import { useMemo } from 'react';
import type { HealthResponse, HealthState } from '../api/client';
import { engineVerdict, useHealth } from '../lib/useHealth';
import { BrandMark } from '../components/Brand';
import { StatusChip, VerdictIcon } from '../components/StatusChip';
import {
  IconAlert,
  IconBars,
  IconChart,
  IconCheck,
  IconClock,
  IconDoc,
  IconGrid,
  IconPlus,
  IconScissors,
  IconSettings,
  IconUpload,
} from '../components/Icons';

type Section = {
  path: string;
  label: string;
  icon: typeof IconGrid;
  badge?: string;
};

const NAV: Section[] = [
  { path: '/app', label: 'Overview', icon: IconGrid },
  { path: '/app/uploads', label: 'Schedules', icon: IconUpload },
  { path: '/app/optimisations', label: 'Optimisations', icon: IconScissors },
  { path: '/app/plans', label: 'Cutting plans', icon: IconBars },
  { path: '/app/settings', label: 'Settings', icon: IconSettings },
];

const TITLES: Record<string, string> = {
  '/app': 'Overview',
  '/app/uploads': 'Schedules',
  '/app/optimisations': 'Optimisations',
  '/app/plans': 'Cutting plans',
  '/app/settings': 'Settings',
};

/** Client-side navigation inside the workspace (no full page reloads). */
function go(path: string): void {
  if (path === window.location.pathname) return;
  window.history.pushState({}, '', path);
  window.dispatchEvent(new PopStateEvent('popstate'));
  window.scrollTo({ top: 0 });
}

function NavItem({ item, active }: { item: Section; active: boolean }) {
  const Icon = item.icon;
  return (
    <a
      className={`nav-item${active ? ' nav-item--active' : ''}`}
      href={item.path}
      aria-current={active ? 'page' : undefined}
      onClick={(event) => {
        event.preventDefault();
        go(item.path);
      }}
    >
      <Icon />
      {item.label}
      {item.badge ? <span className="nav-item__badge">{item.badge}</span> : null}
    </a>
  );
}

function healthTone(data: HealthResponse | undefined): 'ok' | 'warn' | 'danger' {
  if (!data) return 'warn';
  return data.status === 'ok' ? 'ok' : 'warn';
}

function Kpi({
  label,
  value,
  hint,
  suffix,
}: {
  label: string;
  value: string;
  hint: string;
  suffix?: string;
}) {
  return (
    <div className="kpi">
      <span className="kpi__label">{label}</span>
      <span className="kpi__value">
        {value}
        {suffix ? <small>{suffix}</small> : null}
      </span>
      <span className="kpi__hint">{hint}</span>
    </div>
  );
}

function StatusRows({ state }: { state: HealthState }) {
  const engine = engineVerdict(state);
  const data = state.kind === 'ready' ? state.data : undefined;
  const db = data?.database;
  const php = data?.app?.php;

  return (
    <div className="status-list">
      <div className="status-row">
        <VerdictIcon tone={engine.tone} />
        <div>
          <strong>{engine.label}</strong>
          <small>{engine.detail}</small>
        </div>
        <code>{data?.engine?.python ? `py ${data.engine.python}` : '—'}</code>
      </div>

      <div className="status-row">
        <VerdictIcon tone={db ? (db.ok ? 'ok' : 'danger') : state.kind === 'loading' ? 'idle' : 'warn'} />
        <div>
          <strong>Database</strong>
          <small>
            {db
              ? db.ok
                ? `Connected${db.server ? ` · ${db.server}` : ''}`
                : (db.error ?? 'Connection failed')
              : state.kind === 'loading'
                ? 'Checking connection…'
                : 'Not reported by the API'}
          </small>
        </div>
        <code>{php ? `php ${php}` : '—'}</code>
      </div>

      <div className="status-row">
        <VerdictIcon tone={data?.engine?.ortools ? 'ok' : state.kind === 'loading' ? 'idle' : 'warn'} />
        <div>
          <strong>OR-Tools</strong>
          <small>
            {data?.engine?.ortools
              ? `${data.engine.ortools} · ${Object.entries(data.engine.solvers ?? {})
                  .filter(([, available]) => available)
                  .map(([name]) => name.toUpperCase())
                  .join(' / ') || 'no solvers'}`
              : state.kind === 'loading'
                ? 'Loading…'
                : 'Not reported'}
          </small>
        </div>
        <code>{data?.engine?.time_budget_s ? `${data.engine.time_budget_s}s budget` : '—'}</code>
      </div>

      <div className="status-row">
        <VerdictIcon tone={data ? 'ok' : 'idle'} />
        <div>
          <strong>Engine probe executed</strong>
          <small>
            {data?.engine?.executed
              ? 'Yes — the API started Python and imported OR-Tools'
              : 'No — the API could not run the probe'}
          </small>
        </div>
        <code>{state.kind === 'ready' ? `${state.latencyMs} ms` : '—'}</code>
      </div>
    </div>
  );
}

function Overview({
  state,
  refresh,
}: {
  state: HealthState;
  refresh: () => void;
}) {
  const verdict = engineVerdict(state);
  const data = state.kind === 'ready' ? state.data : undefined;

  const checklist = [
    { done: Boolean(data?.engine?.ok), label: 'Python engine starts and OR-Tools loads' },
    { done: Boolean(data?.database?.ok), label: 'MariaDB is reachable and the schema is applied' },
    { done: false, label: 'Import a Bar Bending Schedule (in build)' },
    { done: false, label: 'Run the first optimisation (needs a schedule)' },
  ];

  return (
    <>
      <div className="page-head">
        <div>
          <h1>Overview</h1>
          <p>Live state of the engine, your schedules and the plans produced from them.</p>
        </div>
        <div className="row">
          <button type="button" className="btn btn--ghost btn--sm" onClick={refresh}>
            Re-run engine probe
          </button>
          <button type="button" className="btn btn--primary btn--sm" disabled title="Import ships next">
            <IconPlus width={15} height={15} />
            New optimisation
          </button>
        </div>
      </div>

      {verdict.tone !== 'ok' ? (
        <div className="banner banner--warn" role="status">
          <span className="banner__icon">
            <IconAlert width={15} height={15} />
          </span>
          <div>
            <strong>{verdict.label}.</strong>
            <p>{verdict.detail}</p>
          </div>
          <button type="button" className="btn btn--ghost btn--sm" onClick={refresh}>
            Retry
          </button>
        </div>
      ) : null}

      <div className="kpis">
        <Kpi label="Schedules" value="0" hint="No Bar Bending Schedule imported yet" />
        <Kpi label="Optimisations" value="0" hint="Runs are stored per schedule" />
        <Kpi label="Steel utilisation" value="—" hint="Reported once a plan exists" />
        <Kpi
          label="Engine"
          value={data?.engine?.ok ? 'Ready' : state.kind === 'loading' ? '…' : 'Degraded'}
          hint={
            data?.engine?.ortools ? `OR-Tools ${data.engine.ortools}` : 'Waiting for the probe result'
          }
        />
      </div>

      <div className="grid-2">
        <div className="panel">
          <div className="panel__head">
            <h2>Recent optimisation runs</h2>
            <span className="pill" style={{ marginLeft: 'auto' }}>
              <span className="pill__dot pill__dot--idle" /> 0 total
            </span>
          </div>
          <div className="empty">
            <span className="empty__icon">
              <IconScissors width={18} height={18} />
            </span>
            <h3>No optimisation has run yet</h3>
            <p>
              A run needs a schedule: import a BBS, confirm the column mapping, then choose stock
              length, kerf and the reusable-offcut threshold.
            </p>
            <button type="button" className="btn btn--ghost btn--sm" disabled>
              Import a schedule — in build
            </button>
          </div>
        </div>

        <div className="panel">
          <div className="panel__head">
            <h2>System status</h2>
            <span className="pill" style={{ marginLeft: 'auto' }}>
              <span
                className={`pill__dot${healthTone(data) === 'ok' ? '' : healthTone(data) === 'warn' ? ' pill__dot--warn' : ' pill__dot--danger'}`}
              />
              {data?.status ?? (state.kind === 'loading' ? 'checking' : 'unknown')}
            </span>
          </div>
          <div className="panel__body">
            <StatusRows state={state} />
          </div>
        </div>
      </div>

      <div className="grid-2">
        <div className="panel">
          <div className="panel__head">
            <h2>Start here</h2>
          </div>
          <div className="panel__body">
            <div className="checklist">
              {checklist.map((item) => (
                <div className={`checklist__item${item.done ? '' : ' is-todo'}`} key={item.label}>
                  <span className={`checklist__mark${item.done ? '' : ' checklist__mark--todo'}`}>
                    {item.done ? <IconCheck /> : <IconClock />}
                  </span>
                  <span>{item.label}</span>
                  <span className="mono muted">{item.done ? 'ok' : 'todo'}</span>
                </div>
              ))}
            </div>
          </div>
        </div>

        <div className="panel">
          <div className="panel__head">
            <h2>How a run works</h2>
          </div>
          <div className="panel__body">
            <p className="muted" style={{ fontSize: '0.87rem' }}>
              PHP writes a job file, starts the Python CLI through <code>proc_open</code> with an
              argument array, and validates the result JSON before anything is stored. No queue and
              no worker: the request that asks for a plan is the request that produces it.
            </p>
            <div className="status-list">
              <div className="status-row">
                <VerdictIcon tone="idle" />
                <div>
                  <strong>1 · Group</strong>
                  <small>Demand grouped by diameter and grade, stock length per group</small>
                </div>
              </div>
              <div className="status-row">
                <VerdictIcon tone="idle" />
                <div>
                  <strong>2 · Solve</strong>
                  <small>Pattern generation, integer master, repair within the time budget</small>
                </div>
              </div>
              <div className="status-row">
                <VerdictIcon tone="idle" />
                <div>
                  <strong>3 · Verify and store</strong>
                  <small>Result validated against invariants, then persisted with its label</small>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </>
  );
}

function InBuildView({
  title,
  description,
  icon: Icon,
  actionLabel,
}: {
  title: string;
  description: string;
  icon: typeof IconDoc;
  actionLabel: string;
}) {
  return (
    <>
      <div className="page-head">
        <div>
          <h1>{title}</h1>
          <p>{description}</p>
        </div>
      </div>
      <div className="panel">
        <div className="empty">
          <span className="empty__icon">
            <Icon width={18} height={18} />
          </span>
          <h3>{title} lands with the BBS import</h3>
          <p>
            The engine and result model are ready and tested; the spreadsheet import that feeds them
            is the next thing being built. Nothing here is mocked — when there is no data, this
            screen says so.
          </p>
          <button type="button" className="btn btn--ghost btn--sm" disabled>
            {actionLabel}
          </button>
        </div>
      </div>
    </>
  );
}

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

  return (
    <>
      <div className="page-head">
        <div>
          <h1>Settings</h1>
          <p>Read-only view of what the API reports. Editing arrives with accounts.</p>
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
  const active = useMemo(() => (TITLES[path] ? path : '/app'), [path]);
  const title = TITLES[active] ?? 'Overview';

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
          <span className="sidebar__group">Workspace</span>
          {NAV.map((item) => (
            <NavItem key={item.path} item={item} active={item.path === active} />
          ))}
        </nav>

        <div className="sidebar__foot">
          <StatusChip state={state} onClick={refresh} />
          <span>
            {state.kind === 'ready'
              ? `Probe answered in ${state.latencyMs} ms`
              : state.kind === 'loading'
                ? 'Waiting for the probe…'
                : 'Probe did not answer'}
          </span>
          <a className="link" href="/">
            Product site
          </a>
        </div>
      </aside>

      <div className="main">
        <div className="topbar">
          <span className="topbar__crumb">Workspace</span>
          <span className="muted" aria-hidden="true">
            /
          </span>
          <span className="topbar__title">{title}</span>
          <div className="topbar__actions">
            <StatusChip state={state} onClick={refresh} />
            <span className="avatar" aria-hidden="true">
              AR
            </span>
          </div>
        </div>

        <main className="content">
          {active === '/app' ? <Overview state={state} refresh={refresh} /> : null}
          {active === '/app/uploads' ? (
            <InBuildView
              title="Schedules"
              description="Bar Bending Schedule workbooks and their confirmed column mappings."
              icon={IconUpload}
              actionLabel="Upload a workbook — in build"
            />
          ) : null}
          {active === '/app/optimisations' ? (
            <InBuildView
              title="Optimisations"
              description="Every solve, its parameters, its label and the bars it used."
              icon={IconChart}
              actionLabel="Start an optimisation — in build"
            />
          ) : null}
          {active === '/app/plans' ? (
            <InBuildView
              title="Cutting plans"
              description="Printable bar-by-bar plans, traced back to the schedule rows they came from."
              icon={IconBars}
              actionLabel="Export a plan — in build"
            />
          ) : null}
          {active === '/app/settings' ? <Settings state={state} /> : null}
        </main>
      </div>
    </div>
  );
}
