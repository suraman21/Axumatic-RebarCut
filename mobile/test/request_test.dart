import 'package:axumatic_rebarcut_mobile/api/models.dart';
import 'package:axumatic_rebarcut_mobile/api/request.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  group('optimisation request', () {
    test('automatic import omits sheet_index and keeps explicit answers', () {
      final preview = PreviewData.fromJson({
        'sheet': {'index': 0, 'auto_selected': true},
        'answers': {
          'mapping': {'diameter_mm': 1, 'length_mm': 2},
          'length_unit': 'mm',
          'dedupe': 'drop',
          'incomplete': 'include_rest',
        },
      });

      final request = buildOptimisationRequest(
        uploadId: 'upload-1',
        preview: preview,
        parameters: const CutParameters.defaults(),
      );

      expect(request['upload_id'], 'upload-1');
      expect(request.containsKey('sheet_index'), isFalse);
      expect(request['mapping'], {'diameter_mm': 1, 'length_mm': 2});
      expect(request['length_unit'], 'mm');
      expect(request['dedupe'], 'drop');
      expect(request['incomplete'], 'include_rest');
      expect(request['stock_len_mm'], 12000);
      expect(request['kerf_mm'], 5);
      expect(request['trim_mm'], 20);
      expect(request['min_reusable_offcut_mm'], 1000);
    });

    test('an explicit sheet is retained without inventing an inferred unit', () {
      final preview = PreviewData.fromJson({
        'sheet': {'index': 2, 'auto_selected': false},
        'answers': {
          'mapping': <String, dynamic>{},
          'length_unit': null,
          'dedupe': null,
          'incomplete': null,
        },
      });

      final request = buildOptimisationRequest(
        uploadId: 'upload-2',
        preview: preview,
        parameters: const CutParameters(
          stockLenMm: 6000,
          kerfMm: 0,
          trimMm: 10,
          minReusableOffcutMm: 500,
        ),
      );

      expect(request['sheet_index'], 2);
      expect(request.containsKey('length_unit'), isFalse);
      expect(request.containsKey('mapping'), isFalse);
      expect(request['stock_len_mm'], 6000);
      expect(request['kerf_mm'], 0);
    });
  });

  test('unchanged mapping keeps inferred sheet, columns and unit automatic', () {
    final preview = PreviewData.fromJson({
      'sheet': {'index': 1, 'auto_selected': true},
      'units': {'unit': 'm'},
      'answers': {
        'mapping': <String, dynamic>{},
        'length_unit': null,
        'dedupe': null,
        'incomplete': null,
      },
    });
    final detected = <String, int>{
      'bar_mark': 0,
      'diameter_mm': 1,
      'length_mm': 2,
      'quantity': 3,
    };

    final request = buildMappingPreviewRequest(
      preview: preview,
      sheetIndex: 1,
      sheetExplicit: false,
      mapping: detected,
      initialMapping: detected,
      unit: 'm',
      initialUnit: 'm',
      defaultGrade: '',
    );

    expect(request, {'default_grade': ''});
    expect(request.containsKey('sheet_index'), isFalse);
    expect(request.containsKey('mapping'), isFalse);
    expect(request.containsKey('length_unit'), isFalse);
  });

  test('an explicit dropdown edit confirms the same detected values', () {
    final preview = PreviewData.fromJson({
      'sheet': {'index': 0, 'auto_selected': true},
      'answers': {
        'mapping': <String, dynamic>{},
        'length_unit': null,
        'dedupe': 'drop',
        'incomplete': 'include_rest',
      },
    });
    final detected = <String, int>{'diameter_mm': 1, 'length_mm': 2, 'quantity': 3};

    final request = buildMappingPreviewRequest(
      preview: preview,
      sheetIndex: 0,
      sheetExplicit: false,
      mapping: detected,
      initialMapping: detected,
      unit: 'mm',
      initialUnit: 'mm',
      defaultGrade: ' B500BWR ',
      mappingAnswered: true,
      unitAnswered: true,
    );

    expect(request['mapping'], detected);
    expect(request['length_unit'], 'mm');
    expect(request['default_grade'], 'B500BWR');
    expect(request['dedupe'], 'drop');
    expect(request['incomplete'], 'include_rest');
    expect(request.containsKey('sheet_index'), isFalse);
  });

  test('an unchanged manual preview carries prior operator answers', () {
    final preview = PreviewData.fromJson({
      'sheet': {'index': 2, 'auto_selected': false},
      'answers': {
        'mapping': {'quantity': 3},
        'length_unit': 'm',
        'dedupe': 'keep',
        'incomplete': 'include_rest',
      },
    });
    final initial = <String, int>{'diameter_mm': 1, 'length_mm': 2, 'quantity': 3};

    final request = buildMappingPreviewRequest(
      preview: preview,
      sheetIndex: 2,
      sheetExplicit: true,
      mapping: initial,
      initialMapping: initial,
      unit: 'm',
      initialUnit: 'm',
      defaultGrade: '',
    );

    expect(request['sheet_index'], 2);
    expect(request['mapping'], {'quantity': 3});
    expect(request['length_unit'], 'm');
    expect(request['dedupe'], 'keep');
    expect(request['incomplete'], 'include_rest');
  });

  test('plan parsing preserves server optimality labels and bar geometry', () {
    final plan = Plan.fromJson({
      'id': 'plan-1',
      'upload_id': 'upload-1',
      'filename': 'schedule.xlsx',
      'bars_needed': 1,
      'pieces': 2,
      'optimality': ['FEASIBLE'],
      'verification': {
        'calculation': 'checked',
        'optimisation': 'best_found',
        'engineering_input': 'not_checked',
      },
      'groups': [
        {
          'diameter': 12,
          'grade': 'B500BWR',
          'bars_needed': 1,
          'pieces': 2,
          'optimality': 'FEASIBLE',
          'bars': [
            {
              'pieces_mm': [1000, 2000],
              'remainder_mm': 2995,
              'reusable': true,
              'utilisation_pct': 25,
            },
          ],
        },
      ],
    });

    expect(plan.optimalityLabel, 'FEASIBLE');
    expect(plan.verification['engineering_input'], 'not_checked');
    expect(plan.groups.single.bars.single.piecesMm, [1000, 2000]);
    expect(plan.groups.single.bars.single.remainderMm, 2995);
  });
}
