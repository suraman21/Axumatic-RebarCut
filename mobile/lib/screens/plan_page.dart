import 'package:flutter/material.dart';

import '../api/models.dart';
import '../widgets/common.dart';

class PlanPage extends StatefulWidget {
  const PlanPage({super.key, required this.plan});

  final Plan plan;

  @override
  State<PlanPage> createState() => _PlanPageState();
}

class _PlanPageState extends State<PlanPage> {
  static const int pageSize = 20;
  final Map<int, int> _visibleBars = <int, int>{};

  @override
  Widget build(BuildContext context) {
    final plan = widget.plan;
    final verification = plan.verification;
    final coverage = plan.coverage;
    final unread = jsonInt(coverage['blocks_unread']);
    final flagged = jsonInt(coverage['flagged_rows']);
    final totalsMismatch = coverage['totals_agree'] == false;
    final totalsExpected = jsonObject(coverage['totals_expected']);

    return Scaffold(
      appBar: AppBar(title: const Text('Cutting plan')),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Text(
            plan.filename,
            style: Theme.of(context).textTheme.headlineSmall,
          ),
          const SizedBox(height: 8),
          Text(plan.createdAt),
          const SizedBox(height: 16),
          if (plan.answer.isNotEmpty) ...[
            Card(
              color: Theme.of(context).colorScheme.primaryContainer,
              child: Padding(
                padding: const EdgeInsets.all(16),
                child: Text(
                  plan.answer,
                  style: Theme.of(context).textTheme.titleLarge,
                ),
              ),
            ),
            const SizedBox(height: 16),
          ],
          Wrap(
            spacing: 12,
            runSpacing: 12,
            children: [
              _Kpi(label: 'Stock bars', value: formatInteger(plan.barsNeeded)),
              _Kpi(label: 'Pieces', value: formatInteger(plan.pieces)),
              _Kpi(label: 'Stock used', value: formatPercent(plan.utilisationPct)),
              _Kpi(label: 'Waste', value: formatPercent(plan.wastePct)),
            ],
          ),
          const SizedBox(height: 16),
          Card(
            child: Padding(
              padding: const EdgeInsets.all(16),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text('Verification', style: Theme.of(context).textTheme.titleMedium),
                  const SizedBox(height: 8),
                  _VerificationRow(
                    label: 'Calculation',
                    value: jsonString(verification['calculation'], 'not reported'),
                  ),
                  _VerificationRow(
                    label: 'Optimisation',
                    value: plan.optimalityLabel,
                  ),
                  _VerificationRow(
                    label: 'Engineering input',
                    value: jsonString(
                      verification['engineering_input'],
                      'not_checked',
                    ),
                  ),
                  if (verification['optimisation'] != null &&
                      verification['optimisation'] != 'proven')
                    const Padding(
                      padding: EdgeInsets.only(top: 8),
                      child: Text(
                        'A gap or heuristic result is not a claim of proven optimality.',
                      ),
                    ),
                ],
              ),
            ),
          ),
          if (unread > 0 || flagged > 0) ...[
            const SizedBox(height: 12),
            MessageBanner(
              tone: MessageTone.warning,
              message: 'This plan covers only the rows the importer accepted. '
                  '$unread unread block(s), $flagged flagged row(s). '
                  'Check the source schedule before using it.',
            ),
          ],
          if (totalsMismatch) ...[
            const SizedBox(height: 12),
            MessageBanner(
              tone: MessageTone.warning,
              message: totalsExpected.isEmpty
                  ? 'Partial schedule: the sheet’s own totals do not match the '
                      'rows that were read. Check the workbook before ordering steel.'
                  : 'Partial schedule: ${jsonString(totalsExpected['label'], 'the sheet total')} '
                      'says ${formatInteger(jsonDouble(totalsExpected['value']))}, but '
                      '${formatInteger(jsonDouble(totalsExpected['read']))} could be read '
                      'from the imported rows. Optimality applies to this plan only; '
                      'check the workbook before ordering steel.',
            ),
          ],
          const SizedBox(height: 16),
          Text(
            'Groups and cutting list',
            style: Theme.of(context).textTheme.titleLarge,
          ),
          const SizedBox(height: 8),
          if (plan.groups.isEmpty)
            const Text('The server returned no group details for this plan.')
          else
            for (var groupIndex = 0;
                groupIndex < plan.groups.length;
                groupIndex++)
              _GroupCard(
                group: plan.groups[groupIndex],
                visibleBars: _visibleBars[groupIndex] ?? pageSize,
                onShowMore: () {
                  setState(() {
                    _visibleBars[groupIndex] =
                        (_visibleBars[groupIndex] ?? pageSize) + pageSize;
                  });
                },
              ),
          const SizedBox(height: 24),
          const OnlineNotice(),
        ],
      ),
    );
  }
}

class _Kpi extends StatelessWidget {
  const _Kpi({required this.label, required this.value});

  final String label;
  final String value;

  @override
  Widget build(BuildContext context) {
    return SizedBox(
      width: 140,
      child: Card(
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(label, style: Theme.of(context).textTheme.bodySmall),
              const SizedBox(height: 4),
              Text(value, style: Theme.of(context).textTheme.titleLarge),
            ],
          ),
        ),
      ),
    );
  }
}

class _VerificationRow extends StatelessWidget {
  const _VerificationRow({required this.label, required this.value});

  final String label;
  final String value;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 4),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          SizedBox(width: 130, child: Text(label)),
          Expanded(child: Text(value, style: const TextStyle(fontWeight: FontWeight.w600))),
        ],
      ),
    );
  }
}

class _GroupCard extends StatelessWidget {
  const _GroupCard({
    required this.group,
    required this.visibleBars,
    required this.onShowMore,
  });

  final PlanGroup group;
  final int visibleBars;
  final VoidCallback onShowMore;

  @override
  Widget build(BuildContext context) {
    final visible = group.bars.take(visibleBars).toList(growable: false);
    return Card(
      child: ExpansionTile(
        title: Text('Ø${group.diameter} · ${group.grade.isEmpty ? 'grade not given' : group.grade}'),
        subtitle: Text(
          '${group.barsNeeded} bars · ${group.pieces} pieces · ${group.optimality}',
        ),
        children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  '${formatPercent(group.utilisationPct)} used · '
                  '${formatInteger(group.lowerBoundBars)} lower bound · '
                  '${formatPercent(group.gapPct)} gap',
                ),
                const SizedBox(height: 12),
                for (var index = 0; index < visible.length; index++)
                  Padding(
                    padding: const EdgeInsets.symmetric(vertical: 6),
                    child: Row(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        SizedBox(
                          width: 42,
                          child: Text('Bar ${index + 1}'),
                        ),
                        Expanded(
                          child: Text(
                            visible[index].piecesMm.join(' + ') + ' mm',
                          ),
                        ),
                        Text('${visible[index].remainderMm} mm left'),
                      ],
                    ),
                  ),
                if (group.bars.length > visible.length) ...[
                  const SizedBox(height: 8),
                  Text(
                    'Showing ${visible.length} of ${group.bars.length} bars.',
                    style: Theme.of(context).textTheme.bodySmall,
                  ),
                  TextButton.icon(
                    onPressed: onShowMore,
                    icon: const Icon(Icons.expand_more),
                    label: const Text('Show more bars'),
                  ),
                ],
                if (group.bars.isEmpty)
                  const Text('No bar rows were included in this response.'),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
