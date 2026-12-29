import { useCallback, useEffect, useState } from 'react';
import {
  ApiError,
  fetchPlan,
  listPlans,
  listUploads,
  previewSchedule,
  type HealthState,
  type PlanDetail,
  type PlanSummaryView,
  type UploadRecord,
} from '../api/client';
import { engineVerdict, useHealth } from '../lib/useHealth';
import { isProven, metres, pct, qty, timestamp } from '../lib/format';
import { BrandMark } from '../components/Brand';
import { StatusChip, VerdictIcon } from '../components/StatusChip';
import { PlanView } from '../components/PlanView';
import { RunForm } from '../components/RunForm';
import { Schedules, type ImportState } from './Schedules';
import {
  IconAlert,
  IconBars,
  IconCheck,
  IconPlus,
  IconScissors,
  IconSettings,
  IconUpload,
} from '../components/Icons';

/**
 * One job, one screen.
 *
 * A schedule goes in and a cutting list comes out. Everything the workspace used
 * to spread over five sections — schedules, optimisations, plans, settings and an
 * overview full of KPI tiles — was five answers to the question "where am I?",
 * and none of them answered "what do I do next?". So there is one section now,
 * one flow of four steps, and one button at the end of each step.
 *
 * The old paths still work: they open this flow, because a bookmark to
 * `/app/plans` means "the plans", and the plans are here.
 */
const FLOW_PATHS = ['/app', '/app/uploads', '/app/optimisations', '/app/plans'];

const STEPS = [
  { key: 'schedule', label: 'Schedule' },
  { key: 'check', label: 'Check' },
  { key: 'plan', label: 'Plan' },
  { key: 'download', label: 'Download' },
] as const;

type Stage = 'check' | 'run';

/** Client-side navigation inside the workspace (no full page reloads). */
function go(path: string): void {
  if (path === window.location.pathname) return;
  window.history.pushState({}, '', path);
  window.dispatchEvent(new PopStateEvent('popstate'));
  window.scrollTo({ top: 0 });
}

/** Where the operator is, in four words. */
function Steps({ current }: { current: number }) {
  return (
    <ol className="progress" aria-label="Progress">
      {STEPS.map((step, index) => {
        const done = index < current;
        return (
          <li
            key={step.key}
            className={`progress__item${index === current ? ' is-current' : ''}${done ? ' is-done' : ''}`}
            aria-current={index === current ? 'step' : undefined}
          >
            <span className="progress__mark" aria-hidden="true">
              {done ? <IconCheck width={12} height={12} /> : index + 1}
            </span>
            <span className="progress__label">{step.label}</span>
          </li>
        );
      })}
    </ol>
  );
}

/**
 * One row per job: the schedule that came in, and the plan cut from it.
 *
 * These were two lists — "Past schedules" and "Past plans" — and they asked the
 * operator to hold a distinction the tool should hold for them: a schedule is the
 * input, a plan is the output, and a plan belongs to exactly one schedule. Two
 * lists of the same jobs read as two sets of jobs, which is why the first
 * question they produced was "what is the difference?".
 *
 * A job is: the file, when it arrived, and what came out of it. Opening the row
 * opens the plan; a schedule with no plan opens at the check, ready to plan.
 */
type Job = {
  key: string;
  filename: string;
  sheet: string | null;
  pieces: number | null;
  length_mm: number | null;
  at: string;
  copies: number;
  uploadId: string | null;
  plan: PlanSummaryView | null;
};

function jobsFrom(uploads: UploadRecord[], plans: PlanSummaryView[]): Job[] {
  const latest = new Map<string, PlanSummaryView>();
  for (const plan of plans) {
    const held = latest.get(plan.upload_id);
    if (!held || plan.created_at > held.created_at) latest.set(plan.upload_id, plan);
  }

  const jobs: Job[] = uploads.map((upload) => ({
    key: upload.id,
    filename: upload.filename,
    sheet: upload.sheet?.name ?? null,
    pieces: upload.stats?.pieces ?? null,
    length_mm: upload.stats?.total_length_mm ?? null,
    at: upload.uploaded_at,
    copies: upload.copies ?? 1,
    uploadId: upload.id,
    plan: latest.get(upload.id) ?? null,
  }));

  // A plan whose schedule has been cleaned out of the workspace is still a plan:
  // it stays openable, and hiding it would lose work that was actually done.
  const orphaned = plans
    .filter((plan) => !uploads.some((upload) => upload.id === plan.upload_id))
    .map<Job>((plan) => ({
      key: `plan-${plan.id}`,
      filename: plan.filename,
      sheet: null,
      pieces: plan.pieces,
      length_mm: null,
      at: plan.created_at,
      copies: 1,
      uploadId: null,
      plan,
    }));

  return [...jobs, ...orphaned].sort((left, right) => (left.at < right.at ? 1 : -1));
}

function RecentJobs({
  jobs,
  busy,
  onOpen,
}: {
  jobs: Job[];
  busy: string | null;
  onOpen: (job: Job) => void;
}) {
  return (
    <details className="panel panel--quiet">
      <summary className="panel__summary">
        <IconBars width={15} height={15} />
        Recent jobs
        <span className="pill">{qty(jobs.length)}</span>
      </summary>
      <div className="panel__body">
        {jobs.length === 0 ? (
          <p className="muted small-note">
            Nothing yet. Every schedule you bring in appears here with the plan cut from it.
          </p>
        ) : (
          <div className="list">
            {jobs.map((job) => (
              <button
                type="button"
                className="list__row"
                key={job.key}
                disabled={busy !== null}
                onClick={() => onOpen(job)}
              >
                <span className="list__icon">
                  {job.plan && isProven(job.plan.optimality) ? (
                    <IconCheck width={15} height={15} />
                  ) : job.plan ? (
                    <IconScissors width={15} height={15} />
                  ) : (
                    <IconUpload width={15} height={15} />
                  )}
                </span>
                <span className="list__main">
                  <strong>{job.filename}</strong>
                  <small>
                    {job.sheet ? `${job.sheet} · ` : ''}
                    {job.pieces !== null ? `${qty(job.pieces)} pieces` : 'not read'}
                    {job.length_mm ? ` · ${metres(job.length_mm)} m` : ''}
                    {` · ${timestamp(job.at)}`}
                    {job.copies > 1 ? ` · imported ${qty(job.copies)} times` : ''}
                  </small>
                </span>
                <span className="list__meta">
                  {job.plan
                    ? `${qty(job.plan.bars_needed)} bars · ${pct(job.plan.utilisation_pct)}`
                    : 'no plan yet'}
                  <small>{busy === job.key ? 'opening…' : job.plan ? 'open plan' : 'plan this'}</small>
                </span>
              </button>
            ))}
          </div>
        )}
      </div>
    </details>
  );
}

/** Read-only view of what the API reports. Reached from the sidebar foot. */
function Settings({ state }: { state: HealthState }) {
  const data = state.kind === 'ready' ? state.data : undefined;
  const rows: Array<[string, string]> = [
    ['Application environment', data?.app?.env ?? '—'],
    ['PHP version', data?.app?.php ?? '—'],
    ['Python interpreter', data?.engine?.python_bin || 'not configured'],
    ['Project root for the CLI', data?.engine?.project_root ?? '—'],
    ['Engine time budget', data?.engine?.time_budget_s ? `${data.engine.time_budget_s} s` : '—'],
    ['OR-Tools', data?.engine?.ortools ?? '—'],
    ['Database DSN', data?.database?.dsn ?? '—'],
    ['Database server', data?.database?.server ?? '—'],
  ];
  const engine = engineVerdict(state);

  return (
    <>
      <div className="page-head">
        <div>
          <h1>System status</h1>
          <p>Read-only view of what the API reports. Nothing here changes a plan.</p>
        </div>
        <div className="page-head__actions">
          <a className="btn btn--ghost btn--sm" href="/app">
            Back to the cutting plan
          </a>
        </div>
      </div>

      <div className={engine.tone === 'ok' ? 'banner banner--ok' : 'banner banner--warn'} role="status">
        <span className="banner__icon">
          <VerdictIcon tone={engine.tone} />
        </span>
        <div>
          <strong>{engine.label}</strong>
          <p>{engine.detail}</p>
        </div>
      </div>

      <div className="panel">
        <div className="panel__head">
          <h2>Runtime</h2>
        </div>
        <div className="panel__body">
          <div className="status-list">
            {rows.map(([label, value]) => (
              <div className="status-row" key={label} style={{ gridTemplateColumns: 'minmax(0,1fr) auto' }}>
                <strong style={{ fontWeight: 540, color: 'var(--muted)' }}>{label}</strong>
                <code style={{ textAlign: 'right', wordBreak: 'break-all' }}>{value}</code>
              </div>
            ))}
          </div>
        </div>
      </div>

      <div className="panel">
        <div className="panel__head">
          <h2>Limits</h2>
        </div>
        <div className="panel__body">
          <div className="status-list">
            {Object.entries(data?.limits ?? {}).length === 0 ? (
              <p className="muted" style={{ fontSize: '0.87rem' }}>
                No limits reported yet.
              </p>
            ) : (
              Object.entries(data?.limits ?? {}).map(([key, value]) => (
                <div className="status-row" key={key} style={{ gridTemplateColumns: 'minmax(0,1fr) auto' }}>
                  <strong style={{ fontWeight: 540, color: 'var(--muted)' }}>{key.replace(/_/g, ' ')}</strong>
                  <code>{value}</code>
                </div>
              ))
            )}
          </div>
        </div>
      </div>
    </>
  );
}

export function Workspace({ path }: { path: string }) {
  const { state, refresh } = useHealth();
  const onSettings = path === '/app/settings';

  const [imported, setImported] = useState<ImportState | null>(null);
  const [stage, setStage] = useState<Stage>('check');
  const [plan, setPlan] = useState<PlanDetail | null>(null);
  const [uploads, setUploads] = useState<UploadRecord[]>([]);
  const [plans, setPlans] = useState<PlanSummaryView[]>([]);
  const [opening, setOpening] = useState<string | null>(null);
  const [openError, setOpenError] = useState<string | null>(null);

  const engineReady = engineVerdict(state).tone === 'ok';
  const jobs = jobsFrom(uploads, plans);

  const loadHistory = useCallback(async (): Promise<void> => {
    try {
      const [uploadList, planList] = await Promise.all([listUploads(), listPlans()]);
      setUploads(uploadList.uploads);
      setPlans(planList.plans);
    } catch {
      // History is a convenience: a failed list must never block the flow.
    }
  }, []);

  useEffect(() => {
    void loadHistory();
  }, [loadHistory]);

  // A bookmark to one of the old sections is a bookmark to the job: there is
  // only one, and this is it.
  useEffect(() => {
    if (!onSettings && !FLOW_PATHS.includes(path)) go('/app');
  }, [onSettings, path]);

  function startOver(): void {
    setPlan(null);
    setImported(null);
    setStage('check');
    setOpenError(null);
    go('/app');
  }

  async function openJob(job: Job): Promise<void> {
    setOpening(job.key);
    setOpenError(null);
    try {
      if (job.plan) {
        const detail = await fetchPlan(job.plan.id);
        setPlan(detail.plan);
        setImported(null);
      } else if (job.uploadId) {
        // Re-reading a stored schedule uses the same path as the upload did: no
        // sheet index, so the reader picks the worksheet again.
        const result = await previewSchedule(job.uploadId, {});
        setPlan(null);
        setImported({
          upload: result.upload,
          preview: result.preview,
          sheets: [
            {
              index: result.preview.sheet.index,
              name: result.preview.sheet.name,
              detected_rows: result.preview.summary.rows,
              header: result.preview.header,
              sample_rows: [],
            },
          ],
          previewError: null,
        });
      }
      setStage('check');
      go('/app');
      window.scrollTo({ top: 0 });
    } catch (failure) {
      setOpenError(
        failure instanceof ApiError ? failure.message : 'That job could not be opened. It may have been removed.'
      );
    } finally {
      setOpening(null);
    }
  }

  const current = plan ? 3 : !imported ? 0 : stage === 'check' ? 1 : 2;
  const title = onSettings ? 'System status' : STEPS[current].label;

  return (
    <div className="app">
      <aside className="sidebar">
        <a className="sidebar__brand" href="/" aria-label="Back to the Axumatic RebarCut website">
          <BrandMark size={28} />
          <span style={{ fontWeight: 660, letterSpacing: '-0.02em', fontSize: '0.95rem' }}>
            Axumatic
            <span className="muted" style={{ fontWeight: 520 }}>
              {' '}
              RebarCut
            </span>
          </span>
        </a>

        <nav className="sidebar__nav" aria-label="Workspace">
          <a
            className={`nav-item${onSettings ? '' : ' nav-item--active'}`}
            href="/app"
            aria-current={onSettings ? undefined : 'page'}
            onClick={(event) => {
              event.preventDefault();
              go('/app');
            }}
          >
            <IconScissors />
            Cutting plan
          </a>
        </nav>

        <div className="sidebar__foot">
          <StatusChip state={state} onClick={refresh} />
          <a
            className="link"
            href="/app/settings"
            onClick={(event) => {
              event.preventDefault();
              go('/app/settings');
            }}
          >
            <IconSettings width={13} height={13} /> System status
          </a>
        </div>
      </aside>

      <div className="main">
        <div className="topbar">
          <span className="topbar__crumb">Cutting plan</span>
          <span className="muted" aria-hidden="true">
            /
          </span>
          <span className="topbar__title">{title}</span>
          <div className="topbar__actions">
            {!onSettings ? (
              <button type="button" className="btn btn--ghost btn--sm" onClick={startOver}>
                <IconPlus width={14} height={14} />
                New schedule
              </button>
            ) : null}
            <span className="avatar" aria-hidden="true">
              AR
            </span>
          </div>
        </div>

        <main className="content">
          {onSettings ? <Settings state={state} /> : null}

          {!onSettings ? (
            <>
              <Steps current={current} />

              {openError ? (
                <div className="banner banner--danger" role="alert">
                  <span className="banner__icon">
                    <IconAlert width={15} height={15} />
                  </span>
                  <div>
                    <strong>{openError}</strong>
                    <p>Pick another plan below, or start a new schedule.</p>
                  </div>
                  <button type="button" className="btn btn--ghost btn--sm" onClick={() => void loadHistory()}>
                    Try again
                  </button>
                </div>
              ) : null}

              {plan ? (
                <>
                  <div className="flow-head">
                    <div>
                      <h1>{qty(plan.bars_needed)} bars · {pct(plan.utilisation_pct)} used</h1>
                      <p className="muted">
                        {plan.filename} · {qty(plan.stock_len_mm)} mm stock · {timestamp(plan.created_at)}
                      </p>
                    </div>
                  </div>
                  <PlanView plan={plan} />
                  <div className="flow-actions">
                    <p className="muted small-note">The plan is stored — there is nothing left to do here.</p>
                    <div className="row">
                      <button type="button" className="btn btn--ghost" onClick={() => { setPlan(null); setStage('run'); }}>
                        Try another stock length
                      </button>
                      <button type="button" className="btn btn--primary" onClick={startOver}>
                        <IconPlus width={15} height={15} />
                        New schedule
                      </button>
                    </div>
                  </div>
                </>
              ) : null}

              {!plan ? (
                <Schedules
                  imported={imported}
                  onImported={(next) => {
                    setImported(next);
                    setStage('check');
                    setPlan(null);
                    void loadHistory();
                  }}
                  onContinue={() => setStage('run')}
                />
              ) : null}

              {!plan && imported && imported.preview && stage === 'run' ? (
                <>
                  <div className="flow-head">
                    <div>
                      <h1>How is the steel bought?</h1>
                      <p className="muted">
                        {imported.upload.filename} · {qty(imported.preview.summary.pieces)} pieces of{' '}
                        {imported.preview.summary.by_diameter.length} diameters, read and checked.
                      </p>
                    </div>
                    <button type="button" className="btn btn--ghost btn--sm" onClick={() => setStage('check')}>
                      Back to the check
                    </button>
                  </div>
                  <RunForm
                    upload={imported.upload}
                    preview={imported.preview}
                    engineReady={engineReady}
                    onPlan={(result) => {
                      setPlan(result);
                      void loadHistory();
                      window.scrollTo({ top: 0 });
                    }}
                  />
                </>
              ) : null}

              <RecentJobs jobs={jobs} busy={opening} onOpen={(job) => void openJob(job)} />
            </>
          ) : null}
        </main>
      </div>
    </div>
  );
}
