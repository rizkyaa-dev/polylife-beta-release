import 'dart:async';
import 'dart:typed_data';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:image/image.dart' as img;
import 'package:mobile_ver/features/pengumuman/views/pengumuman_list_screen.dart';

void main() {
  for (final (width, height) in [(40, 60), (60, 40)]) {
    testWidgets(
      'loading a ${width}x$height poster keeps the next activity in place',
      (tester) async {
        final controller = ScrollController(initialScrollOffset: 120);
        addTearDown(controller.dispose);
        final pending = Completer<Uint8List?>();
        const next = Key('next activity');
        await tester.pumpWidget(
          MaterialApp(
            home: Center(
              child: SizedBox(
                width: 320,
                child: ListView(
                  controller: controller,
                  children: [
                    ActivityPoster(
                      imageFuture: pending.future,
                      placeholder: const ColoredBox(color: Colors.grey),
                    ),
                    const SizedBox(key: next, height: 900),
                  ],
                ),
              ),
            ),
          ),
        );
        final anchor = tester.getTopLeft(find.byKey(next)).dy;
        expect(find.byType(CircularProgressIndicator), findsOneWidget);
        final bytes = img.encodePng(img.Image(width: width, height: height));
        final context = tester.element(find.byType(ActivityPoster));
        await tester.runAsync(() => precacheImage(MemoryImage(bytes), context));
        pending.complete(bytes);
        await tester.pumpAndSettle();
        expect(tester.widget<RawImage>(find.byType(RawImage)).image, isNotNull);
        expect(tester.getTopLeft(find.byKey(next)).dy, anchor);

        controller.jumpTo(controller.position.maxScrollExtent);
        await tester.pump();
        expect(find.byType(ActivityPoster), findsNothing);
        controller.jumpTo(120);
        await tester.pump();
        expect(tester.getTopLeft(find.byKey(next)).dy, anchor);
        await tester.pumpAndSettle();
        expect(tester.getTopLeft(find.byKey(next)).dy, anchor);
      },
    );
  }
}
