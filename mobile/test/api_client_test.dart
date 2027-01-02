import 'dart:convert';

import 'package:axumatic_rebarcut_mobile/api/api_client.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

void main() {
  test('requests use a fresh workspace token and decode the data envelope', () async {
    var tokenCalls = 0;
    final authorizations = <String?>[];
    final client = ApiClient(
      baseUri: Uri.parse('https://plans.example.test'),
      tokenProvider: () async => 'fresh-${++tokenCalls}',
      client: MockClient((request) async {
        authorizations.add(request.headers['authorization']);
        return http.Response(
          jsonEncode({
            'data': {
              'plans': [
                {
                  'id': 'plan-1',
                  'upload_id': 'upload-1',
                  'filename': 'schedule.xlsx',
                  'bars_needed': 3,
                  'optimality': ['PROVEN_OPTIMAL'],
                },
              ],
            },
          }),
          200,
          headers: {'content-type': 'application/json'},
        );
      }),
    );

    final first = await client.listPlans(uploadId: 'upload-1');
    await client.listUploads();

    expect(first.single.id, 'plan-1');
    expect(first.single.optimalityLabel, 'PROVEN_OPTIMAL');
    expect(tokenCalls, 2);
    expect(authorizations, ['Bearer fresh-1', 'Bearer fresh-2']);
    client.dispose();
  });

  test('API error envelopes retain code, detail and correlation id', () async {
    final client = ApiClient(
      baseUri: Uri.parse('https://plans.example.test/api'),
      tokenProvider: () async => 'token',
      client: MockClient((request) async {
        expect(request.url.path, '/api/optimisations/missing');
        return http.Response(
          jsonEncode({
            'error': {
              'code': 'E1006',
              'message': 'That plan does not exist.',
              'details': {'detail': 'Import the schedule again.'},
              'correlation_id': 'corr-1',
            },
          }),
          404,
          headers: {'content-type': 'application/json'},
        );
      }),
    );

    try {
      await client.fetchPlan('missing');
      fail('Expected ApiException');
    } on ApiException catch (error) {
      expect(error.code, 'E1006');
      expect(error.message, 'That plan does not exist.');
      expect(error.detail, 'Import the schedule again.');
      expect(error.correlationId, 'corr-1');
      expect(error.statusCode, 404);
    }
    client.dispose();
  });

  test('non-JSON responses become a safe E9000 error', () async {
    final client = ApiClient(
      baseUri: Uri.parse('https://plans.example.test'),
      tokenProvider: () async => 'token',
      client: MockClient((request) async => http.Response('<html>bad gateway</html>', 502)),
    );

    try {
      await client.listPlans();
      fail('Expected ApiException');
    } on ApiException catch (error) {
      expect(error.code, 'E9000');
      expect(error.statusCode, 502);
      expect(error.toString(), isNot(contains('bad gateway')));
    }
    client.dispose();
  });

  test('a missing workspace identity fails closed before making a request', () async {
    var requests = 0;
    final client = ApiClient(
      baseUri: Uri.parse('https://plans.example.test'),
      tokenProvider: () async => null,
      client: MockClient((request) async {
        requests += 1;
        return http.Response('{}', 200);
      }),
    );

    try {
      await client.listPlans();
      fail('Expected ApiException');
    } on ApiException catch (error) {
      expect(error.code, 'E1100');
      expect(requests, 0);
    }
    client.dispose();
  });
}
