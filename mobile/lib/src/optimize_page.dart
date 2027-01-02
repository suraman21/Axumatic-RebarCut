import 'package:flutter/material.dart';

import 'api_client.dart';
import 'app_controller.dart';
import 'models.dart';
import 'ui.dart';

class StockComparison {
  const StockComparison(this.stockLenMm, this.plan);
  final int stockLenMm;
  final PlanDetail plan;
}

/// Shared by a new import and an in-place edit of a saved plan. Temporary
/// comparisons always send save_plan=false; only an explicit save writes a plan.
class OptimizePage extends StatefulWidget {
  const OptimizePage({
    super.key,
    required this.controller,
    required this.upload,
    required this.importBody,
    this.plan,
    this.editPlanId,
  });

  final AppController controller;
  final UploadRecord upload;
  final Map<String, dynamic> importBody;
  final PlanDetail? plan;
  final String? editPlanId;

  @override
  State<OptimizePage> createState() => _OptimizePageState();
}

class _OptimizePageState extends State<OptimizePage> {
  late final TextEditingController _stock;
  late final TextEditingController _kerf;
  late final TextEditingController _trim;
  late final TextEditingController _offcut;
  late final TextEditingController _lengths;
  final List<StockComparison> _comparisons = [];
  int? _selectedComparison;
  OptimisationResult? _result;
  bool _busy = false;
  String? _error;

  bool get _editing => widget.editPlanId != null;
  bool get _readOnly => !widget.upload.sourceAvailable || widget.plan?.sourceAvailable == false;

  @override
  void initState() {
    super.initState();
    final params = widget.plan?.params ?? <String, dynamic>{};
    _stock = TextEditingController(
      text: jsonInt(params['stock_len_mm'] ?? widget.plan?.stockLenMm, 12000).toString(),
    );
    _kerf = TextEditingController(text: jsonInt(params['kerf_mm'], 5).toString());
    _trim = TextEditingController(text: jsonInt(params['trim_mm'], 20).toString());
    _offcut = TextEditingController(
      text: jsonInt(params['min_reusable_offcut_mm'], 1000).toString(),
    );
    _lengths = TextEditingController(text: '12000, 15000');
  }

  @override
  void dispose() {
    _stock.dispose();
    _kerf.dispose();
    _trim.dispose();
    _offcut.dispose();
    _lengths.dispose();
    super.dispose();
  }

  RunOptions _options(int stock, bool savePlan) {
    final body = widget.importBody;
    return RunOptions(
      uploadId: widget.upload.id,
      sheetIndex: body['sheet_index'] is num ? (body['sheet_index'] as num).toInt() : null,
      mapping: jsonMap(body['mapping']).map((key, value) => MapEntry(key, jsonInt(value))),
      defaultGrade: jsonString(body['default_grade']),
      lengthUnit: body['length_unit'] as String?,
      dedupe: body['dedupe'] as String?,
      incomplete: body['incomplete'] as String?,
      acceptSourceRows: body.containsKey('accept_source_rows')
          ? jsonList(body['accept_source_rows']).map((item) => jsonInt(item)).toList()
          : null,
      stockLenMm: stock,
      kerfMm: int.tryParse(_kerf.text) ?? 5,
      trimMm: int.tryParse(_trim.text) ?? 20,
      minReusableOffcutMm: int.tryParse(_offcut.text) ?? 1000,
      savePlan: savePlan,
    );
  }

  List<int> _comparisonLengths() {
    final values = _lengths.text
        .split(RegExp(r'[,\s]+'))
        .where((item) => item.isNotEmpty)
        .map(int.tryParse)
        .whereType<int>()
        .where((value) => value >= 1000 && value <= 30000)
        .toSet()
        .toList()
      ..sort();
    return values.take(6).toList();
  }

  String? _validate() {
    final stock = int.tryParse(_stock.text);
    if (stock == null || stock < 1000 || stock > 30000) {
      return 'Stock length must be between 1,000 and 30,000 mm.';
    }
    final settings = <MapEntry<String, String>>[
      MapEntry('Kerf', _kerf.text),
      MapEntry('End trim', _trim.text),
      MapEntry('Minimum reusable offcut', _offcut.text),
    ];
    for (final setting in settings) {
      final value = int.tryParse(setting.value);
      if (value == null || value < 0) {
        return '${setting.key} must be a non-negative whole number.';
      }
    }
    return null;
  }

  Future<void> _save({int? stock}) async {
    if (_readOnly) return;
    final validation = _validate();
    if (validation != null) {
      setState(() => _error = validation);
      return;
    }
    final selectedStock = stock ?? int.tryParse(_stock.text) ?? 12000;
    setState(() {
      _busy = true;
      _error = null;
      _result = null;
    });
    try {
      final result = _editing
          ? await widget.controller.api.updatePlan(
              widget.editPlanId!,
              _options(selectedStock, true),
            )
          : await widget.controller.api.optimise(_options(selectedStock, true));
      if (mounted) setState(() => _result = result);
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error.description);
    } catch (_) {
      if (mounted) setState(() => _error = 'The optimization could not be completed. Try again.');
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _compare() async {
    if (_readOnly || _editing) return;
    final lengths = _comparisonLengths();
    if (lengths.isEmpty) {
      setState(() => _error = 'Enter at least one valid stock length between 1,000 and 30,000 mm.');
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
      _result = null;
      _comparisons.clear();
    });
    try {
      final comparisons = <StockComparison>[];
      for (final length in lengths) {
        final result = await widget.controller.api.optimise(_options(length, false));
        comparisons.add(StockComparison(length, result.plan));
      }
      if (mounted) setState(() {
        _comparisons.addAll(comparisons);
        _selectedComparison = comparisons.isEmpty ? null : comparisons.first.stockLenMm;
      });
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error.description);
    } catch (_) {
      if (mounted) setState(() => _error = 'The comparison could not be completed. Try again.');
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final validation = _validate();
    return Scaffold(
      appBar: AppBar(title: Text(_editing ? 'Edit saved plan' : 'Optimize schedule')),
      body: SafeArea(
        child: ListView(
          padding: const EdgeInsets.all(18),
          children: [
            SectionCard(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(widget.upload.filename, style: Theme.of(context).textTheme.titleLarge),
                  const SizedBox(height: 10),
                  SourceBadge(!_readOnly),
                  if (_readOnly) ...[
                    const SizedBox(height: 12),
                    const InfoBanner(
                      'The source schedule is missing. This plan is readable and exportable, but editing and optimization are disabled.',
                      icon: Icons.visibility_off_outlined,
                    ),
                  ],
                ],
              ),
            ),
            const SizedBox(height: 16),
            if (_error != null) ...[ErrorBanner(_error!), const SizedBox(height: 16)],
            SectionCard(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text('Cutting rules', style: Theme.of(context).textTheme.titleMedium),
                  const SizedBox(height: 14),
                  TextField(
                    controller: _stock,
                    enabled: !_readOnly && !_busy,
                    keyboardType: TextInputType.number,
                    decoration: fieldDecoration('Stock length (mm)', '12000'),
                  ),
                  const SizedBox(height: 12),
                  Row(
                    children: [
                      Expanded(
                        child: TextField(
                          controller: _kerf,
                          enabled: !_readOnly && !_busy,
                          keyboardType: TextInputType.number,
                          decoration: fieldDecoration('Kerf (mm)'),
                        ),
                      ),
                      const SizedBox(width: 12),
                      Expanded(
                        child: TextField(
                          controller: _trim,
                          enabled: !_readOnly && !_busy,
                          keyboardType: TextInputType.number,
                          decoration: fieldDecoration('End trim (mm)'),
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 12),
                  TextField(
                    controller: _offcut,
                    enabled: !_readOnly && !_busy,
                    keyboardType: TextInputType.number,
                    decoration: fieldDecoration('Minimum reusable offcut (mm)', '1000'),
                  ),
                  if (validation != null && _error == null)
                    Padding(
                      padding: const EdgeInsets.only(top: 10),
                      child: Text(validation, style: const TextStyle(color: warningInk, fontSize: 12)),
                    ),
                ],
              ),
            ),
            if (!_editing && !_readOnly) ...[
              const SizedBox(height: 16),
              SectionCard(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text('Temporary stock-length comparison', style: Theme.of(context).textTheme.titleMedium),
                    const SizedBox(height: 6),
                    const Text(
                      'These runs are not saved to project history. Choose a result only when you want to save it.',
                      style: TextStyle(color: mutedInk),
                    ),
                    const SizedBox(height: 12),
                    TextField(
                      controller: _lengths,
                      enabled: !_busy,
                      decoration: fieldDecoration('Stock lengths (mm)', '12000, 15000'),
                    ),
                    const SizedBox(height: 12),
                    OutlinedButton.icon(
                      onPressed: _busy ? null : _compare,
                      icon: const Icon(Icons.compare_arrows),
                      label: const Text('Compare without saving'),
                    ),
                  ],
                ),
              ),
            ],
            if (_comparisons.isNotEmpty) ...[
              const SizedBox(height: 16),
              SectionCard(
                child: Column(
                  children: _comparisons.map((comparison) => RadioListTile<int>(
                        value: comparison.stockLenMm,
                        groupValue: _selectedComparison,
                        onChanged: _busy
                            ? null
                            : (value) => setState(() => _selectedComparison = value),
                        title: Text('${number(comparison.stockLenMm)} mm stock'),
                        subtitle: Text(
                          '${number(comparison.plan.barsNeeded)} bars · ${decimal(comparison.plan.utilisationPct)}% used',
                        ),
                      )).toList(),
                ),
              ),
              const SizedBox(height: 12),
              FilledButton.icon(
                onPressed: _busy || _selectedComparison == null
                    ? null
                    : () => _save(stock: _selectedComparison),
                icon: const Icon(Icons.save_outlined),
                label: const Text('Save selected comparison'),
              ),
            ],
            const SizedBox(height: 16),
            FilledButton.icon(
              onPressed: _readOnly || _busy ? null : () => _save(),
              icon: const Icon(Icons.content_cut),
              label: Text(_busy ? 'Working…' : _editing ? 'Save changes' : 'Optimize and save'),
            ),
            if (_result != null) ...[
              const SizedBox(height: 18),
              SectionCard(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(
                      children: [
                        const Icon(Icons.check_circle, color: brandGreen),
                        const SizedBox(width: 8),
                        Expanded(
                          child: Text(
                            _result!.reused ? 'Existing matching plan returned' : 'Plan saved',
                            style: Theme.of(context).textTheme.titleMedium,
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: 12),
                    Text('${number(_result!.plan.barsNeeded)} bars · ${number(_result!.plan.pieces)} pieces'),
                    Text(
                      '${decimal(_result!.plan.utilisationPct)}% utilised · ${metres(_result!.plan.reusableOffcutMm)} reusable offcut',
                    ),
                    const SizedBox(height: 12),
                    FilledButton.icon(
                      onPressed: () => Navigator.of(context).pop(_result),
                      icon: const Icon(Icons.visibility_outlined),
                      label: const Text('View saved plan'),
                    ),
                  ],
                ),
              ),
            ],
          ],
        ),
      ),
    );
  }
}
