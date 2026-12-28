/** Number and unit formatting shared by every screen. */

/** 12000 → "12 000": the app separates thousands with a thin space, like the PHP report. */
export function qty(value: number | null | undefined): string {
  if (value === null || value === undefined || !Number.isFinite(value)) return '—';
  return String(Math.round(value)).replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
}

/** Bar lengths are stored in millimetres; screens speak metres. */
export function metres(mm: number | null | undefined, digits = 2): string {
  if (mm === null || mm === undefined || !Number.isFinite(mm)) return '—';
  return (mm / 1000).toFixed(digits);
}

export function pct(value: number | null | undefined, digits = 1): string {
  if (value === null || value === undefined || !Number.isFinite(value)) return '—';
  return `${value.toFixed(digits)} %`;
}

export function bytes(value: number | null | undefined): string {
  if (!value || !Number.isFinite(value)) return '—';
  if (value < 1024) return `${value} B`;
  if (value < 1024 * 1024) return `${(value / 1024).toFixed(0)} kB`;
  return `${(value / (1024 * 1024)).toFixed(1)} MB`;
}

/** ISO timestamp from the API → "28 Dec, 14:02" in the operator's timezone. */
export function timestamp(iso: string | null | undefined): string {
  if (!iso) return '—';
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return iso;
  return date.toLocaleString(undefined, {
    day: '2-digit',
    month: 'short',
    hour: '2-digit',
    minute: '2-digit',
  });
}

export const OPTIMALITY_LABEL: Record<string, string> = {
  PROVEN_OPTIMAL: 'Proven optimal',
  BEST_FOUND: 'Best found',
  FEASIBLE: 'Feasible',
};

export function optimalityLabel(value: string): string {
  return OPTIMALITY_LABEL[value] ?? value;
}

/** Every optimality in a plan is proven → the strongest badge. */
export function isProven(labels: string[]): boolean {
  return labels.length > 0 && labels.every((label) => label === 'PROVEN_OPTIMAL');
}
