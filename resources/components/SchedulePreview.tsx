import { useEffect, useRef, useState } from 'react';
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
import { Modal } from './Modal';
import { ErrorModal } from './ErrorModal';

function rowSheetName(row: PreviewRow, preview: Preview): string {
  return (
    row.sheet_name ||
    row.sheet ||
    row.problems.find((problem) => problem.sheet_name)?.sheet_name ||
    preview.sheet.name
  );
}

function SourceRowDetails({ row, preview }: { row: PreviewRow; preview: Preview }) {
  return (
    <div className="source-row-dialog">
      <p className="source-row-dialog__location">
        <strong>{rowSheetName(row, preview)}</strong> · Excel row {row.source_row}
        {row.bar_mark ? ` · ${row.bar_mark}` : ''}
      </p>
      <p className="muted small-note">
        This is the row the reader returned. The original cells are shown below; no value is
        changed by viewing it. Correct the cited source cell and import again, or use Manual mapping.
      </p>
      <div className="problem-list">
        {row.problems.map((problem, index) => (
          <section className="problem" key={`${problem.field}-${problem.code}-${index}`}>
            <span className={`tag ${problem.source === 'validator' ? 'tag--warn' : 'tag--plain'}`}>
              {problem.source === 'validator' ? 'Application validator' : 'Workbook reader'}
            </span>
            <strong>{problem.message}</strong>
            <p>{problem.cause || 'The value could not be accepted at this stage.'}</p>
            <p>
              <strong>What to do:</strong> {problem.remedy || 'Correct the source cell or use Manual mapping.'}
            </p>
          </section>
        ))}
      </div>
      <details className="details">
        <summary>Original worksheet cells</summary>
        {Object.keys(row.raw).length > 0 ? (
          <table className="data-table data-table--compact">
            <tbody>
              {Object.entries(row.raw).map(([header, value]) => (
                <tr key={header}>
                  <th>{header || '(empty header)'}</th>
                  <td>{value || '—'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        ) : (
          <p className="muted">The reader did not return original cells for this row.</p>
        )}
      </details>
    </div>
  );
}

/** The same evidence dialog is reachable from both the banner and the row table. */
export function SourceRowModal({
  rows,
  viewing,
  preview,
  onSelect,
  onClose,
  onOpenMapping,
}: {
  rows: PreviewRow[];
  viewing: PreviewRow;
  preview: Preview;
  onSelect: (row: PreviewRow) => void;
  onClose: () => void;
  onOpenMapping: () => void;
}) {
  return (
    <Modal
      title={rows.length > 1 ? `Flagged source rows (${rows.length})` : `Source row ${viewing.source_row}`}
      onClose={onClose}
    >
      {rows.length > 1 ? (
        <label className="field">
          <span>Flagged worksheet row</span>
          <select
            value={Math.max(0, rows.indexOf(viewing))}
            onChange={(event) => onSelect(rows[Number(event.target.value)]!)}
          >
            {rows.map((row, index) => (
              <option key={`${row.sheet_index ?? 0}-${row.source_row}-${index}`} value={index}>
                {rowSheetName(row, preview)} · row {row.source_row}
                {row.bar_mark ? ` · ${row.bar_mark}` : ''}
              </option>
            ))}
          </select>
        </label>
      ) : null}
      <SourceRowDetails row={viewing} preview={preview} />
      <div className="row row--end">
        <button
          type="button"
          className="btn btn--ghost"
          onClick={() => {
            onClose();
            onOpenMapping();
          }}
        >
          Open Manual mapping
        </button>
        <button type="button" className="btn btn--primary" onClick={onClose}>
          Close
        </button>
      </div>
    </Modal>
  );
}

function RowTable({
  preview,
  onViewRow,
}: {
  preview: Preview;
  onViewRow: (row: PreviewRow) => void;
}) {
  const [showAll, setShowAll] = useState(false);
  const limit = 150;
  const rows: PreviewRow[] = showAll ? preview.rows : preview.rows.slice(0, limit);

  return (
    <div className="table-scroll">
      <table className="data-table">
        <thead>
          <tr>
            <th>Worksheet / row</th>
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
          {rows.map((row, index) => (
            <tr
              key={`${row.sheet_index ?? 0}-${row.source_row}-${index}`}
              className={row.status === 'ok' ? undefined : 'row--flagged'}
            >
              <td>
                <span className="source-cell">
                  <strong>{rowSheetName(row, preview)}</strong>
                  <span className="muted">row {row.source_row}</span>
                </span>
              </td>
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
                  <span className="row-status">
                    <span className="tag tag--warn" title={row.problems.map((p) => p.message).join(' · ')}>
                      <IconAlert width={12} height={12} /> {row.problems[0]?.message ?? 'check'}
                    </span>
                    <button
                      type="button"
                      className="btn btn--ghost btn--sm"
                      onClick={() => onViewRow(row)}
                      aria-label={`View source row ${row.source_row} on ${rowSheetName(row, preview)}`}
                    >
                      View source row
                    </button>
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

/** Why a line on the sheet was not read as a bar. */
const SKIP_REASON: Record<string, string> = {
  summary: 'the sheet totals its own rows; recalculated from the rows above',
  note: 'a note printed inside the table, not a bar',
  repeat: 'the same bar was read from an earlier worksheet',
};

/**
 * Lines that are not bars: subtotals, notes printed inside the table, and repeats.
 * They are left out of the import and *said* to be left out. Showing them beats
 * hiding them — "SUB TOTAL 76" is how the engineer checks the import against the
 * sheet, and a legend line is how the file explains itself.
 */
function SkippedRows({ rows, incomplete }: { rows: SkippedRow[]; incomplete: IncompleteTable[] }) {
  if (rows.length === 0 && incomplete.length === 0) {
    return null;
  }
  const notes = rows.filter((row) => row.reason === 'note').length;
  const summary = rows.length - notes;
  const parts = [
    summary > 0 ? `${qty(summary)} summary row${summary === 1 ? '' : 's'}` : '',
    notes > 0 ? `${qty(notes)} note line${notes === 1 ? '' : 's'}` : '',
    incomplete.length > 0
      ? `${qty(incomplete.length)} table${incomplete.length === 1 ? '' : 's'} could not be read`
      : '',
  ].filter(Boolean);
  return (
    <details className="details">
      <summary>{`${parts.join(' · ')} skipped — show them`}</summary>
      <ul className="plain-list">
        {rows.map((row) => (
          <li key={`skipped-${row.sheet_index ?? 0}-${row.source_row}`}>
            <span className="mono">
              {row.sheet ? `${row.sheet} · ` : ''}row {row.source_row}
            </span>{' '}
            {row.label || 'subtotal'}
            {row.value === null ? '' : ` · ${qty(row.value)}`}{' '}
            <span className="muted">— {SKIP_REASON[row.reason ?? 'summary'] ?? SKIP_REASON.summary}</span>
          </li>
        ))}
        {incomplete.map((table) => (
          <li key={`incomplete-${table.sheet_index ?? 0}-${table.header_row}`}>
            <span className="mono">
              {table.sheet_name ? `${table.sheet_name} · ` : ''}row {table.header_row}
            </span>{' '}
            table has no{' '}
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
  const weak = state !== 'check' && state !== 'missing' && field.confidence !== undefined && field.confidence !== 'high';
  const tone = state === 'check' ? 'chip--warn' : state === 'missing' ? 'chip--muted' : weak ? 'chip--warn' : 'chip--ok';
  const label =
    state === 'check'
      ? 'Check this column'
      : state === 'missing'
        ? 'Not in the file'
        : state === 'interpreted'
          ? 'Interpreted'
          : weak
            ? field.confidence === 'medium'
              ? 'Confirmed · fair'
              : 'Confirmed · unsure'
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
              key={option.value}
              type="button"
              className={`btn btn--sm ${option.value === note.suggested ? 'btn--primary' : 'btn--quiet'}`}
              disabled={busy}
              onClick={() => onAnswer(option.value as 'mm' | 'cm' | 'm')}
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

/** Spreadsheet column letters are zero-based in the API, one-based on paper. */
function columnName(value: string): string {
  const index = Number(value);
  if (!Number.isInteger(index) || index < 0) return value;
  let column = index + 1;
  let name = '';
  while (column > 0) {
    name = String.fromCharCode(65 + ((column - 1) % 26)) + name;
    column = Math.floor((column - 1) / 26);
  }
  return `column ${name}`;
}

/**
 * The questions that are not about units — "is this the diameter column?" and
 * "the same bars are on two worksheets; import once or twice?". Column choices
 * are actions, not labels: "Use column D" tells the operator what clicking does,
 * while the sample values help them find that column in the worksheet.
 */
function AskQuestion({
  note,
  busy,
  onAnswer,
  onChooseColumn,
}: {
  note: ImportNote;
  busy: boolean;
  onAnswer: (note: ImportNote, value: string) => void;
  onChooseColumn: () => void;
}) {
  const options = note.options ?? [];
  const fieldLabel = note.field === 'length_mm'
    ? 'cutting length'
    : note.field === 'quantity'
      ? 'number of bars'
      : note.field === 'diameter_mm'
        ? 'bar diameter'
        : 'requested';
  return (
    <div className="banner banner--warn" role="status">
      <span className="banner__icon">
        <IconAlert width={15} height={15} />
      </span>
      <div>
        <strong>{note.title}</strong>
        <p>{note.detail}</p>
        {note.question ? <p style={{ marginTop: 8 }}>{note.question}</p> : null}
        <div className="row">
          {options.length === 0 && note.kind === 'columns' ? (
            <button
              type="button"
              className="btn btn--primary btn--sm"
              disabled={busy}
              onClick={onChooseColumn}
            >
              Choose the {fieldLabel} column
            </button>
          ) : null}
          {options.map((option) => (
            <button
              key={`${note.code}-${option.value}`}
              type="button"
              className={`btn btn--sm ${option.value === note.suggested ? 'btn--primary' : 'btn--quiet'}`}
              disabled={busy}
              title={option.sample}
              onClick={() => onAnswer(note, option.value)}
            >
              {note.kind === 'columns' ? `Use ${columnName(option.value)}` : option.label}
              {option.sample ? <span className="chip__muted"> · {option.sample}</span> : null}
            </button>
          ))}
          {note.kind === 'columns' && options.length > 0 ? (
            <button
              type="button"
              className="btn btn--ghost btn--sm"
              disabled={busy}
              onClick={onChooseColumn}
            >
              Choose a different column
            </button>
          ) : null}
        </div>
        <p className="muted small-note" style={{ marginTop: 6 }}>
          {note.kind === 'columns'
            ? `Column letters refer to the worksheet. Choose the column that contains the ${fieldLabel}; the plan stays paused until it is confirmed.`
            : note.kind === 'tables'
              ? 'A plan over part of a schedule must never look like a plan over all of it. Plan the rest, or use Manual mapping in the sidebar to map this block by hand.'
              : 'The plan is not built until this is answered, so the steel is never counted twice by accident.'}
        </p>
      </div>
    </div>
  );
}

/**
 * What the reader checked, and what it did to the sheet.
 *
 * These used to be one tall green card each — six of them, filling the screen
 * with confirmations of things that went right, and pushing the two things that
 * matter (the rows, and the button) below the fold. A statement that needs no
 * decision is a list item, not a panel: the ones that need attention keep their
 * card, the rest are one line each behind a click.
 */
function Notes({
  notes,
  preview,
  onInspectRows,
}: {
  notes: ImportNote[];
  preview: Preview;
  onInspectRows: () => void;
}) {
  // The open question is rendered as a question above; everything else is a
  // statement about the file.
  const rest = notes.filter(
    (note) => note.kind !== 'unit' && note.state !== 'check',
  );
  const quiet = rest.filter((note) => note.state === 'ok');
  const loud = rest.filter((note) => note.state !== 'ok');
  const duplicates = preview.duplicates;
  return (
    <>
      {quiet.length > 0 ? (
        <details className="details details--quiet">
          <summary>
            {quiet.length === 1
              ? 'What the reader checked (1) — show it'
              : `What the reader checked (${qty(quiet.length)}) — show them`}
          </summary>
          <ul className="plain-list">
            {quiet.map((note) => (
              <li key={note.code}>
                <span className="tag tag--ok">
                  <IconCheck width={11} height={11} />
                </span>{' '}
                <strong>{note.title}</strong>{' '}
                <span className="muted">{note.detail}</span>
              </li>
            ))}
          </ul>
        </details>
      ) : null}

      {loud.map((note) => (
        <div key={note.code} className="banner banner--warn" role="status">
          <span className="banner__icon">
            <IconAlert width={15} height={15} />
          </span>
          <div>
            <strong>{note.title}</strong>
            <p>{note.detail}</p>
            {note.kind === 'rows' ? (
              <button type="button" className="btn btn--primary btn--sm" onClick={onInspectRows}>
                {note.rows === 1 ? 'Inspect affected row' : 'Inspect flagged rows'}
              </button>
            ) : null}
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
 * and asks the one thing it cannot know. The eight dropdowns are available through
 * Manual mapping in the sidebar and beside any question that needs them.
 */
export function SchedulePreview({
  upload,
  preview,
  sheets,
  previewError,
  onChange,
  mappingOpen,
  onMappingOpenChange,
}: {
  upload: UploadRecord;
  preview: Preview | null;
  sheets: SheetInfo[];
  previewError: { code: string; detail: string; context?: { missing?: string[] } } | null;
  onChange: (preview: Preview, upload: UploadRecord) => void;
  /** Controlled by the workspace so the sidebar can open the same panel. */
  mappingOpen?: boolean;
  onMappingOpenChange?: (open: boolean) => void;
}) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);
  const [errorOpen, setErrorOpen] = useState(false);
  const [sheetIndex, setSheetIndex] = useState(preview?.sheet.index ?? 0);
  const [sheetExplicit, setSheetExplicit] = useState(preview?.sheet.auto_selected === false);
  const [localMappingOpen, setLocalMappingOpen] = useState(previewError !== null);
  const [questionOpen, setQuestionOpen] = useState(Boolean(preview?.summary.open_question));
  const [reviewRows, setReviewRows] = useState<PreviewRow[]>([]);
  const [viewingRow, setViewingRow] = useState<PreviewRow | null>(null);
  const mappingRef = useRef<HTMLDivElement>(null);
  const mappingVisible = mappingOpen ?? localMappingOpen;
  const setMappingVisible = (open: boolean): void => {
    setLocalMappingOpen(open);
    onMappingOpenChange?.(open);
  };

  // A reader error asks for help automatically. Once the operator closes the
  // panel, do not reopen it on every render; a new error can ask again.
  useEffect(() => {
    if (previewError) setMappingVisible(true);
  }, [previewError]);

  // Blocking import questions are decisions, not another inline form. Ask in a
  // dialog once; closing it leaves a review action instead of reopening on every
  // render or silently allowing the plan to continue.
  useEffect(() => {
    const nextQuestion = preview?.summary.open_question;
    setQuestionOpen(Boolean(nextQuestion) && !previewError);
  }, [preview, previewError]);

  useEffect(() => {
    if (error) setErrorOpen(true);
  }, [error]);

  // A re-read replaces the row objects and can also come from a different job.
  // Do not leave an old source row or a stale worksheet choice on screen.
  useEffect(() => {
    setSheetIndex(preview?.sheet.index ?? 0);
    setSheetExplicit(preview?.sheet.auto_selected === false);
    setReviewRows([]);
    setViewingRow(null);
  }, [preview]);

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
    setErrorOpen(false);
    try {
      const result = await previewSchedule(upload.id, body);
      onChange(result.preview, result.upload);
    } catch (thrown) {
      setError(thrown instanceof ApiError ? thrown : new ApiError('E9000', failureCopy, '', ''));
    } finally {
      setBusy(false);
    }
  }

  // Every answer is echoed back on the next request: the API re-reads the file
  // from scratch each time, so an answer that is not sent again is an answer
  // forgotten, and the question would come back for ever.
  const answers = preview?.answers;
  const carry = (): {
    mapping: Record<string, number>;
    dedupe: 'drop' | 'keep' | null;
    length_unit: 'mm' | 'cm' | 'm' | null;
    incomplete: 'include_rest' | null;
  } => ({
    mapping: answers?.mapping ?? {},
    dedupe: answers?.dedupe ?? null,
    length_unit: answers?.length_unit ?? null,
    incomplete: answers?.incomplete ?? null,
  });

  const requestSheet = (): number | undefined => (sheetExplicit ? sheetIndex : undefined);

  const answerUnit = (unit: 'mm' | 'cm' | 'm'): void => {
    void refresh(
      { sheet_index: requestSheet(), ...carry(), length_unit: unit },
      'The unit could not be applied.',
    );
  };

  const answerQuestion = (note: ImportNote, value: string): void => {
    const carried = carry();
    if (note.kind === 'columns' && note.field) {
      void refresh(
        {
          sheet_index: requestSheet(),
          ...carried,
          mapping: { ...carried.mapping, [note.field]: Number(value) },
        },
        'That column could not be confirmed.',
      );
      return;
    }
    if (note.kind === 'sheets') {
      void refresh(
        {
          sheet_index: requestSheet(),
          ...carried,
          dedupe: value === 'keep' ? 'keep' : 'drop',
        },
        'The answer about the repeated sheets could not be applied.',
      );
      return;
    }
    if (note.kind === 'tables') {
      // "Plan the rest of the schedule" — a decision, and it travels.
      void refresh(
        { sheet_index: requestSheet(), ...carried, incomplete: 'include_rest' },
        'The answer about the unread block could not be applied.',
      );
    }
  };

  const chooseColumn = (): void => {
    setQuestionOpen(false);
    setMappingVisible(true);
    // The action is in the warning above the form. Bring the form into view so
    // choosing a different column does not send the operator hunting for it.
    window.setTimeout(() => {
      mappingRef.current?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }, 0);
  };

  const pickSheet = (index: number): void => {
    setSheetIndex(index);
    setSheetExplicit(true);
    // Only an answered unit travels; an inferred one is the reader's to re-read.
    void refresh({ sheet_index: index, ...carry() }, 'The sheet could not be read.');
  };

  const openRowReview = (rows: PreviewRow[]): void => {
    if (rows.length === 0) return;
    setReviewRows(rows);
    setViewingRow(rows[0]!);
  };

  const closeRowReview = (): void => {
    setViewingRow(null);
    setReviewRows([]);
  };

  const inspectFlaggedRows = (): void => {
    if (!preview) return;
    openRowReview(
      preview.rows.filter((row) => row.status !== 'ok' || row.problems.length > 0),
    );
  };

  // A missing column is the one case that genuinely needs the dropdowns; open
  // them, but say what was recognised so the operator starts from something.
  const missingColumns = previewError?.context?.missing ?? [];
  const showMapping = mappingVisible;
  const tables = preview?.tables ?? [];
  // Opening Manual mapping starts from the columns the reader recognised, not
  // from eight empty dropdowns: the reader already read this sheet, and asking the
  // operator to do it again is asking them to check work that has been checked.
  const detectedMapping: Record<string, number> = {
    ...Object.fromEntries(
      Object.entries(preview?.columns ?? {})
        .filter(([, column]) => column.match !== 'assumed')
        .map(([field, column]) => [field, column.column]),
    ),
    ...(preview?.answers?.mapping ?? {}),
  };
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
              <button type="button" className="btn btn--ghost btn--sm" onClick={() => setErrorOpen(true)}>View error</button>
            </div>
          </div>
        ) : null}

        {error && errorOpen ? (
          <ErrorModal error={error} title="Schedule check needs attention" onClose={() => setErrorOpen(false)} />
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
              {!mappingVisible ? (
                <button
                  type="button"
                  className="btn btn--ghost btn--sm"
                  onClick={() => setMappingVisible(true)}
                >
                  Open manual mapping
                </button>
              ) : null}
            </div>
          </div>
        ) : null}

        {showMapping ? (
          <Modal title="Manual column mapping" onClose={() => setMappingVisible(false)}>
            <div ref={mappingRef} id="manual-column-mapping" className="mapping-dialog">
              <p className="muted small-note">
                Choose the worksheet and the column that holds each value. Apply the mapping to
                re-read the schedule; the automatic import is used again when no sheet is chosen.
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
              key={`${sheetIndex}-${JSON.stringify(detectedMapping)}-${preview?.units.unit ?? 'mm'}-${JSON.stringify(preview?.answers ?? {})}-${preview?.sheet.auto_selected === false}`}
              upload={upload}
              sheetIndex={sheetIndex}
              headers={preview?.header.headers ?? []}
              initialUnit={preview?.units.unit ?? 'mm'}
              initialMapping={detectedMapping}
              answers={preview?.answers}
              sheetExplicit={preview ? sheetExplicit : true}
              onPreviewed={(nextPreview, nextUpload) => {
                setMappingVisible(false);
                onChange(nextPreview, nextUpload);
              }}
              onCancel={() => setMappingVisible(false)}
            />
            </div>
          </Modal>
        ) : null}

        {preview ? (
          <>
            {/* Four numbers and one verdict, in the space one card used to take:
                how much was read is a fact you glance at, not a paragraph you
                read. */}
            <div className={`readout${question ? ' readout--warn' : ''}`}>
              <span className="readout__verdict">
                {question ? <IconAlert width={14} height={14} /> : <IconCheck width={14} height={14} />}
                {question
                  ? 'One question before the plan'
                  : attention === 0
                    ? 'Everything was read'
                    : `${qty(attention)} item${attention === 1 ? '' : 's'} to look at`}
              </span>
              <span className="readout__stat">
                <strong>{qty(summary?.rows ?? 0)}</strong> rows
              </span>
              <span className="readout__stat">
                <strong>{qty(summary?.pieces ?? 0)}</strong> pieces
              </span>
              <span className="readout__stat">
                <strong>{metres(summary?.total_length_mm ?? 0)}</strong> m of bar
              </span>
              <span className="readout__stat">
                <strong>{qty(tables.length)}</strong> {tables.length === 1 ? 'table' : 'tables'}
              </span>
              {preview.totals && preview.totals.checked > 0 ? (
                <span
                  className={
                    preview.totals.agree === false ? 'readout__stat readout__stat--bad' : 'readout__stat readout__stat--good'
                  }
                  title="The sheet's own subtotals, checked against the rows that were imported"
                >
                  <strong>{qty(preview.totals.checked)}</strong> totals{' '}
                  {preview.totals.agree === false ? 'do not add up' : 'add up'}
                </span>
              ) : null}
              <span className="readout__unit muted">
                {preview.units.source === 'header' && preview.units.header
                  ? `lengths in ${preview.units.unit} (“${preview.units.header}”)`
                  : preview.units.source === 'cell'
                    ? 'units read from each cell'
                    : `lengths in ${preview.units.unit}`}
              </span>
            </div>

            {question && questionOpen ? (
              <Modal title={question.title} onClose={() => setQuestionOpen(false)}>
                {question.kind === 'unit' ? (
                  <UnitQuestion note={question} busy={busy} onAnswer={answerUnit} />
                ) : (
                  <AskQuestion
                    note={question}
                    busy={busy}
                    onAnswer={answerQuestion}
                    onChooseColumn={chooseColumn}
                  />
                )}
              </Modal>
            ) : null}

            {question && !questionOpen ? (
              <div className="banner banner--warn attention-review" role="status">
                <span className="banner__icon"><IconAlert width={15} height={15} /></span>
                <div>
                  <strong>{question.title}</strong>
                  <p>This import question is still unanswered. Reopen it before planning the steel.</p>
                  <button type="button" className="btn btn--primary btn--sm" onClick={() => setQuestionOpen(true)}>
                    Review import question
                  </button>
                </div>
              </div>
            ) : null}

            <Notes notes={notes} preview={preview} onInspectRows={inspectFlaggedRows} />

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

            <RowTable preview={preview} onViewRow={(row) => openRowReview([row])} />

            <SkippedRows rows={preview.skipped ?? []} incomplete={preview.tables_incomplete ?? []} />

            {question ? (
              <p className="muted small-note">
                Answer “{question.question ?? question.title}” first — nothing is planned from a guess.
              </p>
            ) : null}

            {viewingRow ? (
              <SourceRowModal
                rows={reviewRows.length > 0 ? reviewRows : [viewingRow]}
                viewing={viewingRow}
                preview={preview}
                onSelect={setViewingRow}
                onClose={closeRowReview}
                onOpenMapping={chooseColumn}
              />
            ) : null}
          </>
        ) : null}

      </div>
    </div>
  );
}
