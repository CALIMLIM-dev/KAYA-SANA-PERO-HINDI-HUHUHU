import 'package:flutter/foundation.dart';
import 'package:flutter_foreground_task/flutter_foreground_task.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../../core/constants/store_build.dart';
import 'api_client.dart';
import 'background_service.dart';

/*
    Starting and stopping the foreground service, from the app side.

    Kept apart from the handler itself because the two run in different
    isolates: this half has the app's token and configuration and can show a
    permission prompt, the other half has neither and only receives what is
    handed to it here.
*/
class BackgroundController {
  BackgroundController._();

  static final BackgroundController instance = BackgroundController._();

  static const _batteryAskedKey = 'battery_settings_opened';

  /// Declares the notification channel and how often the service wakes.
  ///
  /// Called once at start-up. Cheap, and doing it here rather than at start
  /// time means the channel exists before anything tries to post to it —
  /// Android silently drops a notification aimed at a channel that does not
  /// exist yet.
  void configure() => _init(sharing: false);

  /*
      Two channels, because the two notices are not alike.

      Sharing a location is something a person must be able to see, so its
      notice sits on an ordinary channel. Staying connected for messages is
      not news, so its notice sits on a silent one: no sound, no icon in the
      status bar, collapsed at the bottom of the shade. Android fixes a
      channel's importance once it has created it, which is why the quiet
      one has its own id rather than lowering kaya_default.

      The service is started fresh whenever it switches between the two (see
      start), so the channel is chosen there, before each start.
  */
  void _init({required bool sharing}) {
    FlutterForegroundTask.init(
      androidNotificationOptions: sharing
          ? AndroidNotificationOptions(
              channelId: 'kaya_default',
              channelName: 'KAYA',
              channelDescription: 'Shown while KAYA is sharing your location',
              channelImportance: NotificationChannelImportance.LOW,
              priority: NotificationPriority.LOW,
            )
          : AndroidNotificationOptions(
              channelId: 'kaya_connection',
              channelName: 'Connection',
              channelDescription:
                  'Keeps KAYA connected so messages and job updates arrive',
              channelImportance: NotificationChannelImportance.MIN,
              priority: NotificationPriority.MIN,
            ),
      iosNotificationOptions: const IOSNotificationOptions(),
      foregroundTaskOptions: ForegroundTaskOptions(
        // Ticks every five seconds; the handler decides what is actually due,
        // so position stays on its once-a-minute schedule while notifications
        // are checked far more often.
        eventAction: ForegroundTaskEventAction.repeat(5000),
        // The point of the whole exercise: Android restarts the service if it
        // is killed, so swiping the app out of recents no longer ends it.
        autoRunOnBoot: false,
        allowWakeLock: true,
        allowWifiLock: true,
      ),
    );
  }

  /// Whether the service is currently up.
  Future<bool> get isRunning => FlutterForegroundTask.isRunningService;

  /*
      Asks for what the service needs to survive.

      Two separate things, and the second is the one that decides whether this
      works on the phones most KAYA users actually own. Notification permission
      is required from Android 13 to show the persistent notification at all.
      Battery-optimisation exemption is what stops the manufacturer's own power
      manager killing the service anyway — Xiaomi, Oppo, Vivo and Realme are
      aggressive about this, and between them that is most of the Philippine
      market. Without the exemption a worker's location silently stops
      reporting after a few minutes and nothing explains why.
  */
  Future<bool> requestPermissions() async {
    final notification = await FlutterForegroundTask.checkNotificationPermission();
    if (notification != NotificationPermission.granted) {
      final result = await FlutterForegroundTask.requestNotificationPermission();
      if (result != NotificationPermission.granted) return false;
    }

    /*
        The battery list, opened once, not the one-tap exemption dialog.

        The dialog needs REQUEST_IGNORE_BATTERY_OPTIMIZATIONS, which Google
        Play allows only for a few kinds of app. The settings list needs no
        permission; the sharing pop-up has already said to choose KAYA there.
        Skipping it is allowed - the service still runs, it is just more
        likely to be stopped on an aggressive phone.
    */
    if (!await FlutterForegroundTask.isIgnoringBatteryOptimizations) {
      final prefs = await SharedPreferences.getInstance();
      if (prefs.getBool(_batteryAskedKey) != true) {
        await prefs.setBool(_batteryAskedKey, true);
        await FlutterForegroundTask.openIgnoreBatteryOptimizationSettings();
      }
    }

    return true;
  }

  /*
      Starts the service.

      With an applicationId it also reports position for that hire.
      Without one it only watches for notifications, which is what it
      does for most of the time anybody has the app installed.

      It used to require a hire, so outside an active job nothing held
      the app awake and notifications fell to a WorkManager job that
      Doze can defer for hours.
  */
  Future<bool> start({int? applicationId}) async {
    // Google Play does not allow a service that only waits for messages, so
    // that build runs one for a hire alone. BackgroundPoll does the rest.
    if (StoreBuild.isPlay && applicationId == null) return false;

    /*
        A tracked hire outranks a notifications-only run.

        Both want the one service Android allows, so starting the
        notifications one must not tear down a hire that is reporting
        position - the hire carries both jobs anyway.
    */
    if (await isRunning) {
      if (applicationId == null) return true;
      await stop();
    }

    final token = await ApiClient.getToken();
    if (token == null) return false;

    // Handed over rather than looked up: the service isolate has no access to
    // secure storage set up by the app, nor to the compile-time base URL.
    await FlutterForegroundTask.saveData(
        key: BackgroundKeys.token, value: token);
    await FlutterForegroundTask.saveData(
        key: BackgroundKeys.baseUrl, value: ApiClient.root);
    // Cleared when there is no hire, so a restarted service does not
    // resume reporting position for a job that has finished.
    await FlutterForegroundTask.saveData(
        key: BackgroundKeys.applicationId, value: applicationId ?? 0);

    _init(sharing: applicationId != null);

    try {
      await FlutterForegroundTask.startService(
        notificationTitle: applicationId == null
            ? ServiceNotice.connectedTitle
            : ServiceNotice.sharingTitle,
        notificationText: applicationId == null
            ? ServiceNotice.connectedText
            : ServiceNotice.sharingText,
        callback: startBackgroundCallback,
      );

      return true;
    } catch (e) {
      debugPrint('[bg] start failed: $e');

      return false;
    }
  }

  Future<void> stop() async {
    try {
      await FlutterForegroundTask.stopService();
    } catch (e) {
      debugPrint('[bg] stop failed: $e');
    }
  }
}
