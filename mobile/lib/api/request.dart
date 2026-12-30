import 'models.dart';

/// The four cutting rules are sent as integer millimetres. The server remains
/// responsible for range checks and for solving/validating the job.
class CutParameters {
  const CutParameters({
    required this.stockLenMm,
    required this.kerfMm,
    required this.trimMm,
    required this.minReusableOffcutMm,
  });

  const CutParameters.defaults()
      : stockLenMm = 12000,
        kerfMm = 5,
        trimMm = 20,
        minReusableOffcutMm = 1000;

  final int stockLenMm;
  final int kerfMm;
  final int trimMm;
  final int minReusableOffcutMm;

  Map<String, dynamic> toJson() => <String, dynamic>{
        'stock_len_mm': stockLenMm,
        'kerf_mm': kerfMm,
        'trim_mm': trimMm,
        'min_reusable_offcut_mm': minReusableOffcutMm,
      };
}

bool _sameMapping(Map<String, int> left, Map<String, int> right) {
  if (left.length != right.length) return false;
  for (final entry in left.entries) {
    if (right[entry.key] != entry.value) return false;
  }
  return true;
}

/// Build a preview re-read without turning reader detections into new answers.
///
/// This mirrors the web workspace: unchanged detections stay automatic, an
/// explicit dropdown edit confirms the mapping/unit even if its value is the
/// same as the detection, and prior operator answers survive a re-read.
Map<String, dynamic> buildMappingPreviewRequest({
  required PreviewData preview,
  required int sheetIndex,
  required bool sheetExplicit,
  required Map<String, int> mapping,
  required Map<String, int> initialMapping,
  required String unit,
  required String initialUnit,
  required String defaultGrade,
  bool mappingAnswered = false,
  bool unitAnswered = false,
}) {
  final request = <String, dynamic>{'default_grade': defaultGrade.trim()};
  if (sheetExplicit && sheetIndex >= 0) request['sheet_index'] = sheetIndex;

  final answers = preview.answers;
  final previousMapping = answers == null
      ? <String, dynamic>{}
      : jsonObject(answers['mapping']);
  if (mappingAnswered || !_sameMapping(mapping, initialMapping)) {
    request['mapping'] = mapping;
  } else if (previousMapping.isNotEmpty) {
    request['mapping'] = previousMapping;
  }

  final answerUnit = answers == null
      ? ''
      : jsonString(answers['length_unit']);
  if (unitAnswered || unit != initialUnit) {
    request['length_unit'] = unit;
  } else if (answerUnit.isNotEmpty) {
    request['length_unit'] = answerUnit;
  }

  if (answers != null) {
    final dedupe = jsonString(answers['dedupe']);
    if (dedupe.isNotEmpty) request['dedupe'] = dedupe;
    final incomplete = jsonString(answers['incomplete']);
    if (incomplete.isNotEmpty) request['incomplete'] = incomplete;
  }
  return request;
}

/// Build the same request shape as the web client.
///
/// Automatic workbook-wide import deliberately omits `sheet_index`. A preview
/// with an explicit sheet and the answers already given by the operator are
/// retained; an inferred unit is not turned into a new human answer.
Map<String, dynamic> buildOptimisationRequest({
  required String uploadId,
  required PreviewData preview,
  required CutParameters parameters,
}) {
  final request = <String, dynamic>{'upload_id': uploadId};
  final sheet = preview.sheet;
  final automaticallySelected = sheet['auto_selected'] == true;
  if (!automaticallySelected) {
    final sheetIndex = jsonNullableInt(sheet['index']);
    if (sheetIndex != null) request['sheet_index'] = sheetIndex;
  }

  final answers = preview.answers;
  if (answers != null) {
    final mapping = jsonObject(answers['mapping']);
    if (mapping.isNotEmpty) request['mapping'] = mapping;

    final lengthUnit = jsonString(answers['length_unit']);
    if (lengthUnit.isNotEmpty) request['length_unit'] = lengthUnit;

    final dedupe = jsonString(answers['dedupe']);
    if (dedupe.isNotEmpty) request['dedupe'] = dedupe;

    final incomplete = jsonString(answers['incomplete']);
    if (incomplete.isNotEmpty) request['incomplete'] = incomplete;
  }

  request.addAll(parameters.toJson());
  return request;
}
