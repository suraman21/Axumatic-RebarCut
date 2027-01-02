import 'dart:typed_data';

/// Small, null-safe readers for the PHP API's JSON envelopes. Unknown fields
/// are retained in [json] so a server additive change does not break a phone.
Map<String, dynamic> jsonMap(dynamic value) {
  if (value is Map) {
    return value.map((key, dynamic item) => MapEntry(key.toString(), item));
  }
  return <String, dynamic>{};
}

List<dynamic> jsonList(dynamic value) => value is List ? value : const <dynamic>[];

int jsonInt(dynamic value, [int fallback = 0]) {
  if (value is num) return value.toInt();
  return int.tryParse(value?.toString() ?? '') ?? fallback;
}

double jsonDouble(dynamic value, [double fallback = 0]) {
  if (value is num) return value.toDouble();
  return double.tryParse(value?.toString() ?? '') ?? fallback;
}

String jsonString(dynamic value, [String fallback = '']) =>
    value == null ? fallback : value.toString();

bool jsonBool(dynamic value, [bool fallback = false]) =>
    value is bool ? value : fallback;

int? jsonNullableInt(dynamic value) => value is num
    ? value.toInt()
    : int.tryParse(value?.toString() ?? '');

class ApiException implements Exception {
  const ApiException(
    this.code,
    this.message, {
    this.detail = '',
    this.correlationId = '',
    this.status,
  });

  final String code;
  final String message;
  final String detail;
  final String correlationId;
  final int? status;

  String get description => detail.isEmpty ? message : '$message $detail';

  @override
  String toString() => description;
}

class SheetInfo {
  const SheetInfo(this.json);
  final Map<String, dynamic> json;

  factory SheetInfo.fromJson(dynamic value) => SheetInfo(jsonMap(value));
  int get index => jsonInt(json['index']);
  String get name => jsonString(json['name'], 'Sheet ${index + 1}');
  int get rows => jsonInt(json['detected_rows'] ?? json['rows']);
  bool get best => jsonBool(json['best'] ?? json['selected']);
  Map<String, dynamic> get header => jsonMap(json['header']);
  List<List<dynamic>> get sampleRows => jsonList(json['sample_rows'])
      .whereType<List>()
      .map((row) => row.map((item) => item?.toString() ?? '').toList())
      .toList();
}

class PreviewRow {
  const PreviewRow(this.json);
  final Map<String, dynamic> json;

  factory PreviewRow.fromJson(dynamic value) => PreviewRow(jsonMap(value));
  int get sourceRow => jsonInt(json['source_row']);
  String get barMark => jsonString(json['bar_mark'] ?? json['member_ref']);
  String get memberRef => jsonString(json['member_ref']);
  String get sheetName => jsonString(json['sheet_name'] ?? json['sheet']);
  int? get diameterMm => jsonNullableInt(json['diameter_mm']);
  int? get lengthMm => jsonNullableInt(json['length_mm']);
  int? get quantity => jsonNullableInt(json['quantity']);
  String get grade => jsonString(json['grade']);
  String get status => jsonString(json['status'], 'flagged');
  bool get isImportable => status == 'ok' &&
      diameterMm != null &&
      lengthMm != null &&
      quantity != null &&
      quantity! > 0;
  List<Map<String, dynamic>> get problems => jsonList(json['problems'])
      .map(jsonMap)
      .toList();
}

class Preview {
  const Preview(this.json);
  final Map<String, dynamic> json;

  factory Preview.fromJson(dynamic value) => Preview(jsonMap(value));
  Map<String, dynamic> get sheet => jsonMap(json['sheet']);
  int get sheetIndex => jsonInt(sheet['index']);
  String get sheetName => jsonString(sheet['name'], 'Schedule');
  bool get autoSelected => jsonBool(sheet['auto_selected']);
  List<SheetInfo> get sheets => jsonList(sheet['sheets'])
      .map(SheetInfo.fromJson)
      .toList();
  Map<String, dynamic> get header => jsonMap(json['header']);
  Map<String, dynamic> get columns {
    final detected = jsonMap(json['columns']);
    return detected.isNotEmpty ? detected : jsonMap(header['columns']);
  }
  Map<String, dynamic> get answers => jsonMap(json['answers']);
  Map<String, dynamic> get summary => jsonMap(json['summary']);
  List<PreviewRow> get rows => jsonList(json['rows']).map(PreviewRow.fromJson).toList();
  List<Map<String, dynamic>> get notes => jsonList(json['notes']).map(jsonMap).toList();
  List<Map<String, dynamic>> get incompleteTables =>
      jsonList(json['tables_incomplete']).map(jsonMap).toList();

  int get rowCount => jsonInt(summary['rows'] ?? rows.length);
  int get pieceCount => jsonInt(summary['pieces']);
  int get flaggedRows => jsonInt(summary['flagged_rows']);
}

class PreviewResult {
  const PreviewResult({required this.preview, required this.upload});
  final Preview preview;
  final UploadRecord upload;

  factory PreviewResult.fromJson(dynamic value) {
    final json = jsonMap(value);
    return PreviewResult(
      preview: Preview.fromJson(json['preview']),
      upload: UploadRecord.fromJson(json['upload']),
    );
  }
}

class UploadRecord {
  const UploadRecord(this.json);
  final Map<String, dynamic> json;

  factory UploadRecord.fromJson(dynamic value) => UploadRecord(jsonMap(value));
  String get id => jsonString(json['id']);
  String get filename => jsonString(json['filename'], 'Schedule');
  int get bytes => jsonInt(json['bytes']);
  String get uploadedAt => jsonString(json['uploaded_at']);
  bool get sourceAvailable => json['source_available'] != false;
  Map<String, dynamic> get sheet => jsonMap(json['sheet']);
  Map<String, dynamic> get stats => jsonMap(json['stats']);
  int? get barsNeeded => jsonNullableInt(json['bars_needed']);
  int get copies => jsonInt(json['copies'], 1);
  List<String> get copyIds => jsonList(json['copy_ids'])
      .map((item) => item.toString())
      .toList();
}

class UploadResult {
  const UploadResult({
    required this.upload,
    required this.sheets,
    required this.preview,
    this.previewError,
  });

  final UploadRecord upload;
  final List<SheetInfo> sheets;
  final Preview? preview;
  final Map<String, dynamic>? previewError;

  factory UploadResult.fromJson(dynamic value) {
    final json = jsonMap(value);
    return UploadResult(
      upload: UploadRecord.fromJson(json['upload']),
      sheets: jsonList(json['sheets']).map(SheetInfo.fromJson).toList(),
      preview: json['preview'] == null ? null : Preview.fromJson(json['preview']),
      previewError: json['preview_error'] == null
          ? null
          : jsonMap(json['preview_error']),
    );
  }
}

class BarPlan {
  const BarPlan(this.json);
  final Map<String, dynamic> json;

  factory BarPlan.fromJson(dynamic value) => BarPlan(jsonMap(value));
  List<int> get piecesMm => jsonList(json['pieces_mm'])
      .map((item) => jsonInt(item))
      .toList();
  int get remainderMm => jsonInt(json['remainder_mm']);
  bool get reusable => jsonBool(json['reusable']);
  double get utilisationPct => jsonDouble(json['utilisation_pct']);
}

class PlanGroup {
  const PlanGroup(this.json);
  final Map<String, dynamic> json;

  factory PlanGroup.fromJson(dynamic value) => PlanGroup(jsonMap(value));
  int get diameter => jsonInt(json['diameter']);
  String get grade => jsonString(json['grade']);
  int get barsNeeded => jsonInt(json['bars_needed']);
  int get pieces => jsonInt(json['pieces']);
  double get utilisationPct => jsonDouble(json['utilisation_pct']);
  double get wastePct => jsonDouble(json['waste_pct']);
  List<BarPlan> get bars => jsonList(json['bars']).map(BarPlan.fromJson).toList();
}

class PlanSummary {
  const PlanSummary(this.json);
  final Map<String, dynamic> json;

  factory PlanSummary.fromJson(dynamic value) => PlanSummary(jsonMap(value));
  String get id => jsonString(json['id']);
  String get uploadId => jsonString(json['upload_id']);
  String get filename => jsonString(json['filename'], 'Saved plan');
  String get createdAt => jsonString(json['created_at']);
  String get updatedAt => jsonString(json['updated_at']);
  String get displayDate => updatedAt.isNotEmpty ? updatedAt : createdAt;
  bool get sourceAvailable => json['source_available'] != false;
  int get stockLenMm => jsonInt(json['stock_len_mm']);
  int get barsNeeded => jsonInt(json['bars_needed']);
  int get pieces => jsonInt(json['pieces']);
  double get utilisationPct => jsonDouble(json['utilisation_pct']);
  double get wastePct => jsonDouble(json['waste_pct']);
  double get weightKg => jsonDouble(json['weight_kg']);
  double get stockWeightKg => jsonDouble(json['stock_weight_kg']);
  int get reusableOffcutMm => jsonInt(json['reusable_offcut_mm']);
  int get scrapMm => jsonInt(json['scrap_mm']);
  String get answer => jsonString(json['answer']);
  List<String> get optimality => jsonList(json['optimality'])
      .map((item) => item.toString())
      .toList();
  Map<String, dynamic> get coverage => jsonMap(json['coverage']);
}

class PlanDetail extends PlanSummary {
  const PlanDetail(super.json);

  factory PlanDetail.fromJson(dynamic value) => PlanDetail(jsonMap(value));
  Map<String, dynamic> get params => jsonMap(json['params']);
  Map<String, dynamic> get importOptions => jsonMap(json['import_options']);
  Map<String, dynamic> get totals => jsonMap(json['totals']);
  Map<String, dynamic> get preview => jsonMap(json['preview']);
  List<PlanGroup> get groups => jsonList(json['groups']).map(PlanGroup.fromJson).toList();
  String get fingerprint => jsonString(json['fingerprint']);
}

class OptimisationResult {
  const OptimisationResult(this.plan, {this.saved = true, this.reused = false});
  final PlanDetail plan;
  final bool saved;
  final bool reused;

  factory OptimisationResult.fromJson(dynamic value) {
    final json = jsonMap(value);
    return OptimisationResult(
      PlanDetail.fromJson(json['plan']),
      saved: json['saved'] == null ? true : jsonBool(json['saved'], true),
      reused: jsonBool(json['reused']),
    );
  }
}

class PairingResult {
  const PairingResult({
    required this.token,
    required this.tokenId,
    required this.deviceId,
    required this.deviceName,
    required this.expiresAt,
  });
  final String token;
  final String tokenId;
  final String deviceId;
  final String deviceName;
  final String expiresAt;

  factory PairingResult.fromJson(dynamic value) {
    final json = jsonMap(value);
    final device = jsonMap(json['device']);
    return PairingResult(
      token: jsonString(json['token']),
      tokenId: jsonString(json['token_id']),
      deviceId: jsonString(device['id'] ?? json['device_id']),
      deviceName: jsonString(device['name'], 'Android device'),
      expiresAt: jsonString(device['expires_at']),
    );
  }
}

class ExportFile {
  const ExportFile(this.bytes, this.filename, this.mimeType);
  final Uint8List bytes;
  final String filename;
  final String mimeType;
}
