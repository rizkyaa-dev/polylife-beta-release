import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:google_fonts/google_fonts.dart';
import 'package:intl/intl.dart';
import 'package:mobile_ver/core/theme/app_theme_tokens.dart';
import 'package:mobile_ver/features/ai/widgets/ai_app_bar_action.dart';
import 'package:mobile_ver/features/reminder/models/reminder_list_item.dart';
import 'package:mobile_ver/features/reminder/providers/reminder_list_provider.dart';
import 'package:mobile_ver/features/reminder/providers/upcoming_reminder_provider.dart';
import 'package:mobile_ver/features/reminder/widgets/reminder_components.dart';

class ReminderScreen extends ConsumerWidget {
  const ReminderScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final state = ref.watch(reminderListProvider);
    final notifier = ref.read(reminderListProvider.notifier);

    return Scaffold(
      backgroundColor: context.appBackground,
      appBar: AppBar(
        backgroundColor: context.appBackground,
        elevation: 0,
        scrolledUnderElevation: 0,
        title: Text(
          'Kelola Reminder',
          style: GoogleFonts.plusJakartaSans(
            fontSize: 18,
            fontWeight: FontWeight.w800,
            color: context.appText,
          ),
        ),
        actions: const [AiAppBarAction()],
      ),
      body: RefreshIndicator(
        onRefresh: notifier.load,
        child: ListView(
          physics: const AlwaysScrollableScrollPhysics(),
          padding: const EdgeInsets.fromLTRB(16, 8, 16, 24),
          children: [
            _ReminderHeroCard(
              total: state.items.length,
              onCreateReminder: () => context.push('/reminder/new'),
              onTestNotification: () => _testNotification(context, ref),
              onReschedule: () => _rescheduleNotifications(context, ref),
            ),
            const SizedBox(height: 16),
            if (state.errorMessage != null) ...[
              ReminderErrorBanner(message: state.errorMessage!),
              const SizedBox(height: 12),
            ],
            if (state.isLoading && state.items.isEmpty)
              const Padding(
                padding: EdgeInsets.only(top: 72),
                child: Center(child: CircularProgressIndicator()),
              )
            else if (state.items.isEmpty)
              const _ReminderEmptyState()
            else
              Column(
                children: [
                  for (var i = 0; i < state.items.length; i++) ...[
                    _ReminderCard(
                      item: state.items[i],
                      onOpenTarget: () =>
                          _openDestination(context, state.items[i]),
                      onDelete: () =>
                          _deleteReminder(context, ref, state.items[i]),
                    ),
                    if (i != state.items.length - 1) const SizedBox(height: 12),
                  ],
                ],
              ),
          ],
        ),
      ),
    );
  }

  void _openDestination(BuildContext context, ReminderListItem item) {
    if (item.destination == 'jadwal') {
      context.go('/jadwal');
      return;
    }

    context.go('/todo');
  }

  Future<void> _deleteReminder(
    BuildContext context,
    WidgetRef ref,
    ReminderListItem item,
  ) async {
    final remove = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('Hapus Reminder'),
        content: Text('Hapus reminder untuk "${item.title}"?'),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(ctx).pop(false),
            child: const Text('Batal'),
          ),
          FilledButton(
            onPressed: () => Navigator.of(ctx).pop(true),
            child: const Text('Hapus'),
          ),
        ],
      ),
    );

    if (remove != true || !context.mounted) return;

    final success = await ref
        .read(reminderListProvider.notifier)
        .deleteReminder(item.id);
    if (success) {
      await ref
          .read(upcomingReminderProvider.notifier)
          .fetchReminder(showLoader: false, force: true);
    }
    if (!context.mounted) return;

    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(
        content: Text(
          success ? 'Reminder dihapus.' : 'Gagal menghapus reminder.',
        ),
      ),
    );
  }

  Future<void> _testNotification(BuildContext context, WidgetRef ref) async {
    final message = await ref
        .read(reminderListProvider.notifier)
        .testNotification();
    if (!context.mounted) return;

    ScaffoldMessenger.of(
      context,
    ).showSnackBar(SnackBar(content: Text(message)));
  }

  Future<void> _rescheduleNotifications(
    BuildContext context,
    WidgetRef ref,
  ) async {
    final message = await ref
        .read(reminderListProvider.notifier)
        .rescheduleNotifications();
    if (!context.mounted) return;

    ScaffoldMessenger.of(
      context,
    ).showSnackBar(SnackBar(content: Text(message)));
  }
}

class _ReminderHeroCard extends StatelessWidget {
  final int total;
  final VoidCallback onCreateReminder;
  final VoidCallback onTestNotification;
  final VoidCallback onReschedule;

  const _ReminderHeroCard({
    required this.total,
    required this.onCreateReminder,
    required this.onTestNotification,
    required this.onReschedule,
  });

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.fromLTRB(18, 18, 18, 18),
      decoration: reminderCardDecoration(context),
      child: LayoutBuilder(
        builder: (context, constraints) {
          final compact = constraints.maxWidth < 420;

          return Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                'REMINDER CERDAS',
                style: GoogleFonts.plusJakartaSans(
                  color: context.appOnPrimarySoft,
                  fontSize: 12,
                  fontWeight: FontWeight.w800,
                  letterSpacing: 0.6,
                ),
              ),
              const SizedBox(height: 6),
              Text(
                'Aktifkan pengingat untuk to-do, tugas, jadwal, atau kegiatan supaya tenggatmu aman.',
                style: GoogleFonts.plusJakartaSans(
                  color: context.appMuted,
                  fontSize: 12.5,
                  fontWeight: FontWeight.w600,
                  height: 1.35,
                ),
              ),
              const SizedBox(height: 16),
              if (compact)
                Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    _HeroStatsPill(total: total),
                    const SizedBox(height: 12),
                    _CreateReminderButton(onTap: onCreateReminder),
                    const SizedBox(height: 10),
                    _ReminderDebugActions(
                      onTestNotification: onTestNotification,
                      onReschedule: onReschedule,
                    ),
                  ],
                )
              else
                Column(
                  children: [
                    Row(
                      children: [
                        Expanded(child: _HeroStatsPill(total: total)),
                        const SizedBox(width: 14),
                        _CreateReminderButton(onTap: onCreateReminder),
                      ],
                    ),
                    const SizedBox(height: 10),
                    _ReminderDebugActions(
                      onTestNotification: onTestNotification,
                      onReschedule: onReschedule,
                    ),
                  ],
                ),
            ],
          );
        },
      ),
    );
  }
}

class _ReminderDebugActions extends StatelessWidget {
  final VoidCallback onTestNotification;
  final VoidCallback onReschedule;

  const _ReminderDebugActions({
    required this.onTestNotification,
    required this.onReschedule,
  });

  @override
  Widget build(BuildContext context) {
    final style = OutlinedButton.styleFrom(
      foregroundColor: context.appOnPrimarySoft,
    );
    return Wrap(
      spacing: 8,
      runSpacing: 8,
      children: [
        OutlinedButton.icon(
          style: style,
          onPressed: onTestNotification,
          icon: const Icon(Icons.notifications_active_outlined, size: 16),
          label: const Text('Tes Notif'),
        ),
        OutlinedButton.icon(
          style: style,
          onPressed: onReschedule,
          icon: const Icon(Icons.schedule_outlined, size: 16),
          label: const Text('Jadwalkan Ulang'),
        ),
      ],
    );
  }
}

class _ReminderCard extends StatelessWidget {
  final ReminderListItem item;
  final VoidCallback onOpenTarget;
  final VoidCallback onDelete;

  const _ReminderCard({
    required this.item,
    required this.onOpenTarget,
    required this.onDelete,
  });

  @override
  Widget build(BuildContext context) {
    final localScheduledAt = item.scheduledAt?.toLocal();
    final isUpcoming =
        localScheduledAt != null && localScheduledAt.isAfter(DateTime.now());
    final timeText = localScheduledAt == null
        ? 'Waktu belum tersedia'
        : DateFormat(
            "EEEE, dd MMMM yyyy '•' HH:mm",
            'id_ID',
          ).format(localScheduledAt);

    return Container(
      padding: const EdgeInsets.fromLTRB(16, 16, 16, 16),
      decoration: reminderCardDecoration(context, radius: 20),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Wrap(
            spacing: 8,
            runSpacing: 8,
            children: [
              _chip(
                item.targetLabel,
                context.appPrimarySoft,
                context.appOnPrimarySoft,
              ),
              _chip(
                item.active ? 'Aktif' : 'Nonaktif',
                item.active ? context.appSuccessSoft : context.appSubtle,
                item.active
                    ? (context.isDarkMode
                          ? context.appSuccess
                          : const Color(0xFF15803D))
                    : context.appMuted,
              ),
            ],
          ),
          const SizedBox(height: 12),
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Container(
                margin: const EdgeInsets.only(top: 6),
                height: 9,
                width: 9,
                decoration: BoxDecoration(
                  color: isUpcoming
                      ? context.appOnPrimarySoft
                      : context.appWarning,
                  shape: BoxShape.circle,
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      item.title,
                      style: GoogleFonts.plusJakartaSans(
                        fontSize: 18,
                        fontWeight: FontWeight.w800,
                        color: context.appText,
                      ),
                    ),
                    const SizedBox(height: 4),
                    Text(
                      timeText,
                      style: GoogleFonts.plusJakartaSans(
                        fontSize: 13,
                        fontWeight: FontWeight.w600,
                        color: context.appMuted,
                      ),
                    ),
                    const SizedBox(height: 10),
                    Text(
                      item.targetContext,
                      style: GoogleFonts.plusJakartaSans(
                        fontSize: 13,
                        fontWeight: FontWeight.w600,
                        color: context.appMuted,
                      ),
                    ),
                  ],
                ),
              ),
              const SizedBox(width: 12),
              Column(
                children: [
                  OutlinedButton(
                    onPressed: onOpenTarget,
                    style: OutlinedButton.styleFrom(
                      foregroundColor: context.appOnPrimarySoft,
                    ),
                    child: const Text('Buka'),
                  ),
                  const SizedBox(height: 8),
                  TextButton(
                    onPressed: onDelete,
                    style: TextButton.styleFrom(
                      foregroundColor: context.appDanger,
                    ),
                    child: const Text('Hapus'),
                  ),
                ],
              ),
            ],
          ),
        ],
      ),
    );
  }

  Widget _chip(String text, Color background, Color foreground) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
      decoration: BoxDecoration(
        color: background,
        borderRadius: BorderRadius.circular(999),
      ),
      child: Text(
        text,
        style: GoogleFonts.plusJakartaSans(
          color: foreground,
          fontSize: 11.5,
          fontWeight: FontWeight.w800,
        ),
      ),
    );
  }
}

class _HeroStatsPill extends StatelessWidget {
  final int total;

  const _HeroStatsPill({required this.total});

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.fromLTRB(14, 14, 14, 14),
      decoration: BoxDecoration(
        color: context.appSubtle,
        borderRadius: BorderRadius.circular(18),
      ),
      child: Row(
        children: [
          Container(
            height: 48,
            width: 48,
            decoration: BoxDecoration(
              gradient: const LinearGradient(
                colors: [Color(0xFF4D42F2), Color(0xFF5D52F3)],
                begin: Alignment.topLeft,
                end: Alignment.bottomRight,
              ),
              borderRadius: BorderRadius.circular(14),
            ),
            child: const Icon(
              Icons.notifications_active_rounded,
              color: Colors.white,
              size: 24,
            ),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Text(
              '$total reminder aktif di workspace kamu',
              style: GoogleFonts.plusJakartaSans(
                color: context.appText,
                fontSize: 14.5,
                fontWeight: FontWeight.w800,
                height: 1.3,
              ),
            ),
          ),
        ],
      ),
    );
  }
}

class _CreateReminderButton extends StatelessWidget {
  final VoidCallback onTap;

  const _CreateReminderButton({required this.onTap});

  @override
  Widget build(BuildContext context) {
    return FilledButton(
      onPressed: onTap,
      style: FilledButton.styleFrom(
        backgroundColor: const Color(0xFF4E44F2),
        foregroundColor: Colors.white,
        padding: const EdgeInsets.symmetric(horizontal: 18, vertical: 14),
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16)),
      ),
      child: Text(
        '+ Reminder Baru',
        style: GoogleFonts.plusJakartaSans(
          fontSize: 13,
          fontWeight: FontWeight.w800,
        ),
      ),
    );
  }
}

class _ReminderEmptyState extends StatelessWidget {
  const _ReminderEmptyState();

  @override
  Widget build(BuildContext context) {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.fromLTRB(18, 22, 18, 22),
      decoration: BoxDecoration(
        color: context.appSurface,
        borderRadius: BorderRadius.circular(18),
        border: Border.all(color: context.appBorder),
      ),
      child: Column(
        children: [
          Container(
            height: 52,
            width: 52,
            decoration: BoxDecoration(
              color: context.appPrimarySoft,
              borderRadius: BorderRadius.circular(16),
            ),
            child: Icon(
              Icons.notifications_off_outlined,
              color: context.appOnPrimarySoft,
            ),
          ),
          const SizedBox(height: 12),
          Text(
            'Belum ada reminder yang aktif.',
            style: GoogleFonts.plusJakartaSans(
              fontSize: 15,
              fontWeight: FontWeight.w800,
              color: context.appText,
            ),
          ),
          const SizedBox(height: 6),
          Text(
            'Aktifkan reminder dari item To-Do atau Jadwal agar pengingat muncul di sini.',
            textAlign: TextAlign.center,
            style: GoogleFonts.plusJakartaSans(
              fontSize: 12.5,
              fontWeight: FontWeight.w600,
              height: 1.4,
              color: context.appMuted,
            ),
          ),
        ],
      ),
    );
  }
}
