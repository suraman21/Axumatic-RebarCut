import { useMemo, useState } from 'react';
import type { PlanDetail, PlanGroup } from '../api/client';
import { IconAlert, IconCheck, IconDownload, IconEdit, IconShield } from './Icons';
import { BarLine, LengthKey } from './BarLine';
import {
  REUSABLE_COLOUR,
  SCRAP_COLOUR,
  TRIM_COLOUR,
  barTotalMm,
  groupColours,
  segments,
} from '../lib/layout';
import { isProven, metres, optimalityLabel, pct, qty, timestamp } from '../lib/format';

/** How many bars of a group get a line in the overview before "and N more". */
const OVERVIEW_BARS = 8;

function params(plan: PlanDetail): { trim: number; kerf: number } {
  return {
    trim: Number(plan.params.trim_mm ?? 20) || 0,
    kerf: Number(plan.params.kerf_mm ?? 5) || 0,
  };
}

function GroupCard({ plan, group }: { plan: PlanDetail; group: PlanGroup }) {
  // A closed <details> is not printed, and the cutting list is the thing people
  // print — so the toggle is a state class the print sheet can force open.
  const [open, setOpen] = useState(false);
  const { trim, kerf } = params(plan);
  const stock = plan.stock_len_mm;
  const colours = useMemo(() => groupColours(group), [group]);
  const entries = useMemo(
    () =>
      [...colours.keys()].map((length) => ({
        length,
        colour: colours.get(length) as string,
        pieces: group.bars.reduce(
          (total, bar) => total + bar.pieces_mm.filter((piece) => piece === length).length,
          0,
        ),
      })),
    [colours, group],
  );

  const shown = group.bars.slice(0, OVERVIEW_BARS);
  const hidden = group.bars.length - shown.length;

  return (
    <div className="group-card">
      <div className="group-card__head">
        <div>
          <strong>Ø{group.diameter}</strong>{' '}
          <span className="muted">{group.grade.trim() || 'grade not given'}</span>
          <p className="muted small-note">
            {qty(group.bars_needed)} bars of {qty(stock)} mm · {qty(group.pieces)} pieces ·{' '}
            {metres(group.useful_mm)} m cut · {pct(group.utilisation_pct)} used ·{' '}
            {metres(group.reusable_offcut_mm)} m reusable · {metres(group.scrap_mm)} m scrap
          </p>
        </div>
        <span className="tag tag--ok">{optimalityLabel(group.optimality)}</span>
      </div>

      <LengthKey entries={entries} />

      <div className="bar-stack">
        {shown.map((bar, index) => (
          <div className="bar-stack__row" key={index}>
            <span className="bar-stack__no">{index + 1}</span>
            <BarLine
              segments={segments(bar, stock, trim, kerf, colours)}
              stock={stock}
              height={12}
              label={`Bar ${index + 1}: ${bar.pieces_mm.join(', ')} mm, remainder ${bar.remainder_mm} mm`}
            />
            <span className="bar-stack__meta">
              {qty(barTotalMm(bar))}
              {bar.reusable ? ' · reusable' : ''}
            </span>
          </div>
        ))}
        {hidden > 0 ? <p className="muted small-note">…and {qty(hidden)} more bars of the same shape — open the cutting list.</p> : null}
      </div>

      <div className={open ? 'bars bars--open' : 'bars'}>
        <button type="button" className="bars__toggle" aria-expanded={open} onClick={() => setOpen(!open)}>
          {open ? 'Hide' : 'Show'} cutting list — {qty(group.bars_needed)} bars of {qty(stock)} mm
          <span aria-hidden="true">{open ? '−' : '+'}</span>
        </button>
        <div className="bars__body table-scroll">
          <table className="data-table">
            <thead>
              <tr>
                <th className="num">#</th>
                <th>Cuts (mm)</th>
                <th className="num">Pieces</th>
                <th className="num">Cut total</th>
                <th className="num">Remainder</th>
                <th>Offcut</th>
                <th className="layout-col">Bar layout</th>
              </tr>
            </thead>
            <tbody>
              {group.bars.map((bar, index) => (
                <tr key={index}>
                  <td className="num muted">{index + 1}</td>
                  <td className="cuts">{bar.pieces_mm.map((piece) => qty(piece)).join(' + ')}</td>
                  <td className="num muted">{bar.pieces_mm.length}</td>
                  <td className="num muted">{qty(barTotalMm(bar))}</td>
                  <td className="num">{qty(bar.remainder_mm)}</td>
                  <td>
                    <span className={bar.reusable ? 'tag tag--ok' : 'tag tag--muted'}>
                      {bar.reusable ? 'reusable' : 'scrap'}
                    </span>
                  </td>
                  <td className="layout-col">
                    <BarLine
                      segments={segments(bar, stock, trim, kerf, colours)}
                      stock={stock}
                      height={14}
                      label={`Bar ${index + 1} layout`}
                    />
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  );
}

/**
 * Where the steel goes, in one line: cut pieces, reusable offcut, scrap and the
 * kerf/trim loss, as shares of the bars that were bought. Same four categories
 * as the workbook's waste table, so screen and paper cannot disagree.
 */
function Composition({ plan }: { plan: PlanDetail }) {
  const totals = plan.totals;
  const stock = Math.max(1, totals.total_consumption_mm);
  const parts = [
    { key: 'cut', label: 'Cut into pieces', mm: totals.useful_mm, colour: 'var(--brand)' },
    { key: 'reusable', label: 'Reusable offcut', mm: totals.reusable_offcut_mm, colour: REUSABLE_COLOUR },
    { key: 'scrap', label: 'Scrap', mm: totals.scrap_mm, colour: SCRAP_COLOUR },
    { key: 'loss', label: 'Kerf + trim', mm: totals.kerf_loss_mm + totals.trim_loss_mm, colour: TRIM_COLOUR },
  ];

  return (
    <div className="composition">
      <div className="composition__bar" role="img" aria-label="Share of the steel bought that is cut, reusable, scrap or lost">
        {parts.map((part) => (
          <span
            key={part.key}
            className="composition__seg"
            style={{ width: `${(part.mm / stock) * 100}%`, background: part.colour }}
            title={`${part.label}: ${metres(part.mm)} m (${pct((part.mm / stock) * 100)})`}
          />
        ))}
      </div>
      <div className="composition__key">
        {parts.map((part) => (
          <span className="composition__item" key={part.key}>
            <span className="composition__dot" style={{ background: part.colour }} />
            {part.label}
            <strong>{metres(part.mm)} m</strong>
            <span className="muted">{pct((part.mm / stock) * 100)}</span>
          </span>
        ))}
        <span className="composition__item composition__item--total">
          of {metres(stock)} m bought
        </span>
      </div>
    </div>
  );
}

/**
 * The answer. Everything here is a stored, verified plan: the headline bar count
 * comes from `PlanSummary::answer()`, the per-group figures were rebuilt from the
 * cutting list by `ResultValidator`, and the bars are exactly what the engine
 * returned. The drawings are derived from the same `pieces_mm` arrays — the
 * picture cannot drift from the numbers.
 */
type PlanCheck = {
  key: string;
  title: string;
  detail: string;
  tone: 'ok' | 'warn' | 'note';
  status: string;
};

/** Validation is deliberately separate from the optimisation answer. */
function PlanChecks({ plan, ungraded, unread }: { plan: PlanDetail; ungraded: string[]; unread: number }) {
  const coverage = plan.coverage;
  const flagged = Number(coverage?.flagged_rows ?? 0);
  const totalsAgree = coverage?.totals_agree;
  const expected = coverage?.totals_expected;
  const checks: PlanCheck[] = [
    unread > 0
      ? {
          key: 'coverage',
          title: 'Schedule is partially covered',
          detail: `${unread === 1 ? 'One block' : `${unread} blocks`} could not be read. ${qty(coverage?.pieces ?? 0)} pieces were planned from the readable schedule.`,
          tone: 'warn',
          status: 'Review',
        }
      : flagged > 0
        ? {
            key: 'coverage',
            title: 'Some rows need review',
            detail: `${qty(flagged)} schedule rows were flagged. Only the validated rows are included in this plan.`,
            tone: 'warn',
            status: 'Review',
          }
        : {
            key: 'coverage',
            title: 'Schedule coverage checked',
            detail: `${qty(coverage?.rows ?? plan.preview?.rows ?? 0)} rows and ${qty(coverage?.pieces ?? plan.totals?.pieces ?? 0)} pieces were read into the plan.`,
            tone: 'ok',
            status: 'Checked',
          },
    totalsAgree === false
      ? {
          key: 'totals',
          title: 'Sheet total does not match',
          detail: expected
            ? `${expected.label}: the sheet shows ${qty(expected.value)}; the readable rows account for ${qty(expected.read)}.`
            : 'The schedule’s printed total does not agree with the rows read.',
          tone: 'warn',
          status: 'Review',
        }
      : totalsAgree === true
        ? {
            key: 'totals',
            title: 'Sheet total matches',
            detail: 'The readable rows agree with the schedule’s own printed total.',
            tone: 'ok',
            status: 'Checked',
          }
        : {
            key: 'totals',
            title: 'No printed total to compare',
            detail: 'There is no unambiguous schedule total for this checksum check.',
            tone: 'note',
            status: 'Note',
          },
    ungraded.length > 0
      ? {
          key: 'grades',
          title: 'Steel grade needs confirmation',
          detail: `No grade is given for ${ungraded.join(' and ')}. Confirm the grade before ordering or mixing bars of one diameter.`,
          tone: 'warn',
          status: 'Review',
        }
      : {
          key: 'grades',
          title: 'Steel grades recorded',
          detail: 'Each diameter group has a grade from the schedule.',
          tone: 'ok',
          status: 'Checked',
        },
    isProven(plan.optimality)
      ? {
          key: 'optimisation',
          title: 'Bar count proven optimal',
          detail: 'The optimiser proved the minimum bar count for the pieces in this plan.',
          tone: 'ok',
          status: 'Checked',
        }
      : {
          key: 'optimisation',
          title: 'Best solution found',
          detail: 'The optimiser did not prove optimality for every group. Review the cutting list before ordering.',
          tone: 'warn',
          status: 'Review',
        },
    {
      key: 'calculation',
      title: 'Cutting list verified',
      detail: 'Every bar was independently re-derived from its cut list and the totals balance.',
      tone: 'ok',
      status: 'Checked',
    },
    {
      key: 'engineering',
      title: 'Engineering input not checked',
      detail: 'Cut lengths and bending allowances come from your schedule. Confirm them before fabrication.',
      tone: 'note',
      status: 'Note',
    },
  ];
  const reviewCount = checks.filter((check) => check.tone === 'warn').length;

  return (
    <section className="panel plan-checks" aria-labelledby="plan-checks-title">
      <div className="panel__head plan-checks__head">
        <div>
          <span className="eyebrow">Validation</span>
          <h2 id="plan-checks-title">Plan checks</h2>
          <p>Review these notes before using the plan for ordering or fabrication.</p>
        </div>
        <span className={`tag ${reviewCount > 0 ? 'tag--warn' : 'tag--ok'}`}>
          {reviewCount > 0 ? `${reviewCount} to review` : 'No import warnings'}
        </span>
      </div>
      <div className="plan-checks__grid">
        {checks.map((check) => (
          <div className="plan-check" data-tone={check.tone} key={check.key}>
            <span className="plan-check__icon" aria-hidden="true">
              {check.tone === 'ok' ? <IconCheck width={15} height={15} /> : check.tone === 'warn' ? <IconAlert width={15} height={15} /> : <IconShield width={15} height={15} />}
            </span>
            <div className="plan-check__copy">
              <strong>{check.title}</strong>
              <p>{check.detail}</p>
            </div>
            <span className="plan-check__status" data-tone={check.tone}>{check.status}</span>
          </div>
        ))}
      </div>
    </section>
  );
}

export function PlanView({ plan, onEdit, canEdit = true }: { plan: PlanDetail; onEdit?: () => void; canEdit?: boolean }) {
  const editable = canEdit && plan.source_available !== false;
  const totals = plan.totals;
  const proven = isProven(plan.optimality);
  const { trim, kerf } = params(plan);

  // A schedule without a grade is planned — grouped by diameter — but the
  // fitter must be told, on this screen, before steel is ordered. Same wording
  // as `App\Job\PlanText::gradeNote()`, which writes the PDF and the workbook.
  const ungraded = plan.groups.filter((group) => !group.grade.trim()).map((group) => `Ø${group.diameter}`);
  // A block the reader could not read is left out of this plan — by the
  // operator's answer, not by accident. "Proven optimal" is still true, of the
  // pieces that are here; it is not true of the drawings in the folder.
  const unread = Number(plan.coverage?.blocks_unread ?? 0);

  return (
    <>
      <div className="result-hero">
        <span className="result-hero__eyebrow">Answer</span>
        <p className="result-hero__answer">{plan.answer}</p>
        <div className="result-hero__meta">
          <span className={`tag ${proven && unread > 0 ? 'tag--warn' : proven ? 'tag--ok' : 'tag--warn'}`}>
            {proven
              ? unread > 0
                ? 'Proven optimal for the pieces read'
                : 'Proven optimal'
              : plan.optimality.map(optimalityLabel).join(' · ')}
          </span>
          <span className="muted small-note">
            {qty(totals.bars_needed)} bars of {qty(plan.stock_len_mm)} mm · {qty(totals.pieces)} pieces · end trim{' '}
            {qty(trim)} mm · kerf {qty(kerf)} mm · planned {timestamp(plan.created_at)}
          </span>
        </div>
      </div>

      <div className="row plan-actions">
        {onEdit && editable ? (
          <button type="button" className="btn btn--primary btn--sm" onClick={onEdit}>
            <IconEdit width={14} height={14} />
            Edit project
          </button>
        ) : null}
        {!editable ? <span className="muted small-note">View only — the original schedule is unavailable.</span> : null}
        <a
          className="btn btn--brand btn--sm"
          href={`/api/optimisations/${plan.id}/export.xlsx`}
          download={`cutting-plan-${plan.id}.xlsx`}
        >
          <IconDownload width={14} height={14} />
          Download Excel workbook
        </a>
        <a
          className="btn btn--ghost btn--sm"
          href={`/api/optimisations/${plan.id}/export.pdf`}
          download={`cutting-plan-${plan.id}.pdf`}
        >
          <IconDownload width={14} height={14} />
          PDF
        </a>
        <button type="button" className="btn btn--ghost btn--sm" onClick={() => window.print()}>
          Print this plan
        </button>
        <span className="muted small-note">
          Excel for editing and sharing, PDF for printing — the same plan, drawings and details.
        </span>
      </div>

      <Composition plan={plan} />

      <div className="kpis">
        <div className="kpi">
          <span className="kpi__label">Bars to buy</span>
          <span className="kpi__value">{qty(totals.bars_needed)}</span>
          <span className="kpi__hint">
            {plan.groups.map((group) => `Ø${group.diameter}: ${qty(group.bars_needed)}`).join(' · ')}
          </span>
        </div>
        <div className="kpi">
          <span className="kpi__label">Steel utilisation</span>
          <span className="kpi__value">{pct(totals.utilisation_pct)}</span>
          <span className="kpi__hint">{pct(totals.waste_pct)} lost to scrap, kerf and trim</span>
        </div>
        <div className="kpi">
          <span className="kpi__label">Reusable offcuts</span>
          <span className="kpi__value">{metres(totals.reusable_offcut_mm)} m</span>
          <span className="kpi__hint">{qty(totals.reusable_offcuts)} pieces back into stock</span>
        </div>
        <div className="kpi">
          <span className="kpi__label">Steel bought</span>
          <span className="kpi__value">
            {qty(plan.stock_weight_kg)}
            <small>kg</small>
          </span>
          <span className="kpi__hint">
            {qty(totals.weight_kg)} kg of it is cut pieces · nominal d²/162
          </span>
        </div>
      </div>

      <PlanChecks plan={plan} ungraded={ungraded} unread={unread} />

      <div className="panel">
        <div className="panel__head">
          <h2>How each bar is cut</h2>
          <span className="pill" style={{ marginLeft: 'auto' }}>
            {plan.groups.length} diameter{plan.groups.length === 1 ? '' : 's'} · {qty(plan.stock_len_mm)} mm stock
          </span>
        </div>
        <div className="panel__body">
          {plan.groups.map((group) => (
            <GroupCard key={`${group.diameter}-${group.grade}`} plan={plan} group={group} />
          ))}

          {/* One line instead of a panel: what was checked, what was not, and
              the fingerprint. Nothing here should compete with the drawings. */}
          <p className="muted small-note">
            Bars are drawn left to right to scale: pieces in their cut length&rsquo;s colour, grey for end trim
            and saw kerf, green for a reusable offcut, red for scrap. Calculation checked — every bar
            re-derives from its cut list. Bar count {proven ? 'proven minimal' : 'best found, not proven'}.
            Cut lengths and bending allowances come from your schedule, not from this tool.{' '}
            <code>{plan.fingerprint.slice(0, 12)}…</code>
          </p>
        </div>
      </div>
    </>
  );
}
