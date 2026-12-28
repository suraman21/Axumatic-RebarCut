import { useMemo, useState } from 'react';
import type { PlanDetail, PlanGroup } from '../api/client';
import { IconAlert, IconCheck, IconClock, IconDownload } from './Icons';
import { BarLine, LengthKey } from './BarLine';
import {
  REUSABLE_COLOUR,
  SCRAP_COLOUR,
  TRIM_COLOUR,
  barTotalMm,
  groupColours,
  legend,
  segments,
} from '../lib/layout';
import { isProven, metres, optimalityLabel, pct, qty, timestamp } from '../lib/format';

/** How many bars of a group get a line in the overview before "and N more". */
const OVERVIEW_BARS = 16;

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
          <strong>Ø{group.diameter}</strong> <span className="muted">{group.grade || 'grade not given'}</span>
          <p className="muted small-note">
            {qty(group.bars_needed)} bars of {qty(stock)} mm · {qty(group.pieces)} pieces ·{' '}
            {metres(group.useful_mm)} m cut
          </p>
        </div>
        <div className="group-card__stats">
          <span className="tag tag--ok">{optimalityLabel(group.optimality)}</span>
          <span className="muted small-note">lower bound {qty(group.lower_bound_bars)}</span>
        </div>
      </div>

      <div className="group-card__chips">
        <span className="mini-stat">
          <small>Used</small>
          {pct(group.utilisation_pct)}
        </span>
        <span className="mini-stat">
          <small>Reusable offcut</small>
          {metres(group.reusable_offcut_mm)} m
        </span>
        <span className="mini-stat">
          <small>Scrap</small>
          {metres(group.scrap_mm)} m
        </span>
        <span className="mini-stat">
          <small>Kerf + trim</small>
          {metres(group.kerf_loss_mm + group.trim_loss_mm)} m
        </span>
        <span className="mini-stat">
          <small>Mass</small>
          {qty(group.weight_kg)} kg
        </span>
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
export function PlanView({ plan }: { plan: PlanDetail }) {
  const totals = plan.totals;
  const proven = isProven(plan.optimality);
  const entries = useMemo(() => legend(plan), [plan]);
  const { trim, kerf } = params(plan);

  return (
    <>
      <div className="result-hero">
        <span className="result-hero__eyebrow">Answer</span>
        <p className="result-hero__answer">{plan.answer}</p>
        <div className="result-hero__meta">
          <span className={`tag ${proven ? 'tag--ok' : 'tag--warn'}`}>
            {proven ? 'Proven optimal' : plan.optimality.map(optimalityLabel).join(' · ')}
          </span>
          <span className="muted small-note">
            {qty(totals.bars_needed)} bars of {qty(plan.stock_len_mm)} mm · {qty(totals.pieces)} pieces · end trim{' '}
            {qty(trim)} mm · kerf {qty(kerf)} mm · planned {timestamp(plan.created_at)}
          </span>
        </div>
      </div>

      <div className="row plan-actions">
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
          href={`/api/optimisations/${plan.id}/export.csv`}
          download={`cutting-plan-${plan.id}.csv`}
        >
          CSV
        </a>
        <button type="button" className="btn btn--ghost btn--sm" onClick={() => window.print()}>
          Print this plan
        </button>
        <span className="muted small-note">
          Excel has the summary, the bar-by-bar list with the same coloured drawing, and the offcut register.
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

      <div className="panel">
        <div className="panel__head">
          <h2>How each bar is cut</h2>
          <span className="pill" style={{ marginLeft: 'auto' }}>
            {plan.groups.length} diameter{plan.groups.length === 1 ? '' : 's'} · {qty(plan.stock_len_mm)} mm stock
          </span>
        </div>
        <div className="panel__body">
          <div className="panel panel--inset">
            <div className="panel__body">
              <p className="muted small-note">
                Every bar is drawn left to right to scale: pieces in their cut length&rsquo;s colour, grey for end trim
                and saw kerf, pale green for a reusable offcut and pale red for scrap. Same colours as the workbook.
              </p>
              <LengthKey entries={entries} />
            </div>
          </div>

          {plan.groups.map((group) => (
            <GroupCard key={`${group.diameter}-${group.grade}`} plan={plan} group={group} />
          ))}
        </div>
      </div>

      <div className="panel">
        <div className="panel__head">
          <h2>What is verified — and what is not</h2>
          <span className="pill" style={{ marginLeft: 'auto' }}>
            {proven ? 'minimum bar count proven' : 'best list found'}
          </span>
        </div>
        <div className="panel__body">
          <div className="checklist">
            <div className="checklist__item">
              <span className="checklist__mark">
                <IconCheck />
              </span>
              <span>
                <strong>Calculation — checked.</strong> Every bar was re-derived from its cut list: the
                remainder equals stock − trim − cuts − kerf, and pieces + kerf + trim + offcut add up to
                the bars bought, to the millimetre.
              </span>
              <span className="mono muted">checked</span>
            </div>
            <div className="checklist__item">
              <span className="checklist__mark">
                {proven ? <IconCheck /> : <IconClock />}
              </span>
              <span>
                <strong>Optimisation — {proven ? 'proven.' : 'best found.'}</strong>{' '}
                {proven
                  ? 'Each diameter is at its certified minimum bar count, so no shorter cutting list exists for these pieces.'
                  : 'The search stopped at the best list it found; the certified minimum was not reached for every diameter.'}
              </span>
              <span className="mono muted">{proven ? 'proven' : 'best found'}</span>
            </div>
            <div className="checklist__item is-todo">
              <span className="checklist__mark checklist__mark--todo">
                <IconAlert />
              </span>
              <span>
                <strong>Engineering input — your check.</strong> The cut lengths are taken from your
                schedule exactly as given. Bending allowances, bar shapes and the kerf/trim entered here
                are not verified by this tool.
              </span>
              <span className="mono muted">your check</span>
            </div>
          </div>
          <p className="muted small-note">
            Fingerprint <code>{plan.fingerprint.slice(0, 12)}…</code> — the same numbers, the same list,
            every time you export.
          </p>
        </div>
      </div>
    </>
  );
}
