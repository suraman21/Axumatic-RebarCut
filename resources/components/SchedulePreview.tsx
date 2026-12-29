import { useState } from 'react';
import {
  ApiError,
  previewSchedule,
  type FieldStatus,
  type ImportNote,
  type IncompleteTable,
  type Preview,
  type PreviewRow,
  type SheetInfo,
  type SkippedRow,
  type UploadRecord,
} from '../api/client';
import { bytes, metres, qty, timestamp } from '../lib/format';
import { IconAlert, IconCheck } from './Icons';
import { MappingForm } from './MappingForm';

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
 * Subtotal rows are the sheet's own arithmetic: they are left out of the import,
 * and said to be left out. Showing them beats hiding them — "SUB TOTAL 76" is
 * how the engineer checks the import against the sheet.
 */
function SkippedRows({ rows, incomplete }: { rows: SkippedRow[]; incomplete: IncompleteTable[] }) {
  if (rows.length === 0 && incomplete.length === 0) {
    return null;
  }
  return (
    <details className="details">
      <summary>
        {rows.length > 0
          ? `${qty(rows.length)} summary row${rows.length === 1 ? '' : 's'} skipped — show ${
              rows.length === 1 ? 'it' : 'them'
            }`
          : `${qty(incomplete.length)} table${incomplete.length === 1 ? '' : 's'} could not be read — show ${
              incomplete.length === 1 ? 'it' : 'them'
            }`}
      </summary>
      <ul className="plain-list">
        {rows.map((row) => (
          <li key={`skipped-${row.source_row}`}>
            <span className="mono">row {row.source_row}</span> {row.label || 'subtotal'}
            {row.value === null ? '' : ` · ${qty(row.value)}`}{' '}
            <span className="muted">— the sheet totals its own rows; recalculated from the rows above</span>
          </li>
        ))}
        {incomplete.map((table) => (
          <li key={`incomplete-${table.header_row}`}>
            <span className="mono">row {table.header_row}</span> table has no{' '}
            {table.missing.join(' or ')} column <span className="muted">— left out of the import</span>
          </li>
        ))}
      </ul>
    </details>
  );
}

/** One field of the schedule: what was found, and whether it needs a look. */
function FieldChip({ field }: { field: FieldStatus }) {
  const state = field.state;
  const tone = state === 'check' ? 'chip--warn' : state === 'missing' ? 'chip--muted' : 'chip--ok';
  const label =
    state === 'check'
      ? 'Check units'
      : state === 'missing'
        ? 'Not in the file'
        : state === 'interpreted'
          ? 'Interpreted'
          : 'Confirmed';
  return (
    <span className={`chip ${tone}`} title={field.note}>
      <strong>{field.label}</strong>
      <span className="chip__muted">{field.header ? `“${field.header}”` : '—'}</span>
      {field.unit && state !== 'missing' ? <span className="chip__muted">{field.unit}</span> : null}
      <span className="tag tag--plain">{label}</span>
    </span>
  );
}

/**
 * The one question that changes every bar in the plan: does `2.45` mean 2 mm or
 * 2 450 mm? It is asked here, with the three readings side by side, instead of
 * leaving the operator to work it out from a total.
 */
function UnitQuestion({
  note,
  busy,
  onAnswer,
}: {
  note: ImportNote;
  busy: boolean;
  onAnswer: (unit: 'mm' | 'cm' | 'm') => void;
}) {
  return (
    <div className="banner banner--warn" role="status">
      <span className="banner__icon">
        <IconAlert width={15} height={15} />
      </span>
      <div>
        <strong>{note.title}</strong>
        <p>{note.detail}</p>
        <p style={{ marginTop: 8 }}>{note.question}</p>
        <div className="row">
          {(note.options ?? []).map((option) => (
            <button
              key={option.unit}
              type="button"
              className={`btn btn--sm ${option.unit === note.suggested ? 'btn--primary' : 'btn--quiet'}`}
              disabled={busy}
              onClick={() => onAnswer(option.unit)}
            >
              {option.sample || option.label}
            </button>
          ))}
        </div>
        <p className="muted small-note" style={{ marginTop: 6 }}>
          Pick the reading that matches the schedule. Every bar changes with it, so it is not guessed.
        </p>
      </div>
    </div>
  );
}

function Notes({ notes, preview }: { notes: ImportNote[]; preview: Preview }) {
  const rest = notes.filter((note) => note.kind !== 'unit');
  const duplicates = preview.duplicates;
  return (
    <>
      {rest.map((note) => (
        <div
          key={note.code}
          className={`banner ${note.state === 'ok' ? 'banner--ok' : 'banner--warn'}`}
          role="status"
        >
          <span className="banner__icon">
            {note.state === 'ok' ? <IconCheck width={15} height={15} /> : <IconAlert width={15} height={15} />}
          </span>
          <div>
            <strong>{note.title}</strong>
            <p>{note.detail}</p>
          </div>
        </div>
      ))}
      {duplicates && duplicates.groups > 0 && duplicates.details.length > 0 ? (
        <details className="details">
          <summary>
            {duplicates.groups === 1
              ? '1 repeated line kept in the plan — show it'
              : `${qty(duplicates.groups)} repeated lines kept in the plan — show them`}
          </summary>
          <ul className="plain-list">
            {duplicates.details.map((group) => (
              <li key={group.source_rows.join('-')}>
                <span className="mono">rows {group.source_rows.join(', ')}</span>{' '}
                {group.diameter_mm ? `Ø${group.diameter_mm}` : ''}{' '}
                {group.length_mm ? `${qty(group.length_mm)} mm` : ''}{' '}
                {group.quantity ? `× ${group.quantity}` : ''}{' '}
                {group.member_ref ? `· ${group.member_ref}` : ''}
              </li>
            ))}
          </ul>
        </details>
      ) : null}
    </>
  );
}

/**
 * The import, as read. Automatic first: the reader chose the worksheet, found the
 * tables and understood the headings, and this screen only says what it decided
 * and asks the one thing it cannot know. The eight dropdowns are still here for a
 * workbook no reader can understand, behind "Advanced".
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
  previewError: { code: string; detail: string; context?: { missing?: string[] } } | null;
  onChange: (preview: Preview, upload: UploadRecord) => void;
  onContinue: () => void;
}) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);
  const [sheetIndex, setSheetIndex] = useState(preview?.sheet.index ?? 0);
  const [advancedOpen, setAdvancedOpen] = useState(false);

  const summary = preview?.summary;
  const attention = summary?.needs_attention ?? 0;
  const question = summary?.open_question ?? null;
  const notes = preview?.notes ?? [];
  const fields = preview?.fields ?? [];
  const canContinue =
    Boolean(preview) && (summary?.importable_rows ?? 0) > 0 && question === null && !busy;

  async function refresh(body: Parameters<typeof previewSchedule>[1], failureCopy: string): Promise<void> {
    setBusy(true);
    setError(null);
    try {
      const result = await previewSchedule(upload.id, body);
      onChange(result.preview, result.upload);
    } catch (thrown) {
      setError(thrown instanceof ApiError ? thrown : new ApiError('E9000', failureCopy, '', ''));
    } finally {
      setBusy(false);
    }
  }

  const answerUnit = (unit: 'mm' | 'cm' | 'm'): void => {
    void refresh({ sheet_index: preview?.sheet.index, length_unit: unit }, 'The unit could not be applied.');
  };

  const pickSheet = (index: number): void => {
    setSheetIndex(index);
    void refresh({ sheet_index: index, length_unit: preview?.units.unit }, 'The sheet could not be read.');
  };

  // A missing column is the one case that genuinely needs the dropdowns; open
  // them, but say what was recognised so the operator starts from something.
  const missingColumns = previewError?.context?.missing ?? [];
  const showAdvanced = advancedOpen || previewError !== null;
  const tables = preview?.tables ?? [];
  const detected =
    summary === undefined
      ? ''
      : `${qty(summary.importable_rows)} of ${qty(summary.rows)} rows · ${qty(summary.pieces)} pieces`;

  return (
    <div className="panel">
      <div className="panel__head">
        <div>
          <h2>{upload.filename}</h2>
          <p className="muted small-note">
            {bytes(upload.bytes)} · uploaded {timestamp(upload.uploaded_at)}
            {preview ? ` · sheet “${preview.sheet.name}”` : ''}
          </p>
        </div>
        <span className="pill" style={{ marginLeft: 'auto' }}>
          <span className={`pill__dot${canContinue ? '' : ' pill__dot--warn'}`} />{' '}
          {summary === undefined ? 'not read yet' : detected}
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

        {preview ? (
          <>
            <div className="banner banner--ok" role="status">
              <span className="banner__icon">
                {question ? <IconAlert width={15} height={15} /> : <IconCheck width={15} height={15} />}
              </span>
              <div>
                <strong>
                  {attention === 0
                    ? 'Import preview — everything was read'
                    : attention === 1
                      ? 'Import preview — 1 item needs attention'
                      : `Import preview — ${qty(attention)} items need attention`}
                </strong>
                <p>
                  {preview.sheet.sheets_scanned && preview.sheet.sheets_scanned > 1
                    ? `${qty(preview.sheet.sheets_scanned)} worksheets scanned · `
                    : ''}
                  {tables.length > 1
                    ? `${qty(tables.length)} ${
                        tables.some((table) => table.segment) ? 'tables side by side' : 'tables'
                      } · `
                    : ''}
                  {(summary?.skipped ?? 0) > 0 ? `${qty(summary?.skipped ?? 0)} summary rows skipped · ` : ''}
                  {qty(summary?.pieces ?? 0)} detected items
                  {preview.units.source === 'header' && preview.units.header
                    ? ` · lengths in ${preview.units.unit} (the heading says “${preview.units.header}”)`
                    : preview.units.source === 'cell'
                      ? ' · units read from each cell'
                      : ''}
                </p>
              </div>
            </div>

            {question && question.kind === 'unit' ? (
              <UnitQuestion note={question} busy={busy} onAnswer={answerUnit} />
            ) : null}

            <Notes notes={notes} preview={preview} />

            {fields.length > 0 ? (
              <div className="chip-list">
                {fields.map((field) => (
                  <FieldChip key={field.field} field={field} />
                ))}
              </div>
            ) : null}

            <div className="totals">
              {summary?.by_diameter.map((group) => (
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
                <span className="total__value">{qty(summary?.pieces ?? 0)} pcs</span>
                <span className="total__hint">{metres(summary?.total_length_mm ?? 0)} m of bar</span>
              </div>
            </div>

            {summary && summary.flagged_rows > 0 ? (
              <p className="muted small-note">
                {qty(summary.flagged_rows)} row(s) need attention — they stay visible below with the
                reason, and are not used in the plan.
              </p>
            ) : null}

            <RowTable preview={preview} />

            <SkippedRows rows={preview.skipped ?? []} incomplete={preview.tables_incomplete ?? []} />

            <div className="row row--end">
              <button
                type="button"
                className="btn btn--primary"
                disabled={!canContinue}
                onClick={onContinue}
                title={question ? 'Answer the unit question first' : undefined}
              >
                Confirm and optimise
              </button>
            </div>
          </>
        ) : null}

        {previewError ? (
          <div className="banner banner--warn" role="status">
            <span className="banner__icon">
              <IconAlert width={15} height={15} />
            </span>
            <div>
              <strong>
                {previewError.code === 'E2002'
                  ? 'This workbook is readable, but the columns need a hand'
                  : 'No schedule header was found'}
              </strong>
              <p>
                {missingColumns.length > 0
                  ? `Missing: ${missingColumns.join(', ')}. Point each field at the right column below.`
                  : previewError.detail}
              </p>
              {previewError.code === 'E2002' ? (
                <p className="muted small-note">
                  Everything else was read automatically — only this column is unnamed or ambiguous.
                </p>
              ) : null}
            </div>
          </div>
        ) : null}

        <details
          className="details"
          open={showAdvanced}
          onToggle={(event) => setAdvancedOpen((event.target as HTMLDetailsElement).open)}
        >
          <summary>Advanced: manual column mapping</summary>
          <p className="muted small-note">
            Only needed when a workbook names its columns in a way no reader can follow. The automatic
            import above is the normal path.
          </p>

          {sheets.length > 1 ? (
            <div className="field-row">
              <label className="field field--inline">
                <span>Sheet</span>
                <select
                  value={sheetIndex}
                  disabled={busy}
                  onChange={(event) => pickSheet(Number(event.target.value))}
                >
                  {sheets.map((sheet) => (
                    <option key={sheet.index} value={sheet.index}>
                      {sheet.name}
                      {sheet.header
                        ? sheet.tables && sheet.tables.length > 0
                          ? ` · ${sheet.tables.length} ${sheet.tables.length === 1 ? 'table' : 'tables'}`
                          : ' · header found'
                        : ' · no header found'}
                      {sheet.best ? ' · looks like the schedule' : ''}
                    </option>
                  ))}
                </select>
              </label>
              {busy ? <span className="muted small-note">Reading…</span> : null}
            </div>
          ) : null}

          <MappingForm
            upload={upload}
            sheetIndex={sheetIndex}
            headers={preview?.header.headers ?? []}
            initialUnit={preview?.units.unit ?? 'mm'}
            onPreviewed={(nextPreview, nextUpload) => {
              setAdvancedOpen(false);
              onChange(nextPreview, nextUpload);
            }}
            onCancel={() => setAdvancedOpen(false)}
          />
        </details>
      </div>
    </div>
  );
}
