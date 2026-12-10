import 'dart:io' show Platform, SocketException;
import 'dart:typed_data' show BytesBuilder;
import 'dart:math' show Random, min;
import 'package:dio/dio.dart';
import '../../core/constants/store_build.dart';
import '../../core/network/connection_status.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart' show MethodChannel;
import 'package:flutter_secure_storage/flutter_secure_storage.dart';








/// Central Dio-based HTTP client for all API calls.
/// Base URL points to the Laravel backend at /api/v1/
class ApiClient {
  /*
      Where the backend lives, supplied at build time:

        flutter build apk \
          --dart-define=API_BASE_URL=https://kayaadmin.ucucite.tech

      Change the default below and every debug build follows; pass the flag and
      the default is ignored entirely. There is exactly one address in this app
      and this is it.

      The default is the live server, so a build with no flag still works.

      To point at a machine on the local network instead, pass the flag:

        flutter run --dart-define=API_BASE_URL=http://192.168.100.4:8000

      Plain HTTP only reaches that far in a debug build - see
      android/app/src/debug/ for the exception that allows it, which a release
      build does not get. Anything shipped talks HTTPS or does not connect.

      A domain, never a server IP. No certificate authority issues
      certificates for bare IP addresses, so an IP means no HTTPS, and without
      HTTPS Android refuses the connection - which is correct when the payload
      includes somebody's government ID.
  */
  static const String _host = String.fromEnvironment(
    'API_BASE_URL',
    defaultValue: 'https://kayaadmin.ucucite.tech',
  );

  /// Trailing slashes are easy to paste in and would produce `//api/v1`.
  static String get _root =>
      _host.endsWith('/') ? _host.substring(0, _host.length - 1) : _host;

  static String get _baseUrl => '$_root/api/v1';
  static String get storageUrl => '$_root/storage';

  /// The server root, for code that cannot use this client.
  ///
  /// The background service runs in its own isolate with a plain HttpClient —
  /// it has no Dio instance and no access to the compile-time define, so the
  /// address has to be handed to it.
  static String get root => _root;

  /// Build full URL for a stored file path (e.g. "worker_photos/abc.jpg")
  static String fileUrl(String? path) {
    if (path == null || path.isEmpty) return '';
    if (path.startsWith('http')) return path;
    return '$storageUrl/$path';
  }

  static const FlutterSecureStorage _storage = FlutterSecureStorage();
  static const String _tokenKey = 'auth_token';

  /// Marks a request that brings its own key. See [revoke].
  static const String _ownToken = 'own_token';

  /// Marks a request that goes as it is, never in pieces (a piece itself).
  static const String _whole = 'send_whole';

  /*
      The web server in front of KAYA refuses any request over 1 MB. Anything
      larger goes up in pieces under that, and the request itself carries
      "chunked:<id>" where the file was; the server puts the file back
      together before reading it (ChunkedUploads on the server).
  */
  static const int _sendWholeUpTo = 900 * 1024;
  static const int _pieceSize = 700 * 1024;

  /*
      One Dio for the whole app, so one pool of connections.

      Every `ApiClient()` built its own Dio, and every Dio its own
      HttpClient - about forty of them across the providers and screens. A
      request from any of them that was not already warm paid a fresh TCP
      and TLS handshake first: about 90 ms to the live server measured on
      18 Oct 2026, more than the 60 ms most endpoints take to answer. Shared,
      they ride the connection the five-second notification poll keeps open.
  */
  static final Dio _dio = _build();

  
  
  
  
  
  
  
  
  /*
      Somewhere for tests to intercept the network.

      Widget tests mount screens that fetch in initState. With nothing behind
      them Dio arms a 30-second connect timeout and a 30-second receive
      timeout, and those timers outlive the widget — so the test binding
      reports "a timer is still pending" against whichever test happens to be
      running when it notices, which is rarely the one that started it. One
      unfinished request surfaces as several unrelated failures in other
      files.

      Winding the clock forward in each test is guesswork against numbers that
      can change. Handing Dio an adapter that answers immediately means no
      timer is ever armed. Null in production, so the real adapter is used.
  */
  @visibleForTesting
  static HttpClientAdapter? testAdapter;

  ApiClient();

  /// Each file of [form] sent in pieces; the form returned names them instead.
  static Future<FormData> _inPieces(Dio dio, FormData form) async {
    final out = FormData()..fields.addAll(form.fields);
    final random = Random.secure();

    for (final entry in form.files) {
      final file = entry.value;
      final bytes = BytesBuilder(copy: false);
      await for (final chunk in file.finalize()) {
        bytes.add(chunk);
      }
      final all = bytes.takeBytes();
      final id = List.generate(16, (_) => random.nextInt(256).toRadixString(16).padLeft(2, '0')).join();
      final total = all.isEmpty ? 1 : (all.length / _pieceSize).ceil();

      for (var i = 0; i < total; i++) {
        final part = all.sublist(i * _pieceSize, min(all.length, (i + 1) * _pieceSize));
        await dio.post(
          '/uploads/chunk',
          data: FormData.fromMap({
            'id': id,
            'index': i,
            'total': total,
            'name': file.filename ?? 'upload',
            'type': file.contentType?.mimeType ?? '',
            'chunk': MultipartFile.fromBytes(part, filename: 'part'),
          }),
          options: Options(
            extra: {_whole: true},
            contentType: 'multipart/form-data',
            sendTimeout: const Duration(minutes: 3),
            receiveTimeout: const Duration(minutes: 3),
          ),
        );
      }
      out.fields.add(MapEntry(entry.key, 'chunked:$id'));
    }

    return out;
  }

  static Dio _build() {
    final dio = Dio(BaseOptions(
      baseUrl: _baseUrl,
      connectTimeout: const Duration(seconds: 30),
      receiveTimeout: const Duration(seconds: 30),
      headers: {
        'Accept': 'application/json',
        'Content-Type': 'application/json',
      },
    ));

    // Asks for testAdapter on every request, because it changes from one
    // test to the next while this Dio lives for the whole run.
    dio.httpClientAdapter = _CurrentAdapter();

    // Inject auth token on every request
    dio.interceptors.add(InterceptorsWrapper(
      onRequest: (options, handler) async {
        final token = options.extra[_ownToken] == true
            ? null
            : sessionOverride ?? await _storage.read(key: _tokenKey);
        if (token != null) {
          options.headers['Authorization'] = 'Bearer $token';
        }
        // This phone, so a ban reaches it too. See DeviceIds on the server.
        final device = await _deviceId();
        if (device != null) options.headers['X-Device-Id'] = device;
        // So the server sells Barya the way this build is allowed to.
        if (StoreBuild.isPlay) options.headers['X-Kaya-Store'] = 'play';

        final data = options.data;
        if (data is FormData && options.extra[_whole] != true && data.length > _sendWholeUpTo) {
          try {
            options.data = await _inPieces(dio, data);
          } on DioException catch (e) {
            return handler.reject(e);
          } catch (e) {
            return handler.reject(DioException(requestOptions: options, error: e));
          }
        }
        return handler.next(options);
      },
      /*
          A body that is not JSON is a failure, however it arrives.

          Every caller in the app reads the result as `res.data['data']`. When
          the server answers with an HTML page instead — nginx's 413 on a
          multipart upload that is over the size limit, a 502 while PHP is
          restarting, a login redirect — `res.data` is a String, and indexing
          a String throws:

              type 'String' is not a subtype of type 'int' of 'index'

          That message names neither the request nor the screen, and it is
          what a user saw when posting a job with photos failed. There are
          forty-odd places that index a response this way; guarding them one
          at a time would mean forty chances to miss one, so the check belongs
          here, where every response passes through exactly once.
      */
      onResponse: (response, handler) {
        // Any reply at all means the network is working, whatever the
        // reply says. See ConnectionStatus.
        ConnectionStatus.instance.markOnline();

        final body = response.data;
        if (body is String && body.trim().isNotEmpty) {
          return handler.reject(
            DioException(
              requestOptions: response.requestOptions,
              response: response,
              type: DioExceptionType.badResponse,
              error: 'The server returned a page instead of data. '
                  'It may be restarting, or the upload may be too large.',
            ),
            true,
          );
        }
        return handler.next(response);
      },
      onError: (error, handler) async {
        /*
            Only for the session this phone still holds.

            Signing out deletes the token and revokes it, but requests that
            were already out - the five-second notification poll, a home
            refresh the sign-out itself set off - come back refused a moment
            later. Each one used to end the session a second time and slide
            the login screen in again. A refusal for a token that is no
            longer the stored one, or for a request sent with none, is about
            a session that has already ended, and is left alone.
        */
        final refused = error.response?.statusCode == 401 &&
            !_isAuthPath(error.requestOptions.path);
        if (refused && await _isCurrentSession(error.requestOptions)) {
          /*
              The token is dead. Nothing this session does will work again.

              This used to do nothing at all, so the app stayed "logged in"
              while every authenticated request quietly failed. The location
              picker was where people noticed — you type and no suggestions
              appear — but saved jobs, applications and messages were equally
              broken, and the only cure anyone found was clearing app data,
              which wipes the token and forces a fresh login.

              Auth endpoints are excluded: a 401 from /login means the password
              was wrong, not that the session expired.
          */
          onUnauthorized?.call();
        }

        // A permanent ban on the session this phone holds: the lock, not a
        // silent sign-out. A temporary suspension is left to the old check.
        if (error.response?.statusCode == 403 &&
            _isBanAnswer(error.response?.data) &&
            await _isCurrentSession(error.requestOptions)) {
          final token = await _storage.read(key: _tokenKey);
          if (token != null) onBanned?.call(token);
        }
        return handler.next(error);
      },
    ));

    return dio;
  }

  /// Whether [options] went out with the token this phone holds now.
  static Future<bool> _isCurrentSession(RequestOptions options) async {
    try {
      final current = await _storage.read(key: _tokenKey);
      return current != null &&
          options.headers['Authorization'] == 'Bearer $current';
    } catch (_) {
      // Storage unreadable: say nothing rather than sign somebody out.
      return false;
    }
  }

  /*
      A suspended account's short session, held in memory only.

      Signing in to a suspended account returns a token that reaches Account
      status and Support and nothing else (the server enforces that). It is
      never saved, so closing the app leaves nobody signed in; the Account
      status screen sets it and clears it on the way out.
  */
  static String? sessionOverride;

  /// Called once when a request fails because the session is no longer valid.
  ///
  /// A plain callback rather than a navigator key, so this file stays free of
  /// Flutter navigation and can be used from tests and providers alike.
  static void Function()? onUnauthorized;

  /// Called with the session's token when the server says it is banned for
  /// good. main.dart keeps it for the locked pop-up (BanLock).
  static void Function(String token)? onBanned;

  /// "Suspended, no end date". An older server sends no suspended_until at
  /// all, which is not read as a ban.
  static bool _isBanAnswer(dynamic body) {
    final d = body is Map ? body['data'] : null;
    return d is Map && d['is_suspended'] == true && d.containsKey('suspended_until') && d['suspended_until'] == null;
  }

  static const _device = MethodChannel('kaya/device');
  static String? _deviceHash;
  static bool _deviceAsked = false;

  /// SHA-256 of Android's ANDROID_ID, from MainActivity. Asked once.
  static Future<String?> _deviceId() async {
    if (_deviceAsked) return _deviceHash;
    _deviceAsked = true;
    // Only on a phone. In tests the unanswered channel stalled every request.
    if (!Platform.isAndroid) return null;
    try {
      _deviceHash = await _device.invokeMethod<String>('id');
    } catch (_) {
      // Tests and anything without the channel: no header.
    }
    return _deviceHash;
  }

  /// Paths where a 401 is a legitimate answer rather than an expired session.
  static bool _isAuthPath(String path) {
    const authPaths = [
      '/login',
      '/register',
      '/register/code',
      '/google-login',
      '/forgot-password',
      '/verify-reset-code',
      '/reset-password',
      /*
          Logout belongs here even though it is an authenticated route.

          logout() deletes the token locally first — that part must not depend
          on the network — and only then cancels it on the server (revoke). A
          key already dead there answers 401, which is the expected outcome,
          not an expired session.

          Treated as a session expiry it fired the redirect below while the
          profile screen was already navigating to login, so two page
          transitions ran over each other. That was the glitch on sign-out.
      */
      '/logout',
    ];
    return authPaths.any(path.endsWith);
  }

  // ── Token management ────────────────────────────────────────────────────────

  static Future<void> saveToken(String token) async {
    await _storage.write(key: _tokenKey, value: token);
  }

  static Future<void> deleteToken() async {
    await _storage.delete(key: _tokenKey);
  }

  static Future<String?> getToken() async {
    return _storage.read(key: _tokenKey);
  }

  // ── Realtime ────────────────────────────────────────────────────────────────

  /// Where the WebSocket server lives.
  ///
  /// Fetched rather than compiled in: the Reverb host and port differ between
  /// the development machine and the deployed server, and baking them into
  /// the binary would make a deployment detail require a store release.
  Future<Map<String, dynamic>?> getRealtimeConfig() async {
    final response = await get('/realtime/config');
    final data = response.data;
    if (data is Map && data['data'] is Map) {
      return Map<String, dynamic>.from(data['data'] as Map);
    }
    return null;
  }

  /// Asks the server to sign a private-channel subscription.
  ///
  /// Returns null when the server refuses — which is a normal outcome, not an
  /// error: it is exactly what happens when a worker revokes location sharing
  /// while the employer still has the map open.
  ///
  /// Note the path: broadcasting auth sits at `/api/broadcasting/auth`, outside
  /// the `/api/v1` prefix this client is built around, so it is addressed
  /// absolutely.
  Future<String?> authorizeChannel({
    required String channelName,
    required String socketId,
  }) async {
    final base = _baseUrl.replaceFirst(RegExp(r'/v1/?$'), '');

    try {
      final response = await _dio.post(
        '$base/broadcasting/auth',
        data: {'socket_id': socketId, 'channel_name': channelName},
      );

      final data = response.data;
      if (data is Map && data['auth'] is String) return data['auth'] as String;
      return null;
    } on DioException catch (e) {
      // 403 means "you may not listen to this", which the caller handles by
      // simply not subscribing.
      if (e.response?.statusCode == 403) return null;
      rethrow;
    }
  }

  // ── HTTP helpers ─────────────────────────────────────────────────────────────

  Future<Response> get(String path, {Map<String, dynamic>? queryParameters}) async {
    try {
      return await _dio.get(path, queryParameters: queryParameters);
    } on DioException catch (e) {
      throw _handleError(e);
    }
  }

  /// A file, not JSON. Same client, same token, same error handling - the
  /// only difference is the body comes back as bytes.
  Future<Response<List<int>>> getBytes(String path) async {
    try {
      return await _dio.get<List<int>>(
        path,
        options: Options(responseType: ResponseType.bytes),
      );
    } on DioException catch (e) {
      throw _handleError(e);
    }
  }

  Future<Response> post(String path, {dynamic data}) async {
    try {
      return await _dio.post(path, data: data);
    } on DioException catch (e) {
      throw _handleError(e);
    }
  }

  /// Cancels [token] on the server. Sent as it is, never the key the phone
  /// holds now: by then that can be the next account's.
  Future<void> revoke(String token) => _dio.post(
        '/logout',
        options: Options(
          headers: {'Authorization': 'Bearer $token'},
          extra: {_ownToken: true},
        ),
      );

  Future<Response> put(String path, {dynamic data}) async {
    try {
      return await _dio.put(path, data: data);
    } on DioException catch (e) {
      throw _handleError(e);
    }
  }

  Future<Response> patch(String path, {dynamic data}) async {
    try {
      return await _dio.patch(path, data: data);
    } on DioException catch (e) {
      throw _handleError(e);
    }
  }

  Future<Response> delete(String path, {dynamic data}) async {
    try {
      return await _dio.delete(path, data: data);
    } on DioException catch (e) {
      throw _handleError(e);
    }
  }

  /*
      Uploads get longer than the default half minute.

      Everything here shares a 30 second receive timeout, which is right for a
      JSON call and far too short for four job photos going up over mobile
      data. When it fired, the app reported a failure for a request the server
      had already finished - so the employer tapped Post again and got a second
      copy of the job. That is the whole cause of the duplicate posts.

      Three minutes is not generous, it is what a few megabytes takes on a
      connection that is having a bad day. The server also refuses a repeat of
      the same post now, so a retry is survivable either way, but the point is
      not to make people retry something that already worked.
  */
  Future<Response> postMultipart(String path, FormData formData) async {
    try {
      return await _dio.post(
        path,
        data: formData,
        options: Options(
          contentType: 'multipart/form-data',
          sendTimeout: const Duration(minutes: 3),
          receiveTimeout: const Duration(minutes: 3),
        ),
      );
    } on DioException catch (e) {
      throw _handleError(e);
    }
  }

  // ── Error handling ────────────────────────────────────────────────────────────

  /// The failures that mean the request never got anywhere.
  ///
  /// connectionError is the one that was missing: a phone with no signal
  /// at all fails this way immediately, so it never reached the timeout
  /// branch below and fell through to the default case, which is how it
  /// ended up on screen as "no reply from the server
  /// (connectionError)".
  static const _networkFailures = {
    DioExceptionType.connectionError,
    DioExceptionType.connectionTimeout,
    DioExceptionType.sendTimeout,
    DioExceptionType.receiveTimeout,
  };

  Exception _handleError(DioException e) {
    /*
        No signal, no route, or nothing listening.

        An ApiException rather than a bare Exception, and carrying a code
        rather than a sentence, because a screen has to be able to act on
        this without matching on the wording: the words change and the
        wording is not the same in every place it is shown.

        The status is deliberately null. There was no response, and
        inventing one would put this failure into the same shape as a
        refusal that the server actually sent.
    */
    if (_networkFailures.contains(e.type) ||
        e.error is SocketException) {
      ConnectionStatus.instance.markOffline();
      return const ApiException(
        null,
        ApiException.offlineCode,
        'No internet connection.',
      );
    }

    // Something answered, so the connection itself is fine.
    ConnectionStatus.instance.markOnline();

    final status = e.response?.statusCode;

    /*
        The error handler must not throw while handling an error.

        This read `e.response?.data?['message']` with no check on the shape.
        A String body — an HTML error page — throws on that index, so the one
        code path whose job is to explain the failure crashed with

            type 'String' is not a subtype of type 'int' of 'index'

        replacing the real problem with a message about types. Anything the
        interceptor above rejected arrives here carrying its explanation in
        `e.error`, so use that when the body cannot be read.
    */
    final data = e.response?.data;
    final message = data is Map ? data['message'] as String? : null;
    final fallback = e.error is String ? e.error as String : null;

    // The machine readable code, when the server sends one. It is what lets
    // the app tell "you need to top up" from every other refusal without
    // matching on message text, which changes with the wording.
    final code = e.response?.data is Map
        ? e.response?.data['code'] as String?
        : null;

    final path = e.requestOptions.path;

    switch (status) {
      // Only a sign-in attempt can be answered with "wrong password". Every
      // other 401 means the session died, and saying "Incorrect email or
      // password" while someone types into a location field is nonsense.
      case 401:
        return ApiException(status, code, message ??
            (_isAuthPath(path)
                ? 'Incorrect email or password'
                : 'Your session has expired. Please sign in again.'));
      /*
          403 now means two different things.

          It was only ever suspension, so the fallback said so. The
          verification gate answers 403 as well, and a user who has simply
          not sent their ID in yet being told their account is suspended is
          worse than no message at all.

          The two are told apart by `needs_verification` in the body, not by
          reading the sentence — the same rule the suspension check already
          follows, after string matching broke there the first time anyone
          reworded it. Screens route on the code.
      */
      case 403:
        final needsVerification =
            data is Map && data['data'] is Map &&
                (data['data']['needs_verification'] == true);

        return ApiException(
          status,
          code ?? (needsVerification ? 'needs_verification' : null),
          message ??
              (needsVerification
                  ? 'Verify your account to do that.'
                  : 'Your account has been suspended. Contact support.'),
          standingToken: data is Map && data['data'] is Map
              ? data['data']['standing_token'] as String?
              : null,
        );
      /*
          Not enough credits.

          Carried as a type rather than a string so a screen can offer to top
          up. 422 already means dozens of things in this API and its handler
          below reaches for a validation bag first, which is exactly why the
          server answers 402 for this one case.
      */
      case 402:
        return ApiException(
          status,
          code ?? 'insufficient_credits',
          message ?? 'You do not have enough credits.',
          required: _intFrom(e.response?.data, 'required'),
          balance: _intFrom(e.response?.data, 'balance'),
        );
      // Likewise: a 404 is only about an account on the auth paths.
      case 404:
        return ApiException(status, code, message ??
            (_isAuthPath(path)
                ? 'No account found with that email.'
                : 'Not found.'));
      case 422:
        // Validation errors — extract first error message. Shape-checked for
        // the same reason as `message` above: a non-JSON body must not turn a
        // reportable failure into a type error.
        final errors = data is Map ? data['errors'] : null;
        if (errors is Map && errors.isNotEmpty) {
          final firstError = (errors.values.first as List).first.toString();
          return ApiException(status, code, firstError);
        }
        return ApiException(status, code, message ?? 'Validation error.');
      /*
          The server refused the upload before reading it.

          nginx answers an over-sized body with 413 and an HTML page, so there
          is no JSON message to show and this fell through to the default arm
          as "Something went wrong" — which is what posting a job with photos
          reported for as long as the photos went up uncompressed.

          Named here because the user can actually act on it, and because the
          generic wording sent people looking for a problem in the form.
      */
      case 413:
        return ApiException(status, code,
            'Those photos are too large to upload. Try fewer, or smaller ones.');
      case 500:
        return ApiException(status, code,
            fallback ?? 'Server error. Please try again later.');
      // Too soon or too many: the wait comes with it, so a Resend button
      // can count down the real time instead of guessing.
      case 429:
        return ApiException(status, code,
            message ?? 'Too many tries. Please wait a moment.',
            retryAfter: _intFrom(data is Map ? data['data'] : null, 'retry_after'));
      default:
        /*
            Say which failure it was.

            "Something went wrong" is what this returned for every status the
            cases above do not name, and for a request that never got a reply
            at all. Those are completely different problems — a refused
            upload, a dropped connection, a route that has moved — and they
            were indistinguishable to the person reporting them and to anyone
            trying to fix it from a description.

            The status is appended when there is nothing better to say, so a
            report carries the one detail that identifies the cause. `e.type`
            covers the case where the request never reached the server, which
            has no status to print.
        */
        if (message != null) return ApiException(status, code, message);
        if (fallback != null) return ApiException(status, code, fallback);

        final detail = status != null
            ? 'error $status'
            : 'no reply from the server (${e.type.name})';
        return ApiException(status, code, 'Something went wrong — $detail.');
    }
  }
}

/// A pulled-apart HTTP failure, so a screen can act on *why* rather than on
/// the words.
///
/// toString() deliberately returns the bare message. Sixteen providers already
/// do `e.toString().replaceFirst('Exception: ', '')`, and keeping that working
/// is what turned this from a sixteen file change into a one file change.
class ApiException implements Exception {
  const ApiException(this.status, this.code, this.message,
      {this.required, this.balance, this.standingToken, this.retryAfter});

  /// Only on 429: seconds until the server takes this again.
  final int? retryAfter;

  /// HTTP status, when there was a response at all.
  final int? status;

  /// The server's own machine readable reason, e.g. `insufficient_credits`.
  final String? code;

  final String message;

  /// Only on 402: how many credits the action needed, and how many are held.
  final int? required;
  final int? balance;

  /// Only when signing in to a suspended account: the short session that
  /// opens Account status and Support. See ApiClient.sessionOverride.
  final String? standingToken;

  bool get isInsufficientCredits => code == 'insufficient_credits';

  /// The code for a request that never reached the server.
  static const String offlineCode = 'offline';

  /*
      Whether this was the network rather than the server.

      The two need completely different screens - one is worth a Retry
      button and nothing else, the other has a real reason to show - and
      before this they arrived as the same sentence.
  */
  bool get isOffline => code == offlineCode;

  @override
  String toString() => message;
}

int? _intFrom(dynamic data, String key) =>
    data is Map ? (data[key] as num?)?.toInt() : null;

/// The real adapter, or the test's when one is set.
class _CurrentAdapter implements HttpClientAdapter {
  final HttpClientAdapter _real = HttpClientAdapter();

  @override
  Future<ResponseBody> fetch(
    RequestOptions options,
    Stream<Uint8List>? requestStream,
    Future<void>? cancelFuture,
  ) =>
      (ApiClient.testAdapter ?? _real).fetch(options, requestStream, cancelFuture);

  @override
  void close({bool force = false}) => _real.close(force: force);
}