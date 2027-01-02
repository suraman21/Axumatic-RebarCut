import 'package:flutter/material.dart';

import 'app_controller.dart';
import 'pairing_page.dart';
import 'ui.dart';
import 'workspace_page.dart';

class AxumaticApp extends StatefulWidget {
  const AxumaticApp({super.key, required this.controller});
  final AppController controller;

  @override
  State<AxumaticApp> createState() => _AxumaticAppState();
}

class _AxumaticAppState extends State<AxumaticApp> {
  @override
  void initState() {
    super.initState();
    widget.controller.initialize();
  }

  @override
  Widget build(BuildContext context) => MaterialApp(
        title: 'Axumatic RebarCut',
        debugShowCheckedModeBanner: false,
        theme: buildAppTheme(),
        home: AnimatedBuilder(
          animation: widget.controller,
          builder: (context, _) {
            final controller = widget.controller;
            if (!controller.isReady) {
              return const Scaffold(body: Center(child: CircularProgressIndicator()));
            }
            if (controller.initializationError != null) {
              return Scaffold(
                body: Center(
                  child: Padding(
                    padding: const EdgeInsets.all(24),
                    child: Column(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        const Icon(Icons.error_outline, size: 48, color: Color(0xFF9C2F25)),
                        const SizedBox(height: 16),
                        Text(controller.initializationError!, textAlign: TextAlign.center),
                        const SizedBox(height: 18),
                        FilledButton(onPressed: controller.initialize, child: const Text('Try again')),
                      ],
                    ),
                  ),
                ),
              );
            }
            if (!controller.isConnected) {
              return PairingPage(controller: controller);
            }
            return WorkspacePage(controller: controller);
          },
        ),
      );
}

class ConfigurationErrorApp extends StatelessWidget {
  const ConfigurationErrorApp(this.message, {super.key});
  final String message;

  @override
  Widget build(BuildContext context) => MaterialApp(
        theme: buildAppTheme(),
        home: Scaffold(
          body: Center(
            child: Padding(
              padding: const EdgeInsets.all(24),
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  const Icon(Icons.settings_outlined, size: 48, color: brandGreen),
                  const SizedBox(height: 16),
                  Text('Android configuration needed', style: Theme.of(context).textTheme.titleLarge),
                  const SizedBox(height: 12),
                  Text(message, textAlign: TextAlign.center),
                ],
              ),
            ),
          ),
        ),
      );
}
