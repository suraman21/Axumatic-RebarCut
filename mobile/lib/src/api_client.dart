import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:http/http.dart' as http;

import 'config.dart';
import 'device_session.dart';
import 'models.dart';

class RunOptions {
  const RunOptions({
    required this.uploadId,
    required this.stockLenMm,
    required this.kerfMm,
    required this.trimMm,
    required this.minReusableOffcutMm,
    this.sheetIndex,
    this.mapping = const <String, int>{},
    this.defaultGrade = '',
    this.lengthUnit,
    this.dedupe,
    this.incomplete,
    this.acceptSourceRows,
    this.savePlan = true,
  });

  final String uploadId;
  final int? sheetIndex;
  final Map<String, int> mapping;
  final String defaultGrade;
  final String? lengthUnit;
  final String? dedupe;
  final String? incomplete;
  final List<int>? acceptSourceRows;
  final int stockLenMm;
  final int kerfMm;
  final int trimMm;
  final int minReusableOffcutMm;
  final bool savePlan;

  Map<String, dynamic> toJson() => <String, dynamic>{
        'upload_id': uploadId,
        if (sheetIndex != null) 'sheet_index': sheetIndex,
        if (mapping.isNotEmpty) 'mapping': mapping,
        if (defaultGrade.isNotEmpty) 'default_grade': defaultGrade,
        if (lengthUnit != null) 'length_unit': lengthUnit,
        if (dedupe != null) 'dedupe': dedupe,
        if (incomplete != null) 'incomplete': incomplete,
        if (acceptSourceRows != null) 'accept_source_rows': acceptSourceRows,
        'stock_len_mm': stockLenMm,
        'kerf_mm': kerfMm,
        'trim_mm': trimMm,
        'min_reusable_offcut_mm': minReusableOffcutMm,
        if (!savePlan) 'save_plan': false,
      };
}

/// Transport for the same PHP endpoints used by the React workspace. No
/// separate mobile backend, file store, solver, or export implementation exists.
class ApiClient {
  ApiClient({
    required ApiConfig config,
    required DeviceSession session,
    http.Client? client,
    void Function()? onUnauthorized,
  })  : _config = config,
        _session = session,
        _client = client ?? http.Client(),
        _onUnauthorized = onUnauthorized;

  final ApiConfig _config;
  final DeviceSession _session;
  final http.Client _client;
  final void Function()? _onUnauthorized;

  Future<Map<String, dynamic>> getJson(String path) =>
      _jsonRequest(http.Request('GET', _config.apiUri(path)));

  Future<Map<String, dynamic>> postJson(
    String path,
    Map<String, dynamic> body, {
    bool authenticate = true,
  }) {
    final request = http.Request('POST', _config.apiUri(path))
      ..body = jsonEncode(body)
      ..headers[http.HeaderContentType] = 'application/json';
    return _jsonRequest(request, authenticate: authenticate, timeout: const Duration(seconds: 90));
  }

  Future<Map<String, dynamic>> putJson(String path, Map<String, dynamic> body) {
    final request = http.Request('PUT', _config.apiUri(path))
      ..body = jsonEncode(body)
      ..headers[http.HeaderContentType] = 'application/json';
    return _jsonRequest(request, timeout: const Duration(seconds: 90));
  }

  Future<UploadResult> uploadSchedule(String filename, Uint8List bytes) async {
    final request = http.MultipartRequest('POST', _config.apiUri('/api/uploads'))
      ..files.add(http.MultipartFile.fromBytes('file', bytes, filename: filename));
    final data = await _jsonRequest(request, timeout: const Duration(seconds: 90));
    return UploadResult.fromJson(data);
  }

  Future<PreviewResult> previewSchedule(String uploadId, Map<String, dynamic> body) async {
    final data = await postJson('/api/uploads/$uploadId/preview', body);
    return PreviewResult.fromJson(data);
  }

  Future<List<UploadRecord>> listUploads() async {
    final data = await getJson('/api/uploads');
    return jsonList(data['uploads']).map(UploadRecord.fromJson).toList();
  }

  Future<List<PlanSummary>> listPlans({String? uploadId}) async {
    var uri = '/api/optimisations';
    if (uploadId != null && uploadId.isNotEmpty) {
      uri = '$uri?upload_id=${Uri.encodeQueryComponent(uploadId)}';
    }
    final data = await getJson(uri);
    return jsonList(data['plans']).map(PlanSummary.fromJson).toList();
  }

  Future<PlanDetail> fetchPlan(String id) async {
    final data = await getJson('/api/optimisations/$id');
    return PlanDetail.fromJson(data['plan']);
  }

  Future<OptimisationResult> optimise(RunOptions options) async {
    final data = await postJson('/api/optimisations', options.toJson());
    return OptimisationResult.fromJson(data);
  }

  Future<OptimisationResult> updatePlan(String id, RunOptions options) async {
    final data = await putJson('/api/optimisations/$id', options.toJson());
    return OptimisationResult.fromJson(data);
  }

  Future<PairingResult> pairDevice({
    required String deviceId,
    required String deviceName,
    required String pairingCode,
  }) async {
    final data = await postJson(
      '/api/device/pair',
      <String, dynamic>{
        'device_id': deviceId,
        'device_name': deviceName,
        'pairing_code': pairingCode.trim(),
      },
      authenticate: false,
    );
    return PairingResult.fromJson(data);
  }

  Future<void> revokeDevice() => postJson('/api/device/revoke', <String, dynamic>{});

  Future<ExportFile> downloadExport(String planId, String format) async {
    if (format != 'pdf' && format != 'xlsx') {
      throw const ApiException('E2008', 'Only PDF and XLSX exports are available.');
    }
    final request = http.Request('GET', _config.apiUri('/api/optimisations/$planId/export.$format'));
    _authorize(request);
    final response = await _send(request);
    if (response.statusCode < 200 || response.statusCode >= 300) {
      final error = _errorFromResponse(response);
      if (error.status == 401) _onUnauthorized?.call();
      throw error;
    }
    final bytes = response.bodyBytes;
    final validSignature = format == 'pdf'
        ? bytes.length >= 4 && bytes[0] == 0x25 && bytes[1] == 0x50 && bytes[2] == 0x44 && bytes[3] == 0x46
        : bytes.length >= 2 && bytes[0] == 0x50 && bytes[1] == 0x4b;
    if (!validSignature) {
      throw const ApiException('E9000', 'The server did not return a valid $format file.');
    }
    return ExportFile(
      bytes,
      'cutting-plan-$planId.$format',
      format == 'pdf'
          ? 'application/pdf'
          : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    );
  }

  Future<Map<String, dynamic>> _jsonRequest(
    http.BaseRequest request, {
    bool authenticate = true,
    Duration timeout = const Duration(seconds: 45),
  }) async {
    try {
      if (authenticate) _authorize(request);
      final response = await _send(request, timeout: timeout);
      if (response.statusCode == 401 || response.statusCode == 403) {
        final error = _errorFromResponse(response);
        if (error.status == 401) _onUnauthorized?.call();
        throw error;
      }
      final decoded = _decodeEnvelope(response);
      if (decoded == null) {
        throw ApiException(
          'E9000',
          'The server returned an invalid response.',
          status: response.statusCode,
        );
      }
      final envelope = jsonMap(decoded);
      final error = envelope['error'];
      if (error != null) {
        final thrown = _errorFromEnvelope(envelope, response.statusCode);
        if (thrown.status == 401) _onUnauthorized?.call();
        throw thrown;
      }
      if (response.statusCode < 200 || response.statusCode >= 300 || envelope['data'] == null) {
        throw ApiException(
          'E9000',
          'The server answered HTTP ${response.statusCode}.',
          status: response.statusCode,
        );
      }
      return jsonMap(envelope['data']);
    } on ApiException {
      rethrow;
    } on TimeoutException {
      throw const ApiException('E9000', 'The server took too long to answer. Try again.');
    } on SocketException {
      throw const ApiException('E9000', 'The server could not be reached. Check the address and connection.');
    } on http.ClientException {
      throw const ApiException('E9000', 'The server connection failed. Check the address and connection.');
    } on FormatException {
      throw const ApiException('E9000', 'The server returned something that was not JSON.');
    }
  }

  Future<http.Response> _send(http.BaseRequest request, {Duration? timeout}) async {
    final future = _client.send(request).then(http.Response.fromStream);
    return timeout == null ? future : future.timeout(timeout);
  }

  void _authorize(http.BaseRequest request) {
    final token = _session.token;
    if (token != null && token.isNotEmpty) {
      request.headers[http.HeaderAuthorization] = 'Bearer $token';
    }
    request.headers[http.HeaderAccept] = 'application/json';
  }

  dynamic _decodeEnvelope(http.Response response) {
    if (response.bodyBytes.isEmpty) return null;
    return jsonDecode(utf8.decode(response.bodyBytes));
  }

  ApiException _errorFromResponse(http.Response response) {
    try {
      final decoded = _decodeEnvelope(response);
      if (decoded != null) return _errorFromEnvelope(jsonMap(decoded), response.statusCode);
    } on FormatException {
      // A proxy/HTML error is deliberately reduced to a safe client message.
    }
    return ApiException(
      'E9000',
      'The server answered HTTP ${response.statusCode}.',
      status: response.statusCode,
    );
  }

  ApiException _errorFromEnvelope(Map<String, dynamic> envelope, int status) {
    final error = jsonMap(envelope['error']);
    final details = jsonMap(error['details']);
    return ApiException(
      jsonString(error['code'], 'E9000'),
      jsonString(error['message'], 'The request failed.'),
      detail: jsonString(details['detail']),
      correlationId: jsonString(envelope['correlation_id'] ?? error['correlation_id']),
      status: status,
    );
  }
}
