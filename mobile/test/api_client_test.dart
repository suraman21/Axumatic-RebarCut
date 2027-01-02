import 'dart:convert';
import 'dart:typed_data';

import 'package:axumatic_rebarcut/src/api_client.dart';
import 'package:axumatic_rebarcut/src/config.dart';
import 'package:axumatic_rebarcut/src/device_session.dart';
import 'package:axumatic_rebarcut/src/models.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

class FakeTokenStorage implements TokenStorage {
  final values = <String, String>{};

  @override
  Future<String?> read(String key) async => values[key];

  @override
  Future<void> write(String key, String value) async {
    values[key] = value;
  }

  @override
  Future<void> delete(String key) async {
    values.remove(key);
  }
}

void main() {
  test('temporary comparisons explicitly disable plan persistence', () {
    const options = RunOptions(
      uploadId: '0123456789abcdef0123456789abcdef',
      stockLenMm: 12000,
      kerfMm: 5,
      trimMm: 20,
      minReusableOffcutMm: 1000,
      savePlan: false,
    );
    expect(options.toJson()['save_plan'], isFalse);
    expect(options.toJson().containsKey('save_plan'), isTrue);
  });

  test('saved optimization omits the temporary comparison flag', () {
    const options = RunOptions(
      uploadId: '0123456789abcdef0123456789abcdef',
      stockLenMm: 15000,
      kerfMm: 5,
      trimMm: 20,
      minReusableOffcutMm: 1000,
    );
    expect(options.toJson().containsKey('save_plan'), isFalse);
  });

  test('API client sends the secure-session bearer token', () async {
    final storage = FakeTokenStorage();
    final session = DeviceSession(storage: storage);
    await session.savePairing(const PairingResult(
      token: 'axm_test_secret',
      tokenId: '0123456789abcdef0123456789abcdef',
      deviceId: 'device_test_0123456789abcdef',
      deviceName: 'Test phone',
      expiresAt: '2999-01-01T00:00:00Z',
    ));
    final client = MockClient((request) async {
      expect(request.headers['Authorization'], 'Bearer axm_test_secret');
      return http.Response(jsonEncode(<String, dynamic>{'data': <String, dynamic>{'uploads': <dynamic>[]}}), 200);
    });
    final api = ApiClient(
      config: ApiConfig(Uri.parse('https://workspace.example.com')),
      session: session,
      client: client,
    );
    expect(await api.listUploads(), isEmpty);
    client.close();
  });

  test('pairing request does not require an existing bearer token', () async {
    final session = DeviceSession(storage: FakeTokenStorage());
    final client = MockClient((request) async {
      expect(request.headers.containsKey('Authorization'), isFalse);
      final body = jsonDecode((request as http.Request).body) as Map<String, dynamic>;
      expect(body['pairing_code'], 'axm_pair_once');
      return http.Response(jsonEncode(<String, dynamic>{
        'data': <String, dynamic>{
          'token': 'axm_new_secret',
          'token_id': '0123456789abcdef0123456789abcdef',
          'device': <String, dynamic>{
            'id': body['device_id'],
            'name': 'Test phone',
            'expires_at': '2999-01-01T00:00:00Z',
          },
        },
      }), 201);
    });
    final api = ApiClient(
      config: ApiConfig(Uri.parse('https://workspace.example.com')),
      session: session,
      client: client,
    );
    final result = await api.pairDevice(
      deviceId: 'device_test_0123456789abcdef',
      deviceName: 'Test phone',
      pairingCode: 'axm_pair_once',
    );
    expect(result.token, 'axm_new_secret');
    client.close();
  });

  test('PDF export validates the binary signature before saving', () async {
    final session = DeviceSession(storage: FakeTokenStorage());
    final client = MockClient((request) async => http.Response.bytes(
          Uint8List.fromList(<int>[0x25, 0x50, 0x44, 0x46, 0x2d, 0x31]),
          200,
        ));
    final api = ApiClient(
      config: ApiConfig(Uri.parse('https://workspace.example.com')),
      session: session,
      client: client,
    );
    final file = await api.downloadExport('0123456789abcdef0123456789abcdef', 'pdf');
    expect(file.filename, endsWith('.pdf'));
    expect(file.bytes.first, 0x25);
    client.close();
  });

  test('preview uses detected columns and worksheet selection flags', () {
    final preview = Preview.fromJson(<String, dynamic>{
      'sheet': <String, dynamic>{
        'index': 0,
        'sheets': <dynamic>[
          <String, dynamic>{'index': 0, 'name': 'Schedule', 'selected': true},
        ],
      },
      'header': <String, dynamic>{'columns': <String, dynamic>{'quantity': 3}},
      'columns': <String, dynamic>{
        'diameter_mm': <String, dynamic>{'column': 2},
      },
    });
    expect(preview.columns['diameter_mm'], isA<Map<String, dynamic>>());
    expect(preview.columns['diameter_mm']['column'], 2);
    expect(preview.sheets.single.best, isTrue);
  });

  test('missing source remains readable and is explicitly unavailable', () {
    final plan = PlanSummary.fromJson(<String, dynamic>{
      'id': '0123456789abcdef0123456789abcdef',
      'filename': 'deleted-source.xlsx',
      'source_available': false,
      'bars_needed': 4,
    });
    expect(plan.filename, 'deleted-source.xlsx');
    expect(plan.sourceAvailable, isFalse);
    expect(plan.barsNeeded, 4);
  });

  test('release transport rejects cleartext HTTP', () {
    expect(
      () => ApiConfig.validateTransport(Uri.parse('http://10.0.2.2:8080'), release: true),
      throwsA(isA<FormatException>()),
    );
    expect(
      () => ApiConfig.validateTransport(Uri.parse('http://10.0.2.2:8080'), release: false),
      returnsNormally,
    );
  });
}
