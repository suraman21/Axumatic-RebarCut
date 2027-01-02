import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';

import 'api_client.dart';
import 'app_controller.dart';
import 'models.dart';
import 'optimize_page.dart';
import 'ui.dart';

class PlanPage extends StatefulWidget {
  const PlanPage({
    super.key,
    required this.controller,
    required this.planId,
    this.openEditor = false,
  });
  final AppController controller;
  final String planId;
  final bool openEditor;

  @override
  State<PlanPage> createState() => _PlanPageState();
}

class _PlanPageState extends State<PlanPage> {
  PlanDetail? _plan;
  UploadRecord? _upload;
  bool _loading = true;
  bool _exporting = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final plan = await widget.controller.api.fetchPlan(widget.planId);
      UploadRecord? upload;
      try {
        final uploads = await widget.controller.api.listUploads();
        for (final candidate in uploads) {
          // Editing uses the original upload, not a copy that happens to share
          // the same schedule. A copy cannot make an orphaned plan editable.
          if (candidate.id == plan.uploadId) {
            upload = candidate;
            break;
          }
        }
      } on ApiException {
        // The plan itself is still readable if the upload list is temporarily
        // unavailable. The plan's source flag remains the edit guard.
      }
      upload ??= UploadRecord(<String, dynamic>{
        'id': plan.uploadId,
        'filename': plan.filename,
        'source_available': plan.sourceAvailable,
      });
      if (!mounted) return;
      setState(() {
        _plan = plan;
        _upload = upload;
        _loading = false;
      });
      if (widget.openEditor && _canEdit) _edit();
    } on ApiException catch (error) {
      if (mounted) setState(() {
        _error = error.description;
        _loading = false;
      });
    } catch (_) {
      if (mounted) setState(() {
        _error = 'The saved plan could not be loaded.';
        _loading = false;
      });
    }
  }

  bool get _canEdit => _plan?.sourceAvailable == true && _upload?.sourceAvailable == true;

  Future<void> _edit() async {
    final plan = _plan;
    final upload = _upload;
    // This guard is intentionally repeated at the navigation boundary. A
    // direct edit request for a deleted-source project is read-only, not a
    // hidden way around the server-side source check.
    if (plan == null || upload == null || !_canEdit) {
      if (mounted) setState(() => _error = 'This project is read-only because its source schedule is missing.');
      return;
    }
    final result = await Navigator.of(context).push<OptimisationResult>(
      MaterialPageRoute<OptimisationResult>(
        builder: (_) => OptimizePage(
          controller: widget.controller,
          upload: upload,
          plan: plan,
          editPlanId: plan.id,
          importBody: Map<String, dynamic>.of(plan.importOptions),
        ),
      ),
    );
    if (result != null && mounted) {
      setState(() => _plan = result.plan);
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('Saved plan updated')),
      );
    }
  }

  Future<void> _export(String format) async {
    final plan = _plan;
    if (plan == null || _exporting) return;
    setState(() {
      _exporting = true;
      _error = null;
    });
    try {
      final file = await widget.controller.api.downloadExport(plan.id, format);
      final destination = await FilePicker.saveFile(
        dialogTitle: 'Save $format cutting plan',
        fileName: file.filename,
        bytes: file.bytes,
        mimeType: file.mimeType,
      );
      if (destination != null && mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text('${file.filename} saved to the selected document location')),
        );
      }
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error.description);
    } catch (_) {
      if (mounted) setState(() => _error = 'The $format file could not be saved. Choose a document location and try again.');
    } finally {
      if (mounted) setState(() => _exporting = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final plan = _plan;
    return Scaffold(
      appBar: AppBar(
        title: const Text('Saved cutting plan'),
        actions: [
          if (plan != null)
            IconButton(
              tooltip: 'Refresh plan',
              onPressed: _loading ? null : _load,
              icon: const Icon(Icons.refresh),
            ),
        ],
      ),
      body: SafeArea(
        child: _loading
            ? const Center(child: CircularProgressIndicator())
            : plan == null
                ? EmptyState(
                    icon: Icons.error_outline,
                    title: 'Plan unavailable',
                    message: _error ?? 'The saved plan could not be found.',
                    action: TextButton(onPressed: _load, child: const Text('Try again')),
                  )
                : ListView(
                    padding: const EdgeInsets.all(18),
                    children: [
                      if (_error != null) ...[ErrorBanner(_error!), const SizedBox(height: 16)],
                      SectionCard(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(plan.filename, style: Theme.of(context).textTheme.titleLarge),
                            const SizedBox(height: 10),
                            SourceBadge(plan.sourceAvailable && _upload?.sourceAvailable != false),
                            const SizedBox(height: 12),
                            Text('${number(plan.barsNeeded)} bars · ${number(plan.pieces)} pieces'),
                            Text('${decimal(plan.utilisationPct)}% utilised · ${decimal(plan.wastePct)}% waste'),
                            Text('${decimal(plan.weightKg)} kg pieces · ${decimal(plan.stockWeightKg)} kg bought'),
                            const SizedBox(height: 8),
                            Text(dateLabel(plan.displayDate), style: const TextStyle(color: mutedInk)),
                            if (!plan.sourceAvailable) ...[
                              const SizedBox(height: 12),
                              const InfoBanner(
                                'The original schedule is missing. You can read and export this saved plan, but editing is disabled.',
                                icon: Icons.visibility_off_outlined,
                              ),
                            ],
                          ],
                        ),
                      ),
                      const SizedBox(height: 16),
                      SectionCard(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text('Verification', style: Theme.of(context).textTheme.titleMedium),
                            const SizedBox(height: 10),
                            ..._verificationRows(plan),
                            if (jsonInt(plan.coverage['blocks_unread']) > 0)
                              const Padding(
                                padding: EdgeInsets.only(top: 10),
                                child: InfoBanner(
                                  'This plan covers only the readable rows. Review the unread block before using it for cutting.',
                                  icon: Icons.warning_amber_outlined,
                                ),
                              ),
                          ],
                        ),
                      ),
                      const SizedBox(height: 16),
                      Row(
                        children: [
                          Expanded(
                            child: FilledButton.icon(
                              onPressed: _exporting ? null : () => _export('pdf'),
                              icon: const Icon(Icons.picture_as_pdf_outlined),
                              label: Text(_exporting ? 'Preparing…' : 'Export PDF'),
                            ),
                          ),
                          const SizedBox(width: 12),
                          Expanded(
                            child: OutlinedButton.icon(
                              onPressed: _exporting ? null : () => _export('xlsx'),
                              icon: const Icon(Icons.table_view_outlined),
                              label: const Text('Export XLSX'),
                            ),
                          ),
                        ],
                      ),
                      const SizedBox(height: 12),
                      FilledButton.icon(
                        onPressed: _canEdit ? _edit : null,
                        icon: const Icon(Icons.edit_outlined),
                        label: const Text('Edit and re-optimize'),
                      ),
                      if (!_canEdit)
                        const Padding(
                          padding: EdgeInsets.only(top: 10),
                          child: Text(
                            'Editing is unavailable while the source schedule is missing.',
                            style: TextStyle(color: mutedInk, fontSize: 12),
                          ),
                        ),
                      const SizedBox(height: 22),
                      Text('Cutting list by diameter', style: Theme.of(context).textTheme.titleMedium),
                      const SizedBox(height: 10),
                      ...plan.groups.map((group) => Padding(
                            padding: const EdgeInsets.only(bottom: 10),
                            child: SectionCard(
                              padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 4),
                              child: ExpansionTile(
                                title: Text('Ø${group.diameter} mm · ${group.grade.isEmpty ? 'grade not given' : group.grade}'),
                                subtitle: Text(
                                  '${number(group.barsNeeded)} bars · ${number(group.pieces)} pieces · ${decimal(group.utilisationPct)}% used',
                                ),
                                children: group.bars.map((bar) => ListTile(
                                      dense: true,
                                      contentPadding: const EdgeInsets.symmetric(horizontal: 8),
                                      title: Text('Cuts: ${bar.piecesMm.map(number).join(' + ')} mm'),
                                      subtitle: Text(
                                        'Remainder ${number(bar.remainderMm)} mm · ${bar.reusable ? 'reusable offcut' : 'offcut'} · ${decimal(bar.utilisationPct)}% used',
                                      ),
                                    )).toList(),
                              ),
                            ),
                          )),
                      if (plan.groups.isEmpty)
                        const InfoBanner('No bar groups were returned for this plan.'),
                    ],
                  ),
      ),
    );
  }

  List<Widget> _verificationRows(PlanDetail plan) {
    final verification = jsonMap(plan.json['verification']);
    return [
      _verificationRow('Calculation', jsonString(verification['calculation'], 'not reported')),
      _verificationRow('Optimization', jsonString(verification['optimisation'], 'not reported')),
      _verificationRow('Engineering input', jsonString(verification['engineering_input'], 'not checked')),
    ];
  }

  Widget _verificationRow(String label, String value) => Padding(
        padding: const EdgeInsets.only(bottom: 6),
        child: Row(
          children: [
            Expanded(child: Text(label)),
            Text(value.replaceAll('_', ' '), style: const TextStyle(fontWeight: FontWeight.w600)),
          ],
        ),
      );
}
