import { useEffect, useState } from 'react';
import {
  ApiError,
  runOptimisation,
  type PlanDetail,
  type Preview,
  type RunRequest,
  type UploadRecord,
} from '../api/client';
import { qty } from '../lib/format';
import { IconAlert, IconScissors } from './Icons';

const PRESETS_MM = [6000, 9000, 12000, 15000];

export type Params = {
  stock: number;
  kerf: number;
  trim: number;
  offcut: number;
};

/** Build the run request without hiding the automatic-import scope in a click handler. */
export function optimisationRequest(
  upload: UploadRecord,
  preview: Preview,
  params: Params,
): RunRequest {
  return {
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
    stock_len_mm: params.stock,
    kerf_mm: params.kerf,
    trim_mm: params.trim,
    min_reusable_offcut_mm: params.offcut,
  };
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

/**
 * Stock length is the question the customer actually asks ("12 m bars"), so it
 * leads the form; kerf, end trim and the reusable-offcut threshold are the shop's
 * cutting rules and default to the configured values.
 *
 * The run is one synchronous request: PHP writes the job, starts the optimiser,
 * verifies the result bar by bar and stores the plan. The button is disabled when
 * the engine probe says the engine is not ready, so a click cannot fail for a
 * reason the screen already knew.
 */
export type RunAction = { label: string; disabled: boolean; hint: string; run: () => void };

export function RunForm({
  upload,
  preview,
  onPlan,
  engineReady,
  inlineAction = true,
  onAction,
}: {
  upload: UploadRecord;
  preview: Preview;
  onPlan: (plan: PlanDetail) => void;
  engineReady: boolean;
  /**
   * Whether the form draws its own button. The workspace keeps the action in the
   * bar that is always on screen, and registers it through `onAction`, so the one
   * button that starts the plan never needs to be scrolled for.
   */
  inlineAction?: boolean;
  onAction?: (action: RunAction) => void;
}) {
  const [params, setParams] = useState<Params>({ stock: 12000, kerf: 5, trim: 20, offcut: 1000 });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);

  const set = <K extends keyof Params>(key: K) => (value: Params[K]): void =>
    setParams((current) => ({ ...current, [key]: value }));

  // The workspace keeps the primary action in a bar that is always on screen. It
  // needs the action as data: its label (which stock length it will buy), whether
  // it can be pressed, and the words that explain when it cannot.
  useEffect(() => {
    onAction?.({
      label: busy ? 'Optimising…' : `Plan ${params.stock / 1000} m bars`,
      disabled: busy,
      hint: engineReady
        ? `${params.stock / 1000} m stock · ${params.kerf} mm kerf · ${params.trim} mm end trim`
        : 'The engine probe has not passed — the run may still work, and the API will say if it does not.',
      run: () => void run(),
    });
    // `run` closes over the same params the effect depends on.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [busy, params.stock, params.kerf, params.trim, engineReady, onAction]);

  async function run(): Promise<void> {
    if (busy) return;
    setBusy(true);
    setError(null);
    try {
      const result = await runOptimisation(optimisationRequest(upload, preview, params));
      onPlan(result.plan);
    } catch (failure) {
      setError(failure instanceof ApiError ? failure : new ApiError('E9000', 'The run failed.', '', ''));
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="panel">
      <div className="panel__head">
        <div>
          <h2>Cutting parameters</h2>
          <p className="muted small-note">
            {upload.filename} · {qty(preview.summary.pieces)} pieces ·{' '}
            {preview.summary.by_diameter
              .map((group) => `Ø${group.diameter_mm}`)
              .join(' · ')}
          </p>
        </div>
        <span className="pill" style={{ marginLeft: 'auto' }}>
          <span className={`pill__dot${engineReady ? '' : ' pill__dot--warn'}`} />{' '}
          {engineReady ? 'engine ready' : 'engine not ready'}
        </span>
      </div>

      <div className="panel__body">
        {error ? (
          <div className="banner banner--danger" role="alert">
            <span className="banner__icon">
              <IconAlert width={15} height={15} />
            </span>
            <div>
              <strong>{error.message}</strong>
              {error.describe() !== error.message ? <p>{error.describe()}</p> : null}
              <p className="mono muted">{error.code}</p>
            </div>
          </div>
        ) : null}

        <div className="field">
          <span>Stock bar length</span>
          <div className="segmented" role="group" aria-label="Stock bar length">
            {PRESETS_MM.map((length) => (
              <button
                type="button"
                key={length}
                className={params.stock === length ? 'segmented__item segmented__item--active' : 'segmented__item'}
                disabled={busy}
                onClick={() => set('stock')(length)}
              >
                {length / 1000} m
              </button>
            ))}
          </div>
          <small>Bars are bought in these lengths; the plan tells you how many of them the schedule needs.</small>
        </div>

        <div className="field-row">
          <NumberField
            label="Stock length (mm)"
            hint="1 000 – 30 000 mm. A cut longer than this is refused with the row it came from."
            value={params.stock}
            min={1000}
            max={30000}
            step={100}
            disabled={busy}
            onChange={set('stock')}
          />
          <NumberField
            label="Saw kerf (mm)"
            hint="Width lost on every cut."
            value={params.kerf}
            min={0}
            max={50}
            step={1}
            disabled={busy}
            onChange={set('kerf')}
          />
          <NumberField
            label="End trim (mm)"
            hint="Trimmed off each bar before cutting."
            value={params.trim}
            min={0}
            max={500}
            step={5}
            disabled={busy}
            onChange={set('trim')}
          />
          <NumberField
            label="Min reusable offcut (mm)"
            hint="Offcuts shorter than this are counted as scrap."
            value={params.offcut}
            min={0}
            max={5000}
            step={100}
            disabled={busy}
            onChange={set('offcut')}
          />
        </div>

        {inlineAction ? (
          <div className="row row--end">
            <button
              type="button"
              className="btn btn--primary"
              disabled={busy}
              onClick={() => void run()}
            >
              <IconScissors width={15} height={15} />
              {busy ? 'Optimising…' : `Plan ${params.stock / 1000} m bars`}
            </button>
          </div>
        ) : null}
        {!engineReady ? (
          <p className="muted small-note">
            The engine probe has not passed on the Overview — the run may still work, and if it does
            not the API answers with its own code (E3003 engine failed, E3004 verification failed).
          </p>
        ) : null}
      </div>
    </div>
  );
}
