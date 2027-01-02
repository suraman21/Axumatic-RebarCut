/// Build-time configuration for the online mobile client.
///
/// The API origin is supplied with `--dart-define`; no credentials belong in
/// this file or in source control.
class AppConfig {
  const AppConfig({required this.apiBaseUrl});

  factory AppConfig.fromEnvironment() => AppConfig(
        apiBaseUrl: String.fromEnvironment('API_BASE_URL').trim(),
      );

  final String apiBaseUrl;

  Uri? get apiUri => Uri.tryParse(apiBaseUrl);

  bool get isConfigured {
    final uri = apiUri;
    return uri != null && uri.hasAuthority && uri.scheme == 'https';
  }
}
