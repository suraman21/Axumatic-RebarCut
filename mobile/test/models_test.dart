import 'package:axumatic_rebarcut_mobile/api/models.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('upload and preview payloads tolerate omitted optional fields', () {
    final result = UploadResult.fromJson({
      'upload': {
        'id': 'upload-1',
        'filename': 'schedule.csv',
        'bytes': 120,
        'uploaded_at': '2026-12-28T09:15:00Z',
      },
      'sheets': [],
      'preview': null,
      'preview_error': {'code': 'E2002', 'detail': 'Map a length column.'},
    });

    expect(result.upload.id, 'upload-1');
    expect(result.preview, isNull);
    expect(result.previewError?['code'], 'E2002');
    expect(result.sheets, isEmpty);
  });

  test('coverage keeps a sheet-total mismatch and its claim', () {
    final plan = Plan.fromJson({
      'id': 'plan-1',
      'coverage': {
        'totals_agree': false,
        'totals_expected': {'label': 'Grand total pieces', 'value': 104, 'read': 28},
      },
    });

    expect(plan.coverage['totals_agree'], isFalse);
    expect(jsonObject(plan.coverage['totals_expected'])['value'], 104);
  });

  test('numeric JSON values are converted without changing labels', () {
    final plan = Plan.fromJson({
      'id': 'plan-1',
      'stock_len_mm': 12000.0,
      'bars_needed': 2,
      'utilisation_pct': '94.63',
      'optimality': ['BEST_FOUND'],
    });

    expect(plan.stockLenMm, 12000);
    expect(plan.utilisationPct, 94.63);
    expect(plan.optimalityLabel, 'BEST_FOUND');
  });
}
