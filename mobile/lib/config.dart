/// Build-time configuration for the online mobile client.
///
/// Values are supplied with `--dart-define`; no Clerk secret or API credential
/// belongs in this file or in source control.
class AppConfig {
  const AppConfig({
    required this.apiBaseUrl,
    required this.clerkPublishableKey,
    required this.clerkTokenTemplate,
  });

  factory AppConfig.fromEnvironment() => AppConfig(
        apiBaseUrl: String.fromEnvironment('API_BASE_URL').trim(),
        clerkPublishableKey:
            String.fromEnvironment('CLERK_PUBLISHABLE_KEY').trim(),
        clerkTokenTemplate:
            String.fromEnvironment('CLERK_TOKEN_TEMPLATE').trim(),
      );

  final String apiBaseUrl;
  final String clerkPublishableKey;
  final String clerkTokenTemplate;

  Uri? get apiUri => Uri.tryParse(apiBaseUrl);

  bool get isConfigured {
    final uri = apiUri;
    return uri != null &&
        uri.hasAuthority &&
        uri.scheme == 'https' &&
        clerkPublishableKey.isNotEmpty;
  }

  String? get tokenTemplate => clerkTokenTemplate.isEmpty
      ? null
      : clerkTokenTemplate;
}
