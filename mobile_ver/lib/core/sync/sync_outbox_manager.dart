import 'dart:convert';

import 'package:mobile_ver/core/security/local_data_crypto.dart';
import 'package:mobile_ver/core/sync/sync_models.dart';
import 'package:mobile_ver/core/sync/sync_service.dart';
import 'package:mobile_ver/core/sync/sync_uuid.dart';
import 'package:sqflite/sqflite.dart';

class SyncOutboxManager {
  const SyncOutboxManager._();

  static Future<void> enqueueUpsert(
    Transaction txn, {
    required int userId,
    required String entityType,
    required String entityLocalUuid,
    required int? entityServerId,
    required String currentSyncStatus,
    required String requestedAction,
    required Map<String, dynamic> payload,
    required int? baseServerVersion,
    required String now,
  }) async {
    final existing = await txn.query(
      'sync_outbox',
      where: 'user_id = ? AND entity_type = ? AND entity_local_uuid = ?',
      whereArgs: [userId, entityType, entityLocalUuid],
      orderBy: 'created_at ASC',
    );

    final inFlight = <Map<String, Object?>>[];
    final queuedIds = <String>[];

    for (final row in existing) {
      final opId = row['operation_id']?.toString() ?? '';
      if (opId.isEmpty) continue;
      if (SyncService.isOperationInFlight(opId)) {
        inFlight.add(row);
      } else {
        queuedIds.add(opId);
      }
    }

    for (final opId in queuedIds) {
      await txn.delete(
        'sync_outbox',
        where: 'operation_id = ?',
        whereArgs: [opId],
      );
    }

    final normalizedServerId =
        (entityServerId != null && entityServerId > 0) ? entityServerId : null;
    final normalizedBaseVersion =
        (normalizedServerId != null &&
            baseServerVersion != null &&
            baseServerVersion > 0)
        ? baseServerVersion
        : null;

    final String nextAction;
    final String? dependsOnOperationId;
    final int? effectiveBaseVersion;

    if (inFlight.isNotEmpty) {
      nextAction = 'update';
      dependsOnOperationId = inFlight.last['operation_id']?.toString();
      effectiveBaseVersion = normalizedBaseVersion;
    } else if (currentSyncStatus == SyncStatus.pendingCreate.wireName ||
        requestedAction == 'create' ||
        normalizedServerId == null) {
      nextAction = 'create';
      dependsOnOperationId = null;
      effectiveBaseVersion = null;
    } else {
      nextAction = 'update';
      dependsOnOperationId = null;
      effectiveBaseVersion = normalizedBaseVersion;
    }

    final payloadJson = entityType == 'catatan'
        ? await LocalDataCrypto.encryptString(userId, jsonEncode(payload))
        : jsonEncode(payload);

    await txn.insert('sync_outbox', {
      'operation_id': SyncUuid.v4(),
      'user_id': userId,
      'entity_type': entityType,
      'entity_local_uuid': entityLocalUuid,
      'entity_server_id': normalizedServerId,
      'action': nextAction,
      'payload_json': payloadJson,
      'base_server_version': effectiveBaseVersion,
      'depends_on_operation_id': dependsOnOperationId,
      'status': 'pending',
      'attempt_count': 0,
      'schema_version': 1,
      'created_at': now,
      'updated_at': now,
      'locked_until': null,
      'error_message': null,
    });
  }

  /// Returns `true` when the local row was never synced and had no in-flight
  /// operation, so the caller can hard-delete the local row immediately.
  static Future<bool> enqueueDelete(
    Transaction txn, {
    required int userId,
    required String entityType,
    required String entityLocalUuid,
    required int? entityServerId,
    required String currentSyncStatus,
    required int? baseServerVersion,
    required String now,
  }) async {
    final existing = await txn.query(
      'sync_outbox',
      where: 'user_id = ? AND entity_type = ? AND entity_local_uuid = ?',
      whereArgs: [userId, entityType, entityLocalUuid],
      orderBy: 'created_at ASC',
    );

    final inFlight = <Map<String, Object?>>[];
    final queuedIds = <String>[];

    for (final row in existing) {
      final opId = row['operation_id']?.toString() ?? '';
      if (opId.isEmpty) continue;
      if (SyncService.isOperationInFlight(opId)) {
        inFlight.add(row);
      } else {
        queuedIds.add(opId);
      }
    }

    for (final opId in queuedIds) {
      await txn.delete(
        'sync_outbox',
        where: 'operation_id = ?',
        whereArgs: [opId],
      );
    }

    final normalizedServerId =
        (entityServerId != null && entityServerId > 0) ? entityServerId : null;

    if (currentSyncStatus == SyncStatus.pendingCreate.wireName &&
        normalizedServerId == null &&
        inFlight.isEmpty) {
      return true;
    }

    final normalizedBaseVersion =
        (normalizedServerId != null &&
            baseServerVersion != null &&
            baseServerVersion > 0)
        ? baseServerVersion
        : null;

    await txn.insert('sync_outbox', {
      'operation_id': SyncUuid.v4(),
      'user_id': userId,
      'entity_type': entityType,
      'entity_local_uuid': entityLocalUuid,
      'entity_server_id': normalizedServerId,
      'action': 'delete',
      'payload_json': '{}',
      'base_server_version': normalizedBaseVersion,
      'depends_on_operation_id': inFlight.isNotEmpty
          ? inFlight.last['operation_id']?.toString()
          : null,
      'status': 'pending',
      'attempt_count': 0,
      'schema_version': 1,
      'created_at': now,
      'updated_at': now,
      'locked_until': null,
      'error_message': null,
    });

    return false;
  }
}
