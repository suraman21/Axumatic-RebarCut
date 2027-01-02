import 'package:flutter/material.dart';

import 'app_controller.dart';
import 'models.dart';
import 'ui.dart';

class SettingsPage extends StatefulWidget {
  const SettingsPage({super.key, required this.controller});
  final AppController controller;

  @override
  State<SettingsPage> createState() => _SettingsPageState();
}

class _SettingsPageState extends State<SettingsPage> {
  late final TextEditingController _url;
  bool _busy = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _url = TextEditingController(text: widget.controller.session.baseUrl);
  }

  @override
  void dispose() {
    _url.dispose();
    super.dispose();
  }

  Future<void> _saveUrl() async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await widget.controller.changeBaseUrl(_url.text);
      if (mounted) ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: Text('Server URL saved')));
    } on FormatException catch (error) {
      if (mounted) setState(() => _error = error.message);
    } catch (_) {
      if (mounted) setState(() => _error = 'The server URL could not be saved.');
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _disconnect() async {
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('Disconnect this device?'),
        content: const Text(
          'The bearer token will be removed from this phone and revoked on the server when possible. Saved schedules and plans in the shared workspace are not deleted.',
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(context, false), child: const Text('Cancel')),
          FilledButton(onPressed: () => Navigator.pop(context, true), child: const Text('Disconnect')),
        ],
      ),
    );
    if (confirmed != true) return;
    setState(() => _busy = true);
    await widget.controller.disconnect();
  }

  @override
  Widget build(BuildContext context) {
    final session = widget.controller.session;
    return Scaffold(
      appBar: AppBar(title: const Text('Device & privacy')),
      body: SafeArea(
        child: ListView(
          padding: const EdgeInsets.all(18),
          children: [
            if (_error != null) ...[ErrorBanner(_error!), const SizedBox(height: 16)],
            SectionCard(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text('Device access', style: Theme.of(context).textTheme.titleMedium),
                  const SizedBox(height: 12),
                  Text(session.isConnected ? 'Connected' : 'Not connected', style: const TextStyle(fontWeight: FontWeight.w600)),
                  Text('Device: ${session.deviceName ?? 'Android device'}'),
                  if (session.deviceId != null) SelectableText('ID: ${session.deviceId}', style: const TextStyle(fontSize: 12)),
                  if (session.expiresAt != null) Text('Token expires: ${dateLabel(session.expiresAt)}'),
                  const SizedBox(height: 16),
                  TextField(
                    controller: _url,
                    enabled: !_busy,
                    keyboardType: TextInputType.url,
                    decoration: fieldDecoration('PHP server URL'),
                  ),
                  const SizedBox(height: 12),
                  OutlinedButton.icon(
                    onPressed: _busy ? null : _saveUrl,
                    icon: const Icon(Icons.save_outlined),
                    label: const Text('Save server URL'),
                  ),
                  const SizedBox(height: 12),
                  FilledButton.icon(
                    onPressed: _busy || !session.isConnected ? null : _disconnect,
                    icon: const Icon(Icons.link_off),
                    label: const Text('Disconnect this device'),
                  ),
                ],
              ),
            ),
            const SizedBox(height: 16),
            SectionCard(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text('Privacy summary', style: Theme.of(context).textTheme.titleMedium),
                  const SizedBox(height: 10),
                  const Text(
                    'Schedules you choose are sent to the PHP server for import and optimization. The device token is sent only as an Authorization header. The app has no accounts, advertising, analytics, push notifications, or crash-reporting SDK. Android document picking is used instead of broad storage access.',
                    style: TextStyle(height: 1.45),
                  ),
                  const SizedBox(height: 12),
                  TextButton.icon(
                    onPressed: () => Navigator.of(context).push(MaterialPageRoute(
                      builder: (_) => const PrivacyPage(),
                    )),
                    icon: const Icon(Icons.privacy_tip_outlined),
                    label: const Text('Read privacy details'),
                  ),
                ],
              ),
            ),
            const SizedBox(height: 16),
            const InfoBanner(
              'Designed for adults, engineers, and professionals. This is not a child-directed app declaration. Public HTTPS privacy hosting and Play release approval remain separate deployment gates.',
              icon: Icons.admin_panel_settings_outlined,
            ),
          ],
        ),
      ),
    );
  }
}

class PrivacyPage extends StatelessWidget {
  const PrivacyPage({super.key});

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: const Text('Privacy details')),
        body: SafeArea(
          child: ListView(
            padding: const EdgeInsets.all(18),
            children: const [
              SectionCard(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text('Data sent to your PHP server', style: TextStyle(fontSize: 18, fontWeight: FontWeight.w600)),
                    SizedBox(height: 12),
                    Text('• User-selected schedule files and their contents for import/calculation.'),
                    SizedBox(height: 8),
                    Text('• Saved-project IDs and optimization settings needed to read, edit, and export plans.'),
                    SizedBox(height: 8),
                    Text('• A random per-device bearer token for API authentication; the server stores a hash, not the raw token.'),
                    SizedBox(height: 8),
                    Text('• Standard HTTPS/network metadata may be recorded by the server; its operator controls logs and retention.'),
                  ],
                ),
              ),
              SizedBox(height: 16),
              SectionCard(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text('What this app does not do', style: TextStyle(fontSize: 18, fontWeight: FontWeight.w600)),
                    SizedBox(height: 12),
                    Text('• No signup, login, email address, or user-account profile.'),
                    Text('• No advertising, analytics, push notifications, location, contacts, SMS, call-log, microphone, or camera access.'),
                    Text('• No WebView and no separate mobile database or optimizer.'),
                  ],
                ),
              ),
              SizedBox(height: 16),
              InfoBanner(
                'A public worldwide HTTPS privacy-policy page is required before Play submission. Its URL is not available in this local/test build; do not treat this screen as a published policy. The server operator must disclose retention and deletion practices for uploads, plans, jobs, logs, and device tokens.',
                icon: Icons.public_off_outlined,
              ),
            ],
          ),
        ),
      );
}
