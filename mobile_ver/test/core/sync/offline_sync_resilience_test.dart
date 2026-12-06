import 'dart:async';
import 'dart:convert';

import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:mobile_ver/core/storage/local_storage.dart';
import 'package:mobile_ver/core/sync/sync_models.dart';
import 'package:mobile_ver/core/sync/sync_outbox_manager.dart';
import 'package:mobile_ver/core/sync/sync_service.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:sqflite/sqflite.dart';

import '../../support/fake_http_api_client.dart';

const _cursor = '2026-10-13T02:00:00Z';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  const secureStorageChannel = MethodChannel(
    'plugins.it_nomads.com/flutter_secure_storage',
  );
  final secureStore = <String, String>{};

  setUp(() {
    LocalStorage.resetMemoryCacheForTest();
    SharedPreferences.setMockInitialValues({});
    secureStore.clear();
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
        .setMockMethodCallHandler(secureStorageChannel, (call) async {
          final args = (call.arguments as Map?)?.cast<Object?, Object?>() ?? {};
          final key = args['key']?.toString();
          switch (call.method) {
            case 'read':
              return key == null ? null : secureStore[key];
            case 'write':
              if (key != null) {
                secureStore[key] = args['value']?.toString() ?? '';
              }
              return null;
            case 'delete':
              if (key != null) {
                secureStore.remove(key);
              }
              return null;
            case 'deleteAll':
              secureStore.clear();
              return null;
            default:
              return null;
          }
        });
  });

  tearDown(() {
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
        .setMockMethodCallHandler(secureStorageChannel, null);
  });

  test(
    'V-LAT-02 legacy multi-mutation outbox drains sequentially without self-conflict',
    () async {
      final db = _ResilienceMemoryDatabase();
      db.table('todo_local').add({
        'local_uuid': 'todo-1',
        'local_int_id': 1,
        'user_id': 1,
        'server_id': 10,
        'title': 'Edit kedua',
        'server_version': 1,
        'sync_status': SyncStatus.pendingDelete.wireName,
        'deleted_locally': 1,
      });
      db.table('sync_outbox').addAll([
        {
          'operation_id': 'op-update-1',
          'user_id': 1,
          'entity_type': 'todolist',
          'entity_local_uuid': 'todo-1',
          'entity_server_id': 10,
          'action': 'update',
          'payload_json': jsonEncode({'nama_item': 'Edit pertama'}),
          'base_server_version': 1,
          'status': 'pending',
          'attempt_count': 0,
          'created_at': '2026-10-13T02:00:01Z',
        },
        {
          'operation_id': 'op-delete-1',
          'user_id': 1,
          'entity_type': 'todolist',
          'entity_local_uuid': 'todo-1',
          'entity_server_id': 10,
          'action': 'delete',
          'payload_json': '{}',
          'base_server_version': 1,
          'status': 'pending',
          'attempt_count': 0,
          'created_at': '2026-10-13T02:00:02Z',
        },
      ]);

      final client = _StatefulServerSyncClient();
      client.serverTodos[10] = {
        'id': 10,
        'sync_uuid': 'todo-1',
        'server_version': 1,
        'nama_item': 'Awal',
        'status': false,
        'created_at': _cursor,
        'updated_at': _cursor,
      };

      await SyncService(client: client, database: db).pushPending(1);

      expect(db.table('sync_outbox'), isEmpty);
      expect(client.conflictCount, 0);
      expect(db.table('todo_local').single['deleted_locally'], 1);
      expect(db.table('todo_local').single['sync_status'], 'synced');
    },
  );

  test(
    'V-LAT-09 HTTP 422 quarantines offending op and still syncs healthy ops in batch',
    () async {
      final db = _ResilienceMemoryDatabase();
      db.table('sync_outbox').addAll([
        {
          'operation_id': 'op-bad',
          'user_id': 1,
          'entity_type': 'todolist',
          'entity_local_uuid': 'todo-bad',
          'action': 'create',
          'payload_json': jsonEncode({'nama_item': ''}),
          'status': 'pending',
          'attempt_count': 0,
          'created_at': '2026-10-13T02:00:01Z',
        },
        {
          'operation_id': 'op-good',
          'user_id': 1,
          'entity_type': 'todolist',
          'entity_local_uuid': 'todo-good',
          'action': 'create',
          'payload_json': jsonEncode({'nama_item': 'Valid Todo'}),
          'status': 'pending',
          'attempt_count': 0,
          'created_at': '2026-10-13T02:00:02Z',
        },
      ]);

      final client = _Batch422Client();
      await SyncService(client: client, database: db).pushPending(1);

      expect(
        db.table('sync_outbox').where((r) => r['operation_id'] == 'op-good'),
        isEmpty,
      );
      expect(
        db
            .table('sync_outbox')
            .where((r) => r['operation_id'] == 'op-bad')
            .single['status'],
        'rejected',
      );
      expect(db.table('todo_local').single['title'], 'Valid Todo');
    },
  );

  test(
    'V-LAT-10 in-flight push does not overwrite concurrent local edit or resurrect delete',
    () async {
      final db = _ResilienceMemoryDatabase();
      db.table('todo_local').add({
        'local_uuid': 'todo-race',
        'local_int_id': 101,
        'user_id': 1,
        'server_id': 55,
        'title': 'Edit 1 (M1)',
        'server_version': 1,
        'sync_status': SyncStatus.pendingUpdate.wireName,
        'deleted_locally': 0,
      });
      db.table('sync_outbox').add({
        'operation_id': 'op-m1',
        'user_id': 1,
        'entity_type': 'todolist',
        'entity_local_uuid': 'todo-race',
        'entity_server_id': 55,
        'action': 'update',
        'payload_json': jsonEncode({'nama_item': 'Edit 1 (M1)'}),
        'base_server_version': 1,
        'status': 'pending',
        'attempt_count': 0,
        'created_at': '2026-10-13T02:00:01Z',
      });

      final entered = Completer<void>();
      final release = Completer<void>();
      final client = _StatefulServerSyncClient()
        ..serverTodos[55] = {
          'id': 55,
          'sync_uuid': 'todo-race',
          'server_version': 1,
          'nama_item': 'Awal',
          'status': false,
          'created_at': _cursor,
          'updated_at': _cursor,
        }
        ..beforePost = () async {
          if (!entered.isCompleted) {
            entered.complete();
            await release.future;
          }
        };

      final pushFuture = SyncService(client: client, database: db).pushPending(1);
      await entered.future;

      // Simulate concurrent local edit M2 while op-m1 is still in-flight
      await db.transaction((txn) async {
        await txn.update(
          'todo_local',
          {
            'title': 'Edit 2 (M2)',
            'sync_status': SyncStatus.pendingUpdate.wireName,
          },
          where: 'local_uuid = ?',
          whereArgs: ['todo-race'],
        );
        await txn.delete(
          'sync_outbox',
          where: 'operation_id = ?',
          whereArgs: ['op-m1'],
        );
        await txn.insert('sync_outbox', {
          'operation_id': 'op-m2',
          'user_id': 1,
          'entity_type': 'todolist',
          'entity_local_uuid': 'todo-race',
          'entity_server_id': 55,
          'action': 'update',
          'payload_json': jsonEncode({'nama_item': 'Edit 2 (M2)'}),
          'base_server_version': 1,
          'depends_on_operation_id': 'op-m1',
          'status': 'pending',
          'attempt_count': 0,
          'created_at': '2026-10-13T02:00:02Z',
        });
      });

      release.complete();
      await pushFuture;

      expect(db.table('todo_local').single['title'], 'Edit 2 (M2)');
      expect(db.table('sync_outbox'), isEmpty);
      expect(client.serverTodos[55]?['nama_item'], 'Edit 2 (M2)');
      expect(client.conflictCount, 0);
    },
  );

  test(
    'V-LAT-02 & V-LAT-09 SyncOutboxManager coalesces offline edits/deletes and rotates operation_id',
    () async {
      final db = _ResilienceMemoryDatabase();
      await db.transaction((txn) async {
        await SyncOutboxManager.enqueueUpsert(
          txn,
          userId: 1,
          entityType: 'todolist',
          entityLocalUuid: 'todo-coal',
          entityServerId: 20,
          currentSyncStatus: SyncStatus.synced.wireName,
          requestedAction: 'update',
          payload: {'nama_item': 'Edit 1'},
          baseServerVersion: 3,
          now: _cursor,
        );
      });
      final firstOpId = db.table('sync_outbox').single['operation_id'] as String;

      await db.transaction((txn) async {
        await SyncOutboxManager.enqueueUpsert(
          txn,
          userId: 1,
          entityType: 'todolist',
          entityLocalUuid: 'todo-coal',
          entityServerId: 20,
          currentSyncStatus: SyncStatus.pendingUpdate.wireName,
          requestedAction: 'update',
          payload: {'nama_item': 'Edit 2'},
          baseServerVersion: 3,
          now: _cursor,
        );
      });
      expect(db.table('sync_outbox'), hasLength(1));
      final secondOpId = db.table('sync_outbox').single['operation_id'] as String;
      expect(secondOpId, isNot(firstOpId));
      expect(db.table('sync_outbox').single['action'], 'update');

      await db.transaction((txn) async {
        final hardDelete = await SyncOutboxManager.enqueueDelete(
          txn,
          userId: 1,
          entityType: 'todolist',
          entityLocalUuid: 'todo-coal',
          entityServerId: 20,
          currentSyncStatus: SyncStatus.pendingUpdate.wireName,
          baseServerVersion: 3,
          now: _cursor,
        );
        expect(hardDelete, isFalse);
      });
      expect(db.table('sync_outbox'), hasLength(1));
      expect(db.table('sync_outbox').single['action'], 'delete');
    },
  );

  test(
    'V-LAT-11 SyncService 401 notifies callback and recoverAuthRequiredOperations unblocks on re-login',
    () async {
      final db = _ResilienceMemoryDatabase();
      db.table('sync_outbox').add({
        'operation_id': 'op-auth-1',
        'user_id': 1,
        'entity_type': 'todolist',
        'entity_local_uuid': 'todo-auth-1',
        'action': 'create',
        'payload_json': jsonEncode({'nama_item': 'After relogin'}),
        'status': 'pending',
        'attempt_count': 0,
        'created_at': _cursor,
      });

      final authEvents = <(int, int)>[];
      final client401 = _StatusSyncClient(401);
      final service401 = SyncService(
        client: client401,
        database: db,
        onAuthRequired: (userId, statusCode, _) async {
          authEvents.add((userId, statusCode));
        },
      );
      await service401.pushPending(1);

      expect(authEvents, [(1, 401)]);
      expect(db.table('sync_outbox').single['status'], 'auth_required');

      // Re-login recovers auth_required rows back to pending and syncs them
      final client200 = _Batch422Client();
      final service200 = SyncService(client: client200, database: db);
      await service200.recoverAuthRequiredOperations(1);
      expect(db.table('sync_outbox').single['status'], 'pending');

      await service200.pushPending(1);
      expect(db.table('sync_outbox'), isEmpty);
      expect(db.table('todo_local').single['title'], 'After relogin');
    },
  );

  test(
    'V-LAT-10 in-flight create + concurrent SyncOutboxManager.enqueueDelete rebases delete without resurrection',
    () async {
      final db = _ResilienceMemoryDatabase();
      db.table('todo_local').add({
        'local_uuid': 'todo-create-del',
        'local_int_id': 202,
        'user_id': 1,
        'server_id': null,
        'title': 'Item Baru',
        'server_version': 0,
        'sync_status': SyncStatus.pendingCreate.wireName,
        'deleted_locally': 0,
      });
      db.table('sync_outbox').add({
        'operation_id': 'op-create-del-1',
        'user_id': 1,
        'entity_type': 'todolist',
        'entity_local_uuid': 'todo-create-del',
        'entity_server_id': null,
        'action': 'create',
        'payload_json': jsonEncode({'nama_item': 'Item Baru'}),
        'base_server_version': null,
        'status': 'pending',
        'attempt_count': 0,
        'created_at': '2026-10-13T02:00:01Z',
      });

      final entered = Completer<void>();
      final release = Completer<void>();
      final client = _StatefulServerSyncClient()
        ..nextCreatedServerId = 77
        ..beforePost = () async {
          if (!entered.isCompleted) {
            entered.complete();
            await release.future;
          }
        };

      final pushFuture = SyncService(client: client, database: db).pushPending(1);
      await entered.future;

      // Concurrent delete while create is in-flight
      await db.transaction((txn) async {
        final shouldHardDelete = await SyncOutboxManager.enqueueDelete(
          txn,
          userId: 1,
          entityType: 'todolist',
          entityLocalUuid: 'todo-create-del',
          entityServerId: null,
          currentSyncStatus: SyncStatus.pendingCreate.wireName,
          baseServerVersion: 0,
          now: '2026-10-13T02:00:02Z',
        );
        expect(shouldHardDelete, isFalse);
        await txn.update(
          'todo_local',
          {
            'deleted_locally': 1,
            'sync_status': SyncStatus.pendingDelete.wireName,
          },
          where: 'local_uuid = ?',
          whereArgs: ['todo-create-del'],
        );
      });

      release.complete();
      await pushFuture;

      expect(db.table('todo_local').single['deleted_locally'], 1);
      expect(db.table('sync_outbox'), isEmpty);
      expect(client.serverTodos[77]?['deleted_at'], isNotNull);
      expect(client.conflictCount, 0);
    },
  );

  test(
    'V-LAT-02 remote conflict updates local server_version so subsequent edit heals cleanly',
    () async {
      final db = _ResilienceMemoryDatabase();
      db.table('todo_local').add({
        'local_uuid': 'todo-conf',
        'local_int_id': 303,
        'user_id': 1,
        'server_id': 88,
        'title': 'Stale Edit',
        'server_version': 1,
        'sync_status': SyncStatus.pendingUpdate.wireName,
        'deleted_locally': 0,
      });
      db.table('sync_outbox').add({
        'operation_id': 'op-conf-1',
        'user_id': 1,
        'entity_type': 'todolist',
        'entity_local_uuid': 'todo-conf',
        'entity_server_id': 88,
        'action': 'update',
        'payload_json': jsonEncode({'nama_item': 'Stale Edit'}),
        'base_server_version': 1,
        'status': 'pending',
        'attempt_count': 0,
        'created_at': '2026-10-13T02:00:01Z',
      });

      final client = _StatefulServerSyncClient()
        ..serverTodos[88] = {
          'id': 88,
          'sync_uuid': 'todo-conf',
          'server_version': 2,
          'nama_item': 'Remote Edit',
          'status': false,
          'created_at': _cursor,
          'updated_at': _cursor,
        };

      await SyncService(client: client, database: db).pushPending(1);

      expect(db.table('todo_local').single['sync_status'], 'conflict');
      expect(db.table('todo_local').single['server_version'], 2);
      expect(client.conflictCount, 1);

      // User edits again using the updated local server_version = 2
      await db.transaction((txn) async {
        await txn.update(
          'todo_local',
          {
            'title': 'Resolved Local Edit',
            'sync_status': SyncStatus.pendingUpdate.wireName,
          },
          where: 'local_uuid = ?',
          whereArgs: ['todo-conf'],
        );
        await SyncOutboxManager.enqueueUpsert(
          txn,
          userId: 1,
          entityType: 'todolist',
          entityLocalUuid: 'todo-conf',
          entityServerId: 88,
          currentSyncStatus: SyncStatus.conflict.wireName,
          requestedAction: 'update',
          payload: {'nama_item': 'Resolved Local Edit'},
          baseServerVersion: db.table('todo_local').single['server_version'] as int,
          now: '2026-10-13T02:00:03Z',
        );
      });

      await SyncService(client: client, database: db).pushPending(1);

      expect(db.table('sync_outbox'), isEmpty);
      expect(db.table('todo_local').single['sync_status'], 'synced');
      expect(db.table('todo_local').single['server_version'], 3);
      expect(client.serverTodos[88]?['nama_item'], 'Resolved Local Edit');
    },
  );
}

class _StatusSyncClient extends FakeHttpApiClient {
  _StatusSyncClient(this.statusCode);
  final int statusCode;

  @override
  Future<http.Response> post(String endpoint, Map<String, dynamic> body) async {
    return http.Response(jsonEncode({'message': 'Unauthorized'}), statusCode);
  }
}

class _StatefulServerSyncClient extends FakeHttpApiClient {
  final Map<int, Map<String, dynamic>> serverTodos = {};
  int nextCreatedServerId = 70;
  int conflictCount = 0;
  Future<void> Function()? beforePost;

  @override
  Future<http.Response> post(String endpoint, Map<String, dynamic> body) async {
    await beforePost?.call();
    final operations = (body['operations'] as List).cast<Map<String, dynamic>>();
    final results = <Map<String, dynamic>>[];

    for (final op in operations) {
      if (op['action'] == 'create') {
        final newId = nextCreatedServerId++;
        final payload = Map<String, dynamic>.from(op['payload'] as Map);
        final created = {
          'id': newId,
          'sync_uuid': op['client_uuid'],
          'server_version': 1,
          'nama_item': payload['nama_item'] ?? 'Created',
          'status': false,
          'created_at': _cursor,
          'updated_at': _cursor,
        };
        serverTodos[newId] = created;
        results.add({
          'operation_id': op['operation_id'],
          'entity_type': 'todolist',
          'status': 'synced',
          'server_id': newId,
          'client_uuid': op['client_uuid'],
          'server_version': 1,
          'record': Map<String, dynamic>.from(created),
        });
        continue;
      }

      final serverId = op['server_id'] as int?;
      final current = serverId == null ? null : serverTodos[serverId];
      if (current != null &&
          op['base_server_version'] != null &&
          op['base_server_version'] != current['server_version']) {
        conflictCount++;
        results.add({
          'operation_id': op['operation_id'],
          'entity_type': op['entity_type'],
          'status': 'conflict',
          'server_id': serverId,
          'client_uuid': op['client_uuid'],
          'server_version': current['server_version'],
          'server_record': current,
          'error': {'message': 'Record sudah berubah di server.'},
        });
        continue;
      }

      if (op['action'] == 'delete' && current != null) {
        current['server_version'] = (current['server_version'] as int) + 1;
        current['deleted_at'] = _cursor;
        results.add({
          'operation_id': op['operation_id'],
          'entity_type': 'todolist',
          'status': 'synced',
          'server_id': serverId,
          'client_uuid': op['client_uuid'],
          'server_version': current['server_version'],
          'record': Map<String, dynamic>.from(current),
        });
        continue;
      }

      if (op['action'] == 'update' && current != null) {
        final payload = Map<String, dynamic>.from(op['payload'] as Map);
        current['nama_item'] = payload['nama_item'] ?? current['nama_item'];
        current['server_version'] = (current['server_version'] as int) + 1;
        results.add({
          'operation_id': op['operation_id'],
          'entity_type': 'todolist',
          'status': 'synced',
          'server_id': serverId,
          'client_uuid': op['client_uuid'],
          'server_version': current['server_version'],
          'record': Map<String, dynamic>.from(current),
        });
      }
    }

    return http.Response(
      jsonEncode({'data': {'operations': results}}),
      200,
    );
  }
}

class _Batch422Client extends FakeHttpApiClient {
  @override
  Future<http.Response> post(String endpoint, Map<String, dynamic> body) async {
    final operations = (body['operations'] as List).cast<Map<String, dynamic>>();
    if (operations.any((op) => op['operation_id'] == 'op-bad')) {
      final badIndex = operations.indexWhere(
        (op) => op['operation_id'] == 'op-bad',
      );
      return http.Response(
        jsonEncode({
          'message': 'Validation failed',
          'errors': {
            'operations.$badIndex.payload.nama_item': ['Required'],
          },
        }),
        422,
      );
    }

    return http.Response(
      jsonEncode({
        'data': {
          'operations': operations.map((op) {
            return {
              'operation_id': op['operation_id'],
              'entity_type': 'todolist',
              'status': 'synced',
              'server_id': 99,
              'client_uuid': op['client_uuid'],
              'server_version': 1,
              'record': {
                'id': 99,
                'sync_uuid': op['client_uuid'],
                'server_version': 1,
                'nama_item': (op['payload'] as Map)['nama_item'],
                'status': false,
                'created_at': _cursor,
                'updated_at': _cursor,
              },
            };
          }).toList(),
        },
      }),
      200,
    );
  }
}

class _ResilienceMemoryDatabase implements Database, Transaction {
  final _tables = <String, List<Map<String, Object?>>>{};
  List<Map<String, Object?>> table(String name) =>
      _tables.putIfAbsent(name, () => []);

  bool _matches(Map<String, Object?> row, String? where, List<Object?>? args) {
    if (where == null) return true;
    final values = args ?? [];
    if (where == 'key = ?') return row['key'] == values[0];
    if (where == 'local_uuid = ?') return row['local_uuid'] == values[0];
    if (where == 'operation_id = ?') return row['operation_id'] == values[0];
    if (where == 'user_id = ? AND status = ?') {
      return row['user_id'] == values[0] && row['status'] == values[1];
    }
    if (where == 'user_id = ? AND local_uuid = ?') {
      return row['user_id'] == values[0] && row['local_uuid'] == values[1];
    }
    if (where == 'user_id = ? AND entity_type = ? AND entity_local_uuid = ?') {
      return row['user_id'] == values[0] &&
          row['entity_type'] == values[1] &&
          row['entity_local_uuid'] == values[2];
    }
    if (where.startsWith('operation_id IN')) {
      return values.contains(row['operation_id']);
    }
    if (where == 'user_id = ? AND deleted_locally = 0') {
      return row['user_id'] == values[0] && row['deleted_locally'] == 0;
    }
    if (where == 'user_id = ? AND status IN (?, ?)') {
      return row['user_id'] == values[0] &&
          values.skip(1).contains(row['status']);
    }
    throw UnsupportedError('Unsupported predicate: $where');
  }

  @override
  Future<List<Map<String, Object?>>> query(
    String name, {
    bool? distinct,
    List<String>? columns,
    String? where,
    List<Object?>? whereArgs,
    String? groupBy,
    String? having,
    String? orderBy,
    int? limit,
    int? offset,
  }) async {
    final rows = table(name).where((row) => _matches(row, where, whereArgs));
    return rows
        .skip(offset ?? 0)
        .take(limit ?? rows.length)
        .map((row) => Map<String, Object?>.from(row))
        .toList();
  }

  @override
  Future<int> insert(
    String name,
    Map<String, Object?> values, {
    String? nullColumnHack,
    ConflictAlgorithm? conflictAlgorithm,
  }) async {
    final key = name == 'sync_metadata'
        ? 'key'
        : (name == 'sync_outbox' ? 'operation_id' : 'local_uuid');
    if (conflictAlgorithm == ConflictAlgorithm.replace) {
      table(name).removeWhere((row) => row[key] == values[key]);
    }
    table(name).add(Map<String, Object?>.from(values));
    return 1;
  }

  @override
  Future<int> delete(
    String name, {
    String? where,
    List<Object?>? whereArgs,
  }) async {
    final previous = table(name).length;
    table(name).removeWhere((row) => _matches(row, where, whereArgs));
    return previous - table(name).length;
  }

  @override
  Future<int> update(
    String name,
    Map<String, Object?> values, {
    String? where,
    List<Object?>? whereArgs,
    ConflictAlgorithm? conflictAlgorithm,
  }) async {
    final rows = table(
      name,
    ).where((row) => _matches(row, where, whereArgs)).toList();
    for (final row in rows) {
      row.addAll(values);
    }
    return rows.length;
  }

  @override
  Future<int> rawUpdate(String sql, [List<Object?>? arguments]) async {
    final args = arguments!;
    final row = table(
      'sync_outbox',
    ).where((row) => row['operation_id'] == args.last).single;
    row['attempt_count'] = (row['attempt_count'] as int) + 1;
    if (args.length == 4) {
      row.addAll({
        'status': args[0],
        'updated_at': args[1],
        'error_message': args[2],
      });
    }
    return 1;
  }

  @override
  Future<T> transaction<T>(
    Future<T> Function(Transaction txn) action, {
    bool? exclusive,
  }) => action(this);

  @override
  dynamic noSuchMethod(Invocation invocation) => super.noSuchMethod(invocation);
}
