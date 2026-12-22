import 'dart:async';

import 'package:flutter/material.dart';
import 'package:mobile_ver/core/theme/app_theme_tokens.dart';

import '../models/ai_chat_models.dart';

typedef AiProposalActionCallback = Future<void> Function(
  AiActionProposal proposal,
);

class AiProposalCard extends StatefulWidget {
  const AiProposalCard({
    super.key,
    required this.proposal,
    this.onConfirm,
    this.onReject,
    this.onOpenDestination,
  });

  final AiActionProposal proposal;
  final AiProposalActionCallback? onConfirm;
  final AiProposalActionCallback? onReject;
  final ValueChanged<String>? onOpenDestination;

  @override
  State<AiProposalCard> createState() => _AiProposalCardState();
}

class _AiProposalCardState extends State<AiProposalCard> {
  Timer? _expiryTimer;
  bool _busy = false;
  bool _confirming = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _syncExpiryTimer();
  }

  @override
  void didUpdateWidget(covariant AiProposalCard oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.proposal.status != widget.proposal.status ||
        oldWidget.proposal.expiresAt != widget.proposal.expiresAt) {
      _syncExpiryTimer();
    }
  }

  @override
  void dispose() {
    _expiryTimer?.cancel();
    super.dispose();
  }

  void _syncExpiryTimer() {
    _expiryTimer?.cancel();
    _expiryTimer = null;
    if (widget.proposal.isPending && widget.proposal.expiresAt != null) {
      _expiryTimer = Timer.periodic(const Duration(seconds: 30), (_) {
        if (!mounted) return;
        if (!widget.proposal.isPending) {
          _expiryTimer?.cancel();
          _expiryTimer = null;
          setState(() {});
        }
      });
    }
  }

  Future<void> _handleAction({required bool confirm}) async {
    final proposal = widget.proposal;
    if (_busy || !proposal.isPending) return;
    final callback = confirm ? widget.onConfirm : widget.onReject;
    if (callback == null) return;

    setState(() {
      _busy = true;
      _confirming = confirm;
      _error = null;
    });

    try {
      await callback(proposal);
    } on TimeoutException {
      if (!mounted) return;
      setState(() {
        _error = 'Koneksi terlalu lama. Periksa jaringan lalu coba kembali.';
      });
    } catch (error) {
      if (!mounted) return;
      setState(() {
        _error = error.toString().replaceFirst('Exception: ', '');
      });
    } finally {
      if (mounted) {
        setState(() {
          _busy = false;
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final proposal = widget.proposal;
    final status = proposal.effectiveStatus;
    final statusColor = switch (status) {
      'confirmed' => context.appSuccess,
      'rejected' || 'expired' => context.appMuted,
      _ => context.appOnPrimarySoft,
    };
    final statusLabel = _busy
        ? (_confirming ? 'Menyimpan…' : 'Membatalkan…')
        : proposal.statusLabel;
    final receipt = proposal.receipt;
    final noteText = switch (status) {
      'pending' => 'Periksa usulan ini sebelum menyimpannya ke workspace.',
      'confirmed' => receipt?.message ?? 'Perubahan berhasil disimpan.',
      _ => null,
    };
    final destinationLabel =
        status == 'confirmed' ? receipt?.destinationLabel : null;
    final destinationRoute =
        status == 'confirmed' ? receipt?.destinationRoute : null;
    final canOpenDestination =
        destinationLabel != null &&
        destinationRoute != null &&
        widget.onOpenDestination != null;

    return Container(
      width: double.infinity,
      margin: const EdgeInsets.only(top: 10),
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
        color: context.appSurface,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: context.appBorder),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            statusLabel,
            style: TextStyle(
              color: statusColor,
              fontSize: 12,
              fontWeight: FontWeight.w700,
            ),
          ),
          const SizedBox(height: 6),
          Text(
            proposal.summary,
            style: TextStyle(
              color: context.appText,
              fontSize: 14.5,
              fontWeight: FontWeight.w700,
            ),
          ),
          if (noteText != null) ...[
            const SizedBox(height: 6),
            Wrap(
              crossAxisAlignment: WrapCrossAlignment.center,
              spacing: 6,
              runSpacing: 2,
              children: [
                Text(
                  noteText,
                  style: TextStyle(color: context.appMuted, fontSize: 13),
                ),
                if (canOpenDestination)
                  InkWell(
                    onTap: () => widget.onOpenDestination!(destinationRoute),
                    borderRadius: BorderRadius.circular(6),
                    child: Padding(
                      padding: const EdgeInsets.symmetric(
                        horizontal: 2,
                        vertical: 2,
                      ),
                      child: Text(
                        destinationLabel,
                        style: TextStyle(
                          color: context.appOnPrimarySoft,
                          fontSize: 13,
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                    ),
                  ),
              ],
            ),
          ],
          if (proposal.isPending) ...[
            const SizedBox(height: 12),
            Wrap(
              spacing: 8,
              runSpacing: 8,
              crossAxisAlignment: WrapCrossAlignment.center,
              children: [
                FilledButton(
                  onPressed: _busy || widget.onConfirm == null
                      ? null
                      : () => _handleAction(confirm: true),
                  style: FilledButton.styleFrom(
                    backgroundColor: context.appPrimary,
                    foregroundColor: Colors.white,
                    padding: const EdgeInsets.symmetric(
                      horizontal: 14,
                      vertical: 10,
                    ),
                    minimumSize: const Size(0, 40),
                    shape: RoundedRectangleBorder(
                      borderRadius: BorderRadius.circular(10),
                    ),
                  ),
                  child: const Text(
                    'Konfirmasi & simpan',
                    style: TextStyle(fontSize: 13, fontWeight: FontWeight.w700),
                  ),
                ),
                TextButton(
                  onPressed: _busy || widget.onReject == null
                      ? null
                      : () => _handleAction(confirm: false),
                  style: TextButton.styleFrom(
                    foregroundColor: context.appMuted,
                    padding: const EdgeInsets.symmetric(
                      horizontal: 12,
                      vertical: 10,
                    ),
                    minimumSize: const Size(0, 40),
                  ),
                  child: const Text(
                    'Batalkan',
                    style: TextStyle(fontSize: 13, fontWeight: FontWeight.w600),
                  ),
                ),
              ],
            ),
          ],
          if (_error != null) ...[
            const SizedBox(height: 8),
            Text(
              _error!,
              style: TextStyle(
                color: context.appDanger,
                fontSize: 12.5,
                fontWeight: FontWeight.w500,
              ),
            ),
          ],
        ],
      ),
    );
  }
}
