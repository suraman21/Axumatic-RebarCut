import 'package:flutter/material.dart';

import 'api_client.dart';
import 'app_controller.dart';
import 'import_page.dart';
import 'models.dart';
import 'plan_page.dart';
import 'settings_page.dart';
import 'ui.dart';

class WorkspaceItem {
  const WorkspaceItem({required this.key, this.upload, this.plan});
  final String key;
  final UploadRecord? upload;
  final PlanSummary? plan;

  bool get sourceAvailable => plan?.sourceAvailable ?? upload?.sourceAvailable ?? false;
  String get title => plan?.filename ?? upload?.filename ?? 'Saved project';
  String get date => plan?.displayDate ?? upload?.uploadedAt ?? '';
  String get subtitle {
    final plan = this.plan;
    final upload = this.upload;
    if (plan != null) {
      return '${number(plan.barsNeeded)} bars · ${number(plan.pieces)} pieces · ${decimal(plan.utilisationPct)}% used';
    }
    final pieces = upload?.stats['pieces'];
    return pieces == null ? 'Imported schedule · not optimized' : '${jsonInt(pieces)} pieces · not optimized';
  }
}

class WorkspacePage extends StatefulWidget {
  const WorkspacePage({super.key, required this.controller});
  final AppController controller;

  @override
  State<WorkspacePage> createState() => _WorkspacePageState();
}

class _WorkspacePageState extends State<WorkspacePage> {
  List<UploadRecord> _uploads = const [];
  List<PlanSummary> _plans = const [];
  bool _loading = true;
  String? _error;
  String _query = '';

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
      final results = await Future.wait([
        widget.controller.api.listUploads(),
        widget.controller.api.listPlans(),
      ]);
      if (!mounted) return;
      setState(() {
        _uploads = results[0] as List<UploadRecord>;
        _plans = results[1] as List<PlanSummary>;
        _loading = false;
      });
    } on ApiException catch (error) {
      if (mounted) setState(() {
        _error = error.description;
        _loading = false;
      });
    } catch (_) {
      if (mounted) setState(() {
        _error = 'The saved-project workspace could not be loaded.';
        _loading = false;
      });
    }
  }

  List<WorkspaceItem> get _items {
    final plannedUploads = <String>{};
    for (final plan in _plans) {
      plannedUploads.add(plan.uploadId);
    }
    final items = _plans.map((plan) => WorkspaceItem(key: 'plan-${plan.id}', plan: plan)).toList();
    for (final upload in _uploads) {
      final ids = <String>{upload.id, ...upload.copyIds};
      if (ids.any(plannedUploads.contains)) continue;
      items.add(WorkspaceItem(key: 'upload-${upload.id}', upload: upload));
    }
    items.sort((a, b) => b.date.compareTo(a.date));
    if (_query.trim().isEmpty) return items;
    final query = _query.toLowerCase();
    return items.where((item) => item.title.toLowerCase().contains(query)).toList();
  }

  Future<void> _open(WorkspaceItem item) async {
    final plan = item.plan;
    final upload = item.upload;
    if (plan != null) {
      await Navigator.of(context).push(MaterialPageRoute(
        builder: (_) => PlanPage(controller: widget.controller, planId: plan.id),
      ));
    } else if (upload != null) {
      await Navigator.of(context).push(MaterialPageRoute(
        builder: (_) => UploadDraftPage(controller: widget.controller, upload: upload),
      ));
    }
    if (mounted) await _load();
  }

  Future<void> _import() async {
    await Navigator.of(context).push(MaterialPageRoute(
      builder: (_) => ImportPage(controller: widget.controller),
    ));
    if (mounted) await _load();
  }

  @override
  Widget build(BuildContext context) {
    final items = _items;
    return Scaffold(
      appBar: AppBar(
        title: const Text('Saved projects'),
        actions: [
          IconButton(
            tooltip: 'Refresh workspace',
            onPressed: _loading ? null : _load,
            icon: const Icon(Icons.refresh),
          ),
          IconButton(
            tooltip: 'Device and privacy settings',
            onPressed: () => Navigator.of(context).push(MaterialPageRoute(
              builder: (_) => SettingsPage(controller: widget.controller),
            )),
            icon: const Icon(Icons.settings_outlined),
          ),
        ],
      ),
      floatingActionButton: FloatingActionButton.extended(
        onPressed: _import,
        icon: const Icon(Icons.upload_file),
        label: const Text('Import schedule'),
      ),
      body: SafeArea(
        child: RefreshIndicator(
          onRefresh: _load,
          child: ListView(
            physics: const AlwaysScrollableScrollPhysics(),
            padding: const EdgeInsets.fromLTRB(16, 16, 16, 92),
            children: [
              SectionCard(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text('Your shared PHP workspace', style: Theme.of(context).textTheme.titleLarge),
                    const SizedBox(height: 6),
                    Text(
                      '${_plans.length} saved plan${_plans.length == 1 ? '' : 's'} · ${_uploads.length} schedule${_uploads.length == 1 ? '' : 's'}',
                      style: const TextStyle(color: mutedInk),
                    ),
                    const SizedBox(height: 14),
                    TextField(
                      decoration: fieldDecoration('Search schedules', 'Filename').copyWith(
                        prefixIcon: const Icon(Icons.search),
                      ),
                      onChanged: (value) => setState(() => _query = value),
                    ),
                  ],
                ),
              ),
              const SizedBox(height: 16),
              if (_error != null) ...[ErrorBanner(_error!, onRetry: _load), const SizedBox(height: 16)],
              if (_loading)
                const SizedBox(height: 180, child: Center(child: CircularProgressIndicator()))
              else if (items.isEmpty && _error == null)
                EmptyState(
                  icon: Icons.folder_open_outlined,
                  title: _query.isEmpty ? 'No saved projects yet' : 'No matching projects',
                  message: _query.isEmpty
                      ? 'Import a Bar Bending Schedule to begin. The same workspace is available on the web.'
                      : 'Try another filename or clear the search.',
                  action: _query.isEmpty
                      ? FilledButton.icon(onPressed: _import, icon: const Icon(Icons.upload_file), label: const Text('Import schedule'))
                      : TextButton(onPressed: () => setState(() => _query = ''), child: const Text('Clear search')),
                )
              else
                ...items.map((item) => Padding(
                      padding: const EdgeInsets.only(bottom: 10),
                      child: SectionCard(
                        padding: EdgeInsets.zero,
                        child: ListTile(
                          contentPadding: const EdgeInsets.symmetric(horizontal: 16, vertical: 10),
                          leading: CircleAvatar(
                            backgroundColor: brandPale,
                            child: Icon(item.plan == null ? Icons.table_view_outlined : Icons.content_cut, color: brandGreen),
                          ),
                          title: Text(item.title, maxLines: 2, overflow: TextOverflow.ellipsis),
                          subtitle: Padding(
                            padding: const EdgeInsets.only(top: 6),
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(item.subtitle),
                                const SizedBox(height: 4),
                                Text(dateLabel(item.date), style: const TextStyle(fontSize: 12, color: mutedInk)),
                                const SizedBox(height: 6),
                                SourceBadge(item.sourceAvailable),
                              ],
                            ),
                          ),
                          isThreeLine: true,
                          trailing: const Icon(Icons.chevron_right),
                          onTap: () => _open(item),
                        ),
                      ),
                    )),
            ],
          ),
        ),
      ),
    );
  }
}

/// An uploaded schedule with no saved plan remains visible. If its source bytes
/// were deleted, this page is intentionally read-only; it cannot be edited or
/// optimized through a direct route either.
class UploadDraftPage extends StatelessWidget {
  const UploadDraftPage({super.key, required this.controller, required this.upload});
  final AppController controller;
  final UploadRecord upload;

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: const Text('Imported schedule')),
        body: SafeArea(
          child: ListView(
            padding: const EdgeInsets.all(18),
            children: [
              SectionCard(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(upload.filename, style: Theme.of(context).textTheme.titleLarge),
                    const SizedBox(height: 12),
                    SourceBadge(upload.sourceAvailable),
                    const SizedBox(height: 12),
                    Text('Imported ${dateLabel(upload.uploadedAt)}'),
                    Text('${bytes(upload.bytes)} · ${jsonInt(upload.stats['pieces'])} pieces'),
                    if (upload.copies > 1) Text('Same file imported ${upload.copies} times'),
                  ],
                ),
              ),
              const SizedBox(height: 16),
              if (!upload.sourceAvailable)
                const InfoBanner(
                  'The original schedule file is missing. This record remains readable, but preview, optimization, and editing are disabled until the schedule is imported again.',
                  icon: Icons.visibility_off_outlined,
                )
              else
                FilledButton.icon(
                  onPressed: () => Navigator.of(context).push(MaterialPageRoute(
                    builder: (_) => ImportPage(controller: controller, initialUploadId: upload.id),
                  )),
                  icon: const Icon(Icons.rate_review_outlined),
                  label: const Text('Review and optimize'),
                ),
            ],
          ),
        ),
      );
}
