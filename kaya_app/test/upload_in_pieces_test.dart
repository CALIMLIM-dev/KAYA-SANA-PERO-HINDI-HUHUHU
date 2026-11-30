import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:flutter/services.dart';

import 'package:kaya_app/data/services/api_client.dart';

/*
    The web server in front of KAYA refuses any request over 1 MB. A larger
    upload goes up in pieces under that, and the form names them instead.
*/
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  late _Server server;

  setUp(() {
    SharedPreferences.setMockInitialValues({});
    server = _Server();
    ApiClient.testAdapter = server;
    TestWidgetsFlutterBinding.instance.defaultBinaryMessenger.setMockMethodCallHandler(
      const MethodChannel('plugins.it_nomads.com/flutter_secure_storage'),
      (call) async => call.method == 'read' ? 'token' : null,
    );
  });
  tearDown(() => ApiClient.testAdapter = null);

  test('a large upload goes in pieces, each under 1 MB, and the form names them', () async {
    final video = Uint8List(2500 * 1024);
    for (var i = 0; i < video.length; i++) {
      video[i] = i % 251;
    }

    await ApiClient().postMultipart('/reports', FormData.fromMap({
      'reported_id': 9,
      'description': 'What happened, in words.',
      'video': MultipartFile.fromBytes(video, filename: 'clip.mp4'),
    }));

    final pieces = server.requests.where((r) => r.path == '/uploads/chunk').toList();
    expect(pieces, hasLength(4));
    for (final p in pieces) {
      expect(p.bytes, lessThan(1024 * 1024));
    }

    final last = server.requests.last;
    expect(last.path, '/reports');
    expect(last.bytes, lessThan(1024 * 1024));
    expect(last.body, contains('chunked:'));
    expect(last.body, contains('What happened, in words.'));

    // Put back together, the pieces are the file.
    expect(server.joined, video);
  });

  test('a small upload goes as it always did', () async {
    await ApiClient().postMultipart('/reports', FormData.fromMap({
      'video': MultipartFile.fromBytes(Uint8List(200 * 1024), filename: 'clip.mp4'),
    }));

    expect(server.requests.map((r) => r.path), ['/reports']);
  });
}

class _Request {
  _Request(this.path, this.bytes, this.body);
  final String path;
  final int bytes;
  final String body;
}

class _Server implements HttpClientAdapter {
  final requests = <_Request>[];
  final _parts = <int, List<int>>{};

  List<int> get joined => [for (final i in (_parts.keys.toList()..sort())) ..._parts[i]!];

  @override
  Future<ResponseBody> fetch(RequestOptions o, Stream<Uint8List>? s, Future<void>? c) async {
    final body = <int>[];
    if (s != null) {
      await for (final chunk in s) {
        body.addAll(chunk);
      }
    }
    requests.add(_Request(o.path, body.length, latin1.decode(body)));

    if (o.path == '/uploads/chunk') {
      final text = latin1.decode(body);
      final index = int.parse(RegExp(r'name="index"\r\n\r\n(\d+)').firstMatch(text)!.group(1)!);
      final start = text.indexOf('\r\n\r\n', text.indexOf('name="chunk"')) + 4;
      final end = text.lastIndexOf('\r\n--');
      _parts[index] = body.sublist(start, end);
    }

    return ResponseBody.fromString(jsonEncode({'success': true, 'data': null, 'message': 'OK'}), 200,
        headers: {Headers.contentTypeHeader: [Headers.jsonContentType]});
  }

  @override
  void close({bool force = false}) {}
}
