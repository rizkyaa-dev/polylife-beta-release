import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile_ver/features/ai/models/ai_assistant_preferences.dart';
import 'package:mobile_ver/features/ai/models/ai_chat_models.dart';
import 'package:mobile_ver/features/ai/services/ai_chat_service.dart';
import 'package:mobile_ver/features/ai/views/ai_chat_screen.dart';
import 'package:mobile_ver/features/ai/widgets/ai_proposal_card.dart';

class _ProposalChatService extends AiChatService {
  int confirmCalls = 0;
  int rejectCalls = 0;

  @override
  Future<AiAssistantPreferences> assistantPreferences() async {
    throw const AiChatApiException('Not configured', statusCode: 404);
  }

  @override
  Future<AiWelcomePrompt> welcomePrompt() async => AiWelcomePrompt.fallback;

  @override
  Future<Map<String, dynamic>?> entitlement() async => null;

  @override
  Future<List<Map<String, dynamic>>> sessions() async => [
    {'id': 42, 'title': 'Usulan catatan'},
  ];

  @override
  Future<Map<String, dynamic>> messages(int sessionId) async => {
    'messages': [
      {'role': 'user', 'content': 'Buatkan catatan sistem informasi'},
      {
        'role': 'assistant',
        'content': 'Silakan konfirmasi usulan catatan berikut.',
        'proposals': [
          {
            'action_id': 'act_mobile_01',
            'tool_name': 'create_catatan',
            'summary': 'Catatan: Materi Sistem Informasi',
            'signature': 'sig_abc123',
            'expires_at': DateTime.now()
                .add(const Duration(minutes: 15))
                .toIso8601String(),
            'status': 'pending',
          },
        ],
      },
    ],
  };

  @override
  Future<Map<String, dynamic>> confirmProposal({
    required String actionId,
    required String signature,
  }) async {
    confirmCalls++;
    return {
      'status': 'success',
      'action_id': actionId,
      'message': 'Catatan berhasil disimpan.',
      'receipt': {
        'message': 'Catatan berhasil disimpan.',
        'destination_label': 'Buka Catatan',
      },
    };
  }

  @override
  Future<Map<String, dynamic>> rejectProposal({
    required String actionId,
  }) async {
    rejectCalls++;
    return {
      'status': 'success',
      'action_id': actionId,
      'message': 'Proposal aksi telah dibatalkan.',
    };
  }
}

void main() {
  testWidgets('confirm flow transitions card to saved and triggers refresh', (
    tester,
  ) async {
    final service = _ProposalChatService();
    String? refreshedRoute;

    await tester.pumpWidget(
      MaterialApp(
        home: AiChatScreen(
          service: service,
          onProposalConfirmed: (route) => refreshedRoute = route,
        ),
      ),
    );
    await tester.pumpAndSettle();

    await tester.tap(find.byTooltip('Riwayat percakapan'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Usulan catatan'));
    await tester.pumpAndSettle();

    expect(find.text('Menunggu konfirmasi'), findsOneWidget);
    expect(find.text('Catatan: Materi Sistem Informasi'), findsOneWidget);
    expect(find.text('Konfirmasi & simpan'), findsOneWidget);
    expect(find.text('Batalkan'), findsOneWidget);

    await tester.tap(find.text('Konfirmasi & simpan'));
    await tester.pumpAndSettle();

    expect(service.confirmCalls, 1);
    expect(refreshedRoute, '/catatan');
    expect(find.text('Sudah disimpan'), findsOneWidget);
    expect(find.text('Catatan berhasil disimpan.'), findsOneWidget);
    expect(find.text('Buka Catatan'), findsOneWidget);
    expect(find.text('Konfirmasi & simpan'), findsNothing);
  });

  testWidgets('reject flow cancels pending proposal', (tester) async {
    final service = _ProposalChatService();

    await tester.pumpWidget(
      MaterialApp(home: AiChatScreen(service: service)),
    );
    await tester.pumpAndSettle();

    await tester.tap(find.byTooltip('Riwayat percakapan'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Usulan catatan'));
    await tester.pumpAndSettle();

    await tester.tap(find.text('Batalkan'));
    await tester.pumpAndSettle();

    expect(service.rejectCalls, 1);
    expect(find.text('Dibatalkan'), findsOneWidget);
    expect(find.text('Konfirmasi & simpan'), findsNothing);
  });

  testWidgets('expired proposal hides actions and confirm failure shows error', (
    tester,
  ) async {
    final expired = AiActionProposal(
      actionId: 'act_expired',
      toolName: 'create_catatan',
      summary: 'Catatan: Lama',
      status: 'pending',
      expiresAt: DateTime.now().subtract(const Duration(minutes: 1)),
    );

    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(body: AiProposalCard(proposal: expired)),
      ),
    );
    expect(
      find.text('Kedaluwarsa. Minta proposal baru untuk melanjutkan.'),
      findsOneWidget,
    );
    expect(find.text('Konfirmasi & simpan'), findsNothing);

    final active = AiActionProposal(
      actionId: 'act_fail',
      toolName: 'create_catatan',
      summary: 'Catatan: Gagal',
      signature: 'sig',
      status: 'pending',
      expiresAt: DateTime.now().add(const Duration(minutes: 10)),
    );

    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: AiProposalCard(
            proposal: active,
            onConfirm: (_) async {
              throw const AiChatApiException(
                'Proposal sudah diproses.',
                statusCode: 422,
              );
            },
          ),
        ),
      ),
    );

    await tester.tap(find.text('Konfirmasi & simpan'));
    await tester.pumpAndSettle();

    expect(find.text('Proposal sudah diproses.'), findsOneWidget);
    expect(find.text('Konfirmasi & simpan'), findsOneWidget);
  });

  test('mobileRouteForTool maps supported mobile routes only', () {
    expect(AiActionProposal.mobileRouteForTool('create_catatan'), '/catatan');
    expect(AiActionProposal.mobileRouteForTool('create_todolist'), '/todo');
    expect(AiActionProposal.mobileRouteForTool('create_keuangan'), '/keuangan');
    expect(
      AiActionProposal.mobileRouteForTool('set_finance_budget'),
      '/keuangan/anggaran',
    );
    expect(AiActionProposal.mobileRouteForTool('create_jadwal'), '/jadwal');
    expect(AiActionProposal.mobileRouteForTool('create_reminder'), '/reminder');
    expect(
      AiActionProposal.mobileRouteForTool('mark_announcement_read'),
      '/pengumuman',
    );
    expect(AiActionProposal.mobileRouteForTool('create_tugas'), isNull);
    expect(AiActionProposal.mobileRouteForTool('create_course'), isNull);
    expect(
      AiActionProposal.mobileRouteForTool('record_academic_result'),
      isNull,
    );
  });
}
