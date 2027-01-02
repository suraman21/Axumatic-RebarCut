import 'package:flutter/foundation.dart';
import 'package:http/http.dart' as http;

import 'api_client.dart';
import 'config.dart';
import 'device_session.dart';
import 'models.dart';

class AppController extends ChangeNotifier {
  AppController({DeviceSession? session, http.Client? client})
      : session = session ?? DeviceSession(),
        _httpClient = client ?? http.Client() {
    _configure(ApiConfig.fromDartDefine());
  }

  final DeviceSession session;
  final http.Client _httpClient;
  late ApiConfig _config;
  late ApiClient _api;
  bool _ready = false;
  String? _initializationError;

  ApiClient get api => _api;
  bool get isReady => _ready;
  String? get initializationError => _initializationError;
  bool get isConnected => session.isConnected;

  void _configure(ApiConfig config) {
    _config = config;
    _api = ApiClient(
      config: config,
      session: session,
      client: _httpClient,
      onUnauthorized: _credentialRejected,
    );
  }

  Future<void> initialize() async {
    try {
      await session.load();
      final saved = Uri.tryParse(session.baseUrl);
      if (saved != null && saved.toString() != _config.baseUri.toString()) {
        ApiConfig.validateTransport(saved, release: kReleaseMode);
        _configure(ApiConfig(saved));
      }
      _initializationError = null;
    } on FormatException catch (error) {
      _initializationError = error.message;
    } catch (_) {
      _initializationError = 'Device secure storage could not be opened. Check Android device security settings.';
    } finally {
      _ready = true;
      notifyListeners();
    }
  }

  Future<void> pair({
    required String deviceName,
    required String pairingCode,
  }) async {
    final deviceId = await session.ensureDeviceId();
    final result = await api.pairDevice(
      deviceId: deviceId,
      deviceName: deviceName,
      pairingCode: pairingCode,
    );
    await session.savePairing(result);
    notifyListeners();
  }

  Future<void> disconnect() async {
    try {
      if (session.token != null) await api.revokeDevice();
    } catch (_) {
      // Local disconnection still removes the credential. The operator can
      // revoke the server record from the CLI if the network is unavailable.
    } finally {
      await session.clear();
      notifyListeners();
    }
  }

  Future<void> changeBaseUrl(String value) async {
    await session.saveBaseUrl(value);
    final uri = Uri.parse(session.baseUrl);
    _configure(ApiConfig(uri));
    notifyListeners();
  }

  void _credentialRejected() {
    session.clear();
    notifyListeners();
  }

  @override
  void dispose() {
    _httpClient.close();
    super.dispose();
  }
}

// Kept as a typed alias for callers that want to show a pairing response in a
// test without depending on a particular screen implementation.
typedef DevicePairing = PairingResult;
