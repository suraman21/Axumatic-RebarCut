import 'package:clerk_flutter/clerk_flutter.dart';
import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';

import '../account_display.dart';
import '../api/api_client.dart';
import '../api/models.dart';
import '../api/request.dart';
import '../config.dart';
import '../widgets/common.dart';
import 'mapping_form.dart';
import 'plan_page.dart';

class WorkspacePage extends StatefulWidget {
  const WorkspacePage({
    super.key,
    required this.authState,
    required this.config,
  });

  final ClerkAuthState authState;
  final AppConfig config;

  @override
  State<WorkspacePage> createState() => _WorkspacePageState();
}

class _WorkspacePageState extends State<WorkspacePage> {
  late final ApiClient _api;

  final TextEditingController _stockController =
      TextEditingController(text: '12000');
  final TextEditingController _kerfController = TextEditingController(text: '5');
  final TextEditingController _trimController = TextEditingController(text: '20');
  final TextEditingController _offcutController =
      TextEditingController(text: '1000');

  UploadRecord? _upload;
  PreviewData? _preview;
  JsonObject? _previewError;
  List<JsonObject> _sheets = const [];
  List<Plan> _plans = const [];
  List<UploadRecord> _uploads = const [];

  bool _busy = false;
  String? _busyLabel;
  ApiException? _error;

  @override
  void initState() {
    super.initState();
    _api = ApiClient(
      baseUri: widget.config.apiUri!,
      tokenProvider: _readToken,
    );
    WidgetsBinding.instance.addPostFrameCallback((_) => _refresh());
  }

  @override
  void dispose() {
    _api.dispose();
    _stockController.dispose();
    _kerfController.dispose();
    _trimController.dispose();
    _offcutController.dispose();
    super.dispose();
  }

  Future<String?> _readToken() async {
    final token = await widget.authState.sessionToken(
      templateName: widget.config.tokenTemplate,
    );
    return token.jwt;
  }

  Future<void> _guard(
    Future<void> Function() action,
    String label,
  ) async {
    if (_busy) return;
    setState(() {
      _busy = true;
      _busyLabel = label;
      _error = null;
    });
    try {
      await action();
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error);
    } catch (_) {
      if (mounted) {
        setState(() {
          _error = const ApiException(
            code: 'E9000',
            message: 'The request could not be completed. Try again.',
          );
        });
      }
    } finally {
      if (mounted) {
        setState(() {
          _busy = false;
          _busyLabel = null;
        });
      }
    }
  }

  Future<void> _loadHistory() async {
    final results = await Future.wait<Object>([
      _api.listPlans(),
      _api.listUploads(),
    ]);
    if (!mounted) return;
    setState(() {
      _plans = results[0] as List<Plan>;
      _uploads = results[1] as List<UploadRecord>;
    });
  }

  Future<void> _refresh() => _guard(_loadHistory, 'Refreshing…');

  Future<void> _pickAndUpload() => _guard(() async {
        final result = await FilePicker.platform.pickFiles(
          type: FileType.custom,
          allowedExtensions: const ['xlsx', 'xlsm', 'xls', 'csv'],
          withData: true,
        );
        if (result == null || result.files.isEmpty) return;
        final file = result.files.single;
        if (file.size > ApiClient.maxUploadBytes) {
          throw const ApiException(
            code: 'E1002',
            message: 'This file is larger than the 10 MB upload limit.',
          );
        }
        final bytes = file.bytes;
        if (bytes == null || bytes.isEmpty) {
          throw const ApiException(
            code: 'E1001',
            message: 'The selected file could not be read. Choose it again.',
          );
        }
        final response = await _api.uploadSchedule(
          filename: file.name,
          bytes: bytes,
        );
        if (!mounted) return;
        setState(() {
          _upload = response.upload;
          _preview = response.preview;
          _previewError = response.previewError;
          _sheets = response.sheets;
        });
      }, 'Uploading…');

  void _onPreviewed(PreviewResult result) {
    if (!mounted) return;
    setState(() {
      _upload = result.upload;
      _preview = result.preview;
      _previewError = null;
    });
  }

  int _readInteger(
    TextEditingController controller,
    String label, {
    bool allowZero = true,
  }) {
    final value = int.tryParse(controller.text.trim());
    if (value == null || (allowZero ? value < 0 : value <= 0)) {
      throw ApiException(
        code: 'E2008',
        message: '$label must be ${allowZero ? 'zero or a positive' : 'a positive'} whole number.',
      );
    }
    return value;
  }

  Future<void> _runOptimisation() async {
    final upload = _upload;
    final preview = _preview;
    if (upload == null || preview == null) return;
    await _guard(() async {
      final parameters = CutParameters(
        stockLenMm: _readInteger(
          _stockController,
          'Stock length',
          allowZero: false,
        ),
        kerfMm: _readInteger(_kerfController, 'Saw kerf'),
        trimMm: _readInteger(_trimController, 'End trim'),
        minReusableOffcutMm:
            _readInteger(_offcutController, 'Minimum reusable offcut'),
      );
      final result = await _api.optimise(
        buildOptimisationRequest(
          uploadId: upload.id,
          preview: preview,
          parameters: parameters,
        ),
      );
      if (!mounted) return;
      await Navigator.of(context).push(
        MaterialPageRoute<void>(
          builder: (context) => PlanPage(plan: result.plan),
        ),
      );
      if (mounted) await _loadHistory();
    }, 'Optimising on the server…');
  }

  Future<void> _openPlan(String id) => _guard(() async {
        final plan = await _api.fetchPlan(id);
        if (!mounted) return;
        await Navigator.of(context).push(
          MaterialPageRoute<void>(
            builder: (context) => PlanPage(plan: plan),
          ),
        );
      }, 'Opening plan…');

  Future<void> _signOut() => _guard(
        widget.authState.signOut,
        'Signing out…',
      );

  void _chooseAnotherFile() {
    setState(() {
      _upload = null;
      _preview = null;
      _previewError = null;
      _sheets = const [];
      _error = null;
    });
    _pickAndUpload();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('Axumatic RebarCut'),
        actions: [
          IconButton(
            tooltip: 'Refresh online history',
            onPressed: _busy ? null : _refresh,
            icon: const Icon(Icons.refresh),
          ),
        ],
      ),
      body: DefaultTabController(
        length: 3,
        child: Column(
          children: [
            const TabBar(
              tabs: [
                Tab(text: 'New plan'),
                Tab(text: 'History'),
                Tab(text: 'Account'),
              ],
            ),
            if (_busy) LinearProgressIndicator(),
            Expanded(
              child: TabBarView(
                children: [
                  _buildNewPlan(),
                  _buildHistory(),
                  _buildAccount(),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }

  Widget _buildNewPlan() {
    final upload = _upload;
    final preview = _preview;
    return ListView(
      padding: const EdgeInsets.all(16),
      children: [
        const OnlineNotice(),
        if (_error != null) ...[
          const SizedBox(height: 12),
          ErrorBanner(error: _error!),
        ],
        const SizedBox(height: 12),
        if (upload == null) ...[
          Card(
            child: Padding(
              padding: const EdgeInsets.all(20),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Text(
                    'Start with a Bar Bending Schedule',
                    style: Theme.of(context).textTheme.titleLarge,
                  ),
                  const SizedBox(height: 8),
                  const Text(
                    'Choose .xlsx, .xlsm, .xls or .csv (up to 10 MB). '
                    'The server will detect the sheets and columns.',
                  ),
                  const SizedBox(height: 16),
                  FilledButton.icon(
                    onPressed: _busy ? null : _pickAndUpload,
                    icon: const Icon(Icons.upload_file),
                    label: Text(_busy ? _busyLabel ?? 'Working…' : 'Choose file'),
                  ),
                ],
              ),
            ),
          ),
        ] else ...[
          Card(
            child: Padding(
              padding: const EdgeInsets.all(16),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    upload.filename,
                    style: Theme.of(context).textTheme.titleMedium,
                  ),
                  const SizedBox(height: 4),
                  Text('${formatInteger(upload.bytes)} bytes · online upload'),
                  if (_sheets.isNotEmpty) ...[
                    const SizedBox(height: 4),
                    Text('${_sheets.length} worksheet(s) inspected by the server.'),
                  ],
                  TextButton.icon(
                    onPressed: _busy ? null : _chooseAnotherFile,
                    icon: const Icon(Icons.swap_horiz),
                    label: const Text('Choose another file'),
                  ),
                ],
              ),
            ),
          ),
          const SizedBox(height: 12),
          if (_previewError != null)
            MessageBanner(
              tone: MessageTone.error,
              message: jsonString(
                _previewError!['detail'],
                jsonString(_previewError!['code'], 'The import needs attention.'),
              ),
            ),
          if (preview != null) ...[
            if (_previewError != null) const SizedBox(height: 12),
            Card(
              child: Padding(
                padding: const EdgeInsets.all(16),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text('Import preview', style: Theme.of(context).textTheme.titleMedium),
                    const SizedBox(height: 8),
                    Text(
                      '${jsonInt(preview.summary['rows'])} rows · '
                      '${jsonInt(preview.summary['pieces'])} pieces · '
                      '${jsonInt(preview.summary['flagged_rows'])} flagged',
                    ),
                    if (preview.notes.isNotEmpty) ...[
                      const SizedBox(height: 12),
                      for (final note in preview.notes.take(5))
                        Padding(
                          padding: const EdgeInsets.only(bottom: 8),
                          child: MessageBanner(
                            tone: jsonString(note['state']) == 'check'
                                ? MessageTone.warning
                                : MessageTone.info,
                            message: '${jsonString(note['title'])}: '
                                '${jsonString(note['detail'])}',
                          ),
                        ),
                    ],
                  ],
                ),
              ),
            ),
            const SizedBox(height: 12),
            Card(
              child: ExpansionTile(
                title: const Text('Advanced: manual column mapping'),
                children: [
                  Padding(
                    padding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
                    child: MappingForm(
                      api: _api,
                      upload: upload,
                      preview: preview,
                      onPreviewed: _onPreviewed,
                    ),
                  ),
                ],
              ),
            ),
            const SizedBox(height: 12),
            _buildParameters(preview),
          ],
        ],
        if (_uploads.isNotEmpty) ...[
          const SizedBox(height: 16),
          Text(
            '${_uploads.length} stored schedule(s) available in History.',
            style: Theme.of(context).textTheme.bodySmall,
          ),
        ],
      ],
    );
  }

  Widget _buildParameters(PreviewData preview) {
    const presets = [6000, 9000, 12000, 15000];
    final selectedStock = int.tryParse(_stockController.text);
    final importableRows = jsonInt(preview.summary['importable_rows']);
    final hasOpenQuestion = preview.summary['open_question'] != null;
    final canPlan = importableRows > 0 && !hasOpenQuestion;
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text('Cutting parameters', style: Theme.of(context).textTheme.titleMedium),
            const SizedBox(height: 8),
            Text(
              'Kerf is charged per piece; trim is charged once per bar. '
              'The server validates and solves this job.',
            ),
            const SizedBox(height: 12),
            Wrap(
              spacing: 8,
              children: [
                for (final length in presets)
                  ChoiceChip(
                    label: Text('${length ~/ 1000} m'),
                    selected: selectedStock == length,
                    onSelected: _busy
                        ? null
                        : (selected) {
                            if (selected) _stockController.text = '$length';
                          },
                  ),
              ],
            ),
            const SizedBox(height: 12),
            _parameterField(_stockController, 'Stock length (mm)'),
            _parameterField(_kerfController, 'Saw kerf (mm)'),
            _parameterField(_trimController, 'End trim per bar (mm)'),
            _parameterField(
              _offcutController,
              'Minimum reusable offcut (mm)',
            ),
            const SizedBox(height: 16),
            FilledButton.icon(
              onPressed: _busy || !canPlan ? null : _runOptimisation,
              icon: const Icon(Icons.calculate_outlined),
              label: Text(
                _busy ? _busyLabel ?? 'Working…' : 'Calculate online',
              ),
            ),
            if (!canPlan) ...[
              const SizedBox(height: 8),
              MessageBanner(
                tone: MessageTone.warning,
                message: hasOpenQuestion
                    ? 'Answer the import question above before calculating.'
                    : 'No importable rows are ready. Check the preview or mapping.',
              ),
            ],
            const SizedBox(height: 8),
            Text(
              'No offline solver or local calculation is used in this version.',
              style: Theme.of(context).textTheme.bodySmall,
            ),
          ],
        ),
      ),
    );
  }

  Widget _parameterField(TextEditingController controller, String label) {
    return Padding(
      padding: const EdgeInsets.only(bottom: 10),
      child: TextField(
        controller: controller,
        enabled: !_busy,
        keyboardType: TextInputType.number,
        decoration: InputDecoration(labelText: label),
      ),
    );
  }

  Widget _buildHistory() {
    return RefreshIndicator(
      onRefresh: _refresh,
      child: ListView(
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.all(16),
        children: [
          const OnlineNotice(),
          if (_error != null) ...[
            const SizedBox(height: 12),
            ErrorBanner(error: _error!),
          ],
          const SizedBox(height: 12),
          if (_plans.isEmpty && !_busy)
            const Card(
              child: Padding(
                padding: EdgeInsets.all(20),
                child: Text(
                  'No plans yet. Create one from the New plan tab; '
                  'history is fetched from the server.',
                ),
              ),
            )
          else if (_plans.isEmpty)
            const Center(child: CircularProgressIndicator())
          else
            for (final plan in _plans)
              Card(
                child: ListTile(
                  leading: const Icon(Icons.table_chart_outlined),
                  title: Text(plan.filename),
                  subtitle: Text(
                    '${plan.barsNeeded} bars · ${formatPercent(plan.utilisationPct)} used\n'
                    '${plan.optimalityLabel}',
                  ),
                  isThreeLine: true,
                  onTap: _busy
                      ? null
                      : () {
                          _openPlan(plan.id);
                        },
                ),
              ),
        ],
      ),
    );
  }

  Widget _buildAccount() {
    final user = widget.authState.user;
    final displayName = accountDisplayName(user?.name, user?.email);
    final email = user?.email ?? '';
    final initials = accountInitials(displayName);
    final scheme = Theme.of(context).colorScheme;

    return ListView(
      padding: const EdgeInsets.all(16),
      children: [
        const OnlineNotice(),
        if (_error != null) ...[
          const SizedBox(height: 12),
          ErrorBanner(error: _error!),
        ],
        const SizedBox(height: 20),
        Text(
          'Profile & settings',
          style: Theme.of(context).textTheme.headlineSmall,
        ),
        const SizedBox(height: 6),
        const Text('Manage your personal details and keep your account secure.'),
        const SizedBox(height: 16),
        Card(
          child: Padding(
            padding: const EdgeInsets.all(20),
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                CircleAvatar(
                  radius: 28,
                  backgroundColor: scheme.primaryContainer,
                  child: Text(
                    initials,
                    style: TextStyle(
                      color: scheme.onPrimaryContainer,
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                ),
                const SizedBox(width: 14),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        displayName,
                        style: Theme.of(context).textTheme.titleMedium,
                      ),
                      if (email.isNotEmpty) ...[
                        const SizedBox(height: 4),
                        SelectableText(
                          email,
                          style: Theme.of(context).textTheme.bodySmall,
                        ),
                      ],
                    ],
                  ),
                ),
              ],
            ),
          ),
        ),
        const SizedBox(height: 12),
        const Text(
          'Tap your account panel below, then choose Profile to edit your name, '
          'photo, email addresses and connected accounts.',
        ),
        const SizedBox(height: 12),
        // ClerkUserButton is the public entry point to the SDK's profile editor.
        // Do not import the SDK's internal profile widget.
        const ClerkUserButton(),
        const SizedBox(height: 12),
        Card(
          child: Padding(
            padding: const EdgeInsets.all(16),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  'Workspace connection',
                  style: Theme.of(context).textTheme.titleMedium,
                ),
                const SizedBox(height: 12),
                const ListTile(
                  contentPadding: EdgeInsets.zero,
                  leading: Icon(Icons.lock_outline),
                  title: Text('Private workspace'),
                  subtitle: Text(
                    'PHP verifies each request and enforces per-user ownership.',
                  ),
                ),
                const ListTile(
                  contentPadding: EdgeInsets.zero,
                  leading: Icon(Icons.cloud_outlined),
                  title: Text('Online API'),
                  subtitle: Text('Plans are calculated and stored on the server.'),
                ),
                SelectableText('API: ${widget.config.apiBaseUrl}'),
                const SizedBox(height: 16),
                FilledButton.tonalIcon(
                  onPressed: _busy ? null : _signOut,
                  icon: const Icon(Icons.logout),
                  label: Text(_busy ? _busyLabel ?? 'Working…' : 'Sign out'),
                ),
              ],
            ),
          ),
        ),
        const SizedBox(height: 12),
        const MessageBanner(
          message: 'Profile changes are managed by Clerk. Signing out does not '
              'delete stored plans.',
        ),
      ],
    );
  }
}
