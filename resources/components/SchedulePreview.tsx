import { useState } from 'react';
import {
  ApiError,
  previewSchedule,
  type Preview,
  type PreviewRow,
  type SheetInfo,
  type UploadRecord,
} from '../api/client';
import { bytes, metres, qty, timestamp } from '../lib/format';
import { IconAlert, IconCheck } from './Icons';
import { MappingForm } from './MappingForm';

const FIELD_LABEL: Record<string, string> = {
  bar_mark: 'Bar mark',
  member_ref: 'Member',
  diameter_mm: 'Diameter',
  length_mm: 'Cutting length',
  quantity: 'Quantity',
  grade: 'Grade',
  spacing_mm: 'Spacing',
  notes: 'Notes',
};

/** What the reader decided, shown as "field ← column header". */
function MappingChips({ preview }: { preview: Preview }) {
  const entries = Object.entries(preview.header.columns ?? {}).sort(([a], [b]) => a.localeCompare(b));
  if (entries.length === 0) return null;
  return (
    <div className="chip-list">
      {entries.map(([field, column]) => (
        <span className="chip" key={field}>
          <strong>{FIELD_LABEL[field] ?? field}</strong>
          <span className="chip__muted">←</span>
          {preview.header.headers[column] ?? `column ${column}`}
        </span>
      ))}
      <span className="chip chip--static">
        Units: {preview.units.length}
        {preview.header.row_index >= 0 ? ` · header row ${preview.header.row_index + 1}` : ''}
      </span>
    </div>
  );
}

function RowTable({ preview }: { preview: Preview }) {
  const [showAll, setShowAll] = useState(false);
  const limit = 150;
  const rows: PreviewRow[] = showAll ? preview.rows : preview.rows.slice(0, limit);

  return (
    <div className="table-scroll">
      <table className="data-table">
        <thead>
          <tr>
            <th className="num">Row</th>
            <th>Member</th>
            <th>Mark</th>
            <th className="num">Ø</th>
            <th className="num">Cutting length</th>
            <th className="num">Qty</th>
            <th className="num">Total</th>
            <th>Grade</th>
            <th>Status</th>
          </tr>
        </thead>
        <tbody>
          {rows.map((row) => (
            <tr key={row.source_row} className={row.status === 'ok' ? undefined : 'row--flagged'}>
              <td className="num muted">{row.source_row}</td>
              <td>{row.member_ref || '—'}</td>
              <td>{row.bar_mark || '—'}</td>
              <td className="num">{row.diameter_mm ?? '—'}</td>
              <td className="num">{row.length_mm === null ? '—' : qty(row.length_mm)}</td>
              <td className="num">{row.quantity ?? '—'}</td>
              <td className="num muted">{metres(row.total_length_mm)} m</td>
              <td>{row.grade || '—'}</td>
              <td>
                {row.status === 'ok' ? (
                  <span className="tag tag--ok">
                    <IconCheck width={12} height={12} /> ok
                  </span>
                ) : (
                  <span className="tag tag--warn" title={row.problems.map((p) => p.message).join(' · ')}>
                    <IconAlert width={12} height={12} /> {row.problems[0]?.message ?? 'check'}
                  </span>
                )}
              </td>
            </tr>
          ))}
        </tbody>
      </table>
      {!showAll && preview.rows.length > limit ? (
        <button type="button" className="btn btn--ghost btn--sm" onClick={() => setShowAll(true)}>
          Show all {qty(preview.rows.length)} rows
        </button>
      ) : null}
    </div>
  );
}

/**
 * The import is done; this is the operator's chance to check it before steel is
 * planned. Row-level problems are shown in place, and only rows that passed
 * validation are used for optimisation.
 */
export function SchedulePreview({
  upload,
  preview,
  sheets,
  previewError,
  onChange,
  onContinue,
}: {
  upload: UploadRecord;
  preview: Preview | null;
  sheets: SheetInfo[];
  previewError: { code: string; detail: string } | null;
  onChange: (preview: Preview, upload: UploadRecord) => void;
  onContinue: () => void;
}) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);
  const [sheetIndex, setSheetIndex] = useState(preview?.sheet.index ?? 0);
  const [mappingOpen, setMappingOpen] = useState(false);

  async function pickSheet(index: number): Promise<void> {
    setSheetIndex(index);
    setBusy(true);
    setError(null);
    try {
      const result = await previewSchedule(upload.id, { sheet_index: index });
      onChange(result.preview, result.upload);
    } catch (failure) {
      setError(failure instanceof ApiError ? failure : new ApiError('E9000', 'The sheet could not be read.', '', ''));
    } finally {
      setBusy(false);
    }
  }

  const summary = preview?.summary;
  const canContinue = Boolean(preview && preview.summary.importable_rows > 0);
  const headers =
    sheets.find((sheet) => sheet.index === sheetIndex)?.header?.headers ?? preview?.header.headers ?? [];
  const showMapping = mappingOpen || (previewError !== null && preview === null);

  return (
    <div className="panel">
      <div className="panel__head">
        <div>
          <h2>{upload.filename}</h2>
          <p className="muted small-note">
            {bytes(upload.bytes)} · imported {timestamp(upload.uploaded_at)}
            {preview ? ` · sheet “${preview.sheet.name}”` : ''}
          </p>
        </div>
        <span className="pill" style={{ marginLeft: 'auto' }}>
          <span className={`pill__dot${canContinue ? '' : ' pill__dot--warn'}`} />{' '}
          {summary ? `${qty(summary.importable_rows)} of ${qty(summary.rows)} rows` : 'not read yet'}
        </span>
      </div>

      <div className="panel__body">
        {sheets.length > 1 ? (
          <div className="field-row">
            <label className="field field--inline">
              <span>Sheet</span>
              <select
                value={sheetIndex}
                disabled={busy}
                onChange={(event) => void pickSheet(Number(event.target.value))}
              >
                {sheets.map((sheet) => (
                  <option key={sheet.index} value={sheet.index}>
                    {sheet.name}
                    {sheet.header ? ` · header on row ${sheet.header.row_index + 1}` : ' · no header found'}
                  </option>
                ))}
              </select>
            </label>
            {busy ? <span className="muted small-note">Reading…</span> : null}
          </div>
        ) : null}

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

        {showMapping ? (
          <MappingForm
            upload={upload}
            sheetIndex={sheetIndex}
            headers={headers}
            onPreviewed={(nextPreview, nextUpload) => {
              setMappingOpen(false);
              onChange(nextPreview, nextUpload);
            }}
            onCancel={() => setMappingOpen(false)}
          />
        ) : null}

        {previewError && !showMapping ? (
          <div className="banner banner--warn" role="status">
            <span className="banner__icon">
              <IconAlert width={15} height={15} />
            </span>
            <div>
              <strong>The header row could not be detected on this sheet.</strong>
              <p>{previewError.detail}</p>
              <p className="mono muted">{previewError.code}</p>
            </div>
          </div>
        ) : null}

        {preview ? (
          <>
            <div className="mapping-bar">
              <MappingChips preview={preview} />
              <button type="button" className="btn btn--quiet btn--sm" onClick={() => setMappingOpen(true)}>
                Map columns by hand
              </button>
            </div>

            <div className="totals">
              {preview.summary.by_diameter.map((group) => (
                <div className="total" key={`${group.diameter_mm}-${group.grade}`}>
                  <span className="total__label">
                    Ø{group.diameter_mm} {group.grade ? `· ${group.grade}` : ''}
                  </span>
                  <span className="total__value">{qty(group.pieces)} pcs</span>
                  <span className="total__hint">{metres(group.total_length_mm)} m</span>
                </div>
              ))}
              <div className="total total--accent">
                <span className="total__label">Importable</span>
                <span className="total__value">{qty(preview.summary.pieces)} pcs</span>
                <span className="total__hint">{metres(preview.summary.total_length_mm)} m of bar</span>
              </div>
            </div>

            {preview.summary.flagged_rows > 0 ? (
              <p className="muted small-note">
                {qty(preview.summary.flagged_rows)} row(s) need attention — they stay visible above
                with the reason, and are not used in the plan.
              </p>
            ) : null}

            <RowTable preview={preview} />

            <div className="row row--end">
              <button type="button" className="btn btn--primary" disabled={!canContinue} onClick={onContinue}>
                Choose stock length
              </button>
            </div>
          </>
        ) : null}
      </div>
    </div>
  );
}
