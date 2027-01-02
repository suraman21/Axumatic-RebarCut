import { useEffect, useRef, useState } from 'react';
import {
  ApiError,
  runOptimisation,
  type PlanDetail,
  type Preview,
  type PreviewRow,
  type RunRequest,
  type UploadRecord,
} from '../api/client';
import { pct, qty } from '../lib/format';
import { IconAlert, IconCheck, IconScissors } from './Icons';

export const STOCK_PRESETS_MM = [6000, 9000, 12000, 15000];
const MAX_COMPARISONS = 6;

export type Params = {
  /** The selected length when the user chooses one of the compared plans. */
  stock: number;
  /** Candidate lengths for this project. Older callers may only provide stock. */
  stockLengths?: number[];
  kerf: number;
  trim: number;
  offcut: number;
};

export const DEFAULT_PARAMS: Params = {
  stock: 12000,
  stockLengths: [12000, 15000],
  kerf: 5,
  trim: 20,
  offcut: 1000,
};

/** Build the run request without hiding the automatic-import scope in a click handler. */
export function optimisationRequest(
  upload: UploadRecord,
  preview: Preview,
  params: Params,
  stockLengthMm: number = params.stock,
  savePlan = true,
): RunRequest {
  const request: RunRequest = {
    upload_id: upload.id,
    // Automatic import reads every schedule worksheet. Sending the preview's
    // leading sheet here would silently narrow the plan to that one sheet;
    // manual mapping, on the other hand, is explicitly scoped.
    sheet_index: preview.sheet.auto_selected ? undefined : preview.sheet.index,
    // Only a human answer is a workbook-wide override. An inferred unit belongs
    // to one table and must be inferred again for the other tables.
    length_unit: preview.answers?.length_unit ?? undefined,
    mapping: preview.answers?.mapping,
    dedupe: preview.answers?.dedupe ?? undefined,
    incomplete: preview.answers?.incomplete ?? undefined,
    stock_len_mm: stockLengthMm,
    kerf_mm: params.kerf,
    trim_mm: params.trim,
    min_reusable_offcut_mm: params.offcut,
  };
  if (!savePlan) request.save_plan = false;
  return request;
}

export function roundUpTo500(value: number): number {
  return Math.max(1000, Math.ceil(value / 500) * 500);
}

export function normaliseStockLengths(values: number[]): number[] {
  return Array.from(
    new Set(
      values.filter(
        (value) => Number.isFinite(value) && Number.isInteger(value) && value >= 1000 && value <= 30000,
      ),
    ),
  ).sort((left, right) => left - right);
}

export function stockLengthLabel(value: number): string {
  const metresValue = value / 1000;
  return Number.isInteger(metresValue) ? `${metresValue} m` : `${qty(value)} mm`;
}

export type StockLengthGuidance = {
  longest: PreviewRow | null;
  /** Longest cut + kerf + end trim, before supplier rounding. */
  requiredMm: number;
  /** A practical length, rounded up to the next 500 mm. */
  recommendedMm: number;
};

/**
 * The same geometry check as JobBuilder, expressed in the preview the operator
 * can see. This is guidance, not a second optimiser: the API remains the source
 * of the verified cutting plan.
 */
export function stockLengthGuidance(preview: Preview, params: Pick<Params, 'kerf' | 'trim'>): StockLengthGuidance {
  let longest: PreviewRow | null = null;
  for (const row of preview.rows) {
    if (
      row.status !== 'ok' ||
      typeof row.length_mm !== 'number' ||
      !Number.isFinite(row.length_mm) ||
      typeof row.quantity !== 'number' ||
      row.quantity <= 0
    ) {
      continue;
    }
    if (longest === null || (row.length_mm ?? 0) > (longest.length_mm ?? 0)) longest = row;
  }
  const requiredMm = longest?.length_mm ? longest.length_mm + params.kerf + params.trim : 0;
  return {
    longest,
    requiredMm,
    recommendedMm: requiredMm > 0 ? roundUpTo500(requiredMm) : 1000,
  };
}

function rowLocation(row: PreviewRow, preview: Preview): string {
  const sheet = row.sheet_name || row.sheet || preview.sheet.name;
  const mark = row.bar_mark || row.member_ref || `row ${row.source_row}`;
  return `${mark} · ${sheet} row ${row.source_row}`;
}

function NumberField({
  label,
  hint,
  value,
  min,
  max,
  step,
  disabled,
  onChange,
}: {
  label: string;
  hint: string;
  value: number;
  min: number;
  max: number;
  step: number;
  disabled: boolean;
  onChange: (value: number) => void;
}) {
  return (
    <label className="field">
      <span>{label}</span>
      <input
        type="number"
        inputMode="numeric"
        value={Number.isFinite(value) ? value : ''}
        min={min}
        max={max}
        step={step}
        disabled={disabled}
        onChange={(event) => {
          const next = Number(event.target.value);
          onChange(Number.isFinite(next) ? Math.round(next) : min);
        }}
      />
      <small>{hint}</small>
    </label>
  );
}

type ComparisonStatus = 'pending' | 'running' | 'ready' | 'too-short' | 'failed';
type ComparisonItem = {
  stock: number;
  status: ComparisonStatus;
  plan?: PlanDetail;
  error?: ApiError;
};

function itemMinimumStock(item: ComparisonItem, fallback: number): number {
  const fromApi = item.error?.context.minimum_stock_len_mm;
  return typeof fromApi === 'number' && Number.isFinite(fromApi) && fromApi >= 1000 ? fromApi : fallback;
}

function optionClass(status: ComparisonStatus): string {
  if (status === 'ready') return 'stock-option stock-option--ready';
  if (status === 'too-short') return 'stock-option stock-option--warn';
  if (status === 'failed') return 'stock-option stock-option--danger';
  return 'stock-option';
}

/**
 * Compare candidate stock lengths as separate, temporary optimisation runs.
 * The final cutting list still has one stock length, as required by the solver
 * and its exports; choosing a card saves only that chosen plan.
 */
export function RunForm({
  upload,
  preview,
  onPlan,
  engineReady,
  params,
  onParamsChange,
  onCancel,
  onBusyChange,
}: {
  upload: UploadRecord;
  preview: Preview;
  onPlan: (plan: PlanDetail) => void;
  engineReady: boolean;
  params: Params;
  onParamsChange: (params: Params) => void;
  onCancel?: () => void;
  onBusyChange?: (busy: boolean) => void;
}) {
  const [customLength, setCustomLength] = useState('');
  const [busy, setBusy] = useState(false);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const [results, setResults] = useState<ComparisonItem[]>([]);
  const [selectedStock, setSelectedStock] = useState<number | null>(null);
  const operation = useRef(0);
  useEffect(() => () => {
    // Closing the dialog invalidates an in-flight comparison or save. The API
    // request may finish, but it must not update a reopened form or trigger a
    // stale navigation. The workspace keeps the dialog open while busy.
    operation.current += 1;
  }, []);
  useEffect(() => {
    onBusyChange?.(busy);
  }, [busy, onBusyChange]);
  const lengths = normaliseStockLengths(params.stockLengths ?? [params.stock]);
  const guidance = stockLengthGuidance(preview, params);

  function updateParams(next: Params): void {
    setResults([]);
    setSelectedStock(null);
    setFormError(null);
    onParamsChange(next);
  }

  function patchResult(stock: number, patch: Partial<ComparisonItem>): void {
    setResults((current) =>
      current.map((item) => (item.stock === stock ? { ...item, ...patch } : item)),
    );
  }

  function toggleLength(length: number): void {
    if (busy) return;
    const current = lengths.includes(length) ? lengths.filter((value) => value !== length) : [...lengths, length];
    if (current.length > MAX_COMPARISONS) {
      setFormError(`Compare at most ${MAX_COMPARISONS} lengths at a time.`);
      return;
    }
    const next = normaliseStockLengths(current);
    updateParams({
      ...params,
      stockLengths: next,
      stock: next.includes(params.stock) ? params.stock : next[0] ?? params.stock,
    });
  }

  function addLength(length: number): void {
    if (busy || lengths.includes(length)) return;
    if (!Number.isInteger(length) || length < 1000 || length > 30000) {
      setFormError('This schedule needs a stock length above the supported 30 000 mm maximum. Split the schedule before planning.');
      return;
    }
    if (lengths.length >= MAX_COMPARISONS) {
      setFormError(`Compare at most ${MAX_COMPARISONS} lengths at a time.`);
      return;
    }
    const next = normaliseStockLengths([...lengths, length]);
    updateParams({ ...params, stockLengths: next, stock: length });
  }

  function addCustomLength(): void {
    const value = Number(customLength);
    if (!Number.isInteger(value) || value < 1000 || value > 30000) {
      setFormError('Enter a whole stock length between 1 000 and 30 000 mm.');
      return;
    }
    if (lengths.includes(value)) {
      setFormError(`${stockLengthLabel(value)} is already in the comparison.`);
      return;
    }
    addLength(value);
  }

  async function compare(): Promise<void> {
    if (busy) return;
    if (lengths.length === 0) {
      setFormError('Choose at least one stock length to compare.');
      return;
    }
    const token = ++operation.current;
    setBusy(true);
    setSaving(false);
    setSelectedStock(null);
    setFormError(null);
    setResults(lengths.map((stock) => ({ stock, status: 'pending' })));

    // The API allows one solve per upload at a time. Run candidates sequentially
    // rather than firing a lock conflict for every card.
    for (const stock of lengths) {
      if (token !== operation.current) return;
      if (guidance.longest && stock < guidance.requiredMm) {
        patchResult(stock, { status: 'too-short' });
        continue;
      }
      patchResult(stock, { status: 'running' });
      try {
        const response = await runOptimisation(optimisationRequest(upload, preview, params, stock, false));
        if (token !== operation.current) return;
        patchResult(stock, { status: 'ready', plan: response.plan, error: undefined });
      } catch (failure) {
        if (token !== operation.current) return;
        const error = failure instanceof ApiError ? failure : new ApiError('E9000', 'The comparison failed.', '', '');
        patchResult(stock, { status: error.code === 'E3001' ? 'too-short' : 'failed', error });
      }
    }
    if (token === operation.current) setBusy(false);
  }

  async function useLength(stock: number): Promise<void> {
    if (busy) return;
    const item = results.find((candidate) => candidate.stock === stock);
    if (item?.status !== 'ready') return;
    const token = ++operation.current;
    setBusy(true);
    setSaving(true);
    setSelectedStock(stock);
    setFormError(null);
    try {
      // Unlike comparison runs, this request persists the selected plan.
      const response = await runOptimisation(optimisationRequest(upload, preview, params, stock, true));
      if (token !== operation.current) return;
      updateParams({ ...params, stock });
      onPlan(response.plan);
    } catch (failure) {
      if (token !== operation.current) return;
      const error = failure instanceof ApiError ? failure : new ApiError('E9000', 'The plan could not be saved.', '', '');
      patchResult(stock, { status: error.code === 'E3001' ? 'too-short' : 'failed', error });
      setFormError(error.code === 'E3001' ? null : error.describe());
    } finally {
      if (token === operation.current) {
        setBusy(false);
        setSaving(false);
      }
    }
  }

  const tooShort = guidance.longest !== null && lengths.some((stock) => stock < guidance.requiredMm);
  const recommendedIsSelected = lengths.includes(guidance.recommendedMm);

  const readyResults = results.filter((item) => item.status === 'ready' && item.plan);
  const fewestBars = readyResults.length > 0
    ? Math.min(...readyResults.map((item) => item.plan?.bars_needed ?? Number.MAX_SAFE_INTEGER))
    : null;
  const preferredStock = readyResults.length > 0
    ? [...readyResults].sort((left, right) => {
        const bars = (left.plan?.bars_needed ?? 0) - (right.plan?.bars_needed ?? 0);
        return bars !== 0 ? bars : (right.plan?.utilisation_pct ?? 0) - (left.plan?.utilisation_pct ?? 0);
      })[0]?.stock ?? null
    : null;
  const comparisonLabel = lengths.length === 2
    ? `Compare ${stockLengthLabel(lengths[0]!)} & ${stockLengthLabel(lengths[1]!)}`
    : `Compare ${lengths.length} length${lengths.length === 1 ? '' : 's'}`;

  return (
    <div className="run-form">
      <div className="run-form__intro">
        <div>
          <span className="tag tag--ok">Ready to compare</span>
          <strong>{upload.filename}</strong>
          <p className="muted small-note">
            {qty(preview.summary.pieces)} pieces · {preview.summary.by_diameter.map((group) => `Ø${group.diameter_mm}`).join(' · ')}
          </p>
        </div>
        <span className="pill">
          <span className={`pill__dot${engineReady ? '' : ' pill__dot--warn'}`} /> {engineReady ? 'engine ready' : 'engine not ready'}
        </span>
      </div>

      <div className="run-form__body">
        {formError ? (
          <div className="banner banner--danger" role="alert">
            <span className="banner__icon"><IconAlert width={15} height={15} /></span>
            <div><strong>{formError}</strong></div>
          </div>
        ) : null}

        <div className="field">
          <span>Which lengths should I compare?</span>
          <p className="muted small-note">
            Choose one or more. I’ll calculate each option separately; nothing is saved yet.
          </p>
          <div className="stock-length-options" role="group" aria-label="Stock lengths to compare">
            {STOCK_PRESETS_MM.map((length) => (
              <button
                type="button"
                key={length}
                className={`stock-length-option${lengths.includes(length) ? ' stock-length-option--active' : ''}`}
                aria-pressed={lengths.includes(length)}
                disabled={busy}
                onClick={() => toggleLength(length)}
              >
                {lengths.includes(length) ? <IconCheck width={13} height={13} /> : null}
                {stockLengthLabel(length)}
              </button>
            ))}
          </div>
          {lengths.some((length) => !STOCK_PRESETS_MM.includes(length)) ? (
            <div className="stock-length-chips" aria-label="Custom stock lengths">
              {lengths.filter((length) => !STOCK_PRESETS_MM.includes(length)).map((length) => (
                <span className="stock-length-chip" key={length}>
                  {stockLengthLabel(length)}
                  <button type="button" aria-label={`Remove ${stockLengthLabel(length)}`} disabled={busy} onClick={() => toggleLength(length)}>×</button>
                </span>
              ))}
            </div>
          ) : null}
          <details className="details stock-custom">
            <summary>Add a custom length</summary>
            <div className="stock-length-custom">
              <label className="field">
                <span>Custom length (mm)</span>
                <input
                  type="number"
                  inputMode="numeric"
                  min={1000}
                  max={30000}
                  step={100}
                  placeholder="e.g. 13000"
                  value={customLength}
                  disabled={busy}
                  onChange={(event) => setCustomLength(event.target.value)}
                  onKeyDown={(event) => {
                    if (event.key === 'Enter') {
                      event.preventDefault();
                      addCustomLength();
                    }
                  }}
                />
              </label>
              <button type="button" className="btn btn--quiet btn--sm" disabled={busy} onClick={addCustomLength}>Add length</button>
            </div>
            <small>Example: 12 500 or 13 000 mm. Up to six options can be compared.</small>
          </details>
        </div>

        {tooShort && guidance.longest ? (
          <div className="stock-guide stock-guide--warn">
            <span className="stock-guide__icon"><IconAlert width={16} height={16} /></span>
            <div>
              <strong>One selected length is too short</strong>
              <p>
                The longest cut is <strong>{qty(guidance.longest.length_mm)} mm</strong> ({rowLocation(guidance.longest, preview)}).
                With {params.kerf} mm kerf and {params.trim} mm trim, the exact requirement is <strong>{qty(guidance.requiredMm)} mm</strong>;
                choose at least <strong>{qty(guidance.recommendedMm)} mm</strong>.
              </p>
              {!recommendedIsSelected ? (
                <button type="button" className="btn btn--quiet btn--sm" disabled={busy} onClick={() => addLength(guidance.recommendedMm)}>
                  Add {stockLengthLabel(guidance.recommendedMm)} to the comparison
                </button>
              ) : null}
            </div>
          </div>
        ) : null}

        <details className="details advanced-rules">
          <summary>Advanced cutting rules <span>kerf {params.kerf} mm · trim {params.trim} mm</span></summary>
          <div className="field-row">
            <NumberField label="Saw kerf (mm)" hint="Width lost on every cut." value={params.kerf} min={0} max={50} step={1} disabled={busy} onChange={(kerf) => updateParams({ ...params, kerf })} />
            <NumberField label="End trim (mm)" hint="Trimmed off each bar before cutting." value={params.trim} min={0} max={500} step={5} disabled={busy} onChange={(trim) => updateParams({ ...params, trim })} />
            <NumberField label="Min reusable offcut (mm)" hint="Offcuts shorter than this are counted as scrap." value={params.offcut} min={0} max={5000} step={100} disabled={busy} onChange={(offcut) => updateParams({ ...params, offcut })} />
          </div>
        </details>

        {results.length > 0 ? (
          <section className="stock-comparison" aria-live="polite">
            <div className="stock-comparison__head">
              <h3>Choose the option to use</h3>
              <span className="muted small-note">Only your choice is saved</span>
            </div>
            <div className="stock-comparison__grid">
              {results.map((item) => (
                <article className={optionClass(item.status)} key={item.stock}>
                  <div className="stock-option__head">
                    <strong>{stockLengthLabel(item.stock)}</strong>
                    <span className="stock-option__badges">
                      {item.status === 'ready' && item.stock === preferredStock ? <span className="tag tag--ok">Fewest bars</span> : null}
                      <span className={`tag ${item.status === 'ready' ? 'tag--plain' : item.status === 'failed' ? 'tag--plain' : 'tag--warn'}`}>
                        {item.status === 'ready' ? 'Ready' : item.status === 'too-short' ? 'Too short' : item.status === 'failed' ? 'Failed' : item.status === 'running' ? 'Optimising' : 'Queued'}
                      </span>
                    </span>
                  </div>
                  {item.status === 'ready' && item.plan ? (
                    <>
                      <dl className="stock-option__stats">
                        <div><dt>Bars</dt><dd>{qty(item.plan.bars_needed)}</dd></div>
                        <div><dt>Used</dt><dd>{pct(item.plan.utilisation_pct)}</dd></div>
                        <div><dt>Waste</dt><dd>{pct(item.plan.waste_pct)}</dd></div>
                        <div><dt>Steel</dt><dd>{qty(item.plan.stock_weight_kg)} kg</dd></div>
                      </dl>
                      <button
                        type="button"
                        className={`btn btn--sm ${item.stock === preferredStock ? 'btn--primary' : 'btn--ghost'}`}
                        disabled={busy}
                        onClick={() => void useLength(item.stock)}
                      >
                        {saving && selectedStock === item.stock
                          ? 'Saving plan…'
                          : `${item.stock === preferredStock ? 'Use' : 'Choose'} ${stockLengthLabel(item.stock)} · ${qty(item.plan.bars_needed)} bars`}
                      </button>
                    </>
                  ) : null}
                  {item.status === 'running' || item.status === 'pending' ? <p className="muted small-note">Optimising this length…</p> : null}
                  {item.status === 'too-short' ? (
                    <div className="stock-option__message">
                      <p>This length cannot make the longest cut with the current kerf and trim.</p>
                      <p>Use at least <strong>{qty(itemMinimumStock(item, guidance.recommendedMm))} mm</strong> or choose a longer option.</p>
                      {item.error ? <p className="mono muted">{item.error.code}</p> : null}
                      {!lengths.includes(itemMinimumStock(item, guidance.recommendedMm)) ? <button type="button" className="btn btn--quiet btn--sm" disabled={busy} onClick={() => addLength(itemMinimumStock(item, guidance.recommendedMm))}>Add {stockLengthLabel(itemMinimumStock(item, guidance.recommendedMm))}</button> : null}
                    </div>
                  ) : null}
                  {item.status === 'failed' && item.error ? <p className="stock-option__message">{item.error.describe()} <span className="mono">{item.error.code}</span></p> : null}
                </article>
              ))}
            </div>
            {preferredStock !== null ? (
              <p className="stock-comparison__hint">
                Fewest bars: <strong>{stockLengthLabel(preferredStock)}</strong> ({qty(fewestBars)} bars).
                Compare waste too—the fewest-bar option is not always the lowest-waste option.
              </p>
            ) : null}
          </section>
        ) : null}

        {!engineReady ? (
          <p className="muted small-note">The engine probe has not passed. The API will report a specific code if the run cannot start.</p>
        ) : null}
        <div className="row row--end run-form__actions">
          {onCancel ? <button type="button" className="btn btn--ghost" disabled={busy} onClick={onCancel}>Cancel</button> : null}
          {results.length === 0 || (busy && !saving) ? (
            <button type="button" className="btn btn--primary" disabled={busy || lengths.length === 0} onClick={() => void compare()}>
              <IconScissors width={15} height={15} />
              {saving ? 'Saving plan…' : busy ? 'Comparing…' : lengths.length === 0 ? 'Choose a length' : comparisonLabel}
            </button>
          ) : (
            <button
              type="button"
              className="btn btn--ghost"
              disabled={busy}
              onClick={() => {
                setResults([]);
                setSelectedStock(null);
                setFormError(null);
              }}
            >
              Change lengths
            </button>
          )}
        </div>
      </div>
    </div>
  );
}
