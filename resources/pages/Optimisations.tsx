import type { PlanDetail } from '../api/client';
import { PlanView } from '../components/PlanView';
import { RunForm } from '../components/RunForm';
import { IconScissors } from '../components/Icons';
import type { ImportState } from './Schedules';
import { qty, timestamp } from '../lib/format';

/**
 * Optimisations: choose the stock length, run, read the answer.
 *
 * There is nothing to configure before a schedule exists, so the empty state
 * points at Schedules rather than showing a disabled form.
 */
export function Optimisations({
  imported,
  plan,
  engineReady,
  onPlan,
  onGoSchedules,
  onRestart,
}: {
  imported: ImportState | null;
  plan: PlanDetail | null;
  engineReady: boolean;
  onPlan: (plan: PlanDetail) => void;
  onGoSchedules: () => void;
  onRestart: () => void;
}) {
  if (!imported || !imported.preview) {
    return (
      <>
        <div className="page-head">
          <div>
            <h1>Optimisations</h1>
            <p>Every run is stored with its parameters, so a plan can be replayed or reprinted.</p>
          </div>
        </div>
        <div className="panel">
          <div className="panel__body">
            <div className="empty">
              <span className="empty__icon">
                <IconScissors width={22} height={22} />
              </span>
              <h3>Import a schedule first</h3>
              <p>
                The optimiser needs diameters, cutting lengths and quantities. Bring your Bar Bending
                Schedule in, confirm the mapping, then choose 6 m, 9 m, 12 m or 15 m stock.
              </p>
              <button type="button" className="btn btn--primary" onClick={onGoSchedules}>
                Go to Schedules
              </button>
            </div>
          </div>
        </div>
      </>
    );
  }

  if (plan) {
    return (
      <>
        <div className="page-head">
          <div>
            <h1>Optimisations</h1>
            <p>
              {imported.upload.filename} · {qty(plan.stock_len_mm)} mm stock · run{' '}
              {timestamp(plan.created_at)}
            </p>
          </div>
          <div className="page-head__actions">
            <button type="button" className="btn btn--ghost" onClick={onRestart}>
              Try another stock length
            </button>
          </div>
        </div>

        <PlanView plan={plan} />
      </>
    );
  }

  return (
    <>
      <div className="page-head">
        <div>
          <h1>Optimisations</h1>
          <p>{imported.upload.filename} is loaded and parsed — pick how the steel is bought.</p>
        </div>
      </div>

      <RunForm upload={imported.upload} preview={imported.preview} onPlan={onPlan} engineReady={engineReady} />
    </>
  );
}
