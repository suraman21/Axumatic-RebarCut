/**
 * Typed access to the PHP API. Every call is relative, so the same bundle works
 * behind the PHP dev server, behind Apache on cPanel and behind the Vite proxy
 * without a base URL or CORS.
 */

export type SolverAvailability = {
  glop?: boolean;
  scip?: boolean;
  cbc?: boolean;
};

export type HealthResponse = {
  status: 'ok' | 'degraded';
  app?: {
    name?: string;
    env?: string;
    debug?: boolean;
    php?: string;
  };
  engine?: {
    python_bin?: string;
    project_root?: string;
    time_budget_s?: number;
    ok?: boolean;
    executed?: boolean;
    python?: string | null;
    ortools?: string | null;
    solvers?: SolverAvailability;
    detail?: string;
  };
  database?: {
    dsn?: string;
    ok?: boolean;
    server?: string;
    error?: string;
  };
  limits?: Record<string, number>;
  correlation_id?: string;
};

export type HealthState =
  | { kind: 'loading' }
  | { kind: 'ready'; data: HealthResponse; latencyMs: number }
  | { kind: 'error'; message: string };

const PROBE_TIMEOUT_MS = 20_000;

/**
 * The health endpoint starts a Python process, so it is slow by design (up to
 * PYTHON_HEALTH_TIMEOUT_S). The UI shows a loading state instead of pretending
 * the engine is down after a 5-second timeout.
 */
export async function fetchHealth(signal?: AbortSignal): Promise<HealthResponse> {
  const controller = new AbortController();
  const timer = window.setTimeout(() => controller.abort(), PROBE_TIMEOUT_MS);
  const onAbort = (): void => controller.abort();
  signal?.addEventListener('abort', onAbort);

  try {
    const response = await fetch('/api/health', {
      headers: { accept: 'application/json' },
      signal: controller.signal,
    });
    const text = await response.text();
    let parsed: unknown;
    try {
      parsed = JSON.parse(text);
    } catch {
      throw new Error(
        response.ok
          ? 'The server returned HTML instead of JSON — is the front end being served by PHP?'
          : `HTTP ${response.status} ${response.statusText}`,
      );
    }
    return parsed as HealthResponse;
  } finally {
    window.clearTimeout(timer);
    signal?.removeEventListener('abort', onAbort);
  }
}
