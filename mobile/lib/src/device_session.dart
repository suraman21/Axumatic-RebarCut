import 'dart:math';

import 'package:flutter/foundation.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import 'config.dart';
import 'models.dart';

/// A narrow storage interface keeps session tests independent of Android.
abstract class TokenStorage {
  Future<String?> read(String key);
  Future<void> write(String key, String value);
  Future<void> delete(String key);
}

class SecureTokenStorage implements TokenStorage {
  SecureTokenStorage([FlutterSecureStorage? storage])
      : _storage = storage ?? FlutterSecureStorage();

  final FlutterSecureStorage _storage;

  @override
  Future<String?> read(String key) => _storage.read(key: key);

  @override
  Future<void> write(String key, String value) => _storage.write(key: key, value: value);

  @override
  Future<void> delete(String key) => _storage.delete(key: key);
}

/// The raw bearer token lives only in Android secure storage and memory. It is
/// never put in a URL, a log, a plaintext preference, or a source asset.
class DeviceSession {
  DeviceSession({TokenStorage? storage})
      : _storage = storage ?? SecureTokenStorage();

  static const _tokenKey = 'device.token';
  static const _tokenIdKey = 'device.token_id';
  static const _expiresKey = 'device.expires_at';
  static const _deviceIdKey = 'device.id';
  static const _deviceNameKey = 'device.name';
  static const _baseUrlKey = 'app.base_url';

  final TokenStorage _storage;
  String? _token;
  String? _tokenId;
  String? _expiresAt;
  String? _deviceId;
  String? _deviceName;
  String? _baseUrl;

  String? get token => _token;
  String? get tokenId => _tokenId;
  String? get expiresAt => _expiresAt;
  String? get deviceId => _deviceId;
  String? get deviceName => _deviceName;
  String get baseUrl => _baseUrl ?? const String.fromEnvironment(
        'API_BASE_URL',
        defaultValue: 'http://10.0.2.2:8080',
      );

  bool get isConnected => _token != null && _token!.isNotEmpty && !isExpired;
  bool get isExpired => _expiresAt != null &&
      DateTime.tryParse(_expiresAt!)?.isBefore(DateTime.now().toUtc()) == true;

  Future<void> load() async {
    _token = await _storage.read(_tokenKey);
    _tokenId = await _storage.read(_tokenIdKey);
    _expiresAt = await _storage.read(_expiresKey);
    _deviceId = await _storage.read(_deviceIdKey);
    _deviceName = await _storage.read(_deviceNameKey);
    _baseUrl = await _storage.read(_baseUrlKey);
  }

  Future<String> ensureDeviceId() async {
    if (_deviceId != null && _deviceId!.isNotEmpty) return _deviceId!;
    _deviceId = await _storage.read(_deviceIdKey);
    if (_deviceId != null && _deviceId!.isNotEmpty) return _deviceId!;
    final random = Random.secure();
    final id = List.generate(32, (_) => '0123456789abcdef'[random.nextInt(16)]).join();
    _deviceId = id;
    await _storage.write(_deviceIdKey, id);
    return id;
  }

  Future<void> saveBaseUrl(String value) async {
    final uri = Uri.tryParse(value.trim());
    if (uri == null || uri.host.isEmpty) {
      throw const FormatException('Enter an absolute server URL.');
    }
    ApiConfig.validateTransport(uri, release: kReleaseMode);
    _baseUrl = value.trim();
    await _storage.write(_baseUrlKey, _baseUrl!);
  }

  Future<void> savePairing(PairingResult result) async {
    if (result.token.isEmpty || result.tokenId.isEmpty) {
      throw const ApiException('E9000', 'The server returned an incomplete device credential.');
    }
    _token = result.token;
    _tokenId = result.tokenId;
    _expiresAt = result.expiresAt;
    _deviceId = result.deviceId;
    _deviceName = result.deviceName;
    await _storage.write(_tokenKey, result.token);
    await _storage.write(_tokenIdKey, result.tokenId);
    await _storage.write(_expiresKey, result.expiresAt);
    await _storage.write(_deviceIdKey, result.deviceId);
    await _storage.write(_deviceNameKey, result.deviceName);
  }

  /// Disconnect this installation without deleting the shared workspace.
  /// The device id and server URL remain so a new one-time code can be used.
  Future<void> clear() async {
    _token = null;
    _tokenId = null;
    _expiresAt = null;
    await _storage.delete(_tokenKey);
    await _storage.delete(_tokenIdKey);
    await _storage.delete(_expiresKey);
  }
}
