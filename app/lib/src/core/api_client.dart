import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:math';

import 'package:http/http.dart' as http;

import '../config/app_config.dart';
import 'api_exception.dart';
import 'token_store.dart';

typedef ApiErrorListener = void Function(ApiException error);

/// Central HTTP client for the ManasFresh JSON API.
///
/// * Unwraps the `{success, message, data, error_code}` envelope.
/// * Sends `Authorization: Bearer` from secure storage.
/// * Times out requests and normalizes errors into [ApiException].
/// * Retries only idempotent requests (GET, or mutations with an Idempotency-Key).
class ApiClient {
  ApiClient({
    required this.baseUrl,
    required this.tokens,
    http.Client? httpClient,
    this.timeout = AppConfig.requestTimeout,
    this.maxRetries = 2,
  }) : _http = httpClient ?? http.Client();

  final String baseUrl;
  final TokenStore tokens;
  final Duration timeout;
  final int maxRetries;
  final http.Client _http;

  ApiErrorListener? onUnauthorized;
  ApiErrorListener? onMaintenance;

  static String newIdempotencyKey() {
    final r = Random.secure();
    final bytes = List<int>.generate(24, (_) => r.nextInt(256));
    return 'app-${bytes.map((b) => b.toRadixString(16).padLeft(2, '0')).join()}';
  }

  Uri uri(String path, [Map<String, String?>? query]) {
    final q = <String, String>{};
    query?.forEach((k, v) {
      if (v != null && v.isNotEmpty) q[k] = v;
    });
    final base = Uri.parse(
      '$baseUrl/api/${path.replaceFirst(RegExp(r'^/+'), '')}',
    );
    return q.isEmpty ? base : base.replace(queryParameters: q);
  }

  Future<dynamic> get(String path, {Map<String, String?>? query}) =>
      _send('GET', path, query: query);

  Future<dynamic> post(String path, {Object? body, String? idempotencyKey}) =>
      _send('POST', path, body: body, idempotencyKey: idempotencyKey);

  Future<dynamic> patch(
    String path, {
    Object? body,
    Map<String, String?>? query,
  }) => _send('PATCH', path, body: body, query: query);

  Future<dynamic> delete(String path, {Map<String, String?>? query}) =>
      _send('DELETE', path, query: query);

  /// Multipart upload (only for the declared upload routes).
  Future<dynamic> upload(
    String path, {
    required Map<String, String> fields,
    required File file,
    String fileField = 'file',
    String? idempotencyKey,
  }) async {
    var attempt = 0;
    while (true) {
      attempt++;
      final req = http.MultipartRequest('POST', uri(path))
        ..fields.addAll(fields)
        ..files.add(await http.MultipartFile.fromPath(fileField, file.path));
      await _decorate(req.headers, idempotencyKey: idempotencyKey);
      try {
        final streamed = await _http.send(req).timeout(AppConfig.uploadTimeout);
        final res = await http.Response.fromStream(streamed);
        return _handle(res);
      } on TimeoutException {
        if (idempotencyKey != null && attempt <= maxRetries) continue;
        throw ApiException.timeout();
      } on SocketException {
        if (idempotencyKey != null && attempt <= maxRetries) {
          await Future<void>.delayed(Duration(milliseconds: 400 * attempt));
          continue;
        }
        throw ApiException.network();
      } on http.ClientException {
        throw ApiException.network();
      }
    }
  }

  Future<void> _decorate(
    Map<String, String> headers, {
    String? idempotencyKey,
  }) async {
    headers['Accept'] = 'application/json';
    headers['X-Client'] = 'manasfresh-app';
    final token = await tokens.read();
    if (token != null && token.isNotEmpty) {
      headers['Authorization'] = 'Bearer $token';
    }
    if (idempotencyKey != null) headers['Idempotency-Key'] = idempotencyKey;
  }

  Future<dynamic> _send(
    String method,
    String path, {
    Object? body,
    Map<String, String?>? query,
    String? idempotencyKey,
  }) async {
    final idempotent = method == 'GET' || idempotencyKey != null;
    var attempt = 0;
    while (true) {
      attempt++;
      final req = http.Request(method, uri(path, query));
      await _decorate(req.headers, idempotencyKey: idempotencyKey);
      if (body != null) {
        req.headers['Content-Type'] = 'application/json';
        req.body = jsonEncode(body);
      }
      try {
        final streamed = await _http.send(req).timeout(timeout);
        final res = await http.Response.fromStream(streamed).timeout(timeout);
        if (idempotent &&
            (res.statusCode == 502 || res.statusCode == 504) &&
            attempt <= maxRetries) {
          await Future<void>.delayed(Duration(milliseconds: 400 * attempt));
          continue;
        }
        return _handle(res);
      } on TimeoutException {
        if (idempotent && attempt <= maxRetries) continue;
        throw ApiException.timeout();
      } on SocketException {
        if (idempotent && attempt <= maxRetries) {
          await Future<void>.delayed(Duration(milliseconds: 400 * attempt));
          continue;
        }
        throw ApiException.network();
      } on http.ClientException {
        if (idempotent && attempt <= maxRetries) continue;
        throw ApiException.network();
      }
    }
  }

  dynamic _handle(http.Response res) {
    Map<String, dynamic>? payload;
    try {
      final decoded = jsonDecode(utf8.decode(res.bodyBytes));
      if (decoded is Map<String, dynamic>) payload = decoded;
    } on FormatException {
      payload = null;
    }
    if (payload == null || payload['success'] is! bool) {
      throw ApiException.badResponse(res.statusCode);
    }
    if (payload['success'] == true) return payload['data'];
    final errors = <String, String>{};
    final raw = payload['errors'];
    if (raw is Map) {
      raw.forEach((k, v) => errors['$k'] = '$v');
    }
    final error = ApiException(
      status: res.statusCode,
      code: (payload['error_code'] as String?) ?? 'UNKNOWN_ERROR',
      message: (payload['message'] as String?) ?? 'Request failed.',
      fieldErrors: errors,
    );
    if (error.isUnauthorized) onUnauthorized?.call(error);
    if (error.isMaintenance) onMaintenance?.call(error);
    throw error;
  }
}
