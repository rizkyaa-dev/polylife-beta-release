import 'dart:async';
import 'dart:convert';
import 'dart:math';

import 'package:mobile_ver/core/network/api_client.dart';

class AiChatApiException implements Exception {
  const AiChatApiException(
    this.message, {
    required this.statusCode,
    this.code,
  });

  final String message;
  final int statusCode;
  final String? code;

  bool get isEntitlementBlocked => statusCode == 402 || statusCode == 403;

  @override
  String toString() => message;
}

class AiChatService {
  Future<Map<String, dynamic>?> entitlement() async {
    final response = await _retryTimeout(
      () => ApiClient.get('/ai/entitlement'),
    );
    final body = _decode(response.body, response.statusCode);
    final raw = body['entitlement'];
    return raw is Map ? Map<String, dynamic>.from(raw) : null;
  }

  Future<List<Map<String, dynamic>>> sessions() async {
    final response = await _retryTimeout(() => ApiClient.get('/ai/sessions'));
    final body = _decode(response.body, response.statusCode);
    return ((body['sessions'] as List?) ?? const [])
        .whereType<Map>()
        .map((item) => Map<String, dynamic>.from(item))
        .toList();
  }

  Future<Map<String, dynamic>> messages(int sessionId) async {
    final response = await _retryTimeout(
      () => ApiClient.get('/ai/sessions/$sessionId'),
    );
    return _decode(response.body, response.statusCode);
  }

  Future<Map<String, dynamic>> send(String message, {int? sessionId}) async {
    // The server may have accepted the message before the response timed out.
    // Reuse the same request ID so the retry retrieves the original run.
    final payload = {
      'message': message,
      'session_id': sessionId,
      'request_id': _requestId(),
      'stream_reply': true,
    };
    final response = await _retryTimeout(
      () => ApiClient.post('/ai/chat', payload),
    );
    return _decode(response.body, response.statusCode);
  }

  Future<Map<String, dynamic>> run(int runId) async {
    final response = await _retryTimeout(
      () => ApiClient.get('/ai/runs/$runId'),
    );
    return _decode(response.body, response.statusCode, acceptRunning: true);
  }

  Future<T> _retryTimeout<T>(Future<T> Function() request) async {
    try {
      return await request();
    } on TimeoutException {
      return request();
    }
  }

  Map<String, dynamic> _decode(
    String source,
    int statusCode, {
    bool acceptRunning = false,
  }) {
    final decoded = jsonDecode(source);
    if (decoded is! Map) throw const FormatException('Respons AI tidak valid.');
    final body = Map<String, dynamic>.from(decoded);
    final success = statusCode >= 200 && statusCode < 300;
    if (!success && !(acceptRunning && statusCode == 202)) {
      throw AiChatApiException(
        body['message']?.toString() ?? 'Permintaan AI gagal.',
        statusCode: statusCode,
        code: body['code']?.toString(),
      );
    }
    return body;
  }

  String _requestId() {
    final random = Random.secure();
    String group(int length) => List.generate(
      length,
      (_) => random.nextInt(16).toRadixString(16),
    ).join();
    return '${group(8)}-${group(4)}-4${group(3)}-a${group(3)}-${group(12)}';
  }
}
