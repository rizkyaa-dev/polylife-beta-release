import 'package:flutter/material.dart';
import 'package:google_fonts/google_fonts.dart';
import 'package:mobile_ver/core/theme/app_theme_tokens.dart';

BoxDecoration reminderCardDecoration(
  BuildContext context, {
  double radius = 22,
}) {
  return BoxDecoration(
    color: context.appSurface,
    borderRadius: BorderRadius.circular(radius),
    border: Border.all(color: context.appBorder),
    boxShadow: context.appCardShadow,
  );
}

class ReminderErrorBanner extends StatelessWidget {
  final String message;

  const ReminderErrorBanner({super.key, required this.message});

  @override
  Widget build(BuildContext context) {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
      decoration: BoxDecoration(
        color: context.appDangerSoft,
        border: Border.all(color: context.appDanger.withValues(alpha: 0.45)),
        borderRadius: BorderRadius.circular(12),
      ),
      child: Text(
        message,
        style: GoogleFonts.plusJakartaSans(
          color: context.isDarkMode
              ? context.appDanger
              : const Color(0xFFBE123C),
          fontWeight: FontWeight.w700,
          fontSize: 12.5,
        ),
      ),
    );
  }
}
