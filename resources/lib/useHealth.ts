import { useCallback, useEffect, useRef, useState } from 'react';
import { fetchHealth, type HealthState } from '../api/client';

/**
 * Polls /api/health once on mount and on demand.
 *
 * The endpoint starts Python, so it is not polled on a timer: a busy loop of
 * process spawns on shared hosting is exactly what ADR-0002 exists to avoid.
 */
export function useHealth(): { state: HealthState; refresh: () => void } {
  const [state, setState] = useState<HealthState>({ kind: 'loading' });
  const inFlight = useRef<AbortController | null>(null);

  const load = useCallback(() => {
    inFlight.current?.abort();
    const controller = new AbortController();
    inFlight.current = controller;
    setState({ kind: 'loading' });
    const startedAt = performance.now();

    fetchHealth(controller.signal)
      .then((data) => {
        if (controller.signal.aborted) return;
        setState({ kind: 'ready', data, latencyMs: Math.round(performance.now() - startedAt) });
      })
      .catch((error: unknown) => {
        if (controller.signal.aborted) return;
        const message =
          error instanceof Error
            ? error.name === 'AbortError'
              ? 'The health check timed out. The engine may still be starting.'
              : error.message
            : 'Unknown error';
        setState({ kind: 'error', message });
      });
  }, []);

  useEffect(() => {
    load();
    return () => inFlight.current?.abort();
  }, [load]);

  return { state, refresh: load };
}

export function engineVerdict(state: HealthState): {
  tone: 'ok' | 'warn' | 'danger' | 'idle';
  label: string;
  detail: string;
} {
  if (state.kind === 'loading') {
    return { tone: 'idle', label: 'Checking engine', detail: 'Starting the Python probe…' };
  }
  if (state.kind === 'error') {
    return { tone: 'danger', label: 'API unreachable', detail: state.message };
  }
  const engine = state.data.engine;
  if (engine?.ok) {
    return {
      tone: 'ok',
      label: 'Engine ready',
      detail: engine.detail ?? 'Python and OR-Tools responded.',
    };
  }
  return {
    tone: 'warn',
    label: 'Engine degraded',
    detail: engine?.detail ?? 'The engine probe did not pass.',
  };
}
