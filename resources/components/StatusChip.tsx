import type { HealthState } from '../api/client';
import { engineVerdict } from '../lib/useHealth';
import { IconAlert, IconCheck, IconClock } from './Icons';

export function StatusChip({ state, onClick }: { state: HealthState; onClick: () => void }) {
  const verdict = engineVerdict(state);
  const dot =
    verdict.tone === 'ok'
      ? ''
      : verdict.tone === 'warn'
        ? ' pill__dot--warn'
        : verdict.tone === 'danger'
          ? ' pill__dot--danger'
          : ' pill__dot--idle';

  return (
    <button
      type="button"
      className="pill"
      onClick={onClick}
      title="Re-run the engine probe"
      aria-label={`${verdict.label}. ${verdict.detail}. Re-run the check.`}
    >
      <span className={`pill__dot${dot}`} />
      {verdict.label}
    </button>
  );
}

export function VerdictIcon({ tone }: { tone: 'ok' | 'warn' | 'danger' | 'idle' }) {
  if (tone === 'ok') {
    return (
      <span className="status-row__icon">
        <IconCheck />
      </span>
    );
  }
  if (tone === 'warn') {
    return (
      <span className="status-row__icon status-row__icon--warn">
        <IconAlert />
      </span>
    );
  }
  if (tone === 'danger') {
    return (
      <span className="status-row__icon status-row__icon--danger">
        <IconAlert />
      </span>
    );
  }
  return (
    <span className="status-row__icon status-row__icon--idle">
      <IconClock />
    </span>
  );
}
