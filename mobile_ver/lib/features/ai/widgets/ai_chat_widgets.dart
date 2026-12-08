import 'package:flutter/material.dart';
import 'package:mobile_ver/core/theme/app_theme_tokens.dart';

class PolyBotMark extends StatelessWidget {
  const PolyBotMark({super.key, required this.size});

  final double size;

  @override
  Widget build(BuildContext context) => ExcludeSemantics(
    child: Container(
      width: size,
      height: size,
      decoration: BoxDecoration(
        borderRadius: BorderRadius.circular(size * .32),
        gradient: LinearGradient(
          begin: Alignment.topLeft,
          end: Alignment.bottomRight,
          colors: [
            context.appPrimary,
            Color.lerp(context.appPrimary, const Color(0xFF312E81), .58)!,
          ],
        ),
      ),
      child: Icon(
        Icons.auto_awesome_rounded,
        size: size * .58,
        color: Colors.white,
      ),
    ),
  );
}

class AiChatWelcome extends StatelessWidget {
  const AiChatWelcome({super.key, required this.onSelect});

  final ValueChanged<String> onSelect;

  @override
  Widget build(BuildContext context) {
    final suggestions = [
      (
        Icons.calendar_month_outlined,
        context.appPrimary,
        context.appPrimarySoft,
        'Cek jadwal kuliah',
        'Apa jadwal kuliah saya berikutnya?',
      ),
      (
        Icons.checklist_rounded,
        context.appSuccess,
        context.appSuccessSoft,
        'Urutkan tugas saya',
        'Bantu urutkan tugas saya berdasarkan tenggat terdekat.',
      ),
      (
        Icons.account_balance_wallet_outlined,
        context.appWarning,
        context.appWarningSoft,
        'Ringkas pengeluaran',
        'Ringkas pengeluaran saya bulan ini.',
      ),
    ];
    return Center(
      child: SingleChildScrollView(
        padding: const EdgeInsets.symmetric(horizontal: 24, vertical: 18),
        child: ConstrainedBox(
          constraints: const BoxConstraints(maxWidth: 420),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            mainAxisSize: MainAxisSize.min,
            children: [
              const PolyBotMark(size: 54),
              const SizedBox(height: 18),
              Text(
                'Mau bahas apa\nhari ini?',
                style: TextStyle(
                  fontSize: 32,
                  height: 1.13,
                  letterSpacing: -1.0,
                  fontWeight: FontWeight.w800,
                  color: context.appText,
                ),
              ),
              const SizedBox(height: 22),
              Material(
                color: context.appSurface,
                clipBehavior: Clip.antiAlias,
                shape: RoundedRectangleBorder(
                  borderRadius: BorderRadius.circular(20),
                  side: BorderSide(color: context.appBorder),
                ),
                child: Column(
                  children: [
                    for (var i = 0; i < suggestions.length; i++) ...[
                      if (i != 0)
                        Divider(
                          height: 1,
                          indent: 64,
                          color: context.appBorder,
                        ),
                      InkWell(
                        onTap: () => onSelect(suggestions[i].$5),
                        child: Padding(
                          padding: const EdgeInsets.symmetric(
                            horizontal: 14,
                            vertical: 12,
                          ),
                          child: Row(
                            children: [
                              Container(
                                width: 36,
                                height: 36,
                                decoration: BoxDecoration(
                                  color: suggestions[i].$3,
                                  borderRadius: BorderRadius.circular(11),
                                ),
                                child: Icon(
                                  suggestions[i].$1,
                                  color: suggestions[i].$2,
                                  size: 20,
                                ),
                              ),
                              const SizedBox(width: 12),
                              Expanded(
                                child: Text(
                                  suggestions[i].$4,
                                  style: TextStyle(
                                    fontSize: 15,
                                    fontWeight: FontWeight.w600,
                                    color: context.appText,
                                  ),
                                ),
                              ),
                              Icon(
                                Icons.north_west_rounded,
                                size: 16,
                                color: context.appMuted,
                              ),
                            ],
                          ),
                        ),
                      ),
                    ],
                  ],
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class AiUserMessage extends StatelessWidget {
  const AiUserMessage({super.key, required this.text});

  final String text;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.only(left: 42, bottom: 18),
    child: Align(
      alignment: Alignment.centerRight,
      child: Container(
        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 11),
        decoration: BoxDecoration(
          color: Color.alphaBlend(
            context.appPrimary.withValues(
              alpha: context.isDarkMode ? .22 : .12,
            ),
            context.appSurface,
          ),
          borderRadius: const BorderRadius.only(
            topLeft: Radius.circular(20),
            topRight: Radius.circular(20),
            bottomLeft: Radius.circular(20),
            bottomRight: Radius.circular(6),
          ),
        ),
        child: SelectableText(
          text,
          style: TextStyle(fontSize: 16, height: 1.45, color: context.appText),
        ),
      ),
    ),
  );
}

class AiChatReply extends StatelessWidget {
  const AiChatReply({super.key, this.text});

  final String? text;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.only(bottom: 24),
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Row(
          children: [
            const PolyBotMark(size: 23),
            const SizedBox(width: 8),
            Text(
              'PolyBot',
              style: TextStyle(
                fontSize: 13,
                fontWeight: FontWeight.w700,
                color: context.appText,
              ),
            ),
          ],
        ),
        const SizedBox(height: 8),
        if (text != null)
          SelectableText(
            text!,
            style: TextStyle(
              fontSize: 16,
              height: 1.55,
              color: context.appText,
            ),
          )
        else
          Row(
            children: [
              SizedBox.square(
                dimension: 13,
                child: CircularProgressIndicator(
                  strokeWidth: 2,
                  color: context.appPrimary,
                ),
              ),
              const SizedBox(width: 8),
              Flexible(
                child: Text(
                  'Sedang menyiapkan jawaban…',
                  style: TextStyle(color: context.appMuted, fontSize: 14),
                ),
              ),
            ],
          ),
      ],
    ),
  );
}

class AiChatComposer extends StatelessWidget {
  const AiChatComposer({
    super.key,
    required this.controller,
    required this.focus,
    required this.enabled,
    required this.onSend,
  });

  final TextEditingController controller;
  final FocusNode focus;
  final bool enabled;
  final VoidCallback onSend;

  @override
  Widget build(BuildContext context) => Container(
    width: double.infinity,
    decoration: BoxDecoration(
      color: context.appSurface,
      border: Border(top: BorderSide(color: context.appBorder)),
    ),
    child: SafeArea(
      top: false,
      left: false,
      right: false,
      child: Center(
        child: ConstrainedBox(
          constraints: const BoxConstraints(maxWidth: 720),
          child: Padding(
            padding: const EdgeInsets.fromLTRB(12, 9, 12, 10),
            child: ListenableBuilder(
              listenable: focus,
              builder: (_, child) => DecoratedBox(
                decoration: BoxDecoration(
                  color: context.appSurfaceAlt,
                  borderRadius: BorderRadius.circular(25),
                  border: Border.all(
                    color: focus.hasFocus
                        ? context.appPrimary
                        : context.appBorder,
                    width: focus.hasFocus ? 1.5 : 1,
                  ),
                ),
                child: child,
              ),
              child: Padding(
                padding: const EdgeInsets.fromLTRB(16, 3, 3, 3),
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.end,
                  children: [
                    Expanded(
                      child: TextField(
                        controller: controller,
                        focusNode: focus,
                        minLines: 1,
                        maxLines: 4,
                        textInputAction: TextInputAction.newline,
                        keyboardType: TextInputType.multiline,
                        textCapitalization: TextCapitalization.sentences,
                        style: TextStyle(
                          fontSize: 16,
                          height: 1.4,
                          color: context.appText,
                        ),
                        decoration: InputDecoration(
                          hintText: 'Tanya PolyBot…',
                          hintStyle: TextStyle(color: context.appMuted),
                          isCollapsed: true,
                          filled: false,
                          contentPadding: const EdgeInsets.symmetric(
                            vertical: 13,
                          ),
                          border: InputBorder.none,
                          enabledBorder: InputBorder.none,
                          focusedBorder: InputBorder.none,
                        ),
                      ),
                    ),
                    ValueListenableBuilder<TextEditingValue>(
                      valueListenable: controller,
                      builder: (_, value, _) {
                        final canSend = enabled && value.text.trim().isNotEmpty;
                        return IconButton.filled(
                          tooltip: 'Kirim pesan',
                          onPressed: canSend ? onSend : null,
                          style: IconButton.styleFrom(
                            backgroundColor: context.appPrimary,
                            foregroundColor: context.appScheme.onPrimary,
                            disabledBackgroundColor: context.appSubtle,
                            disabledForegroundColor: context.appMuted,
                          ),
                          icon: const Icon(
                            Icons.arrow_upward_rounded,
                            size: 22,
                          ),
                        );
                      },
                    ),
                  ],
                ),
              ),
            ),
          ),
        ),
      ),
    ),
  );
}

class AiHistorySheet extends StatelessWidget {
  const AiHistorySheet({
    super.key,
    required this.sessions,
    required this.activeId,
  });

  final List<Map<String, dynamic>> sessions;
  final int? activeId;

  @override
  Widget build(BuildContext context) => SafeArea(
    top: false,
    child: ConstrainedBox(
      constraints: BoxConstraints(
        maxHeight: MediaQuery.sizeOf(context).height * .65,
      ),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(20, 0, 20, 12),
            child: Text(
              'Riwayat percakapan',
              style: TextStyle(
                color: context.appText,
                fontSize: 21,
                fontWeight: FontWeight.w800,
              ),
            ),
          ),
          if (sessions.isEmpty)
            Padding(
              padding: const EdgeInsets.fromLTRB(20, 4, 20, 24),
              child: Text(
                'Belum ada percakapan.',
                style: TextStyle(color: context.appMuted),
              ),
            )
          else
            Flexible(
              child: ListView.builder(
                shrinkWrap: true,
                padding: const EdgeInsets.fromLTRB(12, 0, 12, 14),
                itemCount: sessions.length,
                itemBuilder: (_, index) {
                  final session = sessions[index];
                  final selected =
                      activeId != null && session['id'] == activeId;
                  final title = session['title']?.toString().trim() ?? '';
                  return ListTile(
                    selected: selected,
                    selectedTileColor: context.appPrimarySoft,
                    selectedColor: context.appPrimary,
                    shape: RoundedRectangleBorder(
                      borderRadius: BorderRadius.circular(14),
                    ),
                    leading: const Icon(
                      Icons.chat_bubble_outline_rounded,
                      size: 20,
                    ),
                    title: Text(
                      title.isEmpty ? 'Percakapan' : title,
                      maxLines: 2,
                      overflow: TextOverflow.ellipsis,
                    ),
                    trailing: selected
                        ? const Icon(Icons.check_rounded, size: 20)
                        : null,
                    onTap: () => Navigator.of(context).pop(session),
                  );
                },
              ),
            ),
        ],
      ),
    ),
  );
}

class AiEntitlementBanner extends StatelessWidget {
  const AiEntitlementBanner({super.key, required this.entitlement});

  final Map<String, dynamic> entitlement;

  @override
  Widget build(BuildContext context) {
    final planName = entitlement['plan_name']?.toString() ?? 'Free';
    final bypass = entitlement['bypass_limits'] == true;
    final fiveHourLimit = (entitlement['five_hour_token_limit'] as num?)?.toInt();
    final fiveHourRemaining = (entitlement['five_hour_tokens_remaining'] as num?)?.toInt();
    final weeklyLimit = (entitlement['weekly_token_limit'] as num?)?.toInt();
    final weeklyRemaining = (entitlement['weekly_tokens_remaining'] as num?)?.toInt();
    final monthlyLimit = (entitlement['monthly_token_limit'] as num?)?.toInt();
    final monthlyRemaining = (entitlement['monthly_tokens_remaining'] as num?)?.toInt();
    final dailyLimit = (entitlement['daily_chat_limit'] as num?)?.toInt();
    final dailyRemaining = (entitlement['daily_chats_remaining'] as num?)?.toInt();
    final cycleLimit = (entitlement['cycle_token_limit'] as num?)?.toInt();
    final cycleRemaining = (entitlement['cycle_tokens_remaining'] as num?)?.toInt();

    final String quotaText;
    if (bypass) {
      quotaText = 'Akses penuh tanpa batas';
    } else if (fiveHourLimit != null) {
      final base = '5j: ${_formatCompactTokens(fiveHourRemaining ?? 0)}/${_formatCompactTokens(fiveHourLimit)}';
      quotaText = weeklyLimit != null
          ? '$base · Mg: ${_formatCompactTokens(weeklyRemaining ?? 0)}/${_formatCompactTokens(weeklyLimit)}'
          : base;
    } else if (weeklyLimit != null) {
      quotaText = 'Mingguan: ${_formatCompactTokens(weeklyRemaining ?? 0)} / ${_formatCompactTokens(weeklyLimit)} token';
    } else if (monthlyLimit != null) {
      quotaText = 'Bulanan: ${_formatCompactTokens(monthlyRemaining ?? 0)} / ${_formatCompactTokens(monthlyLimit)} token';
    } else if (dailyLimit != null) {
      quotaText = 'Sisa ${dailyRemaining ?? 0}/$dailyLimit chat hari ini';
    } else if (cycleLimit != null) {
      quotaText = 'Sisa ${_formatCompactTokens(cycleRemaining ?? 0)} / ${_formatCompactTokens(cycleLimit)} token';
    } else {
      quotaText = 'Aktif';
    }

    return Container(
      width: double.infinity,
      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 8),
      decoration: BoxDecoration(
        color: context.appSurface,
        border: Border(bottom: BorderSide(color: context.appBorder)),
      ),
      child: Row(
        children: [
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
            decoration: BoxDecoration(
              color: context.appPrimary.withValues(alpha: .12),
              borderRadius: BorderRadius.circular(999),
            ),
            child: Text(
              planName,
              style: TextStyle(
                color: context.appPrimary,
                fontSize: 11,
                fontWeight: FontWeight.w700,
              ),
            ),
          ),
          const SizedBox(width: 8),
          Expanded(
            child: Text(
              quotaText,
              overflow: TextOverflow.ellipsis,
              style: TextStyle(
                color: context.appMuted,
                fontSize: 12,
                fontWeight: FontWeight.w500,
              ),
            ),
          ),
        ],
      ),
    );
  }

  String _formatCompactTokens(int value) {
    if (value >= 1000000) {
      return '${(value / 1000000).toStringAsFixed(1)}M';
    }
    if (value >= 1000) {
      return '${(value / 1000).toStringAsFixed(0)}K';
    }
    return value.toString();
  }
}

class AiUpgradeNotice extends StatelessWidget {
  const AiUpgradeNotice({super.key, required this.message});

  final String message;

  @override
  Widget build(BuildContext context) {
    return Container(
      constraints: const BoxConstraints(maxWidth: 720),
      margin: const EdgeInsets.fromLTRB(16, 4, 16, 6),
      padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
      decoration: BoxDecoration(
        color: context.appPrimary.withValues(alpha: .08),
        borderRadius: BorderRadius.circular(12),
        border: Border.all(color: context.appPrimary.withValues(alpha: .28)),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Icon(Icons.workspace_premium_outlined, color: context.appPrimary, size: 18),
          const SizedBox(width: 8),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              mainAxisSize: MainAxisSize.min,
              children: [
                Text(
                  message,
                  style: TextStyle(
                    color: context.appText,
                    fontSize: 13,
                    fontWeight: FontWeight.w600,
                  ),
                ),
                const SizedBox(height: 2),
                Text(
                  'Kelola atau tingkatkan paket AI Anda melalui web PolyLife.',
                  style: TextStyle(color: context.appMuted, fontSize: 12),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
