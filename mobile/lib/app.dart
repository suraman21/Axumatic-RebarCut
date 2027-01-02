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

    return MaterialApp(
      title: 'Axumatic RebarCut',
      debugShowCheckedModeBanner: false,
      theme: ThemeData(
        colorScheme: ColorScheme.fromSeed(seedColor: const Color(0xff175cd3)),
        useMaterial3: true,
      ),
      home: WorkspacePage(config: config),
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
          const Text('Set the API origin at build time.'),
          const SizedBox(height: 16),
          const Text('API_BASE_URL'),
          SelectableText(
            config.apiBaseUrl.isEmpty
                ? 'missing — use an absolute HTTPS origin such as https://plans.example.com'
                : config.apiBaseUrl,
          ),
          const SizedBox(height: 24),
          const SelectableText(
            'flutter run --dart-define=API_BASE_URL=https://plans.example.com',
            style: TextStyle(fontFamily: 'monospace'),
          ),
        ],
      ),
    );
  }
}
