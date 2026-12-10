import 'package:flutter/material.dart';
import 'package:url_launcher/url_launcher.dart';

import '../constants/app_colors.dart';
import '../constants/app_version.dart';
import '../constants/store_build.dart';
import '../../data/services/api_client.dart';
import '../services/app_updater.dart';

/*
    Asks the server whether this build is still allowed to run.

    Two outcomes, and they are deliberately different:

    - Out of date past the minimum: a barrier that cannot be dismissed, with a
      button to the store or download page. There is no point letting somebody carry on into
      endpoints their build no longer speaks to; they would just meet the
      failure later, somewhere less explicable.

    - Behind the latest but still supported: told once, dismissible. Most
      updates are not breaking, and locking people out of a working app to
      make them fetch a nicety is worse than the nicety.

    Fails open, always. A dead network, a typo in the config, an endpoint that
    is not deployed yet - none of those are reasons to stop somebody using the
    app, and a version check that can lock everyone out on its own failure is
    more dangerous than the staleness it prevents.
*/
class VersionGate {
  const VersionGate._();

  /// Whether the blocking dialog is already up, so a second check cannot
  /// stack another one on top of it.
  static bool _showing = false;

  /// The optional update the user already said no to this session. Asked
  /// once; a required update is never remembered here.
  static String? _declined;

  /// Downloads and installs the update inside the app; null when the
  /// installer opened, otherwise why not. Swapped in tests.
  @visibleForTesting
  static Future<String?> Function(String url, void Function(double) onProgress) install =
      (url, onProgress) => AppUpdater.downloadAndInstall(url, onProgress: onProgress);

  /// Opens the update page outside the app, when installing inside it
  /// cannot run. Swapped in tests.
  @visibleForTesting
  static Future<bool> Function(Uri uri) openUrl =
      (uri) => launchUrl(uri, mode: LaunchMode.externalApplication);

  @visibleForTesting
  static void reset() {
    _showing = false;
    _declined = null;
  }

  static Future<void> check(BuildContext context) async {
    Map<String, dynamic> data;

    try {
      final response = await ApiClient().get(
        '/app-version',
        queryParameters: {'version': AppVersion.current},
      );

      final body = response.data;
      if (body is! Map || body['data'] is! Map) return;

      data = Map<String, dynamic>.from(body['data'] as Map);
    } catch (_) {
      // Fails open - see the note above. Nothing is logged loudly because an
      // offline start is ordinary, not an error worth a report.
      return;
    }

    if (!context.mounted) return;

    final required = data['update_required'] == true;
    // Google Play updates its own apps, and a new release reaches it later
    // than the APK, so only a required update is worth saying there.
    final available = data['update_available'] == true && !StoreBuild.isPlay;
    final url = StoreBuild.isPlay
        ? StoreBuild.page.toString()
        : (data['download_url'] ?? '').toString();
    final latest = (data['latest_version'] ?? '').toString();

    if (!required && !available) return;
    if (_showing) return;

    /*
        Once per version, not once per foreground.

        The check runs on every resume so a phone that is never closed still
        hears about updates. But the dialog came back on every resume too,
        and an optional update that reappears each time you switch apps is
        a nag, not a notice. Dismissing it stands until the next version.
    */
    if (!required && latest == _declined) return;

    _showing = true;

    await showDialog<void>(
      context: context,
      // A required update cannot be tapped away, an optional one can.
      barrierDismissible: !required,
      builder: (dialogContext) => _UpdateDialog(
        required: required,
        latest: latest,
        url: url,
      ),
    );

    _showing = false;
    if (!required) _declined = latest;
  }
}

/*
    The update prompt. Update Now opens the download address outside the
    app - the Play Store page on a Play build, the download page for a
    tester's APK - and the store or the browser installs it.

    It used to download the APK itself and hand it to Android's installer,
    which needs REQUEST_INSTALL_PACKAGES. Google Play rejects an app that
    installs its own updates, so that permission and the downloader are
    gone. A sideloaded build still updates the same way it was installed:
    through the browser.
*/
class _UpdateDialog extends StatefulWidget {
  const _UpdateDialog({
    required this.required,
    required this.latest,
    required this.url,
  });

  final bool required;
  final String latest;
  final String url;

  @override
  State<_UpdateDialog> createState() => _UpdateDialogState();
}

class _UpdateDialogState extends State<_UpdateDialog> {
  bool _busy = false;
  double _progress = 0;
  String? _error;

  /// Downloads the update inside the app and opens Android's installer. If
  /// that cannot run (a build without the installer permission, or not
  /// Android), the download page opens in the browser instead.
  Future<void> _update() async {
    setState(() {
      _busy = true;
      _error = null;
      _progress = 0;
    });

    // A Play build never downloads an APK: the store page opens instead.
    final failure = StoreBuild.isPlay
        ? 'Open Google Play to update KAYA.'
        : await VersionGate.install(
            widget.url,
            (p) {
              if (mounted) setState(() => _progress = p);
            },
          );
    if (!mounted) return;

    if (failure != null) {
      var opened = false;
      final uri = Uri.tryParse(widget.url);
      if (uri != null) {
        try {
          opened = await VersionGate.openUrl(uri);
        } catch (_) {
          opened = false;
        }
      }
      if (!mounted) return;
      if (!opened) {
        setState(() {
          _busy = false;
          _error = failure;
        });
        return;
      }
    }

    setState(() => _busy = false);

    // A required update stays up: coming back from the installer without
    // installing must not let somebody carry on with an unsupported build.
    if (!widget.required) Navigator.pop(context);
  }

  @override
  Widget build(BuildContext context) {
    return PopScope(
      canPop: !widget.required && !_busy,
      child: AlertDialog(
        title: Text(widget.required ? 'Update Needed' : 'Update Available'),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              widget.required
                  ? 'This version is too old to keep working.'
                  : 'Version ${widget.latest} is out.',
            ),
            if (_busy) ...[
              const SizedBox(height: 16),
              // Indeterminate until the size is known, so it never sits
              // stuck at zero looking like a hang.
              LinearProgressIndicator(
                value: _progress > 0 ? _progress : null,
                color: AppColors.primary,
                backgroundColor: AppColors.neutral200,
              ),
              const SizedBox(height: 6),
              Text(
                _progress > 0 ? 'Downloading ${(_progress * 100).round()}%' : 'Downloading...',
                style: const TextStyle(fontSize: 12, color: AppColors.neutral600),
              ),
            ],
            if (_error != null) ...[
              const SizedBox(height: 12),
              Text(
                _error!,
                style: const TextStyle(fontSize: 12.5, color: AppColors.error),
              ),
            ],
          ],
        ),
        actions: [
          if (!widget.required && !_busy)
            TextButton(
              onPressed: () => Navigator.pop(context),
              child: const Text('Later'),
            ),
          ElevatedButton(
            style: ElevatedButton.styleFrom(
              backgroundColor: AppColors.primary,
              foregroundColor: Colors.white,
            ),
            onPressed: (_busy || widget.url.isEmpty) ? null : _update,
            child: Text(_error != null ? 'Try Again' : 'Update Now'),
          ),
        ],
      ),
    );
  }
}
