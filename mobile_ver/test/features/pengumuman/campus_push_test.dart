import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile_ver/features/pengumuman/providers/pengumuman_provider.dart';
import 'package:mobile_ver/features/pengumuman/services/campus_push.dart';
import 'package:mobile_ver/features/pengumuman/views/announcement_from_push.dart';

void main() {
  test(
    'FCM IDs select one announcement and legacy payloads fall back to the feed',
    () {
      expect(CampusPush.broadcastId({'broadcast_id': '42'}), 42);
      expect(CampusPush.broadcastId({}), isNull);
      for (final invalid in ['0', '-1', '4/5', 'abc']) {
        expect(CampusPush.broadcastId({'broadcast_id': invalid}), isNull);
      }
    },
  );

  testWidgets(
    'a denied or removed announcement does not display cached content',
    (tester) async {
      var requested = false;
      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            announcementDetailProvider(42).overrideWith((ref) async {
              requested = true;
              return null;
            }),
          ],
          child: const MaterialApp(home: AnnouncementFromPush(id: 42)),
        ),
      );
      await tester.pumpAndSettle();
      expect(requested, isTrue);
      expect(find.text('Pengumuman tidak tersedia.'), findsOneWidget);
    },
  );
}
