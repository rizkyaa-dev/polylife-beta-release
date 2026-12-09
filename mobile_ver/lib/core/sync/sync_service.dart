import 'dart:convert';
import 'dart:math' as math;

import 'package:mobile_ver/core/database/app_database.dart';
import 'package:mobile_ver/core/network/api_client.dart';
import 'package:mobile_ver/core/security/local_data_crypto.dart';
import 'package:mobile_ver/core/sync/sync_models.dart';
import 'package:mobile_ver/core/sync/sync_uuid.dart';
import 'package:sqflite/sqflite.dart';

typedef SyncAuthRequiredCallback =
    Future<void> Function(int userId, int statusCode, String message);

enum _BatchOutcome {
  progressed,
  halted,
}

class SyncService {
  const SyncService({
    HttpApiClient client = const StaticApiClientAdapter(),
    Database? database,
    SyncAuthRequiredCallback? onAuthRequired,
  }) : _client = client,
       _databaseOverride = database,
       _onAuthRequiredOverride = onAuthRequired;

  final HttpApiClient _client;
  final Database? _databaseOverride;
  final SyncAuthRequiredCallback? _onAuthRequiredOverride;

  static final Map<int, Future<void>> _pendingSyncs = {};
  static final Map<int, Future<void>> _refreshes = {};
  static final Set<String> _inFlightOperationIds = <String>{};
  static SyncAuthRequiredCallback? _globalAuthRequiredCallback;

  static const int _pushBatchSize = 25;
  static const int _maxDrainPasses = 8;

  static void setOnAuthRequired(SyncAuthRequiredCallback? callback) {
    _globalAuthRequiredCallback = callback;
  }

  static bool isOperationInFlight(String operationId) =>
      _inFlightOperationIds.contains(operationId);

  Future<Database> get _database async =>
      _databaseOverride ?? await AppDatabase.instance.database;

  Future<void> syncNow(int userId) {
    final existing = _refreshes[userId];
    if (existing != null && identical(_pendingSyncs[userId], existing)) {
      return existing;
    }
    final refresh = _serialize(userId, () async {
      await _pushPending(userId);
      await _pullChanges(userId);
    });
    if (userId > 0) _refreshes[userId] = refresh;
    return refresh;
  }

  Future<void> pushPending(int userId) =>
      _serialize(userId, () => _pushPending(userId));

  Future<void> pullChanges(int userId) =>
      _serialize(userId, () => _pullChanges(userId));

  Future<void> recoverAuthRequiredOperations(int userId) async {
    if (userId <= 0) return;
    final db = await _database;
    final now = DateTime.now().toIso8601String();
    await db.update(
      'sync_outbox',
      {
        'status': 'pending',
        'locked_until': null,
        'error_message': null,
        'updated_at': now,
      },
      where: 'user_id = ? AND status = ?',
      whereArgs: [userId, SyncStatus.authRequired.wireName],
    );
  }

  Future<void> resolveConflictAcceptServer(
    int userId,
    String entityType,
    String localUuid,
  ) async {
    if (userId <= 0 || localUuid.isEmpty) return;
    final db = await _database;
    final table = _tableForEntity(entityType);
    await db.transaction((txn) async {
      await txn.delete(
        'sync_outbox',
        where: 'user_id = ? AND entity_type = ? AND entity_local_uuid = ?',
        whereArgs: [userId, entityType, localUuid],
      );
      if (table != null) {
        await txn.update(
          table,
          {
            'sync_status': SyncStatus.synced.wireName,
            'dirty_at': null,
          },
          where: 'user_id = ? AND local_uuid = ?',
          whereArgs: [userId, localUuid],
        );
      }
    });
    await _pullChanges(userId);
  }

  Future<void> resolveConflictKeepLocal(
    int userId,
    String entityType,
    String localUuid,
  ) async {
    if (userId <= 0 || localUuid.isEmpty) return;
    final db = await _database;
    final table = _tableForEntity(entityType);
    if (table == null) return;
    final rows = await db.query(
      table,
      where: 'user_id = ? AND local_uuid = ?',
      whereArgs: [userId, localUuid],
      limit: 1,
    );
    if (rows.isEmpty) return;
    final latestVersion = _toInt(rows.first['server_version'], fallback: 1);
    final now = DateTime.now().toIso8601String();
    await db.update(
      'sync_outbox',
      {
        'base_server_version': latestVersion > 0 ? latestVersion : null,
        'status': 'pending',
        'locked_until': null,
        'error_message': null,
        'updated_at': now,
      },
      where: 'user_id = ? AND entity_type = ? AND entity_local_uuid = ?',
      whereArgs: [userId, entityType, localUuid],
    );
    await _pushPending(userId);
  }

  Future<void> _serialize(int userId, Future<void> Function() action) {
    if (userId <= 0) return Future<void>.value();
    final previous = _pendingSyncs[userId] ?? Future<void>.value();
    late final Future<void> next;
    next = previous
        .then(
          (_) => action(),
          onError: (Object error, StackTrace stack) => action(),
        )
        .whenComplete(() {
          if (identical(_pendingSyncs[userId], next)) {
            _pendingSyncs.remove(userId);
          }
          if (identical(_refreshes[userId], next)) {
            _refreshes.remove(userId);
          }
        });
    _pendingSyncs[userId] = next;
    return next;
  }

  Future<void> _pushPending(int userId) async {
    final db = await _database;

    for (var pass = 0; pass < _maxDrainPasses; pass++) {
      final rows = await db.query(
        'sync_outbox',
        where: 'user_id = ? AND status IN (?, ?)',
        whereArgs: [userId, 'pending', 'failed'],
        orderBy: 'created_at ASC',
      );

      if (rows.isEmpty) {
        return;
      }

      final pendingOpIds = rows
          .map((row) => row['operation_id']?.toString() ?? '')
          .where((id) => id.isNotEmpty)
          .toSet();

      final now = DateTime.now();
      final eligible = <Map<String, Object?>>[];
      final seenEntities = <String>{};

      for (final row in rows) {
        final opId = row['operation_id']?.toString() ?? '';
        if (opId.isEmpty) continue;

        final dependsOn = row['depends_on_operation_id']?.toString() ?? '';
        if (dependsOn.isNotEmpty &&
            (pendingOpIds.contains(dependsOn) ||
                _inFlightOperationIds.contains(dependsOn))) {
          continue;
        }

        final lockedUntilRaw = row['locked_until']?.toString() ?? '';
        if (lockedUntilRaw.isNotEmpty) {
          final lockedUntil = DateTime.tryParse(lockedUntilRaw);
          if (lockedUntil != null && lockedUntil.isAfter(now)) {
            continue;
          }
        }

        final entityKey =
            '${row['entity_type'] ?? ''}:${row['entity_local_uuid'] ?? opId}';
        if (!seenEntities.add(entityKey)) {
          continue;
        }

        eligible.add(row);
      }

      if (eligible.isEmpty) {
        return;
      }

      var madeProgress = false;
      var halted = false;

      for (var offset = 0; offset < eligible.length; offset += _pushBatchSize) {
        final end = offset + _pushBatchSize < eligible.length
            ? offset + _pushBatchSize
            : eligible.length;
        final result = await _pushBatch(userId, eligible.sublist(offset, end));
        if (result == _BatchOutcome.halted) {
          halted = true;
          break;
        }
        madeProgress = true;
      }

      if (halted || !madeProgress) {
        return;
      }

      // Continue only if remaining outbox rows (e.g. second op on same entity) exist.
      final remaining = await db.query(
        'sync_outbox',
        where: 'user_id = ? AND status IN (?, ?)',
        whereArgs: [userId, 'pending', 'failed'],
        limit: 1,
      );
      if (remaining.isEmpty) {
        return;
      }
    }
  }

  Future<_BatchOutcome> _pushBatch(
    int userId,
    List<Map<String, Object?>> rows,
  ) async {
    final operations = <SyncOutboxOperation>[];
    final rowByOpId = <String, Map<String, Object?>>{};

    for (final row in rows) {
      final operation = await _outboxFromRow(row);
      if (operation == null) {
        await _markRowsFailedWithBackoff(
          [row],
          SyncStatus.rejected.wireName,
          'Cache lokal terenkripsi tidak bisa dibuka.',
        );
        continue;
      }
      operations.add(operation);
      rowByOpId[operation.operationId] = row;
    }

    if (operations.isEmpty) {
      return _BatchOutcome.progressed;
    }

    final batchOpIds = operations.map((op) => op.operationId).toList();
    _inFlightOperationIds.addAll(batchOpIds);

    try {
      final response = await _client.post('/sync/push', {
        'operations': operations.map((item) => item.toApiPayload()).toList(),
      });

      if (response.statusCode == 401 || response.statusCode == 403) {
        await _markRowsAuthRequired(rows, 'Sesi perlu login ulang.');
        await _notifyAuthRequired(
          userId,
          response.statusCode,
          'Sesi berakhir. Silakan login kembali.',
        );
        return _BatchOutcome.halted;
      }

      if (response.statusCode == 422) {
        return await _handle422Batch(userId, rows, operations, response.body);
      }

      if (response.statusCode != 200) {
        await _markRowsFailedWithBackoff(
          rows,
          SyncStatus.failed.wireName,
          'Server menolak sinkronisasi.',
        );
        return _BatchOutcome.halted;
      }

      final decoded = _decodeMap(response.body);
      final rawOps = decoded['data'] is Map
          ? decoded['data']['operations']
          : null;
      final results = rawOps is List
          ? rawOps.whereType<Map>().toList()
          : const <Map>[];

      await (await _database).transaction((txn) async {
        for (final rawResult in results) {
          final result = Map<String, dynamic>.from(rawResult);
          final operationId = result['operation_id']?.toString();
          if (operationId == null || operationId.isEmpty) {
            continue;
          }

          final sentRow = rowByOpId[operationId];
          final sentAction = sentRow?['action']?.toString() ?? '';
          final sentEntityType =
              sentRow?['entity_type']?.toString() ??
              result['entity_type']?.toString() ??
              '';
          final sentLocalUuid = sentRow?['entity_local_uuid']?.toString() ?? '';
          final currentAttempts = _toInt(sentRow?['attempt_count']);

          final status = result['status']?.toString() ?? 'failed';
          if (status == 'synced') {
            await _handleSyncedOperationResult(
              txn,
              userId: userId,
              operationId: operationId,
              entityType: sentEntityType,
              sentLocalUuid: sentLocalUuid,
              sentAction: sentAction,
              result: result,
            );
          } else if (status == 'conflict') {
            await _handleConflictOperationResult(
              txn,
              userId: userId,
              operationId: operationId,
              entityType: sentEntityType,
              sentLocalUuid: sentLocalUuid,
              sentAction: sentAction,
              currentAttempts: currentAttempts,
              result: result,
            );
          } else if (status == 'not_found') {
            if (sentAction == 'delete') {
              await txn.delete(
                'sync_outbox',
                where: 'operation_id = ?',
                whereArgs: [operationId],
              );
            } else {
              await _markOperationInTransaction(
                txn,
                operationId,
                SyncStatus.rejected.wireName,
                _extractErrorMessage(result, 'Record target tidak ditemukan.'),
                currentAttempts: currentAttempts,
                applyBackoff: false,
              );
            }
          } else {
            final retryable = result['retryable'] != false;
            if (!retryable) {
              final promoted = await _tryPromoteDependentAfterFailedCreate(
                txn,
                userId: userId,
                failedOperationId: operationId,
                entityType: sentEntityType,
                localUuid: sentLocalUuid,
                sentAction: sentAction,
              );
              if (!promoted) {
                await _markOperationInTransaction(
                  txn,
                  operationId,
                  SyncStatus.rejected.wireName,
                  _extractErrorMessage(result, 'Sync ditolak server.'),
                  currentAttempts: currentAttempts,
                  applyBackoff: false,
                );
              }
            } else {
              await _markOperationInTransaction(
                txn,
                operationId,
                SyncStatus.failed.wireName,
                _extractErrorMessage(result, 'Sync gagal.'),
                currentAttempts: currentAttempts,
                applyBackoff: true,
              );
            }
          }
        }
      });
      return _BatchOutcome.progressed;
    } catch (_) {
      await _markRowsFailedWithBackoff(
        rows,
        SyncStatus.failed.wireName,
        'Koneksi belum tersedia.',
      );
      return _BatchOutcome.halted;
    } finally {
      _inFlightOperationIds.removeAll(batchOpIds);
    }
  }

  Future<_BatchOutcome> _handle422Batch(
    int userId,
    List<Map<String, Object?>> rows,
    List<SyncOutboxOperation> operations,
    String responseBody,
  ) async {
    final decoded = _decodeMap(responseBody);
    final errors = decoded['errors'];
    final offendingIndices = <int>{};

    if (errors is Map) {
      final pattern = RegExp(r'^operations\.(\d+)(?:\.|$)');
      for (final key in errors.keys) {
        final match = pattern.firstMatch(key.toString());
        if (match != null) {
          final index = int.tryParse(match.group(1)!);
          if (index != null && index >= 0 && index < operations.length) {
            offendingIndices.add(index);
          }
        }
      }
    }

    if (operations.length == 1) {
      await _markRowsFailedWithBackoff(
        rows,
        SyncStatus.rejected.wireName,
        _messageFrom422(decoded),
        applyBackoff: false,
      );
      return _BatchOutcome.progressed;
    }

    if (offendingIndices.isNotEmpty) {
      final badRows = <Map<String, Object?>>[];
      final goodRows = <Map<String, Object?>>[];
      for (var i = 0; i < rows.length; i++) {
        if (offendingIndices.contains(i)) {
          badRows.add(rows[i]);
        } else {
          goodRows.add(rows[i]);
        }
      }
      if (badRows.isNotEmpty) {
        await _markRowsFailedWithBackoff(
          badRows,
          SyncStatus.rejected.wireName,
          _messageFrom422(decoded),
          applyBackoff: false,
        );
      }
      if (goodRows.isEmpty) {
        return _BatchOutcome.progressed;
      }
      return _pushBatch(userId, goodRows);
    }

    // Bisect batch when 422 errors do not carry per-index keys.
    final mid = rows.length ~/ 2;
    final leftOutcome = await _pushBatch(userId, rows.sublist(0, mid));
    if (leftOutcome == _BatchOutcome.halted) {
      return _BatchOutcome.halted;
    }
    return _pushBatch(userId, rows.sublist(mid));
  }

  Future<void> _handleSyncedOperationResult(
    Transaction txn, {
    required int userId,
    required String operationId,
    required String entityType,
    required String sentLocalUuid,
    required String sentAction,
    required Map<String, dynamic> result,
  }) async {
    final deletedCount = await txn.delete(
      'sync_outbox',
      where: 'operation_id = ?',
      whereArgs: [operationId],
    );

    final rawRecord = result['record'];
    final record = rawRecord is Map
        ? Map<String, dynamic>.from(rawRecord)
        : null;
    final resolvedLocalUuid =
        record?['sync_uuid']?.toString().isNotEmpty == true
        ? record!['sync_uuid'].toString()
        : sentLocalUuid;

    final remainingOutbox = resolvedLocalUuid.isEmpty
        ? const <Map<String, Object?>>[]
        : await txn.query(
            'sync_outbox',
            where: 'user_id = ? AND entity_type = ? AND entity_local_uuid = ?',
            whereArgs: [userId, entityType, resolvedLocalUuid],
            orderBy: 'created_at ASC',
          );

    if (deletedCount > 0 && remainingOutbox.isEmpty) {
      if (record != null) {
        await _applyServerRecord(
          txn,
          userId,
          entityType,
          record,
          force: true,
        );
      }
      return;
    }

    // Concurrent local mutation occurred while this operation was in flight:
    // preserve local state and rebase remaining outbox ops to the new server metadata.
    final serverId =
        _toInt(result['server_id']) > 0
            ? _toInt(result['server_id'])
            : _toInt(record?['id']);
    final serverVersion =
        _toInt(result['server_version']) > 0
            ? _toInt(result['server_version'])
            : _toInt(record?['server_version'], fallback: 1);

    final table = _tableForEntity(entityType);
    List<Map<String, Object?>> localRows = const <Map<String, Object?>>[];
    if (table != null && resolvedLocalUuid.isNotEmpty) {
      localRows = await txn.query(
        table,
        where: 'user_id = ? AND local_uuid = ?',
        whereArgs: [userId, resolvedLocalUuid],
        limit: 1,
      );
      if (localRows.isNotEmpty && serverId > 0) {
        await txn.update(
          table,
          {
            'server_id': serverId,
            'server_version': serverVersion,
          },
          where: 'user_id = ? AND local_uuid = ?',
          whereArgs: [userId, resolvedLocalUuid],
        );
      }
    }

    if (remainingOutbox.isNotEmpty && serverId > 0) {
      for (final op in remainingOutbox) {
        final nextOpId = op['operation_id']?.toString() ?? '';
        if (nextOpId.isEmpty) continue;
        await txn.update(
          'sync_outbox',
          {
            'entity_server_id': serverId,
            'base_server_version': serverVersion,
            'depends_on_operation_id': null,
            'updated_at': DateTime.now().toIso8601String(),
          },
          where: 'operation_id = ?',
          whereArgs: [nextOpId],
        );
      }
      return;
    }

    if (localRows.isEmpty &&
        deletedCount == 0 &&
        sentAction == 'create' &&
        remainingOutbox.isEmpty &&
        serverId > 0 &&
        resolvedLocalUuid.isNotEmpty) {
      final now = DateTime.now().toIso8601String();
      await txn.insert('sync_outbox', {
        'operation_id': SyncUuid.v4(),
        'user_id': userId,
        'entity_type': entityType,
        'entity_local_uuid': resolvedLocalUuid,
        'entity_server_id': serverId,
        'action': 'delete',
        'payload_json': '{}',
        'base_server_version': serverVersion,
        'depends_on_operation_id': null,
        'status': 'pending',
        'attempt_count': 0,
        'schema_version': 1,
        'created_at': now,
        'updated_at': now,
        'locked_until': null,
        'error_message': null,
      });
    }
  }

  Future<void> _handleConflictOperationResult(
    Transaction txn, {
    required int userId,
    required String operationId,
    required String entityType,
    required String sentLocalUuid,
    required String sentAction,
    required int currentAttempts,
    required Map<String, dynamic> result,
  }) async {
    final rawServerRecord = result['server_record'];
    final serverRecord = rawServerRecord is Map
        ? Map<String, dynamic>.from(rawServerRecord)
        : null;
    final serverDeleted =
        (serverRecord?['deleted_at']?.toString() ?? '').isNotEmpty;

    if (sentAction == 'delete' && serverDeleted && serverRecord != null) {
      await txn.delete(
        'sync_outbox',
        where: 'operation_id = ?',
        whereArgs: [operationId],
      );
      await _applyServerRecord(
        txn,
        userId,
        entityType,
        serverRecord,
        force: true,
      );
      return;
    }

    await _markOperationInTransaction(
      txn,
      operationId,
      SyncStatus.conflict.wireName,
      _extractErrorMessage(result, 'Konflik data.'),
      currentAttempts: currentAttempts,
      applyBackoff: false,
    );

    final table = _tableForEntity(entityType);
    final localUuid =
        result['client_uuid']?.toString().isNotEmpty == true
            ? result['client_uuid'].toString()
            : sentLocalUuid;
    if (table == null || localUuid.isEmpty) {
      return;
    }

    final latestVersion = _toInt(result['server_version']);
    final updates = <String, Object?>{
      'sync_status': SyncStatus.conflict.wireName,
    };
    if (latestVersion > 0) {
      updates['server_version'] = latestVersion;
    }
    await txn.update(
      table,
      updates,
      where: 'local_uuid = ?',
      whereArgs: [localUuid],
    );
  }

  Future<bool> _tryPromoteDependentAfterFailedCreate(
    Transaction txn, {
    required int userId,
    required String failedOperationId,
    required String entityType,
    required String localUuid,
    required String sentAction,
  }) async {
    if (sentAction != 'create' || localUuid.isEmpty) {
      return false;
    }

    final existing = await txn.query(
      'sync_outbox',
      where: 'user_id = ? AND entity_type = ? AND entity_local_uuid = ?',
      whereArgs: [userId, entityType, localUuid],
      orderBy: 'created_at ASC',
    );

    final followers = existing
        .where((row) => row['operation_id']?.toString() != failedOperationId)
        .toList();
    if (followers.isEmpty) {
      return false;
    }

    await txn.delete(
      'sync_outbox',
      where: 'operation_id = ?',
      whereArgs: [failedOperationId],
    );

    final nextOpId = followers.first['operation_id']?.toString() ?? '';
    if (nextOpId.isEmpty) {
      return false;
    }

    await txn.update(
      'sync_outbox',
      {
        'action': followers.first['action']?.toString() == 'delete'
            ? 'delete'
            : 'create',
        'depends_on_operation_id': null,
        'base_server_version': null,
        'status': 'pending',
        'locked_until': null,
        'updated_at': DateTime.now().toIso8601String(),
      },
      where: 'operation_id = ?',
      whereArgs: [nextOpId],
    );

    return true;
  }

  Future<void> _pullChanges(int userId) async {
    final db = await _database;
    final cursor = await _readCursor(db, userId);

    try {
      final response = await _client.get(
        '/sync/pull?cursor=${Uri.encodeQueryComponent(cursor)}&replay_boundary=1',
      );
      if (response.statusCode == 401 || response.statusCode == 403) {
        await _notifyAuthRequired(
          userId,
          response.statusCode,
          'Sesi berakhir. Silakan login kembali.',
        );
        return;
      }
      if (response.statusCode != 200) {
        return;
      }

      final decoded = _decodeMap(response.body);
      final rawData = decoded['data'];
      if (rawData is! Map) {
        return;
      }

      final data = Map<String, dynamic>.from(rawData);
      final rawEntities = data['entities'];
      if (rawEntities is! Map) {
        return;
      }

      await db.transaction((txn) async {
        for (final entry in rawEntities.entries) {
          final entityType = entry.key.toString();
          final rows = entry.value is List ? entry.value as List : const [];
          for (final rawRow in rows.whereType<Map>()) {
            await _applyServerRecord(
              txn,
              userId,
              entityType,
              Map<String, dynamic>.from(rawRow),
            );
          }
        }

        final nextCursor = data['cursor']?.toString();
        if (nextCursor != null && nextCursor.isNotEmpty) {
          await txn.insert('sync_metadata', {
            'key': syncCursorKey(userId),
            'value': nextCursor,
          }, conflictAlgorithm: ConflictAlgorithm.replace);
        }
      });
    } catch (_) {
      return;
    }
  }

  static Future<void> enqueue(
    Transaction txn, {
    required String operationId,
    required int userId,
    required String entityType,
    required String entityLocalUuid,
    required int? entityServerId,
    required String action,
    required Map<String, dynamic> payload,
    required int? baseServerVersion,
  }) async {
    final now = DateTime.now().toIso8601String();
    final payloadJson = entityType == 'catatan'
        ? await LocalDataCrypto.encryptString(userId, jsonEncode(payload))
        : jsonEncode(payload);

    await txn.insert('sync_outbox', {
      'operation_id': operationId,
      'user_id': userId,
      'entity_type': entityType,
      'entity_local_uuid': entityLocalUuid,
      'entity_server_id': entityServerId,
      'action': action,
      'payload_json': payloadJson,
      'base_server_version':
          (baseServerVersion != null && baseServerVersion > 0)
          ? baseServerVersion
          : null,
      'status': 'pending',
      'attempt_count': 0,
      'schema_version': 1,
      'created_at': now,
      'updated_at': now,
    });
  }

  Future<void> _notifyAuthRequired(
    int userId,
    int statusCode,
    String message,
  ) async {
    final callback = _onAuthRequiredOverride ?? _globalAuthRequiredCallback;
    if (callback != null) {
      await callback(userId, statusCode, message);
    }
  }

  Future<String> _readCursor(Database db, int userId) async {
    final rows = await db.query(
      'sync_metadata',
      columns: ['value'],
      where: 'key = ?',
      whereArgs: [syncCursorKey(userId)],
      limit: 1,
    );

    if (rows.isEmpty) {
      return '1970-01-01T00:00:00Z';
    }

    return rows.first['value']?.toString() ?? '1970-01-01T00:00:00Z';
  }

  Future<void> _markRowsAuthRequired(
    List<Map<String, Object?>> rows,
    String message,
  ) async {
    final db = await _database;
    final now = DateTime.now().toIso8601String();
    final ids = rows
        .map((row) => row['operation_id']?.toString())
        .whereType<String>()
        .toList();
    if (ids.isEmpty) {
      return;
    }

    await db.update(
      'sync_outbox',
      {
        'status': SyncStatus.authRequired.wireName,
        'locked_until': null,
        'updated_at': now,
        'error_message': message,
      },
      where: 'operation_id IN (${List.filled(ids.length, '?').join(',')})',
      whereArgs: ids,
    );
  }

  Future<void> _markRowsFailedWithBackoff(
    List<Map<String, Object?>> rows,
    String status,
    String message, {
    bool applyBackoff = true,
  }) async {
    final db = await _database;
    final now = DateTime.now();
    final nowIso = now.toIso8601String();

    for (final row in rows) {
      final id = row['operation_id']?.toString();
      if (id == null || id.isEmpty) continue;
      final nextAttempts = _toInt(row['attempt_count']) + 1;
      await db.update(
        'sync_outbox',
        {
          'status': status,
          'attempt_count': nextAttempts,
          'locked_until': applyBackoff
              ? _nextLockedUntil(now, nextAttempts)
              : null,
          'updated_at': nowIso,
          'error_message': message,
        },
        where: 'operation_id = ?',
        whereArgs: [id],
      );
    }
  }

  Future<void> _markOperationInTransaction(
    Transaction txn,
    String operationId,
    String status,
    String? message, {
    required int currentAttempts,
    required bool applyBackoff,
  }) async {
    final now = DateTime.now();
    final nextAttempts = currentAttempts + 1;
    await txn.update(
      'sync_outbox',
      {
        'status': status,
        'attempt_count': nextAttempts,
        'locked_until': applyBackoff
            ? _nextLockedUntil(now, nextAttempts)
            : null,
        'updated_at': now.toIso8601String(),
        'error_message': message,
      },
      where: 'operation_id = ?',
      whereArgs: [operationId],
    );
  }

  String _nextLockedUntil(DateTime now, int nextAttempts) {
    final exponent = math.min(6, math.max(0, nextAttempts - 1));
    final delaySeconds = math.min(300, 5 * (1 << exponent));
    return now.add(Duration(seconds: delaySeconds)).toIso8601String();
  }

  String _extractErrorMessage(Map<String, dynamic> result, String fallback) {
    final error = result['error'];
    if (error is Map && error['message'] != null) {
      return error['message'].toString();
    }
    return fallback;
  }

  String _messageFrom422(Map<String, dynamic> decoded) {
    final errors = decoded['errors'];
    if (errors is Map && errors.isNotEmpty) {
      final first = errors.values.first;
      if (first is List && first.isNotEmpty) {
        return first.first.toString();
      }
      return first.toString();
    }
    return decoded['message']?.toString() ?? 'Payload operasi sync tidak valid.';
  }

  Future<void> _applyServerRecord(
    Transaction txn,
    int userId,
    String entityType,
    Map<String, dynamic> record, {
    bool force = false,
  }) async {
    final table = _tableForEntity(entityType);
    if (table == null) {
      return;
    }

    final localUuid = record['sync_uuid']?.toString();
    if (localUuid == null || localUuid.isEmpty) {
      return;
    }

    final existing = await txn.query(
      table,
      where: 'local_uuid = ?',
      whereArgs: [localUuid],
      limit: 1,
    );

    if (!force && existing.isNotEmpty) {
      final status = existing.first['sync_status']?.toString();
      if (status != null && status != SyncStatus.synced.wireName) {
        return;
      }
      // A replay must never regress a newer acknowledged server version.
      final localVersion = _toInt(existing.first['server_version']);
      if (localVersion > _toInt(record['server_version'], fallback: 1)) {
        return;
      }
    }

    final row = await _localRowFromServer(entityType, userId, record);
    if (row == null) {
      return;
    }

    final localId = existing.isEmpty ? null : existing.first['local_int_id'];
    if (localId is int && (entityType == 'todolist' || entityType == 'jadwal')) {
      // A visible offline draft can still be addressed by its original ID
      // after the server assigns an ID and before the next list refresh.
      row['local_int_id'] = localId;
    }
    await txn.insert(table, row, conflictAlgorithm: ConflictAlgorithm.replace);
  }

  Future<SyncOutboxOperation?> _outboxFromRow(Map<String, Object?> row) async {
    final entityType = row['entity_type']?.toString() ?? '';
    final userId = (row['user_id'] as num?)?.toInt() ?? 0;
    final payloadJson = row['payload_json']?.toString() ?? '{}';
    final decodedPayload = await _decodePayload(
      userId: userId,
      entityType: entityType,
      payloadJson: payloadJson,
    );
    if (decodedPayload == null) {
      return null;
    }

    return SyncOutboxOperation(
      operationId: row['operation_id']?.toString() ?? '',
      userId: userId,
      entityType: entityType,
      entityLocalUuid: row['entity_local_uuid']?.toString() ?? '',
      entityServerId: (row['entity_server_id'] as num?)?.toInt(),
      action: row['action']?.toString() ?? '',
      payload: decodedPayload,
      baseServerVersion: (row['base_server_version'] as num?)?.toInt(),
      status: row['status']?.toString() ?? 'pending',
      attemptCount: (row['attempt_count'] as num?)?.toInt() ?? 0,
    );
  }

  Future<Map<String, dynamic>?> _localRowFromServer(
    String entityType,
    int userId,
    Map<String, dynamic> json,
  ) async {
    final deleted = (json['deleted_at']?.toString() ?? '').isNotEmpty;
    final base = <String, dynamic>{
      'local_uuid': json['sync_uuid']?.toString() ?? '',
      'local_int_id': _toInt(json['id']) > 0
          ? _toInt(json['id'])
          : _localIntId(json['sync_uuid']?.toString() ?? ''),
      'user_id': userId,
      'server_id': _toInt(json['id']),
      'server_version': _toInt(json['server_version'], fallback: 1),
      'sync_status': SyncStatus.synced.wireName,
      'deleted_locally': deleted ? 1 : 0,
      'created_at': json['created_at']?.toString(),
      'updated_at': json['updated_at']?.toString(),
      'dirty_at': null,
    };

    switch (entityType) {
      case 'catatan':
        final showPreview = _toBool(json['show_preview']);
        final preview = json['preview_isi']?.toString() ?? '';
        return {
          ...base,
          'judul': json['judul']?.toString() ?? '',
          'isi': await LocalDataCrypto.encryptString(
            userId,
            json['isi']?.toString() ?? '',
          ),
          'preview_isi': await LocalDataCrypto.encryptString(
            userId,
            showPreview ? preview : '',
          ),
          'show_preview': showPreview ? 1 : 0,
          'has_full_isi': _toBool(json['has_full_isi']) ? 1 : 0,
          'tanggal': json['tanggal']?.toString() ?? '',
          'status_sampah': _toBool(json['status_sampah']) ? 1 : 0,
        };
      case 'keuangan':
        return {
          ...base,
          'jenis': json['jenis']?.toString() ?? 'pengeluaran',
          'kategori': json['kategori']?.toString() ?? '',
          'deskripsi': json['deskripsi']?.toString(),
          'nominal': _toDouble(json['nominal']),
          'tanggal': json['tanggal']?.toString() ?? '',
        };
      case 'todolist':
        final reminderAt = json['reminder_at']?.toString();
        return {
          ...base,
          'title': json['nama_item']?.toString() ?? '',
          'description': '',
          'completed': _toBool(json['status']) ? 1 : 0,
          'due_at': reminderAt == null || reminderAt.isEmpty
              ? null
              : reminderAt,
          'priority':
              _toBool(json['reminder_enabled']) || (reminderAt ?? '').isNotEmpty
              ? 'high'
              : 'normal',
        };
      case 'jadwal':
        return {
          ...base,
          'title': json['title']?.toString() ?? '',
          'type': json['type']?.toString() ?? 'personal',
          'start_at':
              json['start_at']?.toString() ?? DateTime.now().toIso8601String(),
          'end_at':
              json['end_at']?.toString() ??
              DateTime.now().add(const Duration(hours: 1)).toIso8601String(),
          'location': json['location']?.toString() ?? '',
          'notes': json['notes']?.toString() ?? '',
          'completed': _toBool(json['completed']) ? 1 : 0,
          'matkul_names_json': _encodeList(json['matkul_names']),
          'primary_matkul_json': _encodeNullableMap(json['primary_matkul']),
          'matkul_previews_json': _encodeList(json['matkul_previews']),
        };
      case 'reminder':
        final targetType = json['target_type']?.toString() ?? 'todolist';
        final serverId = _toInt(json['id']);
        return {
          ...base,
          'local_int_id': serverId > 0
              ? serverId
              : _localIntId(json['sync_uuid']?.toString() ?? ''),
          'target_type': targetType,
          'target_server_id': null,
          'title': json['title']?.toString() ?? 'Reminder',
          'target_label': json['target_label']?.toString() ?? 'Reminder',
          'target_context': json['target_context']?.toString() ?? '',
          'destination':
              json['destination']?.toString() ??
              (targetType == 'jadwal' || targetType == 'kegiatan'
                  ? 'jadwal'
                  : 'todo'),
          'active': _toBool(json['active']) ? 1 : 0,
          'scheduled_at': json['scheduled_at']?.toString(),
          'scheduled_label': json['scheduled_label']?.toString() ?? '',
        };
      default:
        return null;
    }
  }

  static String? _tableForEntity(String entityType) {
    switch (entityType) {
      case 'catatan':
        return 'catatan_local';
      case 'keuangan':
        return 'keuangan_local';
      case 'todolist':
        return 'todo_local';
      case 'jadwal':
        return 'jadwal_local';
      case 'reminder':
        return 'reminder_local';
      default:
        return null;
    }
  }

  static Map<String, dynamic> _decodeMap(String source) {
    try {
      final decoded = jsonDecode(source);
      if (decoded is Map<String, dynamic>) return decoded;
      if (decoded is Map) return Map<String, dynamic>.from(decoded);
    } catch (_) {
      // fall through
    }
    return <String, dynamic>{};
  }

  static String _encodeList(Object? value) {
    if (value is List) {
      return jsonEncode(value);
    }

    return '[]';
  }

  static String? _encodeNullableMap(Object? value) {
    if (value is Map) {
      return jsonEncode(value);
    }

    return null;
  }

  Future<Map<String, dynamic>?> _decodePayload({
    required int userId,
    required String entityType,
    required String payloadJson,
  }) async {
    if (entityType != 'catatan') {
      return _decodeMap(payloadJson);
    }

    final decrypted = await LocalDataCrypto.tryDecryptString(
      userId,
      payloadJson,
    );
    if (decrypted == null) {
      return null;
    }

    return _decodeMap(decrypted);
  }

  static int _toInt(Object? value, {int fallback = 0}) {
    if (value is int) return value;
    if (value is num) return value.toInt();
    return int.tryParse((value ?? '').toString()) ?? fallback;
  }

  static double _toDouble(Object? value) {
    if (value is num) return value.toDouble();
    return double.tryParse((value ?? '').toString()) ?? 0;
  }

  static bool _toBool(Object? value) {
    return value == true || value == 1 || value == '1' || value == 'true';
  }

  static int _localIntId(String value) {
    var hash = 0;
    for (final code in value.codeUnits) {
      hash = 0x1fffffff & (hash + code);
      hash = 0x1fffffff & (hash + ((0x0007ffff & hash) << 10));
      hash ^= hash >> 6;
    }
    return -hash.abs();
  }
}
