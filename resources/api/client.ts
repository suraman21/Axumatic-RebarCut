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

/* -------------------------------------------------------------------------- */
/* Error shape                                                                */
/* -------------------------------------------------------------------------- */

/**
 * An error the API chose to show: a catalogued code plus the specific detail
 * line (which row, which length, which stock). Anything else — a dead server, a
 * proxy page — arrives as a plain Error and is shown as "no answer".
 */
export class ApiError extends Error {
  constructor(
    readonly code: string,
    message: string,
    readonly detail: string,
    readonly correlationId: string,
    readonly context: Record<string, unknown> = {},
  ) {
    super(message);
    this.name = 'ApiError';
  }

  /** Code and detail in one line, for the error banner. */
  describe(): string {
    return this.detail ? `${this.message} ${this.detail}` : this.message;
  }
}

type Envelope<T> = {
  data?: T;
  error?: {
    code?: string;
    message?: string;
    details?: { detail?: string; context?: Record<string, unknown> };
    correlation_id?: string;
  };
};

async function apiFetch<T>(path: string, init?: RequestInit): Promise<T> {
  let response: Response;
  try {
    response = await fetch(path, {
      ...init,
      headers: { accept: 'application/json', ...(init?.headers ?? {}) },
    });
  } catch {
    throw new ApiError('E9000', 'The server did not answer. Is PHP still running?', '', '');
  }

  const text = await response.text();
  let parsed: Envelope<T>;
  try {
    parsed = JSON.parse(text) as Envelope<T>;
  } catch {
    throw new ApiError(
      'E9000',
      response.ok
        ? 'The server answered with something that is not JSON.'
        : `The server answered HTTP ${response.status}.`,
      '',
      '',
    );
  }

  if (parsed.error) {
    throw new ApiError(
      parsed.error.code ?? 'E9000',
      parsed.error.message ?? 'The request failed.',
      parsed.error.details?.detail ?? '',
      parsed.error.correlation_id ?? '',
      parsed.error.details?.context ?? {},
    );
  }
  if (!response.ok || parsed.data === undefined) {
    throw new ApiError('E9000', `The server answered HTTP ${response.status}.`, '', '');
  }
  return parsed.data;
}

/* -------------------------------------------------------------------------- */
/* Schedules                                                                  */
/* -------------------------------------------------------------------------- */

export type SheetHeader = {
  row_index: number;
  /** Rows the heading occupies — 2 when a group title sits above the columns. */
  header_rows?: number[];
  columns: Record<string, number>;
  headers: string[];
  missing?: string[];
};

export type SheetTable = { header_row: number; rows: number; score?: number };

export type SheetInfo = {
  index: number;
  name: string;
  detected_rows: number;
  header: SheetHeader | null;
  /** Every table on the worksheet, top to bottom. */
  tables?: SheetTable[];
  score?: number;
  best?: boolean;
  sample_rows: string[][];
};

export type PreviewProblem = {
  field: string;
  code: string;
  value: string;
  message: string;
  /** Which stage rejected the value; both stages remain visible to the operator. */
  source?: 'reader' | 'validator';
  cause?: string;
  remedy?: string;
  source_row?: number;
  sheet_index?: number;
  sheet_name?: string;
};

export type PreviewRow = {
  sheet_index?: number;
  sheet_name?: string;
  /** Alias used by skipped-row and totals payloads. */
  sheet?: string;
  source_row: number;
  bar_mark: string;
  member_ref: string;
  diameter_mm: number | null;
  length_mm: number | null;
  quantity: number | null;
  grade: string;
  spacing_mm: number | null;
  notes: string;
  total_length_mm: number;
  status: 'ok' | 'flagged';
  problems: PreviewProblem[];
  raw: Record<string, string>;
};

export type DiameterTotal = {
  diameter_mm: number;
  grade: string;
  rows: number;
  pieces: number;
  total_length_mm: number;
};

export type PreviewSummary = {
  rows: number;
  importable_rows: number;
  flagged_rows: number;
  pieces: number;
  total_length_mm: number;
  by_diameter: DiameterTotal[];
  /** Tables that were read; a worksheet often holds more than one. */
  tables?: number;
  /** Subtotal rows ("SUB TOTAL") left out — the sheet's own arithmetic. */
  skipped?: number;
  /** Worksheets that held a table. */
  sheets?: number;
  needs_attention?: number;
  open_question?: ImportNote | null;
};

/** A subtotal row: skipped, and said to be skipped rather than flagged. */
export type SkippedRow = {
  sheet?: string;
  source_row: number;
  /**
   * `summary` — the sheet's own subtotal; `note` — a legend line printed inside the
   * table; `repeat` — the same bar already read from another sheet.
   */
  reason?: 'summary' | 'note' | 'repeat';
  sheet_index?: number;
  label: string;
  text: string;
  value: number | null;
};

/** A table on the sheet the reader could not read on its own headings. */
export type IncompleteTable = {
  sheet_index?: number;
  sheet_name?: string;
  header_row: number;
  missing: string[];
  inferred: string[];
};

export type PreviewTable = {
  sheet_index?: number;
  sheet_name?: string;
  /** How sure the reader is of each required column in this table. */
  confidence?: Record<string, 'high' | 'medium' | 'low'>;
  header_row: number;
  rows: number;
  first_data_row: number;
  last_data_row: number;
  /** Fields this table read from the values instead of from a heading. */
  inferred?: string[];
  /** `[index, total]` when the sheet holds tables side by side. */
  segment?: [number, number] | null;
};

/** How one field was found, in the words the preview shows. */
export type FieldStatus = {
  field: string;
  label: string;
  header: string;
  state: 'confirmed' | 'interpreted' | 'check' | 'missing';
  /** high = nothing to say; medium/low = worth a chip even when confirmed. */
  confidence?: 'high' | 'medium' | 'low';
  note: string;
  unit: string;
};

export type UnitSample = { raw: string; readings: { mm: number; cm: number; m: number } };

export type UnitReading = {
  length: string;
  unit: 'mm' | 'cm' | 'm';
  /** `header` (the heading said so), `cell` (each cell carried its unit),
   *  `magnitude` (guessed from the numbers), `answer` (the operator chose). */
  source: string;
  ambiguous: boolean;
  mixed: boolean;
  header: string;
  candidates: string[];
  samples: UnitSample[];
};

/** A question the import asks inline instead of sending the user to a form. */
/** One answer the operator can give: a column index, a unit, or drop/keep. */
export type NoteOption = {
  value: string;
  label: string;
  sample: string;
  /** Present on the unit question only (kept for the old shape). */
  unit?: 'mm' | 'cm' | 'm';
};

export type ImportNote = {
  code: string;
  kind: 'unit' | 'duplicate' | 'rows' | 'tables' | 'columns' | 'skipped' | 'sheets' | string;
  /** `check` blocks the plan until answered; `warn` is a look; `ok` is information. */
  state?: 'check' | 'warn' | 'ok';
  title: string;
  detail: string;
  field?: string;
  question?: string;
  suggested?: string;
  options?: NoteOption[];
  rows?: number;
  pieces?: number;
  confidence?: 'high' | 'medium' | 'low';
  column?: number;
  table_row?: number;
  sheets?: string[];
};

export type DuplicateGroup = {
  source_rows: number[];
  member_ref: string;
  bar_mark: string;
  diameter_mm: number | null;
  length_mm: number | null;
  quantity: number | null;
};

export type Preview = {
  sheet: {
    index: number;
    name: string;
    auto_selected?: boolean;
    sheets_scanned?: number;
    sheets?: Array<{
      index: number;
      name: string;
      tables?: number;
      tables_read?: number;
      rows?: number;
      selected?: boolean;
    }>;
  };
  header: SheetHeader;
  units: UnitReading;
  columns?: Record<
    string,
    {
      column: number;
      header: string;
      match: string;
      /** high = silent, medium/low = the reader asks before the plan is built. */
      confidence?: 'high' | 'medium' | 'low';
      unit: string;
      table_row?: number;
    }
  >;
  fields?: FieldStatus[];
  notes?: ImportNote[];
  duplicates?: { groups: number; rows: number; pieces: number; details: DuplicateGroup[] };
  tables?: PreviewTable[];
  tables_incomplete?: IncompleteTable[];
  skipped?: SkippedRow[];
  /** Decisions already taken: echo them on the next preview and on the run. */
  answers?: {
    mapping: Record<string, number>;
    dedupe: 'drop' | 'keep' | null;
    length_unit: 'mm' | 'cm' | 'm' | null;
    /** "Plan the rest of the schedule" — an answer to an unread block. */
    incomplete: 'include_rest' | null;
  };
  rows: PreviewRow[];
  /**
   * The sheet's own arithmetic, held against the rows that were read. Every
   * figure keeps the row it was printed on, so the warning can point at it.
   */
  totals?: {
    agree: boolean | null;
    checked: number;
    figures: {
      sheet_index?: number;
      sheet?: string;
      source_row: number;
      label: string;
      value: number | null;
      read: number | null;
      diameter_mm: number | null;
      state: 'agree' | 'disagree' | 'unchecked';
      unit: string;
      expected_pieces?: number;
      expected_length_mm?: number;
      /** `block` for a subtotal, `sheet` for a worksheet/grand total. */
      scope?: 'block' | 'sheet' | string;
      table_header_row?: number | null;
    }[];
    mismatches: unknown[];
  };
  summary: PreviewSummary;
};

export type UploadRecord = {
  id: string;
  filename: string;
  bytes: number;
  uploaded_at: string;
  /** False when the stored source bytes have been removed. */
  source_available?: boolean;
  sheet?: { index: number; name: string } | null;
  stats?: PreviewSummary | null;
  bars_needed?: number | null;
  /**
   * How many times the same bytes were uploaded, and their ids. One file is one
   * row in the list even when it was imported more than once.
   */
  copies?: number;
  copy_ids?: string[];
};

export type UploadResponse = {
  upload: UploadRecord;
  format: string;
  sheets: SheetInfo[];
  /** The worksheet the reader would read, marked `best` in `sheets[]` as well. */
  best_sheet?: number;
  preview: Preview | null;
  preview_error: PreviewError | null;
};

export type PreviewError = {
  code: string;
  detail: string;
  context?: { missing?: string[]; found?: Record<string, { column: number; header: string }> };
};

export type PreviewResponse = { preview: Preview; upload: UploadRecord };

/** One upload, one request: the API stores the file and reads it in the same call. */
export async function uploadSchedule(file: File): Promise<UploadResponse> {
  const body = new FormData();
  body.append('file', file);
  return apiFetch<UploadResponse>('/api/uploads', { method: 'POST', body });
}

export type MappingOverride = {
  /** Omit (or null) to let the reader choose the worksheet that holds the schedule. */
  sheet_index?: number | null;
  /** Rows explicitly kept by an earlier operator decision. */
  accept_source_rows?: number[];
  mapping?: Record<string, number>;
  default_grade?: string;
  /** Only send this when a human answered the unit question. */
  length_unit?: 'mm' | 'cm' | 'm' | null;
  /** Only send this when a human answered the repeats question. */
  dedupe?: 'drop' | 'keep' | null;
  /** Only send this when a human said the rest may be planned without an unread block. */
  incomplete?: 'include_rest' | null;
};

export async function previewSchedule(uploadId: string, body: MappingOverride): Promise<PreviewResponse> {
  return apiFetch<PreviewResponse>(`/api/uploads/${uploadId}/preview`, {
    method: 'POST',
    headers: { 'content-type': 'application/json' },
    body: JSON.stringify(body),
  });
}

export async function listUploads(): Promise<{ uploads: UploadRecord[] }> {
  return apiFetch<{ uploads: UploadRecord[] }>('/api/uploads');
}

/* -------------------------------------------------------------------------- */
/* Plans                                                                      */
/* -------------------------------------------------------------------------- */

export type BarPlan = {
  pieces_mm: number[];
  remainder_mm: number;
  reusable: boolean;
  utilisation_pct: number;
};

export type PlanGroup = {
  diameter: number;
  grade: string;
  bars_needed: number;
  pieces: number;
  total_length_mm: number;
  bars: BarPlan[];
  useful_mm: number;
  kerf_loss_mm: number;
  trim_loss_mm: number;
  reusable_offcut_mm: number;
  reusable_offcuts: number;
  scrap_mm: number;
  total_consumption_mm: number;
  utilisation_pct: number;
  waste_pct: number;
  lower_bound_bars: number;
  optimality: string;
  gap_pct: number;
  /** Mass of the pieces cut out of the bar. */
  weight_kg: number;
  /** Mass of the bars bought — bigger, because the offcut is in it. */
  stock_weight_kg: number;
};

export type PlanTotals = {
  bars_needed: number;
  pieces: number;
  useful_mm: number;
  kerf_loss_mm: number;
  trim_loss_mm: number;
  reusable_offcut_mm: number;
  reusable_offcuts: number;
  scrap_mm: number;
  total_consumption_mm: number;
  utilisation_pct: number;
  waste_pct: number;
  weight_kg: number;
  stock_weight_kg: number;
};

export type PlanSummaryView = {
  id: string;
  upload_id: string;
  filename: string;
  created_at: string;
  /** Empty for plans created before in-place editing was introduced. */
  updated_at?: string;
  /** False when the original schedule is unavailable; the plan stays readable. */
  source_available?: boolean;
  stock_len_mm: number;
  bars_needed: number;
  pieces: number;
  utilisation_pct: number;
  waste_pct: number;
  weight_kg: number;
  reusable_offcut_mm: number;
  scrap_mm: number;
  /** Mass of the bars bought (what the order costs). */
  stock_weight_kg: number;
  answer: string;
  optimality: string[];
  /**
   * What the plan was built from. `blocks_unread` above zero means the sheet
   * held a block the reader could not read: the plan covers the pieces that
   * were read, and says so, because "optimal" over part of a schedule is not
   * "optimal" over the drawings.
   */
  coverage?: {
    rows: number;
    flagged_rows: number;
    blocks_unread: number;
    tables: number;
    pieces: number;
    /**
     * Did the rows add up to the total the sheet prints? `null` is "nothing to
     * check", `false` is the sheet's own arithmetic disagreeing with the import
     * (a block that was never read) — never a question, always a warning.
     */
    totals_agree?: boolean | null;
    totals_expected?: {
      label: string;
      value: number;
      read: number;
      source_row: number;
      sheet_index?: number;
      sheet?: string;
      scope?: string;
      expected_pieces?: number;
      expected_length_mm?: number;
    } | null;
  };
  /**
   * Three levels, deliberately kept apart: arithmetic can be perfect while the
   * drawing the lengths came from is wrong (docs/ADR/0011).
   */
  verification: {
    calculation: 'checked';
    optimisation: 'proven' | 'best_found';
    engineering_input: 'not_checked';
  };
};

export type PlanDetail = PlanSummaryView & {
  params: Record<string, unknown>;
  /** Import decisions persisted with the plan so editing does not discard them. */
  import_options?: MappingOverride;
  preview: PreviewSummary;
  groups: PlanGroup[];
  totals: PlanTotals;
  fingerprint: string;
};

export type RunRequest = {
  upload_id: string;
  /** Omit for automatic, file-wide import; set only for a chosen sheet. */
  sheet_index?: number | null;
  mapping?: Record<string, number>;
  default_grade?: string;
  length_unit?: 'mm' | 'cm' | 'm' | null;
  dedupe?: 'drop' | 'keep' | null;
  /** The operator's answer to "may the rest be planned without the unread block?" */
  incomplete?: 'include_rest' | null;
  stock_len_mm: number;
  kerf_mm: number;
  trim_mm: number;
  min_reusable_offcut_mm: number;
  accept_source_rows?: number[];
  /** False for a temporary stock-length comparison; only the chosen plan is saved. */
  save_plan?: boolean;
};

export async function runOptimisation(body: RunRequest): Promise<{ plan: PlanDetail; saved?: boolean }> {
  return apiFetch<{ plan: PlanDetail; saved?: boolean }>('/api/optimisations', {
    method: 'POST',
    headers: { 'content-type': 'application/json' },
    body: JSON.stringify(body),
  });
}

export async function listPlans(uploadId?: string): Promise<{ plans: PlanSummaryView[] }> {
  const query = uploadId ? `?upload_id=${encodeURIComponent(uploadId)}` : '';
  return apiFetch<{ plans: PlanSummaryView[] }>(`/api/optimisations${query}`);
}

export async function fetchPlan(id: string): Promise<{ plan: PlanDetail }> {
  return apiFetch<{ plan: PlanDetail }>(`/api/optimisations/${id}`);
}

/** Replace one stored project, rather than adding another plan to its history. */
export async function updateOptimisation(
  id: string,
  body: RunRequest,
): Promise<{ plan: PlanDetail; saved?: boolean; reused?: boolean }> {
  return apiFetch<{ plan: PlanDetail; saved?: boolean; reused?: boolean }>(`/api/optimisations/${id}`, {
    method: 'PUT',
    headers: { 'content-type': 'application/json' },
    body: JSON.stringify(body),
  });
}
