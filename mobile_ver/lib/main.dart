import 'dart:async' show unawaited;

import 'package:firebase_messaging/firebase_messaging.dart'
    show RemoteNotification;
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/date_symbol_data_local.dart';
import 'core/config/app_mode.dart';
import 'core/notifications/reminder_notification_service.dart';
import 'core/observability/app_error_reporter.dart';
import 'core/sync/sync_service.dart';
import 'core/theme/app_theme.dart';
import 'features/auth/providers/auth_provider.dart';
import 'features/auth/views/forgot_password_screen.dart';
import 'features/auth/views/login_screen.dart';
import 'features/auth/views/register_screen.dart';
import 'features/dashboard/views/main_layout.dart';
import 'features/dashboard/views/home_screen.dart';
import 'features/ai/views/ai_chat_screen.dart';
import 'features/ai/views/ai_settings_screen.dart';
import 'features/catatan/providers/catatan_provider.dart';
import 'features/catatan/views/catatan_list_screen.dart';
import 'features/pengumuman/views/pengumuman_list_screen.dart';
import 'features/pengumuman/views/announcement_from_push.dart';
import 'features/pengumuman/providers/pengumuman_provider.dart';
import 'features/pengumuman/services/campus_push.dart';
import 'features/keuangan/providers/keuangan_provider.dart';
import 'features/keuangan/views/keuangan_screen.dart';
import 'features/keuangan/views/keuangan_statistics_screen.dart';
import 'features/keuangan/views/keuangan_budget_screen.dart';
import 'features/jadwal/providers/jadwal_provider.dart';
import 'features/jadwal/views/jadwal_screen.dart';
import 'features/profile/views/profile_edit_screen.dart';
import 'features/profile/views/profile_screen.dart';
import 'features/reminder/providers/upcoming_reminder_provider.dart';
import 'features/reminder/views/reminder_create_screen.dart';
import 'features/reminder/views/reminder_screen.dart';
import 'features/todo/providers/todo_provider.dart';
import 'features/todo/views/todo_screen.dart';
import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:sqflite/sqflite.dart' show databaseFactory;
import 'package:sqflite_common_ffi_web/sqflite_ffi_web.dart'
    show databaseFactoryFfiWeb;

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  AppErrorReporter.installGlobalHandlers();

  if (kIsWeb) {
    databaseFactory = databaseFactoryFfiWeb;
  }

  await initializeDateFormatting('id_ID', null);

  runApp(const ProviderScope(child: MyApp()));
  unawaited(ReminderNotificationService.instance.initialize());
}

class MyApp extends ConsumerStatefulWidget {
  const MyApp({super.key});

  @override
  ConsumerState<MyApp> createState() => _MyAppState();
}

class _MyAppState extends ConsumerState<MyApp> with WidgetsBindingObserver {
  late final _RouterRefreshNotifier _routerRefreshNotifier;
  late final ProviderSubscription<bool> _authSubscription;
  late final ProviderSubscription<bool> _authLoadingSubscription;
  late final GoRouter _router;
  final _messenger = GlobalKey<ScaffoldMessengerState>();
  CampusPush? _campusPush;
  String? _pendingCampusRoute;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _routerRefreshNotifier = _RouterRefreshNotifier();
    _router = _buildRouter();

    _authSubscription = ref.listenManual<bool>(authProvider, (previous, next) {
      _routerRefreshNotifier.refresh();
      _updateCampusPushSession();
    });
    _authLoadingSubscription = ref.listenManual<bool>(authLoadingProvider, (
      previous,
      next,
    ) {
      _routerRefreshNotifier.refresh();
      _updateCampusPushSession();
    });
    if (!AppMode.uiOnly) {
      _campusPush = CampusPush(
        onOpened: (id) {
          _pendingCampusRoute = _campusRoute(id);
          _updateCampusPushSession();
        },
        onForeground: _showCampusAnnouncement,
      );
      _updateCampusPushSession();
      unawaited(_campusPush!.initialize());
    }
  }

  void _updateCampusPushSession() {
    final push = _campusPush;
    if (!mounted || push == null) return;
    final loggedIn = ref.read(authProvider) && !ref.read(authLoadingProvider);
    push.setUser(loggedIn ? ref.read(userProvider)?.id : null);
    final route = _pendingCampusRoute;
    if (loggedIn && route != null) {
      _pendingCampusRoute = null;
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (mounted && ref.read(authProvider)) {
          _router.go(route);
        }
      });
      WidgetsBinding.instance.ensureVisualUpdate();
    }
  }

  String _campusRoute(int? id) =>
      id == null ? '/pengumuman' : '/pengumuman/$id';

  void _showCampusAnnouncement(int? id, RemoteNotification? notification) {
    if (!mounted || !ref.read(authProvider)) return;
    unawaited(
      ref
          .read(pengumumanProvider.notifier)
          .fetchPengumuman(showLoader: false, force: true),
    );
    _messenger.currentState?.showSnackBar(
      SnackBar(
        content: Row(
          children: [
            if (notification?.android?.imageUrl case final String url)
              Image.network(
                url,
                width: 60,
                height: 60,
                fit: BoxFit.cover,
                errorBuilder: (_, _, _) => const SizedBox.shrink(),
              ),
            Expanded(
              child: Padding(
                padding: const EdgeInsets.only(left: 8),
                child: Text(
                  [
                    notification?.title ?? 'Pengumuman Kampus',
                    if (notification?.body case final String body) body,
                  ].join('\n'),
                  maxLines: 4,
                  overflow: TextOverflow.ellipsis,
                ),
              ),
            ),
          ],
        ),
        action: SnackBarAction(
          label: 'Lihat',
          onPressed: () => _router.go(_campusRoute(id)),
        ),
      ),
    );
  }

  void _refreshAfterProposalConfirmed(String route) {
    switch (route) {
      case '/catatan':
        unawaited(
          ref.read(catatanProvider.notifier).fetchCatatan(showLoader: false),
        );
      case '/todo':
        unawaited(ref.read(todoProvider.notifier).load());
      case '/jadwal':
        unawaited(ref.read(jadwalProvider.notifier).load());
      case '/keuangan':
      case '/keuangan/anggaran':
        unawaited(
          ref.read(keuanganProvider.notifier).fetchKeuangan(showLoader: false),
        );
      case '/reminder':
        unawaited(
          ref
              .read(upcomingReminderProvider.notifier)
              .fetchReminder(showLoader: false, force: true),
        );
      case '/pengumuman':
        unawaited(
          ref
              .read(pengumumanProvider.notifier)
              .fetchPengumuman(showLoader: false, force: true),
        );
    }
  }

  GoRouter _buildRouter() {
    return GoRouter(
      initialLocation: '/',
      refreshListenable: _routerRefreshNotifier,
      redirect: (context, state) {
        final isLoading = ref.read(authLoadingProvider);
        final authState = ref.read(authProvider);

        final isGuestAuthRoute = {
          '/login',
          '/register',
          '/forgot-password',
        }.contains(state.matchedLocation);

        if (AppMode.uiOnly) {
          if (isGuestAuthRoute) {
            return '/';
          }
          return null;
        }

        if (isLoading) return null; // wait for check to finish

        if (!authState && !isGuestAuthRoute) {
          return '/login';
        }
        if (authState && isGuestAuthRoute) {
          return '/';
        }
        return null;
      },
      routes: [
        GoRoute(
          path: '/login',
          builder: (context, state) => const LoginScreen(),
        ),
        GoRoute(
          path: '/register',
          builder: (context, state) => const RegisterScreen(),
        ),
        GoRoute(
          path: '/forgot-password',
          builder: (context, state) => const ForgotPasswordScreen(),
        ),
        ShellRoute(
          builder: (context, state, child) => MainLayout(child: child),
          routes: [
            GoRoute(
              path: '/reminder',
              builder: (context, state) => const ReminderScreen(),
            ),
            GoRoute(
              path: '/reminder/new',
              builder: (context, state) => const ReminderCreateScreen(),
            ),
            GoRoute(
              path: '/ai',
              builder: (context, state) => AiChatScreen(
                onProposalConfirmed: _refreshAfterProposalConfirmed,
              ),
            ),
            GoRoute(
              path: '/keuangan',
              builder: (context, state) => const KeuanganScreen(),
            ),
            GoRoute(
              path: '/keuangan/statistik',
              builder: (context, state) => const KeuanganStatisticsScreen(),
            ),
            GoRoute(
              path: '/keuangan/anggaran',
              builder: (context, state) => const KeuanganBudgetScreen(),
            ),
            GoRoute(
              path: '/jadwal',
              builder: (context, state) => const JadwalScreen(),
            ),
            GoRoute(path: '/', builder: (context, state) => const HomeScreen()),
            GoRoute(
              path: '/todo',
              builder: (context, state) => const TodoScreen(),
            ),
            GoRoute(
              path: '/catatan',
              builder: (context, state) => const CatatanListScreen(),
            ),
            GoRoute(
              path: '/pengumuman',
              builder: (context, state) => const PengumumanListScreen(),
              routes: [
                GoRoute(
                  path: ':id',
                  builder: (context, state) => AnnouncementFromPush(
                    id: int.tryParse(state.pathParameters['id']!) ?? 0,
                  ),
                ),
              ],
            ),
            GoRoute(
              path: '/profile',
              builder: (context, state) => const ProfileScreen(),
              routes: [
                GoRoute(
                  path: 'ai',
                  name: 'ai-settings',
                  builder: (context, state) => const AiSettingsScreen(),
                ),
                GoRoute(
                  path: 'edit',
                  name: 'profile-edit',
                  builder: (context, state) => const ProfileEditScreen(),
                ),
              ],
            ),
          ],
        ),
      ],
    );
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state != AppLifecycleState.resumed || AppMode.uiOnly) {
      return;
    }
    final userId = ref.read(userProvider)?.id ?? 0;
    if (userId > 0) {
      unawaited(const SyncService().syncNow(userId));
      final push = _campusPush;
      if (push != null) unawaited(push.refresh());
    }
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _authSubscription.close();
    _authLoadingSubscription.close();
    _campusPush?.dispose();
    _router.dispose();
    _routerRefreshNotifier.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final isLoading = ref.watch(authLoadingProvider);
    final themeMode = _themeModeFromPreference(
      ref.watch(userProvider.select((user) => user?.profile?.themePreference)),
    );

    if (isLoading && !AppMode.uiOnly) {
      return MaterialApp(
        theme: AppTheme.lightTheme,
        darkTheme: AppTheme.darkTheme,
        themeMode: themeMode,
        home: const Scaffold(body: Center(child: CircularProgressIndicator())),
      );
    }

    return MaterialApp.router(
      title: 'PolyLife',
      scaffoldMessengerKey: _messenger,
      theme: AppTheme.lightTheme,
      darkTheme: AppTheme.darkTheme,
      themeMode: themeMode,
      routerConfig: _router,
      debugShowCheckedModeBanner: false,
    );
  }
}

class _RouterRefreshNotifier extends ChangeNotifier {
  void refresh() => notifyListeners();
}

ThemeMode _themeModeFromPreference(String? preference) {
  switch ((preference ?? 'system').trim().toLowerCase()) {
    case 'light':
      return ThemeMode.light;
    case 'dark':
      return ThemeMode.dark;
    default:
      return ThemeMode.system;
  }
}
