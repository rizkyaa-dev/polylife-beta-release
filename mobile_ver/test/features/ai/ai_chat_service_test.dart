import 'dart:async';
import 'dart:convert';

import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:mobile_ver/core/storage/local_storage.dart';
import 'package:mobile_ver/features/ai/services/ai_chat_service.dart';

void main() {
  final binding = TestWidgetsFlutterBinding.ensureInitialized();
  const storage = MethodChannel('plugins.it_nomads.com/flutter_secure_storage');

  setUp(() {
    LocalStorage.resetMemoryCacheForTest();
    binding.defaultBinaryMessenger.setMockMethodCallHandler(
      storage,
      (_) async => 'fixture-token',
    );
  });

  tearDown(() {
    binding.defaultBinaryMessenger.setMockMethodCallHandler(storage, null);
  });

  test('retries a timed-out submission with the same request ID', () async {
    final payloads = <Map<String, dynamic>>[];
    final accepted = await http.runWithClient(
      () => AiChatService().send('Ringkas pengeluaran.', sessionId: 12),
      () => MockClient((request) async {
        expect(request.method, 'POST');
        expect(request.url.path, '/api/v1/ai/chat');
        payloads.add(jsonDecode(request.body) as Map<String, dynamic>);
        if (payloads.length == 1) throw TimeoutException('First response lost');
        return http.Response('{"run_id":25,"session_id":12}', 202);
      }),
    );

    expect(accepted['run_id'], 25);
    expect(payloads, hasLength(2));
    expect(payloads.first['request_id'], isNotEmpty);
    expect(payloads.last, payloads.first);
  });

  test('retries a status timeout without losing the completed reply', () async {
    var calls = 0;
    final result = await http.runWithClient(
      () => AiChatService().run(25),
      () => MockClient((request) async {
        expect(request.method, 'GET');
        expect(request.url.path, '/api/v1/ai/runs/25');
        if (++calls == 1) throw TimeoutException('Temporary timeout');
        return http.Response('{"status":"success","reply":"Ringkasan"}', 200);
      }),
    );

    expect(calls, 2);
    expect(result['reply'], 'Ringkasan');
  });

  test('surfaces persistent timeouts after a single retry', () async {
    var calls = 0;
    await expectLater(
      http.runWithClient(
        () => AiChatService().run(25),
        () => MockClient((_) async {
          calls++;
          throw TimeoutException('No response');
        }),
      ),
      throwsA(isA<TimeoutException>()),
    );
    expect(calls, 2);
  });

  test('fetches entitlement summary and parses 402 quota error', () async {
    final entitlement = await http.runWithClient(
      () => AiChatService().entitlement(),
      () => MockClient((request) async {
        expect(request.method, 'GET');
        expect(request.url.path, '/api/v1/ai/entitlement');
        return http.Response(
          '{"entitlement":{"plan_code":"free","plan_name":"Free","monthly_token_limit":60000,"monthly_tokens_remaining":45000}}',
          200,
        );
      }),
    );

    expect(entitlement?['plan_name'], 'Free');
    expect(entitlement?['monthly_tokens_remaining'], 45000);

    await expectLater(
      http.runWithClient(
        () => AiChatService().send('Halo'),
        () => MockClient((_) async => http.Response(
          '{"status":"error","code":"monthly_token_limit_exceeded","message":"Kuota habis."}',
          402,
        )),
      ),
      throwsA(
        isA<AiChatApiException>()
            .having((e) => e.statusCode, 'statusCode', 402)
            .having((e) => e.code, 'code', 'monthly_token_limit_exceeded')
            .having((e) => e.isEntitlementBlocked, 'isEntitlementBlocked', isTrue),
      ),
    );
  });
}
