import 'package:flutter/foundation.dart';

/*
    Whether this is the Google Play build.

    Built with --dart-define=KAYA_PLAY=true, which also makes Gradle sign it
    with the upload key and drop the permissions Play refuses. Google allows
    a Play app to sell Barya through Google Play only, and to update through
    the store only, so this build never shows the QR or downloads an APK.
*/
class StoreBuild {
  const StoreBuild._();

  static const _built = bool.fromEnvironment('KAYA_PLAY');

  static bool get isPlay => testOverride ?? _built;

  @visibleForTesting
  static bool? testOverride;

  static final Uri page =
      Uri.parse('https://play.google.com/store/apps/details?id=com.alphatech.kaya_app');
}
