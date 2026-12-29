import { useState } from 'react';
import { ApiError, previewSchedule, type Preview, type UploadRecord } from '../api/client';
import { IconAlert } from './Icons';

/** The fields the reader needs, in the order an operator reads a schedule. */
const FIELDS: Array<{ key: string; label: string; required: boolean }> = [
  { key: 'member_ref', label: 'Member / footing id', required: false },
  { key: 'bar_mark', label: 'Bar mark', required: false },
  { key: 'diameter_mm', label: 'Diameter', required: true },
  { key: 'length_mm', label: 'Cutting length', required: true },
  { key: 'quantity', label: 'Quantity', required: true },
  { key: 'spacing_mm', label: 'Spacing', required: false },
  { key: 'grade', label: 'Grade', required: false },
  { key: 'notes', label: 'Notes / direction', required: false },
];

/**
 * Manual column mapping — the escape hatch for a workbook whose header row is a
 * merged title, a two-line header or a language the synonyms do not cover.
 *
 * The API re-reads the stored file with exactly this mapping, so what the
 * operator picks here is what the plan is built from; there is no second,
 * hidden interpretation.
 */
export function MappingForm({
  upload,
  sheetIndex,
  headers,
  initialUnit = 'mm',
  initialMapping = {},
  onPreviewed,
  onCancel,
}: {
  upload: UploadRecord;
  sheetIndex: number;
  headers: string[];
  /** The unit the preview settled on, so applying a mapping cannot change it by accident. */
  initialUnit?: 'mm' | 'cm' | 'm';
  /**
   * The columns the reader already recognised. Opening this form must never throw
   * that away: a person who wants to change one column should not have to re-map
   * the six that were already right — and the sheet is the same file either way.
   */
  initialMapping?: Record<string, number>;
  onPreviewed: (preview: Preview, upload: UploadRecord) => void;
  onCancel: () => void;
}) {
  const [mapping, setMapping] = useState<Record<string, number>>(initialMapping);
  const preset = Object.keys(initialMapping).length;
  const [grade, setGrade] = useState('');
  const [unit, setUnit] = useState<'mm' | 'cm' | 'm'>(initialUnit);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);

  const missing = FIELDS.filter((field) => field.required && mapping[field.key] === undefined).map(
    (field) => field.label,
  );

  async function submit(): Promise<void> {
    setBusy(true);
    setError(null);
    try {
      const result = await previewSchedule(upload.id, {
        sheet_index: sheetIndex,
        mapping,
        default_grade: grade.trim(),
        length_unit: unit,
      });
      onPreviewed(result.preview, result.upload);
    } catch (failure) {
      setError(failure instanceof ApiError ? failure : new ApiError('E9000', 'The columns could not be applied.', '', ''));
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="mapping">
      <div className="mapping__head">
        <h3>Map the columns by hand</h3>
        <p className="muted small-note">
          {preset > 0
            ? `The reader recognised ${preset} of these ${FIELDS.length} columns; they are set below. Change only what is wrong.`
            : `Pick the column that holds each value on sheet ${sheetIndex + 1}. Anything left as “not in this sheet” is simply not read.`}
        </p>
      </div>

      <div className="field-row">
        {FIELDS.map((field) => (
          <label className="field" key={field.key}>
            <span>
              {field.label}
              {field.required ? ' *' : ''}
            </span>
            <select
              value={mapping[field.key] ?? -1}
              disabled={busy}
              className={initialMapping[field.key] !== undefined ? 'field--preset' : undefined}
              onChange={(event) => {
                const value = Number(event.target.value);
                setMapping((current) => {
                  const next = { ...current };
                  if (value < 0) delete next[field.key];
                  else next[field.key] = value;
                  return next;
                });
              }}
            >
              <option value={-1}>— not in this sheet —</option>
              {headers.map((header, index) => (
                <option key={`${header}-${index}`} value={index}>
                  {String.fromCharCode(65 + (index % 26))} · {header || '(empty header)'}
                </option>
              ))}
            </select>
          </label>
        ))}
      </div>

      <div className="field-row">
        <label className="field">
          <span>Default grade</span>
          <input
            type="text"
            value={grade}
            placeholder="e.g. B500BWR"
            disabled={busy}
            onChange={(event) => setGrade(event.target.value)}
          />
          <small>Used only where the grade cell is empty.</small>
        </label>
        <label className="field">
          <span>Lengths are in</span>
          <select value={unit} disabled={busy} onChange={(event) => setUnit(event.target.value as 'mm' | 'cm' | 'm')}>
            <option value="mm">millimetres</option>
            <option value="cm">centimetres</option>
            <option value="m">metres</option>
          </select>
          <small>Converted to millimetres before anything is planned.</small>
        </label>
      </div>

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

      <div className="row row--end">
        <button type="button" className="btn btn--ghost" disabled={busy} onClick={onCancel}>
          Cancel
        </button>
        <button
          type="button"
          className="btn btn--primary"
          disabled={busy || missing.length > 0}
          onClick={() => void submit()}
          title={missing.length > 0 ? `Still needed: ${missing.join(', ')}` : 'Read with this mapping'}
        >
          {busy ? 'Reading…' : 'Apply mapping'}
        </button>
      </div>
      {missing.length > 0 ? (
        <p className="muted small-note">Still needed: {missing.join(', ')}.</p>
      ) : null}
    </div>
  );
}
