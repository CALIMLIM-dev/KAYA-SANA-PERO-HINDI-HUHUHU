import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kaya_app/core/constants/store_build.dart';
import 'package:kaya_app/core/widgets/version_gate.dart';
import 'package:kaya_app/data/services/api_client.dart';
import 'package:kaya_app/data/services/background_controller.dart';
import 'package:kaya_app/features/help/screens/faq_screen.dart';
import 'package:kaya_app/features/legal/data/legal_documents.dart';
import 'package:kaya_app/providers/credits_provider.dart';

/*
    What the Google Play build must not do: show another way to pay, install
    its own updates, or run a service that only waits for messages. The APK
    keeps all of it.
*/
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  late _Server server;

  setUp(() {
    server = _Server();
    ApiClient.testAdapter = server;
    VersionGate.reset();
    TestWidgetsFlutterBinding.instance.defaultBinaryMessenger.setMockMethodCallHandler(
      const MethodChannel('plugins.it_nomads.com/flutter_secure_storage'),
      (call) async => call.method == 'read' ? 'token' : null,
    );
  });
  tearDown(() {
    StoreBuild.testOverride = null;
    ApiClient.testAdapter = null;
    VersionGate.reset();
  });

  final otherPayment = RegExp(r'\bQR\b|GCash|\bMaya\b');

  test('the Play build tells the server, the APK does not', () async {
    await CreditsProvider().refresh();
    expect(server.headers['X-Kaya-Store'], isNull);

    StoreBuild.testOverride = true;
    await CreditsProvider().refresh();
    expect(server.headers['X-Kaya-Store'], 'play');
  });

  test('the QR never opens in the Play build, even from an older server', () async {
    final apk = CreditsProvider();
    await apk.refresh();
    expect(apk.usesGcash, isTrue);
    expect(apk.onSale, hasLength(1));

    StoreBuild.testOverride = true;
    final play = CreditsProvider();
    await play.refresh();
    expect(play.usesGcash, isFalse);
    expect(play.usesPlay, isFalse);
    expect(play.onSale, isEmpty);
    expect(play.topUpNote, isNot(matches(otherPayment)));
  });

  test('the terms name no other way to pay in the Play build', () {
    String all() => [LegalDocuments.terms, LegalDocuments.privacy]
        .expand((d) => d.sections)
        .map((s) => s.body)
        .join('\n');
    expect(all(), matches(otherPayment));

    StoreBuild.testOverride = true;
    expect(all(), isNot(matches(otherPayment)));
    expect(all(), contains('With Google Play, the Barya is added once'));
    expect(all(), contains('We keep a record of each top-up'));
  });

  testWidgets('the FAQ names no other way to pay in the Play build', (tester) async {
    StoreBuild.testOverride = true;
    await tester.pumpWidget(const MaterialApp(home: FAQScreen()));
    await tester.enterText(find.byType(TextField), 'top up');
    await tester.pump();
    expect(find.textContaining('through Google Play', skipOffstage: false), findsWidgets);
    expect(find.textContaining(otherPayment, skipOffstage: false), findsNothing);

    await tester.enterText(find.byType(TextField), 'send my receipt');
    await tester.pump();
    expect(find.text('What happens after I send my receipt?'), findsNothing);
  });

  testWidgets('an update opens the store page and downloads nothing', (tester) async {
    StoreBuild.testOverride = true;
    var downloads = 0;
    Uri? opened;
    VersionGate.install = (url, onProgress) async {
      downloads++;
      return null;
    };
    VersionGate.openUrl = (uri) async {
      opened = uri;
      return true;
    };

    late BuildContext context;
    await tester.pumpWidget(MaterialApp(home: Builder(builder: (c) {
      context = c;
      return const SizedBox();
    })));

    // A newer APK is not news to a Play build.
    server.updateAvailable = true;
    VersionGate.check(context);
    await tester.pumpAndSettle();
    expect(find.text('Update Available'), findsNothing);

    server.updateRequired = true;
    VersionGate.check(context);
    await tester.pumpAndSettle();
    await tester.tap(find.text('Update Now'));
    await tester.pumpAndSettle();
    expect(downloads, 0);
    expect(opened, StoreBuild.page);
  });

  test('the service does not run only to wait for messages', () async {
    StoreBuild.testOverride = true;
    expect(await BackgroundController.instance.start(), isFalse);
  });
}

class _Server implements HttpClientAdapter {
  Map<String, dynamic> headers = {};
  bool updateAvailable = false;
  bool updateRequired = false;

  @override
  Future<ResponseBody> fetch(RequestOptions o, Stream<Uint8List>? s, Future<void>? c) async {
    headers = o.headers;
    final data = o.path == '/app-version'
        ? {
            'update_required': updateRequired,
            'update_available': updateAvailable,
            'latest_version': '9.9.9',
            'download_url': 'https://example.test/kaya.apk',
          }
        : {
            'balance': 0, 'billing': 'gcash', 'costs': {}, 'comparison': [],
            'gcash': {'qr_url': 'x', 'name': 'KAYA', 'waiting': null},
            'packages': [
              {'id': 1, 'name': 'Regular', 'credits': 60, 'amount_php': 100, 'play_product_id': 'barya_60'},
            ],
          };
    return ResponseBody.fromString(jsonEncode({'success': true, 'data': data}), 200,
        headers: {Headers.contentTypeHeader: [Headers.jsonContentType]});
  }

  @override
  void close({bool force = false}) {}
}
