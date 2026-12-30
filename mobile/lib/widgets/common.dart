import 'package:flutter/material.dart';

import '../api/api_client.dart';

class OnlineNotice extends StatelessWidget {
  const OnlineNotice({super.key});

  @override
  Widget build(BuildContext context) {
    return Card(
      color: Theme.of(context).colorScheme.primaryContainer,
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const Icon(Icons.cloud_outlined),
            const SizedBox(width: 12),
            Expanded(
              child: Text(
                'Online only: the server reads the file and calculates the plan. '
                'This first app does not calculate or save results offline.',
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class ErrorBanner extends StatelessWidget {
  const ErrorBanner({super.key, required this.error});

  final ApiException error;

  @override
  Widget build(BuildContext context) {
    return Card(
      color: Theme.of(context).colorScheme.errorContainer,
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              error.description,
              style: Theme.of(context).textTheme.bodyLarge,
            ),
            if (error.code.isNotEmpty) ...[
              const SizedBox(height: 6),
              Text(
                error.code,
                style: Theme.of(context).textTheme.bodySmall?.copyWith(
                      fontFamily: 'monospace',
                    ),
              ),
            ],
            if (error.correlationId.isNotEmpty) ...[
              const SizedBox(height: 4),
              Text('Reference: ${error.correlationId}'),
            ],
          ],
        ),
      ),
    );
  }
}

class MessageBanner extends StatelessWidget {
  const MessageBanner({
    super.key,
    required this.message,
    this.tone = MessageTone.info,
  });

  final String message;
  final MessageTone tone;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final color = tone == MessageTone.warning
        ? scheme.tertiaryContainer
        : tone == MessageTone.error
            ? scheme.errorContainer
            : scheme.surfaceContainerHighest;
    return Card(
      color: color,
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Text(message),
      ),
    );
  }
}

enum MessageTone { info, warning, error }

String formatInteger(num value) {
  final text = value.toString();
  final buffer = StringBuffer();
  for (var index = 0; index < text.length; index++) {
    if (index > 0 && (text.length - index) % 3 == 0) buffer.write(' ');
    buffer.write(text[index]);
  }
  return buffer.toString();
}

String formatPercent(num value) => '${value.toStringAsFixed(2)}%';

String columnLetter(int index) {
  var value = index + 1;
  var result = '';
  while (value > 0) {
    value--;
    result = String.fromCharCode(65 + (value % 26)) + result;
    value ~/= 26;
  }
  return result;
}
