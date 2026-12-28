import { useState } from 'react';
import type { PlanDetail, PlanGroup } from '../api/client';
import { IconDownload } from './Icons';
import { isProven, metres, optimalityLabel, pct, qty, timestamp } from '../lib/format';

function GroupCard({ group, stock }: { group: PlanGroup; stock: number }) {
  // A closed <details> is not printed, and the cutting list is the thing people
  // print — so the toggle is a state class the print sheet can force open.
  const [open, setOpen] = useState(false);

  return (
    <div className="group-card">
      <div className="group-card__head">
        <div>
          <strong>Ø{group.diameter}</strong> <span className="muted">{group.grade || 'grade not given'}</span>
          <p className="muted small-note">
            {qty(group.bars_needed)} bars · {qty(group.pieces)} pieces · {metres(group.useful_mm)} m cut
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
                <th className="num">Bar</th>
                <th className="num">Remainder</th>
                <th>Offcut</th>
              </tr>
            </thead>
            <tbody>
              {group.bars.map((bar, index) => (
                <tr key={index}>
                  <td className="num muted">{index + 1}</td>
                  <td className="cuts">{bar.pieces_mm.map((piece) => qty(piece)).join(' + ')}</td>
                  <td className="num muted">{qty(pieceSum(bar.pieces_mm))}</td>
                  <td className="num">{qty(bar.remainder_mm)}</td>
                  <td>
                    <span className={bar.reusable ? 'tag tag--ok' : 'tag tag--muted'}>
                      {bar.reusable ? 'reusable' : 'scrap'}
                    </span>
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

function pieceSum(pieces: number[]): number {
  return pieces.reduce((total, piece) => total + piece, 0);
}

/**
 * The answer. Everything here is a stored, verified plan: the headline bar count
 * comes from `PlanSummary::answer()`, the per-group figures were rebuilt from the
 * cutting list by `ResultValidator`, and the bars are exactly what the engine
 * returned.
 */
export function PlanView({ plan }: { plan: PlanDetail }) {
  const totals = plan.totals;
  const proven = isProven(plan.optimality);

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
            {qty(totals.bars_needed)} bars of {qty(plan.stock_len_mm)} mm · {qty(totals.pieces)} pieces ·
            planned {timestamp(plan.created_at)}
          </span>
        </div>
      </div>

      <div className="row plan-actions">
        <a
          className="btn btn--ghost btn--sm"
          href={`/api/optimisations/${plan.id}/export.csv`}
          download={`cutting-plan-${plan.id}.csv`}
        >
          <IconDownload width={14} height={14} />
          Download cutting list (CSV)
        </a>
        <button type="button" className="btn btn--ghost btn--sm" onClick={() => window.print()}>
          Print this plan
        </button>
        <span className="muted small-note">
          The CSV opens in Excel or on the shop floor phone; printing keeps the bar list even when
          it is folded away here.
        </span>
      </div>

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
          <span className="kpi__label">Steel mass</span>
          <span className="kpi__value">
            {qty(totals.weight_kg)}
            <small>kg</small>
          </span>
          <span className="kpi__hint">Nominal d²/162 kg per metre</span>
        </div>
      </div>

      <div className="panel">
        <div className="panel__head">
          <h2>Groups</h2>
          <span className="pill" style={{ marginLeft: 'auto' }}>
            {plan.groups.length} diameter{plan.groups.length === 1 ? '' : 's'} · {qty(plan.stock_len_mm)} mm stock
          </span>
        </div>
        <div className="panel__body">
          {plan.groups.map((group) => (
            <GroupCard key={`${group.diameter}-${group.grade}`} group={group} stock={plan.stock_len_mm} />
          ))}
        </div>
      </div>

      <div className="panel">
        <div className="panel__head">
          <h2>How this plan was checked</h2>
        </div>
        <div className="panel__body">
          <p className="muted small-note">
            The result was re-derived from the cutting list before it was stored: each bar&rsquo;s
            remainder equals stock − trim − cuts − kerf, the waste budget balances to the millimetre,
            every demanded length was cut and nothing else, and the optimality label matches the
            certified lower bound. Fingerprint <code>{plan.fingerprint.slice(0, 12)}…</code>
          </p>
        </div>
      </div>
    </>
  );
}
