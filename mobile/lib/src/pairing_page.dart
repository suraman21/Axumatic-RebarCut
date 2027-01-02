import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import 'app_controller.dart';
import 'models.dart';
import 'ui.dart';

/// Device enrollment is deliberately not a user login: there are no email,
/// password, signup, or account fields. A server operator supplies a one-time
/// code for this installation's random device id.
class PairingPage extends StatefulWidget {
  const PairingPage({super.key, required this.controller});
  final AppController controller;

  @override
  State<PairingPage> createState() => _PairingPageState();
}

class _PairingPageState extends State<PairingPage> {
  final _formKey = GlobalKey<FormState>();
  final _urlController = TextEditingController();
  final _nameController = TextEditingController(text: 'Android device');
  final _codeController = TextEditingController();
  String _deviceId = '';
  bool _busy = false;
  bool _showCode = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _urlController.text = widget.controller.session.baseUrl;
    widget.controller.session.ensureDeviceId().then((id) {
      if (mounted) setState(() => _deviceId = id);
    });
  }

  @override
  void dispose() {
    _urlController.dispose();
    _nameController.dispose();
    _codeController.dispose();
    super.dispose();
  }

  Future<void> _connect() async {
    if (!_formKey.currentState!.validate()) return;
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await widget.controller.changeBaseUrl(_urlController.text.trim());
      await widget.controller.pair(
        deviceName: _nameController.text.trim().isEmpty ? 'Android device' : _nameController.text.trim(),
        pairingCode: _codeController.text,
      );
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error.description);
    } on FormatException catch (error) {
      if (mounted) setState(() => _error = error.message);
    } catch (_) {
      if (mounted) setState(() => _error = 'The device could not be connected. Check the server and try again.');
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: const Text('Connect this device')),
        body: SafeArea(
          child: Center(
            child: SingleChildScrollView(
              padding: const EdgeInsets.all(22),
              child: ConstrainedBox(
                constraints: const BoxConstraints(maxWidth: 560),
                child: Form(
                  key: _formKey,
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      const Icon(Icons.phone_android, size: 54, color: brandGreen),
                      const SizedBox(height: 18),
                      Text('Axumatic RebarCut', style: Theme.of(context).textTheme.headlineSmall),
                      const SizedBox(height: 8),
                      const Text(
                        'Connect this phone to the existing PHP workspace. No account, email address, or password is requested.',
                        style: TextStyle(color: mutedInk, height: 1.45),
                      ),
                      const SizedBox(height: 22),
                      if (_error != null) ...[ErrorBanner(_error!), const SizedBox(height: 16)],
                      TextFormField(
                        controller: _urlController,
                        decoration: fieldDecoration('PHP server URL', 'https://workspace.example.com'),
                        keyboardType: TextInputType.url,
                        autocorrect: false,
                        validator: (value) => value == null || value.trim().isEmpty ? 'Enter the server URL' : null,
                      ),
                      const SizedBox(height: 14),
                      TextFormField(
                        controller: _nameController,
                        decoration: fieldDecoration('Device name', 'Pixel 9'),
                        textCapitalization: TextCapitalization.words,
                      ),
                      const SizedBox(height: 14),
                      SelectableText(
                        'Device ID: ${_deviceId.isEmpty ? 'generating…' : _deviceId}',
                        style: const TextStyle(fontFamily: 'monospace', fontSize: 12),
                      ),
                      const SizedBox(height: 8),
                      const Text(
                        'On the PHP host, run: php scripts/device-access.php pair --device-id <this id> --name “Device name”. Enter the single-use code below.',
                        style: TextStyle(fontSize: 12, color: mutedInk, height: 1.4),
                      ),
                      const SizedBox(height: 14),
                      TextFormField(
                        controller: _codeController,
                        decoration: fieldDecoration('Single-use pairing code')
                            .copyWith(suffixIcon: IconButton(
                              tooltip: _showCode ? 'Hide pairing code' : 'Show pairing code',
                              onPressed: () => setState(() => _showCode = !_showCode),
                              icon: Icon(_showCode ? Icons.visibility_off : Icons.visibility),
                            )),
                        obscureText: !_showCode,
                        autocorrect: false,
                        enableSuggestions: false,
                        inputFormatters: [FilteringTextInputFormatter.allow(RegExp(r'[A-Za-z0-9_-]'))],
                        validator: (value) => value == null || value.trim().isEmpty ? 'Enter the pairing code' : null,
                      ),
                      const SizedBox(height: 22),
                      FilledButton.icon(
                        onPressed: _busy ? null : _connect,
                        icon: _busy
                            ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2))
                            : const Icon(Icons.link),
                        label: Text(_busy ? 'Connecting…' : 'Connect device'),
                      ),
                      const SizedBox(height: 18),
                      const InfoBanner(
                        'The app stores the returned bearer token in Android secure storage. The server stores only its hash and can expire or revoke it. Local HTTP is for debug testing only; release builds require HTTPS.',
                        icon: Icons.lock_outline,
                      ),
                    ],
                  ),
                ),
              ),
            ),
          ),
        ),
      );
}
