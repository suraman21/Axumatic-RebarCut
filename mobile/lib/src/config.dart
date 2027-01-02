import 'package:flutter/foundation.dart';

/// Build-time configuration. No backend secret or signing key belongs here.
/// Android emulator local development uses 10.0.2.2; a physical phone must be
/// given its reachable test server address explicitly.
class ApiConfig {
  const ApiConfig(this.baseUri);

  final Uri baseUri;

  factory ApiConfig.fromDartDefine() {
    final value = const String.fromEnvironment(
      'API_BASE_URL',
      defaultValue: 'http://10.0.2.2:8080',
    );
    final uri = Uri.tryParse(value);
    if (uri == null || uri.scheme.isEmpty || uri.host.isEmpty) {
      throw const FormatException(
        'API_BASE_URL must be an absolute HTTP(S) URL, for example https://workspace.example.com',
      );
    }
    validateTransport(uri, release: kReleaseMode);
    return ApiConfig(uri);
  }

  /// Release builds must never silently fall back to cleartext HTTP.
  static void validateTransport(Uri uri, {required bool release}) {
    if (release && uri.scheme.toLowerCase() != 'https') {
      throw const FormatException(
        'Release Android builds require an HTTPS API_BASE_URL. '
        'Public HTTPS hosting is not configured yet.',
      );
    }
    if (uri.scheme.toLowerCase() != 'http' && uri.scheme.toLowerCase() != 'https') {
      throw const FormatException('API_BASE_URL must use HTTP for local tests or HTTPS for release.');
    }
  }

  Uri apiUri(String path) {
    final clean = path.startsWith('/') ? path : '/$path';
    return baseUri.resolve(clean);
  }
}
