import 'dart:convert';

import 'package:http/http.dart' as http;

import 'models.dart';

typedef TokenProvider = Future<String?> Function();

/// An API error with the stable code supplied by PHP. Network and malformed
/// response failures use E9000 rather than exposing a stack trace to the UI.
class ApiException implements Exception {
  const ApiException({
    required this.code,
    required this.message,
    this.detail = '',
    this.correlationId = '',
    this.statusCode,
  });

  final String code;
  final String message;
  final String detail;
  final String correlationId;
  final int? statusCode;

  String get description => detail.isEmpty ? message : '$message $detail';

  @override
  String toString() => '$code: $description';
}

/// Online-only access to the existing PHP API. No solver or local result store
/// lives here; every calculation is performed and verified by the server.
class ApiClient {
  ApiClient({
    required Uri baseUri,
    required this.tokenProvider,
    http.Client? client,
    this.timeout = const Duration(seconds: 90),
  })  : _client = client ?? http.Client(),
        _ownsClient = client == null,
        _apiBase = _normaliseBaseUri(baseUri);

  static const int maxUploadBytes = 10 * 1024 * 1024;

  final TokenProvider tokenProvider;
  final Duration timeout;
  final http.Client _client;
  final bool _ownsClient;
  final Uri _apiBase;

  static Uri _normaliseBaseUri(Uri uri) {
    if (uri.scheme != 'https' || !uri.hasAuthority) {
      throw ArgumentError.value(
        uri.toString(),
        'baseUri',
        'Use an absolute HTTPS API origin, for example https://plans.example.com',
      );
    }
    if (uri.query.isNotEmpty || uri.fragment.isNotEmpty) {
      throw ArgumentError.value(uri.toString(), 'baseUri', 'Query strings are not supported');
    }

    var path = uri.path;
    while (path.length > 1 && path.endsWith('/')) {
      path = path.substring(0, path.length - 1);
    }
    if (path == '/' || path.isEmpty) {
      path = '/api';
    } else if (!path.endsWith('/api')) {
      path = '$path/api';
    }
    return uri.replace(path: path, query: null, fragment: null);
  }

  Uri _endpoint(String path, [Map<String, String?>? queryParameters]) {
    final encodedPath = path
        .split('/')
        .where((part) => part.isNotEmpty)
        .map(Uri.encodeComponent)
        .join('/');
    return _apiBase.replace(
      path: '${_apiBase.path}/$encodedPath',
      queryParameters: queryParameters,
    );
  }

  Future<Map<String, String>> _headers() async {
    final headers = <String, String>{'accept': 'application/json'};
    final String? token;
    try {
      token = await tokenProvider();
    } catch (_) {
      throw const ApiException(
        code: 'E1100',
        message: 'The private workspace could not be opened. Try again.',
      );
    }
    if (token == null || token.trim().isEmpty) {
      throw const ApiException(
        code: 'E1100',
        message: 'No workspace identity is available. Reopen the app and try again.',
      );
    }
    headers['authorization'] = 'Bearer $token';
    return headers;
  }

  Map<String, dynamic> _decode(http.Response response) {
    final Object? decoded;
    try {
      decoded = jsonDecode(utf8.decode(response.bodyBytes, allowMalformed: true));
    } on FormatException {
      throw ApiException(
        code: 'E9000',
        message: 'The server returned an invalid response.',
        statusCode: response.statusCode,
      );
    }

    if (decoded is! Map) {
      throw ApiException(
        code: 'E9000',
        message: 'The server returned an unexpected response.',
        statusCode: response.statusCode,
      );
    }
    final envelope = Map<String, dynamic>.from(decoded);
    final error = envelope['error'];
    if (error is Map) {
      final errorObject = Map<String, dynamic>.from(error);
      final details = errorObject['details'];
      final detail = details is Map ? jsonString(details['detail']) : '';
      throw ApiException(
        code: jsonString(errorObject['code'], 'E9000'),
        message: jsonString(errorObject['message'], 'The request failed.'),
        detail: detail,
        correlationId: jsonString(errorObject['correlation_id']),
        statusCode: response.statusCode,
      );
    }
    if (response.statusCode < 200 ||
        response.statusCode >= 300 ||
        !envelope.containsKey('data')) {
      throw ApiException(
        code: 'E9000',
        message: 'The server answered HTTP ${response.statusCode}.',
        statusCode: response.statusCode,
      );
    }
    return envelope;
  }

  Future<Map<String, dynamic>> _send(http.BaseRequest request) async {
    try {
      final streamed = await _client.send(request).timeout(timeout);
      final response = await http.Response.fromStream(streamed);
      return _decode(response);
    } on ApiException {
      rethrow;
    } catch (_) {
      throw const ApiException(
        code: 'E9000',
        message: 'The server could not be reached. Check your connection and API URL.',
      );
    }
  }

  Future<JsonObject> _jsonRequest(
    String method,
    String path, {
    Map<String, dynamic>? body,
    Map<String, String?>? queryParameters,
  }) async {
    final request = http.Request(
      method,
      _endpoint(path, queryParameters),
    );
    request.headers.addAll(await _headers());
    if (body != null) {
      request.bodyBytes = utf8.encode(jsonEncode(body));
      request.headers['content-type'] = 'application/json';
    }
    final envelope = await _send(request);
    return jsonObject(envelope['data']);
  }

  Future<UploadResult> uploadSchedule({
    required String filename,
    required List<int> bytes,
  }) async {
    if (bytes.isEmpty) {
      throw ArgumentError.value(bytes, 'bytes', 'The selected file is empty');
    }
    if (bytes.length > maxUploadBytes) {
      throw const ApiException(
        code: 'E1002',
        message: 'This file is larger than the 10 MB upload limit.',
      );
    }

    final request = http.MultipartRequest('POST', _endpoint('uploads'));
    request.headers.addAll(await _headers());
    request.files.add(
      http.MultipartFile.fromBytes('file', bytes, filename: filename),
    );
    final envelope = await _send(request);
    return UploadResult.fromJson(envelope['data']);
  }

  Future<PreviewResult> previewSchedule(
    String uploadId,
    Map<String, dynamic> body,
  ) async {
    final data = await _jsonRequest(
      'POST',
      'uploads/$uploadId/preview',
      body: body,
    );
    return PreviewResult.fromJson(data);
  }

  Future<List<UploadRecord>> listUploads() async {
    final data = await _jsonRequest('GET', 'uploads');
    return jsonList(data['uploads'])
        .map(UploadRecord.fromJson)
        .toList(growable: false);
  }

  Future<OptimisationResult> optimise(Map<String, dynamic> body) async {
    final data = await _jsonRequest('POST', 'optimisations', body: body);
    return OptimisationResult.fromJson(data);
  }

  Future<List<Plan>> listPlans({String? uploadId}) async {
    final data = await _jsonRequest(
      'GET',
      'optimisations',
      queryParameters: uploadId == null ? null : <String, String?>{'upload_id': uploadId},
    );
    return jsonList(data['plans']).map(Plan.fromJson).toList(growable: false);
  }

  Future<Plan> fetchPlan(String id) async {
    final data = await _jsonRequest('GET', 'optimisations/$id');
    return Plan.fromJson(data['plan']);
  }

  void dispose() {
    if (_ownsClient) _client.close();
  }
}
