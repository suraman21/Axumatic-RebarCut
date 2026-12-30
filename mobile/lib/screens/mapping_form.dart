import 'package:flutter/material.dart';

import '../api/api_client.dart';
import '../api/models.dart';
import '../api/request.dart';
import '../widgets/common.dart';

/// Keeps the form decoration without relying on the deprecated
/// DropdownButtonFormField.value parameter. `initialValue` is not available on
/// the minimum supported Flutter version, while DropdownButton.value remains
/// supported there and in current Flutter releases.
class _MappingDropdown<T> extends StatelessWidget {
  const _MappingDropdown({
    super.key,
    required this.value,
    required this.items,
    required this.onChanged,
    required this.decoration,
  });

  final T? value;
  final List<DropdownMenuItem<T>> items;
  final ValueChanged<T?>? onChanged;
  final InputDecoration decoration;

  @override
  Widget build(BuildContext context) {
    return InputDecorator(
      decoration: decoration,
      child: DropdownButton<T>(
        value: value,
        items: items,
        onChanged: onChanged,
        isDense: true,
        isExpanded: true,
        underline: const SizedBox.shrink(),
      ),
    );
  }
}

class MappingField {
  const MappingField(this.key, this.label, {this.required = false});

  final String key;
  final String label;
  final bool required;
}

const mappingFields = <MappingField>[
  MappingField('member_ref', 'Member / footing id'),
  MappingField('bar_mark', 'Bar mark'),
  MappingField('diameter_mm', 'Diameter', required: true),
  MappingField('length_mm', 'Cutting length', required: true),
  MappingField('quantity', 'Quantity', required: true),
  MappingField('spacing_mm', 'Spacing'),
  MappingField('grade', 'Grade'),
  MappingField('notes', 'Notes / direction'),
];

/// Advanced mapping is a re-read of the already stored upload. It never runs a
/// parser or changes a cutting length on the phone.
class MappingForm extends StatefulWidget {
  const MappingForm({
    super.key,
    required this.api,
    required this.upload,
    required this.preview,
    required this.onPreviewed,
  });

  final ApiClient api;
  final UploadRecord upload;
  final PreviewData preview;
  final ValueChanged<PreviewResult> onPreviewed;

  @override
  State<MappingForm> createState() => _MappingFormState();
}

class _MappingFormState extends State<MappingForm> {
  late Map<String, int> _mapping;
  late Map<String, int> _initialMapping;
  late int _selectedSheet;
  late bool _sheetExplicit;
  late String _unit;
  late String _initialUnit;
  late TextEditingController _grade;
  bool _mappingAnswered = false;
  bool _unitAnswered = false;
  bool _busy = false;
  ApiException? _error;

  @override
  void initState() {
    super.initState();
    _grade = TextEditingController();
    _resetFromPreview();
  }

  @override
  void didUpdateWidget(covariant MappingForm oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.upload.id != widget.upload.id ||
        oldWidget.preview.json != widget.preview.json) {
      _grade.dispose();
      _grade = TextEditingController();
      _resetFromPreview();
    }
  }

  void _resetFromPreview() {
    final columns = jsonObject(widget.preview.json['columns']);
    final answers = widget.preview.answers;
    final answerMapping = answers == null
        ? <String, dynamic>{}
        : jsonObject(answers['mapping']);
    _mapping = <String, int>{};
    for (final field in mappingFields) {
      final detected = columns[field.key];
      final detectedIndex = detected is Map && detected['match'] != 'assumed'
          ? jsonNullableInt(detected['column'])
          : null;
      final answerIndex = jsonNullableInt(answerMapping[field.key]);
      final index = answerIndex ?? detectedIndex;
      if (index != null) _mapping[field.key] = index;
    }

    _initialMapping = Map<String, int>.unmodifiable(_mapping);

    final sheet = widget.preview.sheet;
    _selectedSheet = sheet['auto_selected'] == true
        ? -1
        : jsonInt(sheet['index'], -1);
    _sheetExplicit = sheet['auto_selected'] == false && _selectedSheet >= 0;

    final answerUnit = answers == null
        ? ''
        : jsonString(answers['length_unit']);
    final units = jsonObject(widget.preview.json['units']);
    final inferredUnit = jsonString(units['unit'], jsonString(units['length'], 'mm'));
    _unit = answerUnit.isNotEmpty ? answerUnit : inferredUnit;
    if (!const ['mm', 'cm', 'm'].contains(_unit)) _unit = 'mm';
    _initialUnit = _unit;
    _mappingAnswered = false;
    _unitAnswered = false;
  }

  @override
  void dispose() {
    _grade.dispose();
    super.dispose();
  }

  List<String> get _headers {
    final headers = widget.preview.columnHeaders;
    if (headers.isNotEmpty) return headers;
    var largest = -1;
    for (final index in _mapping.values) {
      if (index > largest) largest = index;
    }
    return List<String>.generate(
      largest + 1,
      (index) => 'Column ${columnLetter(index)}',
      growable: false,
    );
  }

  List<JsonObject> get _sheets {
    final sheets = jsonList(widget.preview.sheet['sheets'])
        .map(jsonObject)
        .toList(growable: false);
    if (sheets.isNotEmpty) return sheets;
    final index = jsonNullableInt(widget.preview.sheet['index']);
    if (index == null) return const [];
    return [
      {
        'index': index,
        'name': jsonString(widget.preview.sheet['name'], 'Sheet ${index + 1}'),
      },
    ];
  }

  List<MappingField> get _missingRequired => mappingFields
      .where((field) => field.required && !_mapping.containsKey(field.key))
      .toList(growable: false);

  Future<void> _apply() async {
    if (_busy || _missingRequired.isNotEmpty) return;
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final body = buildMappingPreviewRequest(
        preview: widget.preview,
        sheetIndex: _selectedSheet,
        sheetExplicit: _sheetExplicit,
        mapping: _mapping,
        initialMapping: _initialMapping,
        unit: _unit,
        initialUnit: _initialUnit,
        defaultGrade: _grade.text,
        mappingAnswered: _mappingAnswered,
        unitAnswered: _unitAnswered,
      );
      final result = await widget.api.previewSchedule(widget.upload.id, body);
      if (mounted) widget.onPreviewed(result);
    } on ApiException catch (error) {
      if (mounted) setState(() => _error = error);
    } catch (_) {
      if (mounted) {
        setState(() {
          _error = const ApiException(
            code: 'E9000',
            message: 'The mapping could not be applied. Try again.',
          );
        });
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final headers = _headers;
    final sheets = _sheets;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(
          'Choose the columns to re-read. Required: diameter, cutting length '
          'and quantity. Applying sends the choices to the server.',
        ),
        const SizedBox(height: 12),
        _MappingDropdown<int>(
          decoration: const InputDecoration(labelText: 'Worksheet scope'),
          value: _selectedSheet,
          items: [
            const DropdownMenuItem<int>(
              value: -1,
              child: Text('Automatic / all sheets'),
            ),
            for (final sheet in sheets)
              DropdownMenuItem<int>(
                value: jsonInt(sheet['index']),
                child: Text(
                  'Sheet ${jsonInt(sheet['index']) + 1}: '
                  '${jsonString(sheet['name'], 'unnamed')}',
                ),
              ),
          ],
          onChanged: _busy
              ? null
              : (int? value) {
                  setState(() {
                    _selectedSheet = value ?? -1;
                    _sheetExplicit = value != null && value >= 0;
                  });
                },
        ),
        const SizedBox(height: 12),
        for (final field in mappingFields)
          Padding(
            padding: const EdgeInsets.only(bottom: 10),
            child: _MappingDropdown<int>(
              decoration: InputDecoration(
                labelText: '${field.label}${field.required ? ' *' : ''}',
              ),
              value: _mapping[field.key] ?? -1,
              items: [
                const DropdownMenuItem<int>(
                  value: -1,
                  child: Text('Not in this sheet'),
                ),
                for (var index = 0; index < headers.length; index++)
                  DropdownMenuItem<int>(
                    value: index,
                    child: Text(
                      '${columnLetter(index)} · ${headers[index]}',
                      overflow: TextOverflow.ellipsis,
                    ),
                  ),
              ],
              onChanged: _busy
                  ? null
                  : (int? value) {
                      setState(() {
                        _mappingAnswered = true;
                        if (value == null || value < 0) {
                          _mapping.remove(field.key);
                        } else {
                          _mapping[field.key] = value;
                        }
                      });
                    },
            ),
          ),
        TextFormField(
          controller: _grade,
          enabled: !_busy,
          decoration: const InputDecoration(
            labelText: 'Default grade (optional)',
            hintText: 'Used only where the grade cell is empty',
          ),
        ),
        const SizedBox(height: 12),
        _MappingDropdown<String>(
          decoration: const InputDecoration(labelText: 'Lengths are in'),
          value: _unit,
          items: const [
            DropdownMenuItem<String>(value: 'mm', child: Text('Millimetres')),
            DropdownMenuItem<String>(value: 'cm', child: Text('Centimetres')),
            DropdownMenuItem<String>(value: 'm', child: Text('Metres')),
          ],
          onChanged: _busy
              ? null
              : (String? value) {
                  if (value != null) {
                    setState(() {
                      _unitAnswered = true;
                      _unit = value;
                    });
                  }
                },
        ),
        if (_missingRequired.isNotEmpty) ...[
          const SizedBox(height: 12),
          MessageBanner(
            tone: MessageTone.warning,
            message: 'Still needed: ${_missingRequired.map((field) => field.label).join(', ')}.',
          ),
        ],
        if (_error != null) ...[
          const SizedBox(height: 12),
          ErrorBanner(error: _error!),
        ],
        const SizedBox(height: 12),
        FilledButton.icon(
          onPressed: _busy || _missingRequired.isNotEmpty ? null : _apply,
          icon: _busy
              ? const SizedBox(
                  width: 18,
                  height: 18,
                  child: CircularProgressIndicator(strokeWidth: 2),
                )
              : const Icon(Icons.refresh),
          label: Text(_busy ? 'Re-reading…' : 'Apply mapping'),
        ),
      ],
    );
  }
}
