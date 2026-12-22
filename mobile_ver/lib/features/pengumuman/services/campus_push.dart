import 'dart:async';

import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';
import 'package:mobile_ver/core/network/api_client.dart';

class CampusPush {
  final void Function(int?) onOpened;
  final void Function(int?, RemoteNotification?) onForeground;
  final _subscriptions = <StreamSubscription<dynamic>>[];
  FirebaseMessaging? _messaging;
  Future<void>? _registration;
  String? _installationId;
  (int, String)? _registered;
  int? _userId;
  bool _disposed = false;
  bool _requestedPermission = false;

  CampusPush({required this.onOpened, required this.onForeground});

  Future<void> initialize() async {
    if (kIsWeb || defaultTargetPlatform != TargetPlatform.android) return;

    try {
      await Firebase.initializeApp();
      await FlutterLocalNotificationsPlugin()
          .resolvePlatformSpecificImplementation<
            AndroidFlutterLocalNotificationsPlugin
          >()
          ?.createNotificationChannel(
            const AndroidNotificationChannel(
              'campus_announcements',
              'Pengumuman Kampus',
              importance: Importance.high,
            ),
          );
      if (_disposed) return;

      final messaging = _messaging = FirebaseMessaging.instance;
      _subscriptions.add(
        messaging.onRegistered.listen((id) {
          _installationId = id;
          unawaited(refresh());
        }),
      );
      _subscriptions.add(
        FirebaseMessaging.onMessage.listen((message) {
          if (_userId != null && _isAnnouncement(message)) {
            onForeground(broadcastId(message.data), message.notification);
          }
        }),
      );
      _subscriptions.add(
        FirebaseMessaging.onMessageOpenedApp.listen((message) {
          if (_isAnnouncement(message)) onOpened(broadcastId(message.data));
        }),
      );
      final initial = await messaging.getInitialMessage();
      if (!_disposed && initial != null && _isAnnouncement(initial)) {
        onOpened(broadcastId(initial.data));
      }
      await refresh();
    } catch (_) {
      debugPrint('Campus push setup is unavailable.');
    }
  }

  static int? broadcastId(Map<String, dynamic> data) {
    final id = int.tryParse(data['broadcast_id']?.toString() ?? '');
    return id != null && id > 0 ? id : null;
  }

  static bool _isAnnouncement(RemoteMessage message) =>
      message.data['type'] == 'campus_announcement';

  void setUser(int? userId) {
    if (_userId == userId) return;
    _userId = userId;
    _registered = null;
    unawaited(refresh());
  }

  Future<void> refresh() async {
    final messaging = _messaging;
    final userId = _userId;
    if (_disposed || messaging == null || userId == null) return;
    if (_registration case final pending?) {
      await pending;
      if (_userId != userId || _disposed) return;
    }
    if (_registration != null) return;
    final pending = _register(messaging, userId);
    _registration = pending;
    try {
      await pending;
    } finally {
      _registration = null;
    }
  }

  Future<void> _register(FirebaseMessaging messaging, int userId) async {
    try {
      var settings = await messaging.getNotificationSettings();
      if (!_requestedPermission &&
          settings.authorizationStatus != AuthorizationStatus.authorized) {
        _requestedPermission = true;
        settings = await messaging.requestPermission();
      }
      if (settings.authorizationStatus != AuthorizationStatus.authorized) {
        return;
      }
      if (_disposed || _userId != userId) return;
      final id = _installationId;
      if (id == null) {
        await messaging.register();
        return;
      }
      if (_registered == (userId, id)) return;
      final response = await ApiClient.put('/push/device', {'fid': id});
      if (!_disposed && _userId == userId && response.statusCode == 204) {
        _registered = (userId, id);
      }
    } catch (_) {
      debugPrint('Campus push registration is unavailable.');
    }
  }

  void dispose() {
    _disposed = true;
    for (final subscription in _subscriptions) {
      unawaited(subscription.cancel());
    }
  }
}
