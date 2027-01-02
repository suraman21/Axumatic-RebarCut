import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import 'api_client.dart';
import 'app_controller.dart';
import 'models.dart';
import 'optimize_page.dart';
import 'plan_page.dart';
import 'ui.dart';

class ImportPage extends StatefulWidget {
  const ImportPage({super.key, required this.controller, this.initialUploadId});
  final AppController controller;
  final String? initialUploadId;

  @override
  State<ImportPage> createState() => _ImportPageState();
}

class _ImportPageState extends State<ImportPage> {
  static const _mappingFields = <String>[
    'member_ref',
    'bar_mark',
    'diameter_mm',
    'length_mm',
    'quantity',
    'grade',
    'spacing_mm',
    'notes',
  ];

  final _mappingControllers = <String, TextEditingController>{
    for (final field in _mappingFields) field: TextEditingController(),
  };
  final _gradeController = TextEditingController();
  final _acceptedRowsController = TextEditingController();
  UploadRecord? _upload;
  Preview? _preview;
  List<SheetInfo> _sheets = const [];
  Map<String, dynamic>? _previewError;
  int _selectedSheet = -1;
  String? _lengthUnit;
  String? _dedupe;
  String? _incomplete;
  bool _busy = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    if (widget.initialUploadId != null) _loadInitial(widget.initialUploadId!);
  }

  @override
  void dispose() {
    for (final controller in _mappingControllers.values) {
      controller.dispose();
    }
    _gradeController.dispose();
    _acceptedRowsController.dispose();
    super.dispose();
  }

  Future<void> _loadInitial(String id) async {
    setState(() => _busy = true);
    try {
      final result = await widget.controller.api.previewSchedule(id, <String, dynamic>{});
      if (mounted) _setImport(result.upload, result.preview, result.preview.sheets, null);
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error.description);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  void _setImport(
    UploadRecord upload,
    Preview? preview,
    List<SheetInfo> sheets,
    Map<String, dynamic>? previewError,
  ) {
    final newUpload = _upload?.id != upload.id;
    if (newUpload) {
      // Manual choices belong to one source file. Do not carry a mapping or an
      // accepted-row list into a different schedule when the user imports again.
      for (final controller in _mappingControllers.values) {
        controller.clear();
      }
      _gradeController.clear();
      _acceptedRowsController.clear();
    }
    _upload = upload;
    _preview = preview;
    _sheets = sheets;
    _previewError = previewError;
    _error = null;
    _selectedSheet = preview == null || preview.autoSelected ? -1 : preview.sheetIndex;
    final answers = preview?.answers ?? <String, dynamic>{};
    _lengthUnit = answers['length_unit'] as String?;
    _dedupe = answers['dedupe'] as String?;
    _incomplete = answers['incomplete'] as String?;
    // Python's compact preview answers intentionally omit this optional list.
    // Keep the operator's current choice when a re-read does not return it;
    // otherwise Apply and re-read would silently discard the accepted rows.
    if (answers.containsKey('accept_source_rows')) {
      _acceptedRowsController.text = jsonList(answers['accept_source_rows']).join(', ');
    }
  }

  Future<void> _pickAndUpload() async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final file = await FilePicker.pickFile(
        dialogTitle: 'Choose a Bar Bending Schedule',
        type: FileType.custom,
        allowedExtensions: const ['xlsx', 'xlsm', 'csv', 'txt'],
      );
      if (file == null) return;
      final contents = await file.readAsBytes();
      if (contents.length > 10 * 1024 * 1024) {
        throw const ApiException('E1002', 'Choose a schedule no larger than 10 MB.');
      }
      final result = await widget.controller.api.uploadSchedule(file.name, contents);
      if (mounted) {
        _setImport(
          result.upload,
          result.preview,
          result.sheets,
          result.previewError,
        );
      }
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error.description);
    } catch (_) {
      if (mounted) setState(() => _error = 'The schedule could not be picked or uploaded. Try again.');
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Map<String, dynamic> _importBody() {
    final answers = _preview?.answers ?? <String, dynamic>{};
    final mapping = jsonMap(answers['mapping']).map((key, value) => MapEntry(key, jsonInt(value)));
    for (final field in _mappingFields) {
      final text = _mappingControllers[field]!.text.trim();
      if (text.isEmpty) continue;
      final column = int.tryParse(text);
      if (column != null && column >= 0) mapping[field] = column;
    }
    final acceptedRows = _acceptedRowsController.text
        .split(RegExp(r'[,\s]+'))
        .where((item) => item.isNotEmpty)
        .map(int.tryParse)
        .whereType<int>()
        .where((row) => row > 0)
        .toList();
    return <String, dynamic>{
      if (_selectedSheet >= 0) 'sheet_index': _selectedSheet,
      'mapping': mapping,
      if (_gradeController.text.trim().isNotEmpty) 'default_grade': _gradeController.text.trim(),
      if (_lengthUnit != null) 'length_unit': _lengthUnit,
      if (_dedupe != null) 'dedupe': _dedupe,
      if (_incomplete != null) 'incomplete': _incomplete,
      if (acceptedRows.isNotEmpty) 'accept_source_rows': acceptedRows,
    };
  }

  Future<void> _applyMapping() async {
    final upload = _upload;
    if (upload == null || !upload.sourceAvailable) return;
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final result = await widget.controller.api.previewSchedule(upload.id, _importBody());
      if (mounted) _setImport(result.upload, result.preview, result.preview.sheets, null);
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error.description);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _openOptimize() async {
    final upload = _upload;
    final preview = _preview;
    if (upload == null || preview == null || !upload.sourceAvailable) return;
    if (preview.summary['open_question'] != null) {
      setState(() => _error = 'Answer the import question above and apply the mapping again before optimizing.');
      return;
    }
    if (jsonInt(preview.summary['importable_rows']) == 0) {
      setState(() => _error = 'There are no valid schedule rows to optimize. Correct the flagged rows first.');
      return;
    }
    final result = await Navigator.of(context).push<OptimisationResult>(
      MaterialPageRoute<OptimisationResult>(
        builder: (_) => OptimizePage(
          controller: widget.controller,
          upload: upload,
          importBody: _importBody(),
        ),
      ),
    );
    if (result != null && mounted) {
      await Navigator.of(context).pushReplacement(MaterialPageRoute<void>(
        builder: (_) => PlanPage(controller: widget.controller, planId: result.plan.id),
      ));
    }
  }

  @override
  Widget build(BuildContext context) {
    final upload = _upload;
    final preview = _preview;
    final openQuestion = preview == null ? <String, dynamic>{} : jsonMap(preview.summary['open_question']);
    final hasOpenQuestion = preview?.summary['open_question'] != null;
    final importableRows = preview == null ? 0 : jsonInt(preview.summary['importable_rows']);
    final flaggedRows = preview?.rows.where((row) => row.status == 'flagged').toList() ?? <PreviewRow>[];
    return Scaffold(
      appBar: AppBar(title: const Text('Import & review')),
      body: SafeArea(
        child: ListView(
          padding: const EdgeInsets.all(18),
          children: [
            if (_error != null) ...[ErrorBanner(_error!, onRetry: upload == null ? _pickAndUpload : null), const SizedBox(height: 16)],
            if (upload == null)
              SectionCard(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    const Icon(Icons.upload_file_rounded, size: 48, color: brandGreen),
                    const SizedBox(height: 14),
                    Text('Bring your schedule', style: Theme.of(context).textTheme.titleLarge),
                    const SizedBox(height: 8),
                    const Text(
                      'Choose an .xlsx, .xlsm, .csv, or .txt file with Android’s document picker. No broad storage permission is requested.',
                      style: TextStyle(color: mutedInk, height: 1.45),
                    ),
                    const SizedBox(height: 20),
                    FilledButton.icon(
                      onPressed: _busy ? null : _pickAndUpload,
                      icon: const Icon(Icons.folder_open_outlined),
                      label: Text(_busy ? 'Reading schedule…' : 'Choose schedule'),
                    ),
                  ],
                ),
              )
            else ...[
              SectionCard(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(upload.filename, style: Theme.of(context).textTheme.titleLarge),
                    const SizedBox(height: 10),
                    SourceBadge(upload.sourceAvailable),
                    const SizedBox(height: 10),
                    Text('${bytes(upload.bytes)} · imported ${dateLabel(upload.uploadedAt)}'),
                  ],
                ),
              ),
              const SizedBox(height: 16),
              if (!upload.sourceAvailable)
                const InfoBanner(
                  'The source file is missing. This record is readable but cannot be previewed or optimized. Import the schedule again.',
                  icon: Icons.visibility_off_outlined,
                )
              else if (preview == null)
                SectionCard(
                  child: Column(
                    children: [
                      if (_previewError != null)
                        Text(
                          jsonString(_previewError!['detail'] ?? _previewError!['message'], 'The reader needs your help.'),
                          style: const TextStyle(color: warningInk),
                        )
                      else
                        const Text('Choose a worksheet and review the import before optimizing.'),
                      const SizedBox(height: 14),
                      FilledButton.icon(
                        onPressed: _busy ? null : _applyMapping,
                        icon: const Icon(Icons.rate_review_outlined),
                        label: const Text('Read schedule'),
                      ),
                    ],
                  ),
                )
              else ...[
                SectionCard(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text('What the reader found', style: Theme.of(context).textTheme.titleMedium),
                      const SizedBox(height: 14),
                      Wrap(
                        spacing: 18,
                        runSpacing: 10,
                        children: [
                          Text('${number(preview.rowCount)} rows'),
                          Text('${number(preview.pieceCount)} pieces'),
                          Text('$importableRows importable'),
                          Text('${number(preview.flaggedRows)} flagged'),
                        ],
                      ),
                      if (hasOpenQuestion) ...[
                        const SizedBox(height: 16),
                        InfoBanner(
                          '${jsonString(openQuestion['question'], 'An import decision is still needed.')}\n'
                          '${jsonString(openQuestion['message'], 'Apply the mapping again after answering it.')}',
                          icon: Icons.help_outline,
                        ),
                      ],
                      if (flaggedRows.isNotEmpty) ...[
                        const SizedBox(height: 8),
                        ExpansionTile(
                          title: Text('Flagged rows (${flaggedRows.length} shown)'),
                          children: flaggedRows.take(20).map((row) {
                            final problem = row.problems.isEmpty
                                ? 'Review this row before optimizing.'
                                : jsonString(row.problems.first['message'], 'Review this row.');
                            return ListTile(
                              dense: true,
                              title: Text(row.barMark.isEmpty ? 'Row ${row.sourceRow}' : row.barMark),
                              subtitle: Text('${row.sheetName} · row ${row.sourceRow}\n$problem'),
                            );
                          }).toList(),
                        ),
                      ],
                      const SizedBox(height: 16),
                      DropdownButtonFormField<int>(
                        value: _selectedSheet,
                        decoration: fieldDecoration('Worksheet'),
                        items: [
                          const DropdownMenuItem<int>(value: -1, child: Text('Automatic file-wide selection')),
                          ..._sheetItems(),
                        ],
                        onChanged: _busy ? null : (value) => setState(() => _selectedSheet = value ?? -1),
                      ),
                      if (preview.notes.isNotEmpty) ...[
                        const SizedBox(height: 16),
                        ...preview.notes.take(5).map((note) => Padding(
                              padding: const EdgeInsets.only(bottom: 8),
                              child: InfoBanner(
                                '${jsonString(note['title'])}: ${jsonString(note['detail'])}',
                                icon: jsonString(note['state']) == 'check' ? Icons.help_outline : Icons.info_outline,
                              ),
                            )),
                      ],
                    ],
                  ),
                ),
                const SizedBox(height: 16),
                SectionCard(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text('Detected columns', style: Theme.of(context).textTheme.titleMedium),
                      const SizedBox(height: 8),
                      const Text(
                        'Column indexes are zero-based in the PHP API. Leave a mapping field blank to keep the reader’s detection.',
                        style: TextStyle(fontSize: 12, color: mutedInk),
                      ),
                      const SizedBox(height: 10),
                      ...preview.columns.entries.map((entry) {
                        final detail = jsonMap(entry.value);
                        return ListTile(
                          dense: true,
                          contentPadding: EdgeInsets.zero,
                          title: Text(entry.key.replaceAll('_', ' ')),
                          subtitle: Text('Column ${jsonInt(detail['column'])} · ${jsonString(detail['match'])}'),
                        );
                      }),
                    ],
                  ),
                ),
                const SizedBox(height: 16),
                SectionCard(
                  child: ExpansionTile(
                    tilePadding: EdgeInsets.zero,
                    title: const Text('Import answers & manual mapping'),
                    children: [
                      const SizedBox(height: 8),
                      ..._mappingFields.map((field) => Padding(
                            padding: const EdgeInsets.only(bottom: 10),
                            child: TextField(
                              controller: _mappingControllers[field],
                              enabled: !_busy,
                              keyboardType: TextInputType.number,
                              inputFormatters: [FilteringTextInputFormatter.digitsOnly],
                              decoration: fieldDecoration('${field.replaceAll('_', ' ')} column')
                                  .copyWith(hintText: _detectedColumn(preview, field)),
                            ),
                          )),
                      TextField(
                        controller: _gradeController,
                        enabled: !_busy,
                        decoration: fieldDecoration('Default grade (optional)', 'B500BWR'),
                      ),
                      const SizedBox(height: 12),
                      _answerDropdown<String>(
                        label: 'Length unit',
                        value: _lengthUnit ?? 'auto',
                        items: const [
                          DropdownMenuItem<String>(value: 'auto', child: Text('Infer from the file')),
                          DropdownMenuItem<String>(value: 'mm', child: Text('Millimetres')),
                          DropdownMenuItem<String>(value: 'cm', child: Text('Centimetres')),
                          DropdownMenuItem<String>(value: 'm', child: Text('Metres')),
                        ],
                        onChanged: (value) => setState(() => _lengthUnit = value == 'auto' ? null : value),
                      ),
                      const SizedBox(height: 12),
                      _answerDropdown<String>(
                        label: 'Repeated rows',
                        value: _dedupe ?? 'auto',
                        items: const [
                          DropdownMenuItem<String>(value: 'auto', child: Text('Ask me')),
                          DropdownMenuItem<String>(value: 'drop', child: Text('Import the first copy')),
                          DropdownMenuItem<String>(value: 'keep', child: Text('Keep every copy')),
                        ],
                        onChanged: (value) => setState(() => _dedupe = value == 'auto' ? null : value),
                      ),
                      const SizedBox(height: 12),
                      _answerDropdown<String>(
                        label: 'Unread schedule block',
                        value: _incomplete ?? 'auto',
                        items: const [
                          DropdownMenuItem<String>(value: 'auto', child: Text('Ask me')),
                          DropdownMenuItem<String>(value: 'include_rest', child: Text('Plan the readable rest')),
                        ],
                        onChanged: (value) => setState(() => _incomplete = value == 'auto' ? null : value),
                      ),
                      const SizedBox(height: 12),
                      TextField(
                        controller: _acceptedRowsController,
                        enabled: !_busy,
                        decoration: fieldDecoration('Accepted source rows (optional)', '2, 4, 7'),
                      ),
                      const SizedBox(height: 14),
                      OutlinedButton.icon(
                        onPressed: _busy ? null : _applyMapping,
                        icon: const Icon(Icons.refresh),
                        label: const Text('Apply and re-read'),
                      ),
                    ],
                  ),
                ),
                const SizedBox(height: 16),
                FilledButton.icon(
                  onPressed: _busy ? null : _openOptimize,
                  icon: const Icon(Icons.content_cut),
                  label: const Text('Review cutting rules & optimize'),
                ),
              ],
            ],
            if (_busy && upload != null) ...[
              const SizedBox(height: 18),
              const Center(child: CircularProgressIndicator()),
            ],
          ],
        ),
      ),
    );
  }

  List<DropdownMenuItem<int>> _sheetItems() {
    final sheets = _sheets.isNotEmpty ? _sheets : _preview?.sheets ?? const <SheetInfo>[];
    return sheets.map((sheet) => DropdownMenuItem<int>(
          value: sheet.index,
          child: Text('${sheet.name} (${sheet.rows} rows)'),
        )).toList();
  }

  String? _detectedColumn(Preview preview, String field) {
    final column = jsonMap(preview.columns[field])['column'];
    return column == null ? null : 'Detected: $column';
  }

  Widget _answerDropdown<T>({
    required String label,
    required T value,
    required List<DropdownMenuItem<T>> items,
    required ValueChanged<T?> onChanged,
  }) => DropdownButtonFormField<T>(
        value: value,
        decoration: fieldDecoration(label),
        items: items,
        onChanged: _busy ? null : onChanged,
      );
}
