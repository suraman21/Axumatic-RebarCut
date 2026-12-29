import { useEffect, useState } from 'react';
import { ApiError, fetchPlan, type PlanDetail, type PlanSummaryView } from '../api/client';
import { PlanView } from '../components/PlanView';
import { IconAlert, IconCheck, IconScissors } from '../components/Icons';
import { isProven, metres, optimalityLabel, pct, qty, timestamp } from '../lib/format';

/**
 * Cutting plans: the history of every stored plan, and the plan itself.
 *
 * A plan is immutable once written (`storage/plans/{id}.json`), which is why the
 * list can print the bar count and utilisation without re-running the optimiser.
 */
export function Plans({
  plans,
  focusId,
  onLoaded,
  onGoSchedules,
}: {
  plans: PlanSummaryView[];
  focusId: string | null;
  onLoaded: () => void;
  onGoSchedules: () => void;
}) {
  const [detail, setDetail] = useState<PlanDetail | null>(null);
  const [opening, setOpening] = useState<string | null>(null);
  const [error, setError] = useState<ApiError | null>(null);

  async function open(id: string): Promise<void> {
    setOpening(id);
    setError(null);
    try {
      setDetail((await fetchPlan(id)).plan);
    } catch (failure) {
      setError(failure instanceof ApiError ? failure : new ApiError('E9000', 'That plan could not be opened.', '', ''));
    } finally {
      setOpening(null);
    }
  }

  useEffect(() => {
    if (focusId) void open(focusId);
    // A new id from the Overview or a finished run is the only trigger we want.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [focusId]);

  if (detail) {
    return (
      <>
        <div className="page-head">
          <div>
            <h1>Cutting plans</h1>
            <p>
              {qty(detail.stock_len_mm)} mm stock · {qty(detail.totals.bars_needed)} bars ·{' '}
              {timestamp(detail.created_at)}
            </p>
          </div>
          <div className="page-head__actions">
            <button type="button" className="btn btn--ghost" onClick={() => setDetail(null)}>
              Back to all plans
            </button>
          </div>
        </div>
        <PlanView plan={detail} />
      </>
    );
  }

  return (
    <>
      <div className="page-head">
        <div>
          <h1>Cutting plans</h1>
          <p>Stored plans, newest first. Open one to see the bar-by-bar cutting list.</p>
        </div>
        <div className="page-head__actions">
          <button
            type="button"
            className="btn btn--ghost btn--sm"
            disabled={opening !== null}
            onClick={() => onLoaded()}
          >
            Refresh
          </button>
        </div>
      </div>

      {error ? (
        <div className="banner banner--danger" role="alert">
          <span className="banner__icon">
            <IconAlert width={15} height={15} />
          </span>
          <div>
            <strong>{error.message}</strong>
            {error.describe() !== error.message ? <p>{error.describe()}</p> : null}
            <p className="mono muted">{error.code}</p>
          </div>
        </div>
      ) : null}

      <div className="panel">
        {plans.length === 0 ? (
          <div className="panel__body">
            <div className="empty">
              <span className="empty__icon">
                <IconScissors width={22} height={22} />
              </span>
              <h3>No plans yet</h3>
              <p>
                A plan appears here the moment an optimisation finishes. It stores the stock length,
                every cut and the verification result, so you can print the same list next month.
              </p>
              <button type="button" className="btn btn--primary" onClick={onGoSchedules}>
                Import a schedule
              </button>
            </div>
          </div>
        ) : (
          <div className="panel__body">
            <div className="table-scroll">
              <table className="data-table">
                <thead>
                  <tr>
                    <th>Schedule</th>
                    <th className="num">Stock</th>
                    <th className="num">Bars</th>
                    <th className="num">Pieces</th>
                    <th className="num">Used</th>
                    <th className="num">Offcut</th>
                    <th>Status</th>
                    <th className="num">Planned</th>
                    <th />
                  </tr>
                </thead>
                <tbody>
                  {plans.map((plan) => (
                    <tr key={plan.id}>
                      <td>
                        <strong>{plan.filename}</strong>
                        {(plan.coverage?.blocks_unread ?? 0) > 0 ? (
                          // A plan over part of a workbook is marked in the list
                          // too: "proven" alone would read as "proven for all of it".
                          <span className="tag tag--warn" style={{ marginLeft: 8 }}>
                            partial
                          </span>
                        ) : null}
                      </td>
                      <td className="num">{qty(plan.stock_len_mm)}</td>
                      <td className="num">{qty(plan.bars_needed)}</td>
                      <td className="num muted">{qty(plan.pieces)}</td>
                      <td className="num">{pct(plan.utilisation_pct)}</td>
                      <td className="num muted">{metres(plan.reusable_offcut_mm)} m</td>
                      <td>
                        <span className={isProven(plan.optimality) ? 'tag tag--ok' : 'tag tag--warn'}>
                          {isProven(plan.optimality) ? (
                            <>
                              <IconCheck width={12} height={12} /> proven
                            </>
                          ) : (
                            plan.optimality.map(optimalityLabel).join(' · ') || 'unconfirmed'
                          )}
                        </span>
                      </td>
                      <td className="num muted">{timestamp(plan.created_at)}</td>
                      <td className="num">
                        <button
                          type="button"
                          className="btn btn--ghost btn--sm"
                          disabled={opening !== null}
                          onClick={() => void open(plan.id)}
                        >
                          {opening === plan.id ? 'Opening…' : 'Open'}
                        </button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </div>
        )}
      </div>
    </>
  );
}
