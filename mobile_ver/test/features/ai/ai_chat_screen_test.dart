import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile_ver/features/ai/services/ai_chat_service.dart';
import 'package:mobile_ver/features/ai/views/ai_chat_screen.dart';

class _ChatService extends AiChatService {
  final sent = <String>[];
  int polls = 0;

  @override
  Future<List<Map<String, dynamic>>> sessions() async => [
    {'id': 17, 'title': 'Jadwal minggu ini'},
  ];

  @override
  Future<Map<String, dynamic>> messages(int sessionId) async => {
    'messages': [
      {'role': 'user', 'content': 'Apa jadwal kuliah saya?'},
      {'role': 'assistant', 'content': 'Kuliah berikutnya hari Senin.'},
    ],
  };

  @override
  Future<Map<String, dynamic>> send(String message, {int? sessionId}) async {
    sent.add(message);
    return {'session_id': 17, 'run_id': 3};
  }

  @override
  Future<Map<String, dynamic>> run(int runId) async => ++polls == 1
      ? {'status': 'running', 'partial_reply': 'Jadwal berikutnya'}
      : {'status': 'success', 'reply': 'Jadwal berikutnya hari Senin.'};
}

void main() {
  for (final brightness in Brightness.values) {
    testWidgets(
      'compose, stream and open history on a narrow ${brightness.name} screen',
      (tester) async {
        final service = _ChatService();
        tester.view.devicePixelRatio = 1;
        tester.view.physicalSize = const Size(320, 640);
        addTearDown(tester.view.reset);

        await tester.pumpWidget(
          MaterialApp(
            theme: ThemeData(brightness: brightness),
            home: AiChatScreen(service: service),
          ),
        );
        await tester.pumpAndSettle();
        final send = find.byTooltip('Kirim pesan');
        bool canSend() =>
            tester
                .widget<IconButton>(
                  find.widgetWithIcon(IconButton, Icons.arrow_upward_rounded),
                )
                .onPressed !=
            null;
        expect(canSend(), isFalse);
        await tester.tap(find.text('Cek jadwal kuliah'));
        await tester.pump();
        expect(
          tester.widget<TextField>(find.byType(TextField)).controller!.text,
          contains('jadwal'),
        );
        expect(service.sent, isEmpty);

        tester.view.viewInsets = const FakeViewPadding(bottom: 270);
        await tester.enterText(
          find.byType(TextField),
          'Cek jadwal saya\nuntuk minggu ini.',
        );
        await tester.pumpAndSettle();
        expect(tester.getBottomRight(send).dy, lessThanOrEqualTo(370));
        expect(canSend(), isTrue);
        await tester.tap(send);
        await tester.pump();
        expect(service.sent, ['Cek jadwal saya\nuntuk minggu ini.']);
        expect(canSend(), isFalse);
        await tester.pump(const Duration(seconds: 1));
        await tester.pump();
        expect(find.text('Jadwal berikutnya'), findsOneWidget);
        await tester.pump(const Duration(seconds: 1));
        await tester.pumpAndSettle();
        expect(find.text('Jadwal berikutnya hari Senin.'), findsOneWidget);
        expect(find.text('Sedang menyiapkan jawaban…'), findsNothing);

        tester.view.resetViewInsets();
        await tester.tap(find.byTooltip('Riwayat percakapan'));
        await tester.pumpAndSettle();
        await tester.tap(find.text('Jadwal minggu ini'));
        await tester.pumpAndSettle();
        expect(find.text('Kuliah berikutnya hari Senin.'), findsOneWidget);
        await tester.tap(find.byTooltip('Percakapan baru'));
        await tester.pumpAndSettle();
        expect(find.text('Cek jadwal kuliah'), findsOneWidget);
        expect(tester.takeException(), isNull);
      },
    );
  }
}
