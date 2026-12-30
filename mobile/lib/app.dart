import 'package:clerk_flutter/clerk_flutter.dart';
import 'package:flutter/material.dart';

import 'config.dart';
import 'screens/workspace_page.dart';

class AxumaticApp extends StatelessWidget {
  const AxumaticApp({super.key, required this.config});

  final AppConfig config;

  @override
  Widget build(BuildContext context) {
    if (!config.isConfigured) {
      return MaterialApp(
        title: 'Axumatic RebarCut',
        home: ConfigurationPage(config: config),
      );
    }

    return ClerkAuth(
      config: ClerkAuthConfig(
        publishableKey: config.clerkPublishableKey,
        defaultSessionTokenTemplate: config.tokenTemplate,
      ),
      child: MaterialApp(
        title: 'Axumatic RebarCut',
        debugShowCheckedModeBanner: false,
        theme: ThemeData(
          colorScheme: ColorScheme.fromSeed(seedColor: const Color(0xff175cd3)),
          useMaterial3: true,
        ),
        builder: (context, child) => ClerkErrorListener(
          handler: (context, error) async {
            final messenger = ScaffoldMessenger.of(context);
            messenger
              ..hideCurrentSnackBar()
              ..showSnackBar(
                SnackBar(content: Text(error.toString())),
              );
          },
          child: child ?? const SizedBox.shrink(),
        ),
        home: AuthGate(config: config),
      ),
    );
  }
}

class AuthGate extends StatelessWidget {
  const AuthGate({super.key, required this.config});

  final AppConfig config;

  @override
  Widget build(BuildContext context) {
    return ClerkAuthBuilder(
      signedInBuilder: (context, authState) => WorkspacePage(
        authState: authState,
        config: config,
      ),
      signedOutBuilder: (context, authState) => Scaffold(
        appBar: AppBar(title: const Text('Axumatic RebarCut')),
        body: SafeArea(
          child: Center(
            child: SingleChildScrollView(
              padding: const EdgeInsets.all(24),
              child: ConstrainedBox(
                constraints: const BoxConstraints(maxWidth: 480),
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Text(
                      'Sign in to calculate online',
                      style: Theme.of(context).textTheme.headlineSmall,
                      textAlign: TextAlign.center,
                    ),
                    const SizedBox(height: 8),
                    const Text(
                      'Use the same Clerk application as the web workspace. '
                      'An internet connection is required.',
                      textAlign: TextAlign.center,
                    ),
                    const SizedBox(height: 24),
                    const ClerkAuthentication(),
                  ],
                ),
              ),
            ),
          ),
        ),
      ),
      builder: (context, authState) => const Scaffold(
        body: Center(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              CircularProgressIndicator(),
              SizedBox(height: 16),
              Text('Connecting to Clerk… internet required'),
            ],
          ),
        ),
      ),
    );
  }
}

class ConfigurationPage extends StatelessWidget {
  const ConfigurationPage({super.key, required this.config});

  final AppConfig config;

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('Axumatic RebarCut')),
      body: ListView(
        padding: const EdgeInsets.all(24),
        children: [
          Text(
            'Mobile configuration needed',
            style: Theme.of(context).textTheme.headlineSmall,
          ),
          const SizedBox(height: 16),
          const Text(
            'Set both values at build time. Do not put a Clerk secret key in the app.',
          ),
          const SizedBox(height: 16),
          const Text('API_BASE_URL'),
          SelectableText(
            config.apiBaseUrl.isEmpty
                ? 'missing — use an absolute HTTPS origin such as https://plans.example.com'
                : config.apiBaseUrl,
          ),
          const SizedBox(height: 12),
          const Text('CLERK_PUBLISHABLE_KEY'),
          Text(config.clerkPublishableKey.isEmpty ? 'missing' : 'configured'),
          const SizedBox(height: 24),
          const Text(
            'Example:\n'
            'flutter run \\\n'
            '  --dart-define=API_BASE_URL=https://plans.example.com \\\n'
            '  --dart-define=CLERK_PUBLISHABLE_KEY=pk_test_...',
            style: TextStyle(fontFamily: 'monospace'),
          ),
          const SizedBox(height: 16),
          const Text(
            'The API must already have migration 0004 applied and a working '
            'Clerk issuer/JWKS configuration. See mobile/README.md.',
          ),
        ],
      ),
    );
  }
}
