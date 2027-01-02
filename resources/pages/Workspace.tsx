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
import { DEFAULT_PARAMS, RunForm, type Params } from '../components/RunForm';
import { Modal } from '../components/Modal';
import { Schedules, type ImportState } from './Schedules';
import {
  IconAlert,
  IconBars,
  IconCheck,
  IconGrid,
  IconPlus,
  IconScissors,
  IconSettings,
  IconUpload,
} from '../components/Icons';

/**
 * One job, one screen at a time.
 *
 * A schedule goes in and a cutting list comes out, in four steps: bring the file
 * in, check what was read, choose the steel, take the cutting list away. Exactly
 * one of those is on screen — the next step replaces this one, it does not open
 * underneath it — and the button that moves you on sits in a bar that never
 * scrolls away.
 *
 * The steps live in the top bar as tabs, while the sidebar holds job tools such
 * as manual column mapping and a new job. This keeps process navigation separate
 * from the actions that help with the schedule itself.
 */
const FLOW_PATHS = ['/app', '/app/uploads', '/app/optimisations', '/app/plans'];

const STEPS = [
  { key: 'schedule', label: 'Schedule', hint: 'the file you were given' },
  { key: 'check', label: 'Check', hint: 'what we read from it' },
  { key: 'plan', label: 'Plan', hint: 'how the steel is bought' },
  { key: 'cutting-list', label: 'Cutting list', hint: 'the plan, to take away' },
] as const;

type Stage = 'check' | 'run';

/** Client-side navigation inside the workspace (no full page reloads). */
function go(path: string): void {
  if (path === window.location.pathname) return;
  window.history.pushState({}, '', path);
  window.dispatchEvent(new PopStateEvent('popstate'));
  window.scrollTo({ top: 0 });
}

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

/**
 * One row per job: the schedule that came in, and the plan cut from it.
 *
 * These were two lists — "Past schedules" and "Past plans" — and they asked the
 * operator to hold a distinction the tool should hold for them: a schedule is the
 * input, a plan is the output, and a plan belongs to exactly one schedule.
 */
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
    <section className="panel panel--quiet recent-projects" aria-labelledby="recent-projects-title">
      <div className="panel__summary" id="recent-projects-title">
        <IconBars width={15} height={15} />
        Recent projects
        <span className="pill">{qty(jobs.length)}</span>
      </div>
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
    </section>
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
  const [mappingRequested, setMappingRequested] = useState(false);
  const [parametersOpen, setParametersOpen] = useState(false);
  const [parametersBusy, setParametersBusy] = useState(false);
  const [params, setParams] = useState<Params>(DEFAULT_PARAMS);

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

  // A bookmark to one of the old sections is a bookmark to the job.
  useEffect(() => {
    if (!onSettings && !FLOW_PATHS.includes(path)) go('/app');
  }, [onSettings, path]);

  function openMapping(): void {
    if (imported) {
      setMappingRequested(true);
      setPlan(null);
      setStage('check');
      go('/app');
      window.setTimeout(() => {
        document.getElementById('manual-column-mapping')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }, 0);
    }
  }

  function startOver(): void {
    setMappingRequested(false);
    setPlan(null);
    setImported(null);
    setStage('check');
    setParametersOpen(false);
    setParametersBusy(false);
    setOpenError(null);
    go('/app');
    window.scrollTo({ top: 0 });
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
          sheets: (result.preview.sheet.sheets?.length
            ? result.preview.sheet.sheets
            : [{
                index: result.preview.sheet.index,
                name: result.preview.sheet.name,
                rows: result.preview.summary.rows,
                selected: true,
              }]
          ).map((sheet) => ({
            index: sheet.index,
            name: sheet.name,
            detected_rows: sheet.rows ?? 0,
            header: sheet.index === result.preview.sheet.index ? result.preview.header : null,
            sample_rows: [],
            best: sheet.selected,
          })),
          previewError: null,
        });
      }
      setMappingRequested(false);
      setParametersOpen(false);
      setParametersBusy(false);
      setStage('check');
      go('/app');
      window.scrollTo({ top: 0 });
    } catch (failure) {
      setOpenError(
        failure instanceof ApiError ? failure.message : 'That job could not be opened. It may have been removed.',
      );
    } finally {
      setOpening(null);
    }
  }

  const current = plan ? 3 : !imported ? 0 : stage === 'check' ? 1 : 2;
  const preview = imported?.preview ?? null;
  const selectedLengthCount = params.stockLengths?.length ?? 1;
  const stockActionLabel = selectedLengthCount === 1 ? 'Choose steel length' : 'Compare lengths';
  const readyToPlan = Boolean(preview) && (preview?.summary.importable_rows ?? 0) > 0 && !preview?.summary.open_question;
  const fileLabel = plan?.filename ?? imported?.upload.filename ?? null;
  const stepAvailable = (index: number): boolean => {
    if (index === 0) return true;
    if (index === 1) return imported !== null;
    if (index === 2) return imported !== null && readyToPlan;
    return plan !== null;
  };
  const stepUnavailableReason = (index: number): string => {
    if (index === 1) return 'Upload a schedule first';
    if (index === 2) return 'Check the schedule and answer any question first';
    if (index === 3) return 'Plan the bars first';
    return '';
  };

  const goto = (index: number): void => {
    if (!stepAvailable(index)) return;
    setMappingRequested(false);
    if (index === 0) {
      startOver();
      return;
    }
    if (index === 3) return;
    if (index >= 1 && imported) {
      setPlan(null);
      setStage(index === 2 ? 'run' : 'check');
      if (index === 2) setParametersOpen(true);
      window.scrollTo({ top: 0 });
    }
  };

  return (
    <div className="workspace">
      <aside className="workspace-sidebar">
        <a className="sidebar__brand" href="/" aria-label="Back to the Axumatic RebarCut website">
          <BrandMark size={28} />
          <span className="workspace-brand__wordmark">
            Axumatic <strong>RebarCut</strong>
          </span>
        </a>

        <nav className="sidebar__nav" aria-label="Job tools">
          <div className="sidebar__group">Job tools</div>
          <button
            type="button"
            className="nav-item"
            disabled={!imported}
            title={imported ? 'Choose the worksheet and map each column by hand' : 'Upload a schedule first'}
            onClick={openMapping}
          >
            <IconGrid width={16} height={16} />
            Manual mapping
            <span className="nav-item__badge">Tool</span>
          </button>
          <button type="button" className="nav-item" onClick={startOver}>
            <IconPlus width={16} height={16} />
            New job
          </button>
        </nav>
        {!imported ? (
          <p className="sidebar__hint">Upload a schedule before using manual mapping.</p>
        ) : (
          <p className="sidebar__hint">Choose the worksheet and columns when the automatic import needs help.</p>
        )}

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
          <span className="workspace-copyright">
            © {new Date().getFullYear()} Axumatic RebarCut
          </span>
        </div>
      </aside>

      <div className="workspace-main">
        <div className="workspace-topbar">
          <nav className="progress" aria-label="Cutting plan steps">
            {STEPS.map((step, index) => {
              const done = index < current;
              const reachable = stepAvailable(index);
              const unavailableReason = stepUnavailableReason(index);
              return (
                <button
                  type="button"
                  key={step.key}
                  className={`progress__item${index === current ? ' is-current' : ''}${done ? ' is-done' : ''}`}
                  aria-current={index === current ? 'step' : undefined}
                  aria-label={reachable ? step.label : `${step.label} — ${unavailableReason}`}
                  title={reachable ? step.hint : `${step.label} unavailable: ${unavailableReason}`}
                  disabled={!reachable}
                  onClick={() => goto(index)}
                >
                  <span className="progress__mark" aria-hidden="true">
                    {done ? <IconCheck width={12} height={12} /> : index + 1}
                  </span>
                  <span className="progress__label">{step.label}</span>
                </button>
              );
            })}
          </nav>
          <div className="topbar__actions">
            {fileLabel ? <span className="topbar__title">{fileLabel}</span> : null}
            <span className="workspace-topbar__badge">
              <span aria-hidden="true" /> BBS workspace
            </span>
          </div>
        </div>

        <main className="workspace-content">
          {onSettings ? <Settings state={state} /> : null}

          {!onSettings ? (
            <>
              {openError ? (
                <div className="banner banner--danger" role="alert">
                  <span className="banner__icon">
                    <IconAlert width={15} height={15} />
                  </span>
                  <div>
                    <strong>{openError}</strong>
                    <p>Pick another job below, or start a new one.</p>
                  </div>
                  <button type="button" className="btn btn--ghost btn--sm" onClick={() => void loadHistory()}>
                    Try again
                  </button>
                </div>
              ) : null}

              {/* One step on screen. The next step replaces this one. */}
              {current === 0 || current === 1 ? (
                <Schedules
                  imported={current === 0 ? null : imported}
                  mappingRequested={mappingRequested}
                  onMappingOpenChange={setMappingRequested}
                  onImported={(next) => {
                    setImported(next);
                    setStage('check');
                    setPlan(null);
                    void loadHistory();
                  }}
                />
              ) : null}

              {current === 2 && imported?.preview ? (
                <>
                  <div className="step-head">
                    <h1>How is the steel bought?</h1>
                    <p className="muted">
                      {qty(imported.preview.summary.pieces)} pieces of{' '}
                      {imported.preview.summary.by_diameter.length} diameters are read and checked.
                      Choose the supplier length for your cutting list.
                    </p>
                  </div>
                  <div className="panel steel-summary">
                    <div className="panel__body">
                      <div>
                        <span className="tag tag--ok">{selectedLengthCount === 1 ? 'Ready to plan' : 'Ready to compare'}</span>
                        <h2>Choose your steel length</h2>
                        <p className="muted">
                          {selectedLengthCount} length{selectedLengthCount === 1 ? '' : 's'} selected · {params.kerf} mm kerf · {params.trim} mm end trim
                        </p>
                      </div>
                      <button type="button" className="btn btn--primary" onClick={() => setParametersOpen(true)}>
                        <IconScissors width={15} height={15} /> {stockActionLabel}
                      </button>
                    </div>
                  </div>
                  {parametersOpen ? (
                    <Modal title="Choose your steel length" onClose={() => {
                      if (!parametersBusy) setParametersOpen(false);
                    }}>
                      <RunForm
                        upload={imported.upload}
                        preview={imported.preview}
                        engineReady={engineReady}
                        params={params}
                        onParamsChange={setParams}
                        onCancel={() => setParametersOpen(false)}
                        onBusyChange={setParametersBusy}
                        onPlan={(result) => {
                          setParametersBusy(false);
                          setParametersOpen(false);
                          setPlan(result);
                          void loadHistory();
                          window.scrollTo({ top: 0 });
                        }}
                      />
                    </Modal>
                  ) : null}
                </>
              ) : null}

              {current === 3 && plan ? <PlanView plan={plan} /> : null}

              {current === 0 ? (
                <RecentJobs jobs={jobs.slice(0, 5)} busy={opening} onOpen={(job) => void openJob(job)} />
              ) : null}
            </>
          ) : null}
        </main>

        {/* The bar is always on screen: the step's own action, and the way back
            one step. Nothing that matters lives below the fold any more. */}
        {!onSettings ? (
          <div className="workspace-workbar">
            <span className="work-bar__where">
              <span className="work-bar__step">Step {current + 1} of 4</span>
              {current === 1 && preview
                ? `${qty(preview.summary.pieces)} pieces ready to plan`
                : current === 2
                  ? selectedLengthCount === 1
                    ? 'Create one cutting plan'
                    : 'Compare stock lengths, then choose one'
                  : current === 3
                    ? 'The plan is stored — download it above'
                    : 'Choose the schedule you were given'}
            </span>
            <div className="work-bar__actions">
              {current === 1 ? (
                <button type="button" className="btn btn--ghost" onClick={startOver}>
                  Choose another file
                </button>
              ) : null}
              {current === 2 ? (
                <button type="button" className="btn btn--ghost" onClick={() => setStage('check')}>
                  Back to the check
                </button>
              ) : null}
              {current === 3 ? (
                <button
                  type="button"
                  className="btn btn--ghost"
                  onClick={() => {
                    setPlan(null);
                    setStage('run');
                    setParametersOpen(true);
                  }}
                >
                  Try another stock length
                </button>
              ) : null}

              {current === 1 ? (
                <button
                  type="button"
                  className="btn btn--primary"
                  disabled={!readyToPlan}
                  title={readyToPlan ? undefined : 'Answer the question above first'}
                  onClick={() => {
                    setStage('run');
                    setParametersOpen(true);
                  }}
                >
                  Choose steel length
                </button>
              ) : null}

              {current === 2 ? (
                <button type="button" className="btn btn--primary" onClick={() => setParametersOpen(true)}>
                  <IconScissors width={15} height={15} />
                  {stockActionLabel}
                </button>
              ) : null}

              {current === 3 ? (
                <button type="button" className="btn btn--primary" onClick={startOver}>
                  <IconPlus width={15} height={15} />
                  New job
                </button>
              ) : null}
            </div>
          </div>
        ) : null}
      </div>
    </div>
  );
}
