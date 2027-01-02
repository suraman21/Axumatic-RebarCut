import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
  ApiError,
  fetchPlan,
  listPlans,
  listUploads,
  previewSchedule,
  type HealthState,
  type MappingOverride,
  type PlanDetail,
  type PlanSummaryView,
  type Preview,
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
  IconArrowLeft,
  IconBars,
  IconCheck,
  IconClose,
  IconEdit,
  IconEye,
  IconFolder,
  IconGrid,
  IconMenu,
  IconPlus,
  IconScissors,
  IconSearch,
  IconSettings,
  IconUpload,
} from '../components/Icons';

/** Client-side navigation inside the workspace (no full page reloads). */
function go(path: string): void {
  if (path === window.location.pathname) return;
  window.history.pushState({}, '', path);
  window.dispatchEvent(new PopStateEvent('popstate'));
  window.scrollTo({ top: 0 });
}

const STEPS = [
  { key: 'schedule', label: 'Schedule', hint: 'the file you were given' },
  { key: 'check', label: 'Check', hint: 'what we read from it' },
  { key: 'plan', label: 'Plan', hint: 'how the steel is bought' },
  { key: 'cutting-list', label: 'Cutting list', hint: 'the plan, to take away' },
] as const;

type Stage = 'check' | 'run';
type RouteKind = 'dashboard' | 'new' | 'project' | 'edit' | 'settings' | 'unknown';
type WorkspaceRoute = { kind: RouteKind; id?: string };

function parseRoute(path: string): WorkspaceRoute {
  const clean = path.length > 1 ? path.replace(/\/+$/, '') : path;
  if (clean === '/app/settings') return { kind: 'settings' };
  if (clean === '/app' || clean === '/app/plans') return { kind: 'dashboard' };
  if (clean === '/app/projects/new' || clean === '/app/uploads' || clean === '/app/optimisations') {
    return { kind: 'new' };
  }
  const project = clean.match(/^\/app\/projects\/([^/]+)(?:\/(edit))?$/);
  if (project) return { kind: project[2] ? 'edit' : 'project', id: project[1] };
  return { kind: 'unknown' };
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
  sourceAvailable: boolean;
};

/**
 * A project is a saved plan, not just an uploaded file. Keeping every plan
 * visible means two stock-length options remain two manageable projects, while
 * an upload with no plan still appears as a draft.
 */
export function jobsFrom(uploads: UploadRecord[], plans: PlanSummaryView[]): Job[] {
  const plannedUploadIds = new Set(plans.map((plan) => plan.upload_id));
  const plannedGroups = new Set<string>();
  for (const upload of uploads) {
    if ([upload.id, ...(upload.copy_ids ?? [])].some((id) => plannedUploadIds.has(id))) {
      plannedGroups.add(upload.id);
    }
  }

  const jobs = plans.map<Job>((plan) => {
    const upload = uploads.find(
      (candidate) => candidate.id === plan.upload_id || candidate.copy_ids?.includes(plan.upload_id),
    );
    // A copy can keep display metadata alive, but only the original upload is
    // the source that the server uses when editing or re-optimising this plan.
    const sourceUpload = uploads.find((candidate) => candidate.id === plan.upload_id);
    return {
      key: `plan-${plan.id}`,
      filename: plan.filename,
      sheet: upload?.sheet?.name ?? null,
      pieces: upload?.stats?.pieces ?? plan.pieces,
      length_mm: upload?.stats?.total_length_mm ?? null,
      at: plan.updated_at || plan.created_at,
      copies: upload?.copies ?? 1,
      uploadId: plan.upload_id,
      plan,
      sourceAvailable: sourceUpload !== undefined
        && sourceUpload.source_available !== false
        && plan.source_available !== false,
    };
  });

  for (const upload of uploads) {
    if (plannedGroups.has(upload.id)) continue;
    jobs.push({
      key: `upload-${upload.id}`,
      filename: upload.filename,
      sheet: upload.sheet?.name ?? null,
      pieces: upload.stats?.pieces ?? null,
      length_mm: upload.stats?.total_length_mm ?? null,
      at: upload.uploaded_at,
      copies: upload.copies ?? 1,
      uploadId: upload.id,
      plan: null,
      sourceAvailable: upload.source_available !== false,
    });
  }

  return jobs.sort((left, right) => right.at.localeCompare(left.at));
}

type ReadyImportState = ImportState & { preview: Preview };

function importStateFromPreview(result: { preview: Preview; upload: UploadRecord }): ReadyImportState {
  const { preview, upload } = result;
  const sheets = preview.sheet.sheets?.length
    ? preview.sheet.sheets
    : [{
        index: preview.sheet.index,
        name: preview.sheet.name,
        rows: preview.summary.rows,
        selected: true,
      }];
  return {
    upload,
    preview,
    sheets: sheets.map((sheet) => ({
      index: sheet.index,
      name: sheet.name,
      detected_rows: sheet.rows ?? 0,
      header: sheet.index === preview.sheet.index ? preview.header : null,
      sample_rows: [],
      best: sheet.selected,
    })),
    previewError: null,
  };
}

function numberParam(value: unknown, fallback: number): number {
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : fallback;
}

function paramsFromPlan(plan: PlanDetail): Params {
  const stock = numberParam(plan.params.stock_len_mm ?? plan.stock_len_mm, DEFAULT_PARAMS.stock);
  return {
    stock,
    stockLengths: [stock],
    kerf: numberParam(plan.params.kerf_mm, DEFAULT_PARAMS.kerf),
    trim: numberParam(plan.params.trim_mm, DEFAULT_PARAMS.trim),
    offcut: numberParam(plan.params.min_reusable_offcut_mm, DEFAULT_PARAMS.offcut),
  };
}

function storedPreviewOptions(plan: PlanDetail): MappingOverride {
  const saved = plan.import_options;
  const options: MappingOverride = {
    sheet_index: saved?.sheet_index,
    mapping: saved?.mapping,
    default_grade: saved?.default_grade,
    length_unit: saved?.length_unit,
    dedupe: saved?.dedupe,
    incomplete: saved?.incomplete,
    accept_source_rows: saved?.accept_source_rows,
  };
  // Older records did not persist import answers. Their params still identify
  // the worksheet that produced the answer, so use it for the first edit. An
  // explicit null is different: it means automatic sheet selection.
  const hasSavedSheet = saved !== null && saved !== undefined
    && Object.prototype.hasOwnProperty.call(saved, 'sheet_index');
  if (!hasSavedSheet && options.sheet_index === undefined) {
    const sheet = plan.params.sheet;
    if (sheet && typeof sheet === 'object' && 'index' in sheet) {
      const legacySheet = sheet as { index?: unknown; auto_selected?: unknown };
      // A legacy automatic import was workbook-wide; its leading sheet is not
      // permission to narrow the next edit to just that worksheet.
      if (legacySheet.auto_selected !== true) {
        const index = Number(legacySheet.index);
        if (Number.isInteger(index) && index >= 0) options.sheet_index = index;
      }
    }
  }
  return options;
}

export function ProjectDashboard({
  jobs,
  busy,
  loading,
  error,
  onOpen,
  onEdit,
  onNew,
  onRetry,
}: {
  jobs: Job[];
  busy: string | null;
  loading: boolean;
  error: string | null;
  onOpen: (job: Job) => void;
  onEdit: (job: Job) => void;
  onNew: () => void;
  onRetry: () => void;
}) {
  const [query, setQuery] = useState('');
  const [filter, setFilter] = useState<'all' | 'ready' | 'draft'>('all');
  const planned = jobs.filter((job) => job.plan !== null);
  const totalBars = planned.reduce((total, job) => total + (job.plan?.bars_needed ?? 0), 0);
  const averageUtilisation = planned.length
    ? planned.reduce((total, job) => total + (job.plan?.utilisation_pct ?? 0), 0) / planned.length
    : null;
  const filtered = useMemo(() => {
    const needle = query.trim().toLowerCase();
    return jobs.filter((job) => {
      if (filter === 'ready' && !job.plan) return false;
      if (filter === 'draft' && job.plan) return false;
      return !needle || `${job.filename} ${job.sheet ?? ''}`.toLowerCase().includes(needle);
    });
  }, [jobs, query, filter]);

  return (
    <div className="dashboard">
      <section className="dashboard-hero">
        <div>
          <span className="eyebrow">Rebar cutting workspace</span>
          <h1>Your projects, in one place.</h1>
          <p>Open a cutting plan, adjust the steel settings, or start a new schedule. Every saved project stays easy to find.</p>
        </div>
        <button type="button" className="btn btn--primary dashboard-hero__new" onClick={onNew}>
          <IconPlus width={16} height={16} /> New project
        </button>
      </section>

      <div className="dashboard-stats" aria-label="Workspace summary">
        <div className="dashboard-stat">
          <span className="dashboard-stat__icon"><IconFolder width={18} height={18} /></span>
          <div><span>Saved projects</span><strong>{qty(planned.length)}</strong><small>plans ready to open</small></div>
        </div>
        <div className="dashboard-stat">
          <span className="dashboard-stat__icon"><IconBars width={18} height={18} /></span>
          <div><span>Bars planned</span><strong>{qty(totalBars)}</strong><small>across all saved projects</small></div>
        </div>
        <div className="dashboard-stat">
          <span className="dashboard-stat__icon"><IconCheck width={18} height={18} /></span>
          <div><span>Average utilisation</span><strong>{averageUtilisation === null ? '—' : pct(averageUtilisation)}</strong><small>useful steel across projects</small></div>
        </div>
      </div>

      <section className="panel project-panel" aria-labelledby="projects-title">
        <div className="project-panel__head">
          <div>
            <h2 id="projects-title">Projects</h2>
            <p>{jobs.length === 0 ? 'Your schedules and cutting plans will appear here.' : `${qty(jobs.length)} schedule${jobs.length === 1 ? '' : 's'} and plan${jobs.length === 1 ? '' : 's'}`}</p>
          </div>
          <label className="project-search">
            <IconSearch width={15} height={15} />
            <span className="sr-only">Search projects</span>
            <input value={query} onChange={(event) => setQuery(event.target.value)} placeholder="Search projects…" />
          </label>
        </div>
        <div className="project-filters" role="group" aria-label="Filter projects">
          {([['all', 'All'], ['ready', 'With plans'], ['draft', 'Needs a plan']] as const).map(([value, label]) => (
            <button type="button" key={value} className={filter === value ? 'is-active' : ''} aria-pressed={filter === value} onClick={() => setFilter(value)}>
              {label}
            </button>
          ))}
        </div>

        {loading ? (
          <div className="workspace-loading" role="status"><span className="spinner" /> Loading your projects…</div>
        ) : error ? (
          <div className="project-empty project-empty--error">
            <IconAlert width={22} height={22} />
            <h3>We could not load your projects</h3>
            <p>{error}</p>
            <button type="button" className="btn btn--ghost btn--sm" onClick={onRetry}>Try again</button>
          </div>
        ) : filtered.length === 0 ? (
          <div className="project-empty">
            <span className="project-empty__icon"><IconFolder width={24} height={24} /></span>
            <h3>{jobs.length === 0 ? 'Start your first project' : 'No matching projects'}</h3>
            <p>{jobs.length === 0 ? 'Upload a bar bending schedule and RebarCut will turn it into a checked cutting plan.' : 'Try another search or filter.'}</p>
            {jobs.length === 0 ? <button type="button" className="btn btn--primary" onClick={onNew}><IconPlus width={15} height={15} /> New project</button> : null}
          </div>
        ) : (
          <div className="project-list">
            {filtered.map((job) => {
              const plan = job.plan;
              const isBusy = busy === job.key;
              const unavailableDraft = !plan && !job.sourceAvailable;
              return (
                <article className={`project-row${plan ? '' : ' project-row--draft'}`} key={job.key}>
                  <button type="button" className="project-row__identity" disabled={busy !== null || unavailableDraft} onClick={() => onOpen(job)}>
                    <span className="project-row__icon">
                      {plan && isProven(plan.optimality) ? <IconCheck width={17} height={17} /> : plan ? <IconScissors width={17} height={17} /> : <IconUpload width={17} height={17} />}
                    </span>
                    <span>
                      <strong>{job.filename}</strong>
                      <small>
                        {job.sheet ? `${job.sheet} · ` : ''}
                        {job.pieces !== null ? `${qty(job.pieces)} pieces` : 'Schedule not read yet'}
                        {job.length_mm ? ` · ${metres(job.length_mm)} m` : ''}
                        {job.copies > 1 ? ` · ${qty(job.copies)} imports` : ''}
                      </small>
                    </span>
                  </button>
                  <div className="project-row__result">
                    {plan ? (
                      <><strong>{qty(plan.bars_needed)} <small>bars</small></strong><span>{pct(plan.utilisation_pct)} utilised</span></>
                    ) : unavailableDraft ? (
                      <span className="tag tag--plain">Source unavailable</span>
                    ) : (
                      <span className="tag tag--warn">Plan needed</span>
                    )}
                  </div>
                  <div className="project-row__status">
                    <span className={`tag ${plan ? isProven(plan.optimality) ? 'tag--ok' : 'tag--warn' : 'tag--plain'}`}>
                      {plan ? isProven(plan.optimality) ? 'Ready' : 'Review' : 'Draft'}
                    </span>
                    <small>{timestamp(job.at)}</small>
                  </div>
                  <div className="project-row__actions">
                    <button type="button" className="btn btn--ghost btn--sm" disabled={busy !== null || unavailableDraft} onClick={() => onOpen(job)}>
                      <IconEye width={14} height={14} /> {isBusy ? 'Opening…' : unavailableDraft ? 'Source unavailable' : plan ? 'Open' : 'Plan this'}
                    </button>
                    {plan ? (
                      <button
                        type="button"
                        className="btn btn--quiet btn--sm"
                        disabled={busy !== null || !job.sourceAvailable}
                        title={job.sourceAvailable ? 'Edit this project' : 'The original schedule is no longer available'}
                        onClick={() => onEdit(job)}
                      >
                        <IconEdit width={14} height={14} /> Edit
                      </button>
                    ) : null}
                  </div>
                </article>
              );
            })}
          </div>
        )}
      </section>
    </div>
  );
}

/** Read-only runtime information, kept out of the project workflow. */
function Settings({ state, onBack }: { state: HealthState; onBack: () => void }) {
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
        <div><h1>System status</h1><p>Read-only runtime details. Nothing here changes a project.</p></div>
        <div className="page-head__actions"><button type="button" className="btn btn--ghost btn--sm" onClick={onBack}><IconArrowLeft width={14} height={14} /> Back to projects</button></div>
      </div>
      <div className={engine.tone === 'ok' ? 'banner banner--ok' : 'banner banner--warn'} role="status">
        <span className="banner__icon"><VerdictIcon tone={engine.tone} /></span>
        <div><strong>{engine.label}</strong><p>{engine.detail}</p></div>
      </div>
      <div className="panel">
        <div className="panel__head"><h2>Runtime</h2></div>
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
        <div className="panel__head"><h2>Limits</h2></div>
        <div className="panel__body">
          <div className="status-list">
            {Object.entries(data?.limits ?? {}).length === 0 ? <p className="muted" style={{ fontSize: '0.87rem' }}>No limits reported yet.</p> : Object.entries(data?.limits ?? {}).map(([key, value]) => (
              <div className="status-row" key={key} style={{ gridTemplateColumns: 'minmax(0,1fr) auto' }}>
                <strong style={{ fontWeight: 540, color: 'var(--muted)' }}>{key.replace(/_/g, ' ')}</strong><code>{value}</code>
              </div>
            ))}
          </div>
        </div>
      </div>
    </>
  );
}

type EditSession = { plan: PlanDetail; imported: ReadyImportState; params: Params };

export function Workspace({ path }: { path: string }) {
  const { state, refresh } = useHealth();
  const route = parseRoute(path);
  const [sidebarOpen, setSidebarOpen] = useState(false);
  const [imported, setImported] = useState<ImportState | null>(null);
  const [stage, setStage] = useState<Stage>('check');
  const [plan, setPlan] = useState<PlanDetail | null>(null);
  const [editSession, setEditSession] = useState<EditSession | null>(null);
  const [uploads, setUploads] = useState<UploadRecord[]>([]);
  const [plans, setPlans] = useState<PlanSummaryView[]>([]);
  const [historyLoading, setHistoryLoading] = useState(true);
  const [historyError, setHistoryError] = useState<string | null>(null);
  const [opening, setOpening] = useState<string | null>(null);
  const [routeBusy, setRouteBusy] = useState<string | null>(null);
  const [openError, setOpenError] = useState<string | null>(null);
  const [mappingRequested, setMappingRequested] = useState(false);
  const [parametersOpen, setParametersOpen] = useState(false);
  const [parametersBusy, setParametersBusy] = useState(false);
  const [editorBusy, setEditorBusy] = useState(false);
  const [params, setParams] = useState<Params>(DEFAULT_PARAMS);
  const routeOperation = useRef(0);

  const engineReady = engineVerdict(state).tone === 'ok';
  const jobs = useMemo(() => jobsFrom(uploads, plans), [uploads, plans]);

  const loadHistory = useCallback(async (): Promise<void> => {
    setHistoryLoading(true);
    try {
      const [uploadList, planList] = await Promise.all([listUploads(), listPlans()]);
      setUploads(uploadList.uploads);
      setPlans(planList.plans);
      setHistoryError(null);
    } catch (failure) {
      setHistoryError(failure instanceof ApiError ? failure.describe() : 'The project list could not be loaded.');
    } finally {
      setHistoryLoading(false);
    }
  }, []);

  useEffect(() => { void loadHistory(); }, [loadHistory]);

  const openProject = useCallback(async (id: string): Promise<void> => {
    const operation = ++routeOperation.current;
    setRouteBusy(id);
    setOpenError(null);
    setPlan(null);
    setEditSession(null);
    try {
      const result = await fetchPlan(id);
      if (operation !== routeOperation.current) return;
      setPlan(result.plan);
    } catch (failure) {
      if (operation !== routeOperation.current) return;
      setOpenError(failure instanceof ApiError ? failure.describe() : 'That project could not be opened.');
    } finally {
      if (operation === routeOperation.current) setRouteBusy(null);
    }
  }, []);

  const openEditor = useCallback(async (id: string): Promise<void> => {
    const operation = ++routeOperation.current;
    setRouteBusy(id);
    setOpenError(null);
    setPlan(null);
    setEditSession(null);
    try {
      const result = await fetchPlan(id);
      if (result.plan.source_available === false) {
        setOpenError('The original schedule is no longer available. This project is view only.');
        return;
      }
      const options = storedPreviewOptions(result.plan);
      const preview = await previewSchedule(result.plan.upload_id, options);
      if (operation !== routeOperation.current) return;
      setEditSession({
        plan: result.plan,
        imported: importStateFromPreview(preview),
        params: paramsFromPlan(result.plan),
      });
    } catch (failure) {
      if (operation !== routeOperation.current) return;
      setOpenError(failure instanceof ApiError ? failure.describe() : 'This project could not be opened for editing.');
    } finally {
      if (operation === routeOperation.current) setRouteBusy(null);
    }
  }, []);

  useEffect(() => {
    if (route.kind === 'unknown') {
      go('/app');
      return;
    }
    if (route.kind === 'project' && route.id) {
      void openProject(route.id);
      return;
    }
    if (route.kind === 'edit' && route.id) {
      void openEditor(route.id);
      return;
    }
    // Leaving a project invalidates any request that is still in flight.
    routeOperation.current += 1;
    setRouteBusy(null);
    setOpenError(null);
    setPlan(null);
    setEditSession(null);
  }, [path, route.kind, route.id, openProject, openEditor]);

  function closeSidebar(): void { setSidebarOpen(false); }

  function showDashboard(): void {
    routeOperation.current += 1;
    setPlan(null);
    setEditSession(null);
    setOpenError(null);
    closeSidebar();
    go('/app');
  }

  function startNew(): void {
    routeOperation.current += 1;
    setMappingRequested(false);
    setPlan(null);
    setEditSession(null);
    setImported(null);
    setStage('check');
    setParametersOpen(false);
    setParametersBusy(false);
    setOpenError(null);
    closeSidebar();
    go('/app/projects/new');
    window.scrollTo({ top: 0 });
  }

  function openMapping(): void {
    if (!imported) return;
    setMappingRequested(true);
    setStage('check');
    setParametersOpen(false);
    closeSidebar();
    go('/app/projects/new');
    window.setTimeout(() => document.getElementById('manual-column-mapping')?.scrollIntoView({ behavior: 'smooth', block: 'center' }), 0);
  }

  async function openJob(job: Job): Promise<void> {
    setOpening(job.key);
    setOpenError(null);
    try {
      if (job.plan) {
        go(`/app/projects/${job.plan.id}`);
        return;
      }
      if (!job.uploadId) return;
      if (!job.sourceAvailable) {
        setOpenError('The original schedule is no longer available. Upload it again before planning.');
        return;
      }
      const result = await previewSchedule(job.uploadId, {});
      setImported(importStateFromPreview(result));
      setPlan(null);
      setEditSession(null);
      setMappingRequested(false);
      setParametersOpen(false);
      setStage('check');
      go('/app/projects/new');
    } catch (failure) {
      setOpenError(failure instanceof ApiError ? failure.describe() : 'That project could not be opened.');
    } finally {
      setOpening(null);
    }
  }

  function editJob(job: Job): void {
    if (!job.plan || !job.sourceAvailable) return;
    closeSidebar();
    go(`/app/projects/${job.plan.id}/edit`);
  }

  const current = imported ? (stage === 'check' ? 1 : 2) : 0;
  const preview = imported?.preview ?? null;
  const selectedLengthCount = params.stockLengths?.length ?? 1;
  const stockActionLabel = selectedLengthCount === 1 ? 'Choose steel length' : 'Compare lengths';
  const readyToPlan = Boolean(preview) && (preview?.summary.importable_rows ?? 0) > 0 && !preview?.summary.open_question;
  const fileLabel = imported?.upload.filename ?? null;
  const stepAvailable = (index: number): boolean => {
    if (index === 0) return true;
    if (index === 1) return imported !== null;
    if (index === 2) return imported !== null && readyToPlan;
    return false;
  };
  const stepUnavailableReason = (index: number): string => {
    if (index === 1) return 'Upload a schedule first';
    if (index === 2) return 'Check the schedule and answer any question first';
    return 'Create a plan to open the cutting list';
  };
  const goto = (index: number): void => {
    if (!stepAvailable(index)) return;
    setMappingRequested(false);
    if (index === 0) { startNew(); return; }
    if (!imported) return;
    setPlan(null);
    if (index === 1) {
      setStage('check');
      setParametersOpen(false);
    } else if (index === 2) {
      setStage('run');
      setParametersOpen(true);
    }
    window.scrollTo({ top: 0 });
  };

  const routeTitle = route.kind === 'dashboard'
    ? 'Projects'
    : route.kind === 'new'
      ? 'New project'
      : route.kind === 'settings'
        ? 'System status'
        : plan?.filename ?? editSession?.plan.filename ?? 'Project';

  return (
    <div className="workspace workspace-refresh">
      <aside className={`workspace-sidebar${sidebarOpen ? ' is-open' : ''}`}>
        <div className="sidebar__top">
          <a className="sidebar__brand" href="/app" aria-label="Axumatic RebarCut projects" onClick={(event) => { event.preventDefault(); showDashboard(); }}>
            <BrandMark size={28} />
            <span className="workspace-brand__wordmark">Axumatic <strong>RebarCut</strong></span>
          </a>
          <button type="button" className="sidebar__menu" aria-label={sidebarOpen ? 'Close navigation' : 'Open navigation'} aria-expanded={sidebarOpen} onClick={() => setSidebarOpen(!sidebarOpen)}>
            {sidebarOpen ? <IconClose width={19} height={19} /> : <IconMenu width={19} height={19} />}
          </button>
        </div>

        <nav className="sidebar__nav" aria-label="Workspace navigation">
          <div className="sidebar__group">Workspace</div>
          <button type="button" className={`nav-item${route.kind === 'dashboard' ? ' is-active' : ''}`} onClick={showDashboard}>
            <IconFolder width={17} height={17} /> Projects <span className="nav-item__badge">{qty(plans.length)}</span>
          </button>
          <button type="button" className={`nav-item${route.kind === 'new' ? ' is-active' : ''}`} onClick={startNew}>
            <IconPlus width={17} height={17} /> New project
          </button>
          <button
            type="button"
            className="nav-item"
            disabled={!imported}
            title={imported ? 'Choose the worksheet and map each column by hand' : 'Start a project before using manual mapping'}
            onClick={openMapping}
          >
            <IconGrid width={17} height={17} /> Manual mapping <span className="nav-item__badge">Tool</span>
          </button>
        </nav>
        <p className="sidebar__hint">{imported ? 'Choose the worksheet and columns when the automatic import needs help.' : 'Upload a schedule to start a project, or open a saved cutting plan.'}</p>

        <div className="sidebar__foot">
          <StatusChip state={state} onClick={refresh} />
          <button type="button" className="link sidebar__status-link" onClick={() => { closeSidebar(); go('/app/settings'); }}>
            <IconSettings width={14} height={14} /> System status
          </button>
          <span className="workspace-copyright">© {new Date().getFullYear()} Axumatic RebarCut</span>
        </div>
      </aside>

      <div className="workspace-main">
        <header className="workspace-topbar">
          {route.kind === 'new' ? (
            <nav className="progress" aria-label="Cutting plan steps">
              {STEPS.map((step, index) => {
                const done = index < current;
                const reachable = stepAvailable(index);
                return (
                  <button
                    type="button"
                    key={step.key}
                    className={`progress__item${index === current ? ' is-current' : ''}${done ? ' is-done' : ''}`}
                    aria-current={index === current ? 'step' : undefined}
                    aria-label={reachable ? step.label : `${step.label} — ${stepUnavailableReason(index)}`}
                    title={reachable ? step.hint : `${step.label} unavailable: ${stepUnavailableReason(index)}`}
                    disabled={!reachable}
                    onClick={() => goto(index)}
                  >
                    <span className="progress__mark" aria-hidden="true">{done ? <IconCheck width={12} height={12} /> : index + 1}</span>
                    <span className="progress__label">{step.label}</span>
                  </button>
                );
              })}
            </nav>
          ) : (
            <div className="workspace-breadcrumb">
              <button type="button" onClick={showDashboard}>Projects</button>
              <span aria-hidden="true">/</span>
              <strong>{routeTitle}</strong>
            </div>
          )}
          <div className="topbar__actions">
            {fileLabel && route.kind === 'new' ? <span className="topbar__title">{fileLabel}</span> : null}
            <span className="workspace-topbar__badge"><span aria-hidden="true" /> BBS workspace</span>
          </div>
        </header>

        <main className="workspace-content">
          {route.kind === 'settings' ? <Settings state={state} onBack={showDashboard} /> : null}

          {route.kind === 'dashboard' ? (
            <ProjectDashboard
              jobs={jobs}
              busy={opening}
              loading={historyLoading}
              error={historyError ?? openError}
              onOpen={(job) => void openJob(job)}
              onEdit={editJob}
              onNew={startNew}
              onRetry={() => { setOpenError(null); void loadHistory(); }}
            />
          ) : null}

          {route.kind === 'new' ? (
            <>
              {openError ? <div className="banner banner--danger" role="alert"><span className="banner__icon"><IconAlert width={15} height={15} /></span><div><strong>{openError}</strong><p>Choose another schedule or return to your projects.</p></div></div> : null}
              {current === 0 || current === 1 ? (
                <Schedules
                  imported={current === 0 ? null : imported}
                  mappingRequested={mappingRequested}
                  onMappingOpenChange={setMappingRequested}
                  onImported={(next) => { setImported(next); setStage('check'); setPlan(null); void loadHistory(); }}
                />
              ) : null}

              {current === 2 && imported?.preview ? (
                <>
                  <div className="step-head">
                    <h1>How is the steel bought?</h1>
                    <p className="muted">{qty(imported.preview.summary.pieces)} pieces of {imported.preview.summary.by_diameter.length} diameters are read and checked. Choose the supplier length for your cutting list.</p>
                  </div>
                  <div className="panel steel-summary">
                    <div className="panel__body">
                      <div>
                        <span className="tag tag--ok">{selectedLengthCount === 1 ? 'Ready to plan' : 'Ready to compare'}</span>
                        <h2>Choose your steel length</h2>
                        <p className="muted">{selectedLengthCount} length{selectedLengthCount === 1 ? '' : 's'} selected · {params.kerf} mm kerf · {params.trim} mm end trim</p>
                      </div>
                      <button type="button" className="btn btn--primary" onClick={() => setParametersOpen(true)}><IconScissors width={15} height={15} /> {stockActionLabel}</button>
                    </div>
                  </div>
                  {parametersOpen ? (
                    <Modal title="Choose your steel length" onClose={() => { if (!parametersBusy) setParametersOpen(false); }}>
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
                          void loadHistory();
                          go(`/app/projects/${result.id}`);
                        }}
                      />
                    </Modal>
                  ) : null}
                </>
              ) : null}
            </>
          ) : null}

          {route.kind === 'project' ? (
            <>
              {openError ? <div className="banner banner--danger" role="alert"><span className="banner__icon"><IconAlert width={15} height={15} /></span><div><strong>{openError}</strong><p>Return to the project list and try again.</p></div><button type="button" className="btn btn--ghost btn--sm" onClick={showDashboard}>Back to projects</button></div> : null}
              {routeBusy ? <div className="workspace-loading" role="status"><span className="spinner" /> Opening project…</div> : null}
              {plan ? (
                <>
                  <div className="page-head project-detail-head">
                    <div><span className="eyebrow">Saved project</span><h1>{plan.filename}</h1><p>{qty(plan.pieces)} pieces · planned {timestamp(plan.created_at)}{plan.updated_at ? ` · updated ${timestamp(plan.updated_at)}` : ''}</p></div>
                    <div className="page-head__actions"><button type="button" className="btn btn--ghost btn--sm" onClick={showDashboard}><IconArrowLeft width={14} height={14} /> All projects</button></div>
                  </div>
                  <PlanView
                    plan={plan}
                    canEdit={plan.source_available !== false}
                    onEdit={() => go(`/app/projects/${plan.id}/edit`)}
                  />
                </>
              ) : null}
            </>
          ) : null}

          {route.kind === 'edit' ? (
            <>
              {openError ? <div className="banner banner--danger" role="alert"><span className="banner__icon"><IconAlert width={15} height={15} /></span><div><strong>{openError}</strong><p>The saved plan is still available. Return to it without making changes.</p></div><button type="button" className="btn btn--ghost btn--sm" onClick={() => route.id ? go(`/app/projects/${route.id}`) : showDashboard()}>Back to plan</button></div> : null}
              {routeBusy ? <div className="workspace-loading" role="status"><span className="spinner" /> Preparing the project editor…</div> : null}
              {editSession ? (
                <div className="editor-page">
                  <div className="page-head">
                    <div><span className="eyebrow">Edit project</span><h1>{editSession.plan.filename}</h1><p>Update the stock length or cutting rules. This replaces the current plan without creating a duplicate project.</p></div>
                    <div className="page-head__actions"><button type="button" className="btn btn--ghost btn--sm" onClick={() => go(`/app/projects/${editSession.plan.id}`)}><IconArrowLeft width={14} height={14} /> Cancel editing</button></div>
                  </div>
                  <div className="editor-current panel">
                    <div className="panel__body">
                      <span className="tag tag--plain">Current answer</span>
                      <strong>{editSession.plan.answer}</strong>
                      <p className="muted small-note">The original project ID and creation date are preserved when you save.</p>
                    </div>
                  </div>
                  <section className="panel editor-panel" aria-labelledby="editor-title">
                    <div className="panel__head"><div><h2 id="editor-title">Project settings</h2><p className="muted small-note">Compare options first if you are unsure. Only your final choice is saved.</p></div></div>
                    <div className="panel__body">
                      <RunForm
                        upload={editSession.imported.upload}
                        preview={editSession.imported.preview}
                        engineReady={engineReady}
                        params={editSession.params}
                        onParamsChange={(next) => setEditSession((currentSession) => currentSession ? { ...currentSession, params: next } : currentSession)}
                        onCancel={() => go(`/app/projects/${editSession.plan.id}`)}
                        onBusyChange={setEditorBusy}
                        onPlan={(result) => { setEditorBusy(false); setEditSession(null); void loadHistory(); go(`/app/projects/${result.id}`); }}
                        planId={editSession.plan.id}
                        importOptions={storedPreviewOptions(editSession.plan)}
                      />
                    </div>
                  </section>
                  {editorBusy ? <p className="muted small-note editor-busy" role="status">Saving your changes…</p> : null}
                </div>
              ) : null}
            </>
          ) : null}
        </main>

        {route.kind === 'new' ? (
          <div className="workspace-workbar">
            <span className="work-bar__where">
              <span className="work-bar__step">Step {current + 1} of 4</span>
              {current === 1 && preview ? `${qty(preview.summary.pieces)} pieces ready to plan` : current === 2 ? selectedLengthCount === 1 ? 'Create one cutting plan' : 'Compare stock lengths, then choose one' : 'Choose the schedule you were given'}
            </span>
            <div className="work-bar__actions">
              <button type="button" className="btn btn--ghost" onClick={showDashboard}>All projects</button>
              {current === 1 ? <button type="button" className="btn btn--ghost" onClick={() => { setImported(null); setStage('check'); setParametersOpen(false); }}>Choose another file</button> : null}
              {current === 2 ? <button type="button" className="btn btn--ghost" onClick={() => setStage('check')}>Back to the check</button> : null}
              {current === 1 ? <button type="button" className="btn btn--primary" disabled={!readyToPlan} title={readyToPlan ? undefined : 'Answer the question above first'} onClick={() => { setStage('run'); setParametersOpen(true); }}>Choose steel length</button> : null}
              {current === 2 ? <button type="button" className="btn btn--primary" onClick={() => setParametersOpen(true)}><IconScissors width={15} height={15} /> {stockActionLabel}</button> : null}
            </div>
          </div>
        ) : null}
      </div>
    </div>
  );
}
