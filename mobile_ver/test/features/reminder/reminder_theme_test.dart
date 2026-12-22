import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:intl/date_symbol_data_local.dart';
import 'package:mobile_ver/core/theme/app_theme.dart';
import 'package:mobile_ver/core/theme/app_theme_tokens.dart';
import 'package:mobile_ver/features/reminder/models/reminder_list_item.dart';
import 'package:mobile_ver/features/reminder/models/reminder_target_option.dart';
import 'package:mobile_ver/features/reminder/providers/reminder_list_provider.dart';
import 'package:mobile_ver/features/reminder/views/reminder_create_screen.dart';
import 'package:mobile_ver/features/reminder/views/reminder_screen.dart';

class _Reminders extends ReminderListNotifier {
  _Reminders() : super(userId: 0);

  @override
  Future<void> load() async {
    state = const ReminderListState(
      isLoading: false,
      items: [],
      errorMessage: null,
    );
  }

  void showCachedReminder() {
    state = state.copyWith(
      items: [
        ReminderListItem.fromJson({'title': 'Ujian', 'active': true}),
      ],
      errorMessage: 'Offline',
    );
  }

  @override
  Future<List<ReminderTargetOption>> loadOptions() async => const [
    ReminderTargetOption(
      key: 'todolist',
      label: 'To-Do',
      helper: 'Pilih tugas',
      options: [ReminderOptionItem(id: 1, label: 'Ujian')],
    ),
  ];
}

Color? _background(WidgetTester tester, String text) {
  final containers = find.ancestor(
    of: find.text(text),
    matching: find.byType(Container),
  );
  return tester
      .widgetList<Container>(containers)
      .map((box) => box.decoration)
      .whereType<BoxDecoration>()
      .first
      .color;
}

void main() {
  setUpAll(() => initializeDateFormatting('id_ID'));

  Future<_Reminders> open(WidgetTester tester, Widget screen) async {
    tester.view.physicalSize = const Size(390, 900);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    final reminders = _Reminders();
    await tester.pumpWidget(
      ProviderScope(
        overrides: [reminderListProvider.overrideWith((ref) => reminders)],
        child: MaterialApp(
          theme: AppTheme.lightTheme,
          darkTheme: AppTheme.darkTheme,
          home: screen,
        ),
      ),
    );
    await tester.pumpAndSettle();
    return reminders;
  }

  testWidgets(
    'management cards follow theme changes with empty and cached data',
    (tester) async {
      final reminders = await open(tester, const ReminderScreen());
      const empty = 'Belum ada reminder yang aktif.';
      expect(_background(tester, empty), Colors.white);
      tester.platformDispatcher.platformBrightnessTestValue = Brightness.dark;
      addTearDown(tester.platformDispatcher.clearPlatformBrightnessTestValue);
      await tester.pumpAndSettle();
      final context = tester.element(find.byType(ReminderScreen));
      expect(context.isDarkMode, isTrue);
      expect(_background(tester, 'REMINDER CERDAS'), context.appSurface);
      expect(_background(tester, empty), context.appSurface);
      expect(
        tester.widget<Text>(find.text(empty)).style?.color,
        context.appText,
      );
      expect(
        _background(tester, '0 reminder aktif di workspace kamu'),
        context.appSubtle,
      );

      reminders.showCachedReminder();
      await tester.pumpAndSettle();
      expect(_background(tester, 'Ujian'), context.appSurface);
      expect(_background(tester, 'Aktif'), context.appSuccessSoft);
      expect(_background(tester, 'Offline'), context.appDangerSoft);
      await tester.tap(find.text('Hapus'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Batal'));
      await tester.pumpAndSettle();
      expect(find.text('Ujian'), findsOneWidget);
    },
  );

  testWidgets('new reminder uses dark surfaces and keeps its switch working', (
    tester,
  ) async {
    tester.platformDispatcher.platformBrightnessTestValue = Brightness.dark;
    addTearDown(tester.platformDispatcher.clearPlatformBrightnessTestValue);
    await open(tester, const ReminderCreateScreen());
    final context = tester.element(find.byType(ReminderCreateScreen));
    expect(_background(tester, 'PENGINGAT BARU'), context.appSurface);
    expect(_background(tester, 'PILIH JENIS REMINDER'), context.appSurface);
    expect(
      tester.widget<Text>(find.text('Status Aktif')).style?.color,
      context.appText,
    );
    await tester.tap(find.byType(Switch));
    await tester.pumpAndSettle();
    expect(
      find.text('Reminder disimpan dalam keadaan nonaktif.'),
      findsOneWidget,
    );
  });
}
