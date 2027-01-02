/// Build-time configuration for the online mobile client.
///
/// Only the API origin is needed. The app creates its own anonymous workspace
/// token on first use; no account credential belongs in source control.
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
