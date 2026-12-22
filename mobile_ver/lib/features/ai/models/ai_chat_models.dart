import 'dart:math' as math;

class AiWelcomePrompt {
  const AiWelcomePrompt({required this.key, required this.text});

  static const String defaultKey = 'default';
  static const String defaultText = 'Apa yang ingin kamu bereskan?';
  static const AiWelcomePrompt fallback = AiWelcomePrompt(
    key: defaultKey,
    text: defaultText,
  );

  final String key;
  final String text;

  bool get isDefault => key == defaultKey;

  String? get requestKey => isDefault ? null : key;

  static AiWelcomePrompt? tryParse(Object? raw) {
    if (raw is! Map) return null;
    final nested = raw['welcome_prompt'];
    final source = nested is Map ? nested : raw;
    final rawText = source['text']?.toString().trim();
    if (rawText == null || rawText.isEmpty) return null;
    final rawKey = source['key']?.toString().trim();
    return AiWelcomePrompt(
      key: (rawKey == null || rawKey.isEmpty) ? defaultKey : rawKey,
      text: rawText,
    );
  }

  factory AiWelcomePrompt.fromJson(Map<String, dynamic> json) =>
      tryParse(json) ?? fallback;

  @override
  bool operator ==(Object other) =>
      identical(this, other) ||
      other is AiWelcomePrompt && other.key == key && other.text == text;

  @override
  int get hashCode => Object.hash(key, text);
}

class AiProcessStep {
  const AiProcessStep({
    required this.kind,
    required this.status,
    required this.label,
    this.executionMode,
    this.durationMs,
  });

  final String kind;
  final String status;
  final String label;
  final String? executionMode;
  final int? durationMs;

  bool get isToolCall => kind == 'tool_call';

  bool get isClientScript => executionMode == 'client_script';

  bool get isFailed => status == 'failed';

  bool get isRunning => status == 'running';

  static AiProcessStep? tryParse(Object? raw) {
    if (raw is! Map) return null;
    final label = raw['label']?.toString().trim();
    if (label == null || label.isEmpty) return null;
    final kind = raw['kind']?.toString().trim();
    final status = raw['status']?.toString().trim();
    final mode = raw['execution_mode']?.toString().trim();
    final duration = (raw['duration_ms'] as num?)?.toInt();
    return AiProcessStep(
      kind: (kind == null || kind.isEmpty) ? 'thinking' : kind,
      status: (status == null || status.isEmpty) ? 'done' : status,
      label: label,
      executionMode: (mode == null || mode.isEmpty) ? null : mode,
      durationMs: duration != null && duration >= 0 ? duration : null,
    );
  }

  @override
  bool operator ==(Object other) =>
      identical(this, other) ||
      other is AiProcessStep &&
          other.kind == kind &&
          other.status == status &&
          other.label == label &&
          other.executionMode == executionMode &&
          other.durationMs == durationMs;

  @override
  int get hashCode => Object.hash(kind, status, label, executionMode, durationMs);
}

class AiRunProcess {
  const AiRunProcess({
    this.phase,
    this.durationMs,
    required this.steps,
  });

  final String? phase;
  final int? durationMs;
  final List<AiProcessStep> steps;

  bool get hasSteps => steps.isNotEmpty;

  int get scriptCount => steps.where((step) => step.isClientScript).length;

  int get failedScriptCount =>
      steps.where((step) => step.isClientScript && step.isFailed).length;

  String get summaryLabel {
    final buffer = StringBuffer('Proses AI');
    if (durationMs != null) {
      final seconds = math.max(1, (durationMs! / 1000).ceil());
      buffer.write(' · $seconds dtk');
    }
    if (scriptCount > 0) {
      buffer.write(' · $scriptCount skrip');
    }
    if (failedScriptCount > 0) {
      buffer.write(' · $failedScriptCount gagal');
    }
    return buffer.toString();
  }

  static AiRunProcess? tryParse(Object? raw) {
    if (raw is! Map) return null;
    final rawPhase = raw['phase']?.toString().trim();
    final phase = (rawPhase == null || rawPhase.isEmpty) ? null : rawPhase;
    final rawDuration = (raw['duration_ms'] as num?)?.toInt();
    final durationMs =
        rawDuration != null && rawDuration >= 0 ? rawDuration : null;
    final rawSteps = raw['steps'];
    final parsedSteps = rawSteps is List
        ? rawSteps.map(AiProcessStep.tryParse).nonNulls.toList()
        : const <AiProcessStep>[];
    if (parsedSteps.isEmpty && phase == null) return null;
    return AiRunProcess(
      phase: phase,
      durationMs: durationMs,
      steps: List.unmodifiable(parsedSteps),
    );
  }
}

class AiActionReceipt {
  const AiActionReceipt({
    required this.message,
    this.destinationLabel,
    this.destinationRoute,
  });

  final String message;
  final String? destinationLabel;
  final String? destinationRoute;

  static AiActionReceipt? tryParse(Object? raw, {String? toolName}) {
    if (raw is! Map) return null;
    final message = raw['message']?.toString().trim();
    if (message == null || message.isEmpty) return null;
    final rawLabel = raw['destination_label']?.toString().trim();
    final route = AiActionProposal.mobileRouteForTool(toolName ?? '');
    return AiActionReceipt(
      message: message,
      destinationLabel: route != null && rawLabel != null && rawLabel.isNotEmpty
          ? rawLabel
          : null,
      destinationRoute: route,
    );
  }
}

class AiActionProposal {
  const AiActionProposal({
    required this.actionId,
    required this.toolName,
    required this.summary,
    this.signature,
    this.expiresAt,
    required this.status,
    this.receipt,
  });

  final String actionId;
  final String toolName;
  final String summary;
  final String? signature;
  final DateTime? expiresAt;
  final String status;
  final AiActionReceipt? receipt;

  bool get isExpiredByClock =>
      expiresAt != null && !DateTime.now().isBefore(expiresAt!);

  String get effectiveStatus {
    if (status == 'pending' && isExpiredByClock) return 'expired';
    return status;
  }

  bool get isPending => effectiveStatus == 'pending';

  bool get isConfirmed => effectiveStatus == 'confirmed';

  bool get isRejected => effectiveStatus == 'rejected';

  bool get isExpired => effectiveStatus == 'expired';

  String get statusLabel => switch (effectiveStatus) {
    'confirmed' => 'Sudah disimpan',
    'rejected' => 'Dibatalkan',
    'expired' => 'Kedaluwarsa. Minta proposal baru untuk melanjutkan.',
    _ => 'Menunggu konfirmasi',
  };

  AiActionProposal copyWith({
    String? status,
    AiActionReceipt? receipt,
    bool clearSignature = false,
  }) => AiActionProposal(
    actionId: actionId,
    toolName: toolName,
    summary: summary,
    signature: clearSignature ? null : signature,
    expiresAt: expiresAt,
    status: status ?? this.status,
    receipt: receipt ?? this.receipt,
  );

  static String? mobileRouteForTool(String toolName) => switch (toolName) {
    'create_catatan' ||
    'update_catatan' ||
    'archive_note' ||
    'restore_note' => '/catatan',
    'create_todolist' || 'manage_todolist' => '/todo',
    'create_keuangan' || 'update_keuangan' => '/keuangan',
    'set_finance_budget' => '/keuangan/anggaran',
    'create_jadwal' ||
    'update_jadwal' ||
    'duplicate_schedule' ||
    'create_kegiatan' ||
    'update_kegiatan' => '/jadwal',
    'create_reminder' || 'update_reminder' || 'snooze_reminder' => '/reminder',
    'mark_announcement_read' => '/pengumuman',
    _ => null,
  };

  static AiActionProposal? tryParse(Object? raw) {
    if (raw is! Map) return null;
    final actionId = raw['action_id']?.toString().trim();
    if (actionId == null || actionId.isEmpty) return null;
    final toolName = raw['tool_name']?.toString().trim() ?? '';
    final rawSummary = raw['summary']?.toString().trim();
    final rawSignature = raw['signature']?.toString().trim();
    final rawExpires = raw['expires_at']?.toString().trim();
    final expiresAt = rawExpires != null ? DateTime.tryParse(rawExpires) : null;
    final rawStatus = raw['status']?.toString().trim();
    final status = (rawStatus == null || rawStatus.isEmpty)
        ? 'pending'
        : rawStatus;
    return AiActionProposal(
      actionId: actionId,
      toolName: toolName,
      summary: (rawSummary == null || rawSummary.isEmpty)
          ? 'Usulan perubahan data'
          : rawSummary,
      signature: (rawSignature == null || rawSignature.isEmpty)
          ? null
          : rawSignature,
      expiresAt: expiresAt,
      status: status,
      receipt: AiActionReceipt.tryParse(raw['receipt'], toolName: toolName),
    );
  }

  static List<AiActionProposal> parseList(Object? raw) {
    if (raw is! List) return const [];
    return List.unmodifiable(raw.map(tryParse).nonNulls);
  }
}

class AiChatMessage {
  const AiChatMessage({
    this.id,
    required this.role,
    required this.content,
    this.createdAt,
    this.process,
    this.proposals = const [],
  });

  final int? id;
  final String role;
  final String content;
  final DateTime? createdAt;
  final AiRunProcess? process;
  final List<AiActionProposal> proposals;

  bool get isUser => role == 'user';

  bool get isAssistant => role == 'assistant';

  AiChatMessage copyWith({List<AiActionProposal>? proposals}) => AiChatMessage(
    id: id,
    role: role,
    content: content,
    createdAt: createdAt,
    process: process,
    proposals: proposals ?? this.proposals,
  );

  factory AiChatMessage.fromJson(Map<String, dynamic> json) {
    final rawCreated = json['created_at']?.toString();
    return AiChatMessage(
      id: (json['id'] as num?)?.toInt(),
      role: json['role']?.toString() ?? 'assistant',
      content: json['content']?.toString() ?? '',
      createdAt: rawCreated != null ? DateTime.tryParse(rawCreated) : null,
      process: AiRunProcess.tryParse(json['process']),
      proposals: AiActionProposal.parseList(json['proposals']),
    );
  }
}

class AiWorkspaceBootstrap {
  const AiWorkspaceBootstrap({
    required this.sessions,
    required this.welcomePrompt,
  });

  final List<Map<String, dynamic>> sessions;
  final AiWelcomePrompt welcomePrompt;
}
