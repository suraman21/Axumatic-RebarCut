library;

/// Small, defensive JSON helpers keep a malformed server response from
/// crashing a phone screen. The API remains the source of every reported value.
typedef JsonObject = Map<String, dynamic>;

JsonObject jsonObject(Object? value) {
  if (value is Map<String, dynamic>) return value;
  if (value is Map) return Map<String, dynamic>.from(value);
  return <String, dynamic>{};
}

List<dynamic> jsonList(Object? value) => value is List ? value : const [];

String jsonString(Object? value, [String fallback = '']) {
  if (value is String) return value;
  if (value is num || value is bool) return value.toString();
  return fallback;
}

int jsonInt(Object? value, [int fallback = 0]) {
  if (value is int) return value;
  if (value is num) return value.toInt();
  if (value is String) return int.tryParse(value) ?? fallback;
  return fallback;
}

int? jsonNullableInt(Object? value) {
  if (value == null) return null;
  final parsed = jsonInt(value, -1);
  return parsed < 0 ? null : parsed;
}

double jsonDouble(Object? value, [double fallback = 0]) {
  if (value is num) return value.toDouble();
  if (value is String) return double.tryParse(value) ?? fallback;
  return fallback;
}

bool jsonBool(Object? value, [bool fallback = false]) {
  if (value is bool) return value;
  return fallback;
}

class UploadRecord {
  const UploadRecord({
    required this.id,
    required this.filename,
    required this.bytes,
    required this.uploadedAt,
    this.sheet,
    this.stats,
    this.barsNeeded,
  });

  factory UploadRecord.fromJson(Object? value) {
    final json = jsonObject(value);
    return UploadRecord(
      id: jsonString(json['id']),
      filename: jsonString(json['filename']),
      bytes: jsonInt(json['bytes']),
      uploadedAt: jsonString(json['uploaded_at']),
      sheet: json['sheet'] is Map ? jsonObject(json['sheet']) : null,
      stats: json['stats'] is Map ? jsonObject(json['stats']) : null,
      barsNeeded: jsonNullableInt(json['bars_needed']),
    );
  }

  final String id;
  final String filename;
  final int bytes;
  final String uploadedAt;
  final JsonObject? sheet;
  final JsonObject? stats;
  final int? barsNeeded;
}

class PreviewData {
  const PreviewData(this.json);

  factory PreviewData.fromJson(Object? value) =>
      PreviewData(jsonObject(value));

  final JsonObject json;

  JsonObject get sheet => jsonObject(json['sheet']);
  JsonObject get header => jsonObject(json['header']);
  JsonObject get summary => jsonObject(json['summary']);
  JsonObject? get answers => json['answers'] is Map
      ? jsonObject(json['answers'])
      : null;

  List<String> get columnHeaders => jsonList(header['headers'])
      .map((value) => jsonString(value))
      .toList(growable: false);

  List<JsonObject> get notes => jsonList(json['notes'])
      .map(jsonObject)
      .toList(growable: false);

  List<JsonObject> get rows => jsonList(json['rows'])
      .map(jsonObject)
      .toList(growable: false);
}

class UploadResult {
  const UploadResult({
    required this.upload,
    required this.sheets,
    this.bestSheet,
    this.preview,
    this.previewError,
  });

  factory UploadResult.fromJson(Object? value) {
    final json = jsonObject(value);
    return UploadResult(
      upload: UploadRecord.fromJson(json['upload']),
      sheets: jsonList(json['sheets']).map(jsonObject).toList(growable: false),
      bestSheet: jsonNullableInt(json['best_sheet']),
      preview: json['preview'] == null
          ? null
          : PreviewData.fromJson(json['preview']),
      previewError: json['preview_error'] is Map
          ? jsonObject(json['preview_error'])
          : null,
    );
  }

  final UploadRecord upload;
  final List<JsonObject> sheets;
  final int? bestSheet;
  final PreviewData? preview;
  final JsonObject? previewError;
}

class PreviewResult {
  const PreviewResult({required this.upload, required this.preview});

  factory PreviewResult.fromJson(Object? value) {
    final json = jsonObject(value);
    return PreviewResult(
      upload: UploadRecord.fromJson(json['upload']),
      preview: PreviewData.fromJson(json['preview']),
    );
  }

  final UploadRecord upload;
  final PreviewData preview;
}

class BarPlan {
  const BarPlan({
    required this.piecesMm,
    required this.remainderMm,
    required this.reusable,
    required this.utilisationPct,
  });

  factory BarPlan.fromJson(Object? value) {
    final json = jsonObject(value);
    return BarPlan(
      piecesMm: jsonList(json['pieces_mm'])
          .map((piece) => jsonInt(piece))
          .toList(growable: false),
      remainderMm: jsonInt(json['remainder_mm']),
      reusable: jsonBool(json['reusable']),
      utilisationPct: jsonDouble(json['utilisation_pct']),
    );
  }

  final List<int> piecesMm;
  final int remainderMm;
  final bool reusable;
  final double utilisationPct;
}

class PlanGroup {
  const PlanGroup({
    required this.diameter,
    required this.grade,
    required this.barsNeeded,
    required this.pieces,
    required this.optimality,
    required this.bars,
    this.utilisationPct = 0,
    this.wastePct = 0,
    this.lowerBoundBars = 0,
    this.gapPct = 0,
    this.weightKg = 0,
    this.stockWeightKg = 0,
  });

  factory PlanGroup.fromJson(Object? value) {
    final json = jsonObject(value);
    return PlanGroup(
      diameter: jsonInt(json['diameter']),
      grade: jsonString(json['grade']),
      barsNeeded: jsonInt(json['bars_needed']),
      pieces: jsonInt(json['pieces']),
      optimality: jsonString(json['optimality'], 'not reported'),
      utilisationPct: jsonDouble(json['utilisation_pct']),
      wastePct: jsonDouble(json['waste_pct']),
      lowerBoundBars: jsonInt(json['lower_bound_bars']),
      gapPct: jsonDouble(json['gap_pct']),
      weightKg: jsonDouble(json['weight_kg']),
      stockWeightKg: jsonDouble(json['stock_weight_kg']),
      bars: jsonList(json['bars'])
          .map(BarPlan.fromJson)
          .toList(growable: false),
    );
  }

  final int diameter;
  final String grade;
  final int barsNeeded;
  final int pieces;
  final String optimality;
  final double utilisationPct;
  final double wastePct;
  final int lowerBoundBars;
  final double gapPct;
  final double weightKg;
  final double stockWeightKg;
  final List<BarPlan> bars;
}

class Plan {
  const Plan({
    required this.id,
    required this.uploadId,
    required this.filename,
    required this.createdAt,
    required this.stockLenMm,
    required this.barsNeeded,
    required this.pieces,
    required this.optimality,
    this.utilisationPct = 0,
    this.wastePct = 0,
    this.weightKg = 0,
    this.stockWeightKg = 0,
    this.reusableOffcutMm = 0,
    this.scrapMm = 0,
    this.answer = '',
    this.verification = const <String, dynamic>{},
    this.coverage = const <String, dynamic>{},
    this.groups = const <PlanGroup>[],
    this.totals = const <String, dynamic>{},
  });

  factory Plan.fromJson(Object? value) {
    final json = jsonObject(value);
    return Plan(
      id: jsonString(json['id']),
      uploadId: jsonString(json['upload_id']),
      filename: jsonString(json['filename']),
      createdAt: jsonString(json['created_at']),
      stockLenMm: jsonInt(json['stock_len_mm']),
      barsNeeded: jsonInt(json['bars_needed']),
      pieces: jsonInt(json['pieces']),
      utilisationPct: jsonDouble(json['utilisation_pct']),
      wastePct: jsonDouble(json['waste_pct']),
      weightKg: jsonDouble(json['weight_kg']),
      stockWeightKg: jsonDouble(json['stock_weight_kg']),
      reusableOffcutMm: jsonInt(json['reusable_offcut_mm']),
      scrapMm: jsonInt(json['scrap_mm']),
      answer: jsonString(json['answer']),
      optimality: jsonList(json['optimality'])
          .map((label) => jsonString(label))
          .where((label) => label.isNotEmpty)
          .toList(growable: false),
      verification: jsonObject(json['verification']),
      coverage: jsonObject(json['coverage']),
      groups: jsonList(json['groups'])
          .map(PlanGroup.fromJson)
          .toList(growable: false),
      totals: jsonObject(json['totals']),
    );
  }

  final String id;
  final String uploadId;
  final String filename;
  final String createdAt;
  final int stockLenMm;
  final int barsNeeded;
  final int pieces;
  final List<String> optimality;
  final double utilisationPct;
  final double wastePct;
  final double weightKg;
  final double stockWeightKg;
  final int reusableOffcutMm;
  final int scrapMm;
  final String answer;
  final JsonObject verification;
  final JsonObject coverage;
  final List<PlanGroup> groups;
  final JsonObject totals;

  String get optimalityLabel => optimality.isEmpty
      ? 'not reported'
      : optimality.join(' / ');
}

class OptimisationResult {
  const OptimisationResult({required this.plan, required this.reused});

  factory OptimisationResult.fromJson(Object? value) {
    final json = jsonObject(value);
    return OptimisationResult(
      plan: Plan.fromJson(json['plan']),
      reused: jsonBool(json['reused']),
    );
  }

  final Plan plan;
  final bool reused;
}
