import 'package:flutter/material.dart';

const Color brandGreen = Color(0xFF126E5B);
const Color brandDark = Color(0xFF123B36);
const Color brandPale = Color(0xFFE8F4EF);
const Color ink = Color(0xFF17231F);
const Color mutedInk = Color(0xFF62716B);
const Color warningInk = Color(0xFF8A5A00);

ThemeData buildAppTheme() {
  final scheme = ColorScheme.fromSeed(
    seedColor: brandGreen,
    brightness: Brightness.light,
  );
  return ThemeData(
    useMaterial3: true,
    colorScheme: scheme,
    scaffoldBackgroundColor: const Color(0xFFF5F8F6),
    appBarTheme: const AppBarTheme(
      backgroundColor: brandDark,
      foregroundColor: Colors.white,
      elevation: 0,
      centerTitle: false,
    ),
    cardTheme: CardThemeData(
      color: Colors.white,
      elevation: 0,
      margin: EdgeInsets.zero,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(16),
        side: const BorderSide(color: Color(0xFFDDE8E2)),
      ),
    ),
    inputDecorationTheme: const InputDecorationTheme(
      border: OutlineInputBorder(),
      filled: true,
      fillColor: Colors.white,
    ),
    filledButtonTheme: FilledButtonThemeData(
      style: FilledButton.styleFrom(
        backgroundColor: brandGreen,
        foregroundColor: Colors.white,
        minimumSize: const Size.fromHeight(48),
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
      ),
    ),
  );
}

String number(int? value) {
  if (value == null) return '—';
  final raw = value.abs().toString();
  final buffer = StringBuffer();
  for (var i = 0; i < raw.length; i++) {
    if (i > 0 && (raw.length - i) % 3 == 0) buffer.write(',');
    buffer.write(raw[i]);
  }
  return value < 0 ? '-$buffer' : buffer.toString();
}

String decimal(double? value, [int places = 1]) {
  if (value == null) return '—';
  return value.toStringAsFixed(places);
}

String metres(int? value) => value == null ? '—' : '${decimal(value / 1000, 2)} m';

String bytes(int? value) {
  if (value == null || value <= 0) return '—';
  if (value < 1024) return '$value B';
  if (value < 1024 * 1024) return '${decimal(value / 1024)} KB';
  return '${decimal(value / (1024 * 1024))} MB';
}

String dateLabel(String? value) {
  if (value == null || value.isEmpty) return 'Unknown date';
  final parsed = DateTime.tryParse(value);
  if (parsed == null) return value;
  return '${parsed.year}-${parsed.month.toString().padLeft(2, '0')}-${parsed.day.toString().padLeft(2, '0')} '
      '${parsed.hour.toString().padLeft(2, '0')}:${parsed.minute.toString().padLeft(2, '0')} UTC';
}

class ErrorBanner extends StatelessWidget {
  const ErrorBanner(this.message, {super.key, this.onRetry});
  final String message;
  final VoidCallback? onRetry;

  @override
  Widget build(BuildContext context) => Container(
        width: double.infinity,
        padding: const EdgeInsets.all(14),
        decoration: BoxDecoration(
          color: const Color(0xFFFFF1F0),
          border: Border.all(color: const Color(0xFFE5A39D)),
          borderRadius: BorderRadius.circular(12),
        ),
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const Icon(Icons.error_outline, color: Color(0xFF9C2F25)),
            const SizedBox(width: 10),
            Expanded(child: Text(message, style: const TextStyle(color: Color(0xFF7C241D)))),
            if (onRetry != null)
              TextButton(onPressed: onRetry, child: const Text('Retry')),
          ],
        ),
      );
}

class InfoBanner extends StatelessWidget {
  const InfoBanner(this.message, {super.key, this.icon = Icons.info_outline});
  final String message;
  final IconData icon;

  @override
  Widget build(BuildContext context) => Container(
        width: double.infinity,
        padding: const EdgeInsets.all(14),
        decoration: BoxDecoration(
          color: brandPale,
          borderRadius: BorderRadius.circular(12),
        ),
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Icon(icon, color: brandGreen),
            const SizedBox(width: 10),
            Expanded(child: Text(message, style: const TextStyle(color: brandDark))),
          ],
        ),
      );
}

class SectionCard extends StatelessWidget {
  const SectionCard({super.key, required this.child, this.padding = const EdgeInsets.all(18)});
  final Widget child;
  final EdgeInsets padding;

  @override
  Widget build(BuildContext context) => Card(child: Padding(padding: padding, child: child));
}

class LoadingState extends StatelessWidget {
  const LoadingState(this.message, {super.key});
  final String message;

  @override
  Widget build(BuildContext context) => const Center(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            CircularProgressIndicator(),
            SizedBox(height: 16),
            Text('Please wait…'),
          ],
        ),
      );
}

class EmptyState extends StatelessWidget {
  const EmptyState({super.key, required this.icon, required this.title, required this.message, this.action});
  final IconData icon;
  final String title;
  final String message;
  final Widget? action;

  @override
  Widget build(BuildContext context) => Center(
        child: Padding(
          padding: const EdgeInsets.all(28),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Icon(icon, size: 48, color: brandGreen),
              const SizedBox(height: 16),
              Text(title, style: Theme.of(context).textTheme.titleLarge),
              const SizedBox(height: 8),
              Text(message, textAlign: TextAlign.center, style: const TextStyle(color: mutedInk)),
              if (action != null) ...[const SizedBox(height: 20), action!],
            ],
          ),
        ),
      );
}

class SourceBadge extends StatelessWidget {
  const SourceBadge(this.available, {super.key});
  final bool available;

  @override
  Widget build(BuildContext context) => Chip(
        avatar: Icon(available ? Icons.check_circle : Icons.visibility, size: 16),
        label: Text(available ? 'Source available' : 'Read only · source missing'),
        backgroundColor: available ? brandPale : const Color(0xFFFFF4D6),
        labelStyle: TextStyle(color: available ? brandDark : warningInk, fontSize: 12),
      );
}

InputDecoration fieldDecoration(String label, [String? hint]) => InputDecoration(
      labelText: label,
      hintText: hint,
      helperMaxLines: 3,
    );
