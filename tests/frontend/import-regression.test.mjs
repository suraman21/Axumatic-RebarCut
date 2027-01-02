import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { after, test } from 'node:test';
import path from 'node:path';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { createServer } from 'vite';

const server = await createServer({
  root: path.resolve('resources'),
  configFile: path.resolve('vite.config.ts'),
  appType: 'custom',
  logLevel: 'silent',
  server: { middlewareMode: true },
});
after(async () => {
  await server.close();
});

const {
  DEFAULT_PARAMS,
  RunForm,
  StockComparisonTable,
  normaliseStockLengths,
  optimisationRequest,
  roundUpTo500,
  stockLengthGuidance,
} = await server.ssrLoadModule('/components/RunForm.tsx');
const { mappingPreviewRequest } = await server.ssrLoadModule('/components/MappingForm.tsx');
const { ErrorModal } = await server.ssrLoadModule('/components/ErrorModal.tsx');
const { ApiError, updateOptimisation } = await server.ssrLoadModule('/api/client.ts');
const { PlanView } = await server.ssrLoadModule('/components/PlanView.tsx');
const { jobsFrom, ProjectDashboard } = await server.ssrLoadModule('/pages/Workspace.tsx');
const { SchedulePreview, SourceRowModal } = await server.ssrLoadModule('/components/SchedulePreview.tsx');
const { UploadCard } = await server.ssrLoadModule('/components/UploadCard.tsx');
const { SCHEDULE_ACCEPT, SCHEDULE_EXTENSIONS, hasSupportedScheduleExtension } = await server.ssrLoadModule('/lib/scheduleFormats.ts');
const flow = JSON.parse(readFileSync(path.resolve('tests/fixtures/bbs/unchanged-mapping-flow.json'), 'utf8'));

const upload = {
  id: 'upload-1',
  filename: 'BBS-05.xlsx',
  bytes: 13366,
  uploaded_at: '2026-12-28T10:00:00Z',
};
const params = { stock: 12000, kerf: 5, trim: 20, offcut: 1000 };
const preview = {
  sheet: {
    index: 1,
    name: 'Annex',
    auto_selected: true,
    sheets: [{ index: 1, name: 'Annex', rows: 1, selected: true }],
  },
  header: { row_index: 0, columns: {}, headers: ['Mark', 'Dia', 'Length', 'Qty'] },
  units: {
    length: 'm', unit: 'm', source: 'header', ambiguous: false, mixed: false,
    header: 'Length (m)', candidates: [], samples: [],
  },
  columns: {},
  fields: [],
  notes: [],
  duplicates: { groups: 0, rows: 0, pieces: 0, details: [] },
  tables: [],
  tables_incomplete: [],
  skipped: [],
  answers: { mapping: {}, dedupe: null, length_unit: null, incomplete: null },
  rows: [{
    sheet_index: 1,
    sheet_name: 'Annex',
    source_row: 3,
    bar_mark: 'QA-02',
    member_ref: '',
    diameter_mm: 20,
    length_mm: 3450,
    quantity: null,
    grade: '',
    spacing_mm: null,
    notes: '',
    total_length_mm: 0,
    status: 'flagged',
    problems: [{
      field: 'quantity', code: 'not_a_number', value: 'N/A', message: 'Quantity is not a number',
      source: 'reader', cause: 'The workbook reader could not convert this cell.',
      remedy: 'Correct the quantity or use Manual mapping.',
    }],
    raw: { Mark: 'QA-02', Quantity: 'N/A' },
  }],
  totals: { agree: null, checked: 0, figures: [], mismatches: [] },
  summary: {
    rows: 1, importable_rows: 0, flagged_rows: 1, pieces: 0, total_length_mm: 0,
    by_diameter: [], needs_attention: 1, open_question: null,
  },
};
const sheets = [{
  index: 1, name: 'Annex', detected_rows: 1, header: preview.header, sample_rows: [],
}];

test('the upload chooser and filename guard accept exactly the parser formats', () => {
  assert.deepEqual([...SCHEDULE_EXTENSIONS], ['xlsx', 'xlsm', 'csv', 'txt']);
  assert.equal(SCHEDULE_ACCEPT, '.xlsx,.xlsm,.csv,.txt');
  for (const filename of ['schedule.xlsx', 'schedule.XLSM', 'schedule.csv', 'schedule.txt']) {
    assert.equal(hasSupportedScheduleExtension(filename), true, filename);
  }
  for (const filename of ['schedule.xls', 'schedule.tsv', 'schedule.pdf', 'schedule.xlsx.exe', 'schedule']) {
    assert.equal(hasSupportedScheduleExtension(filename), false, filename);
  }

  const html = renderToStaticMarkup(React.createElement(UploadCard, { onUploaded: () => {} }));
  assert.match(html, /accept="\.xlsx,\.xlsm,\.csv,\.txt"/);
  assert.match(html, /\.xlsx · \.xlsm · \.csv · \.txt/);
});

test('automatic runs stay workbook-wide and do not send an inferred unit override', () => {
  const request = optimisationRequest(upload, preview, params);
  assert.equal(request.sheet_index, undefined);
  assert.equal(request.length_unit, undefined);
  const wire = JSON.parse(JSON.stringify(request));
  assert.equal('sheet_index' in wire, false);
  assert.equal('length_unit' in wire, false);
});

test('manual runs retain the chosen sheet and explicit unit answer', () => {
  const manual = {
    ...preview,
    sheet: { ...preview.sheet, auto_selected: false },
    answers: { ...preview.answers, length_unit: 'm' },
  };
  const request = optimisationRequest(upload, manual, params);
  assert.equal(request.sheet_index, 1);
  assert.equal(request.length_unit, 'm');
});

test('unchanged mapping keeps automatic sheet and unit inference out of the request', () => {
  const detected = { bar_mark: 0, diameter_mm: 1, length_mm: 2, quantity: 3 };
  const request = mappingPreviewRequest({
    sheetIndex: 0,
    sheetExplicit: false,
    mapping: detected,
    initialMapping: detected,
    unit: 'mm',
    initialUnit: 'mm',
    answers: { mapping: {}, dedupe: null, length_unit: null, incomplete: null },
    grade: '',
  });

  assert.deepEqual(request, { default_grade: '' });
  const wire = JSON.parse(JSON.stringify(request));
  assert.equal('sheet_index' in wire, false);
  assert.equal('mapping' in wire, false);
  assert.equal('length_unit' in wire, false);
});

test('editing a dropdown can explicitly confirm the same inferred values', () => {
  const detected = { bar_mark: 0, diameter_mm: 1, length_mm: 2, quantity: 3 };
  const request = mappingPreviewRequest({
    sheetIndex: 0,
    sheetExplicit: false,
    mapping: detected,
    initialMapping: detected,
    unit: 'mm',
    initialUnit: 'mm',
    answers: { mapping: {}, dedupe: null, length_unit: null, incomplete: null },
    grade: '',
    mappingAnswered: true,
    unitAnswered: true,
  });
  assert.deepEqual(request, {
    mapping: detected,
    length_unit: 'mm',
    default_grade: '',
  });
});

test('the recorded parser to PHP to frontend flow keeps the warning actionable after unchanged Apply', () => {
  const initial = flow.preview.automatic;
  const detected = Object.fromEntries(
    Object.entries(initial.columns)
      .filter(([, column]) => column.match !== 'assumed')
      .map(([field, column]) => [field, column.column]),
  );
  const request = mappingPreviewRequest({
    sheetIndex: initial.sheet.index,
    sheetExplicit: initial.sheet.auto_selected === false,
    mapping: detected,
    initialMapping: detected,
    unit: initial.units.unit,
    initialUnit: initial.units.unit,
    answers: initial.answers,
    grade: '',
  });
  assert.equal(request.sheet_index, undefined);
  assert.equal(request.mapping, undefined);
  assert.equal(request.length_unit, undefined);

  // The fixture contains the actual PHP previews for the legacy and fixed
  // requests. Selecting by the wire shape models the API response without
  // hiding the fact that the old request changed the parser's scope.
  const legacyRequest = request.sheet_index === 0 && request.mapping && request.length_unit === 'mm';
  const next = legacyRequest ? flow.preview.legacy_apply : flow.preview.unchanged_apply;
  assert.equal(next.summary.flagged_rows, 1);
  assert.equal(next.summary.needs_attention, 1);
  const flagged = next.rows.find((row) => row.status === 'flagged');
  assert.equal(flagged.sheet_name, 'QA Exceptions');
  assert.equal(flagged.source_row, 3);
  assert.equal(flagged.raw.Quantity, 'N/A');
  assert.equal(flagged.problems[0].code, 'not_a_number');

  const html = renderToStaticMarkup(React.createElement(SchedulePreview, {
    upload, preview: next, sheets: [], previewError: null, onChange: () => {}, mappingOpen: false,
  }));
  assert.match(html, /Inspect affected row/);
  assert.match(html, /QA Exceptions/);
  assert.match(html, /row 3/);

  const dialogHtml = renderToStaticMarkup(React.createElement(SourceRowModal, {
    rows: [flagged], viewing: flagged, preview: next,
    onSelect: () => {}, onClose: () => {}, onOpenMapping: () => {},
  }));
  assert.match(dialogHtml, /QA Exceptions/);
  assert.match(dialogHtml, /Excel row 3/);
  assert.match(dialogHtml, /Original worksheet cells/);
  assert.match(dialogHtml, /N\/A/);
  assert.match(dialogHtml, /Quantity is not a number/);
  assert.match(dialogHtml, /The workbook reader could not convert/);
  assert.match(dialogHtml, /Manual mapping/);

  const legacyHtml = renderToStaticMarkup(React.createElement(SchedulePreview, {
    upload, preview: flow.preview.legacy_apply, sheets: [], previewError: null, onChange: () => {}, mappingOpen: false,
  }));
  assert.doesNotMatch(legacyHtml, /1 row needs attention/);
});

test('unchanged mapping carries answers, while a real edit remains an explicit override', () => {
  const detected = { bar_mark: 0, diameter_mm: 1, length_mm: 2, quantity: 3 };
  const answers = {
    mapping: { quantity: 3 },
    dedupe: 'drop',
    length_unit: 'm',
    incomplete: 'include_rest',
  };
  const initialMapping = { ...detected, quantity: 3 };
  const unchanged = mappingPreviewRequest({
    sheetIndex: 1,
    sheetExplicit: true,
    mapping: initialMapping,
    initialMapping,
    unit: 'm',
    initialUnit: 'm',
    answers,
    grade: 'B500BWR',
  });
  assert.deepEqual(unchanged, {
    sheet_index: 1,
    mapping: answers.mapping,
    length_unit: 'm',
    dedupe: 'drop',
    incomplete: 'include_rest',
    default_grade: 'B500BWR',
  });

  const edited = mappingPreviewRequest({
    sheetIndex: 1,
    sheetExplicit: false,
    mapping: { ...initialMapping, diameter_mm: 2 },
    initialMapping,
    unit: 'm',
    initialUnit: 'mm',
    answers: { ...answers, length_unit: null },
    grade: '',
  });
  assert.equal(edited.sheet_index, undefined);
  assert.deepEqual(edited.mapping, { ...initialMapping, diameter_mm: 2 });
  assert.equal(edited.length_unit, 'm');
});

test('flagged rows expose their worksheet, source row, and a working view action', () => {
  const html = renderToStaticMarkup(React.createElement(SchedulePreview, {
    upload, preview, sheets, previewError: null, onChange: () => {}, mappingOpen: false,
  }));
  assert.match(html, /Annex/);
  assert.match(html, /row 3/);
  assert.match(html, /View source row/);
  assert.match(html, /aria-label="View source row 3 on Annex"/);
});

test('the attention banner exposes a flagged-row review action', () => {
  const flaggedPreview = {
    ...preview,
    notes: [{
      code: 'rows_need_attention',
      kind: 'rows',
      state: 'warn',
      title: '1 row needs attention',
      detail: 'One source row was excluded from the plan.',
      rows: 1,
    }],
  };
  const html = renderToStaticMarkup(React.createElement(SchedulePreview, {
    upload, preview: flaggedPreview, sheets, previewError: null, onChange: () => {}, mappingOpen: false,
  }));
  assert.match(html, /Inspect affected row/);
  assert.match(html, /View source row/);
});

test('skipped and unread blocks keep their worksheet in the Check screen', () => {
  const contextual = {
    ...preview,
    skipped: [{
      sheet: 'Annex', sheet_index: 1, source_row: 84, reason: 'summary',
      label: 'TOTAL', text: 'TOTAL 10', value: 10,
    }],
    tables_incomplete: [{
      sheet: 'Annex', sheet_index: 1, sheet_name: 'Annex', header_row: 90,
      missing: ['quantity'], inferred: [],
    }],
  };
  const html = renderToStaticMarkup(React.createElement(SchedulePreview, {
    upload, preview: contextual, sheets, previewError: null, onChange: () => {}, mappingOpen: false,
  }));
  assert.match(html, /Annex · row 84/);
  assert.match(html, /Annex · row 90/);
});

test('manual mapping is a labelled modal rather than a hidden inline panel', () => {
  const html = renderToStaticMarkup(React.createElement(SchedulePreview, {
    upload, preview, sheets, previewError: null, onChange: () => {}, mappingOpen: true,
  }));
  assert.match(html, /role="dialog"/);
  assert.match(html, /aria-modal="true"/);
  assert.match(html, /Manual column mapping/);
  assert.match(html, /Apply mapping/);
});

const longCutPreview = {
  ...preview,
  rows: [{
    ...preview.rows[0],
    bar_mark: 'QA-001',
    sheet_name: 'QA Exceptions',
    length_mm: 12600,
    quantity: 4,
    status: 'ok',
    problems: [],
  }],
  summary: {
    ...preview.summary,
    importable_rows: 1,
    flagged_rows: 0,
    pieces: 4,
    needs_attention: 0,
    by_diameter: [{ diameter_mm: 20, grade: '', rows: 1, pieces: 4, total_length_mm: 50400 }],
  },
};

test('stock guidance includes kerf and trim and recommends a purchasable length', () => {
  const guidance = stockLengthGuidance(longCutPreview, { kerf: 5, trim: 20 });
  assert.equal(guidance.requiredMm, 12625);
  assert.equal(guidance.recommendedMm, 13000);
  assert.equal(roundUpTo500(12625), 13000);
  assert.deepEqual(normaliseStockLengths([15000, 12000, 12000, 999]), [12000, 15000]);
});

test('comparison requests are temporary and selecting a length still uses the normal run request', () => {
  const comparison = optimisationRequest(upload, longCutPreview, { ...params, stockLengths: [12000, 15000] }, 12000, false);
  assert.equal(comparison.stock_len_mm, 12000);
  assert.equal(comparison.save_plan, false);
  const selected = optimisationRequest(upload, longCutPreview, { ...params, stockLengths: [12000, 15000] }, 15000, true);
  assert.equal(selected.stock_len_mm, 15000);
  assert.equal('save_plan' in selected, false);
});

test('edit comparisons retain saved import answers as well as the final update', () => {
  const request = optimisationRequest(upload, preview, params, 15000, false, {
    sheet_index: 1,
    mapping: { length_mm: 6 },
    default_grade: 'B500BWR',
    length_unit: null,
    dedupe: 'keep',
    incomplete: 'include_rest',
    accept_source_rows: [3, 7],
  });
  assert.equal(request.save_plan, false);
  assert.equal(request.sheet_index, 1);
  assert.equal(request.default_grade, 'B500BWR');
  assert.equal(request.length_unit, null);
  assert.deepEqual(request.accept_source_rows, [3, 7]);
  const wire = JSON.parse(JSON.stringify(request));
  assert.equal('length_unit' in wire, true, 'an explicit automatic-unit answer stays on the wire');
  assert.equal(wire.length_unit, null);
});

test('multiple steel lengths lead with a clear comparison action and visible basic cutting rules', () => {
  const html = renderToStaticMarkup(React.createElement(RunForm, {
    upload,
    preview: longCutPreview,
    engineReady: true,
    params: { ...DEFAULT_PARAMS, stockLengths: [12000, 15000] },
    onParamsChange: () => {},
    onPlan: () => {},
    onCancel: () => {},
  }));
  assert.match(html, /Which stock lengths should I compare/);
  assert.match(html, /Custom length/);
  assert.match(html, /One selected length is too short/);
  assert.match(html, /12 625 mm/);
  assert.match(html, /13 000 mm/);
  assert.match(html, /Compare 12 m/);
  assert.match(html, /Cutting rules/);
  assert.match(html, /kerf 5 mm/);
  assert.match(html, /trim 20 mm/);
  assert.match(html, /offcut 1000 mm/);
  assert.doesNotMatch(html, /Advanced cutting rules/);
});

test('one selected steel length creates a plan directly without a comparison screen', () => {
  const html = renderToStaticMarkup(React.createElement(RunForm, {
    upload,
    preview: longCutPreview,
    engineReady: true,
    params: { ...DEFAULT_PARAMS, stock: 15000, stockLengths: [15000] },
    onParamsChange: () => {},
    onPlan: () => {},
    onCancel: () => {},
  }));
  assert.match(html, /Which stock length should I use/);
  assert.match(html, /no comparison needed/);
  assert.match(html, /Create plan with 15 m/);
  assert.doesNotMatch(html, /Compare 1 length/);
  assert.doesNotMatch(html, /stock-comparison__table/);
});

test('stock comparison is a neutral table with equal actions for every length', () => {
  const plan = (barsNeeded, utilisation, waste, weight) => ({
    bars_needed: barsNeeded,
    utilisation_pct: utilisation,
    waste_pct: waste,
    stock_weight_kg: weight,
  });
  const html = renderToStaticMarkup(React.createElement(StockComparisonTable, {
    results: [
      { stock: 12000, status: 'ready', plan: plan(23, 94.6, 1.4, 303) },
      { stock: 15000, status: 'ready', plan: plan(19, 91.6, 4.0, 316) },
    ],
    lengths: [12000, 15000],
    guidance: { longest: null, requiredMm: 0, recommendedMm: 13000 },
    busy: false,
    saving: false,
    selectedStock: null,
    onUse: () => {},
    onAddLength: () => {},
  }));
  assert.match(html, /<table/);
  assert.match(html, /Bars needed/);
  assert.match(html, /Steel used/);
  assert.match(html, /Waste/);
  assert.match(html, /Steel weight/);
  assert.match(html, /Use 12 m · 23 bars/);
  assert.match(html, /Use 15 m · 19 bars/);
  assert.equal((html.match(/class="btn btn--ghost btn--sm"/g) ?? []).length, 2);
  assert.doesNotMatch(html, /btn--primary/);
  assert.doesNotMatch(html, /Fewest bars/);
});

test('a blocking import question is presented in a modal', () => {
  const note = {
    code: 'length_unit_ambiguous',
    kind: 'unit',
    state: 'check',
    title: 'Which length unit?',
    detail: 'The workbook contains an ambiguous length.',
    question: 'Choose the unit before planning.',
    suggested: 'mm',
    options: [{ value: 'mm', label: 'mm', sample: '12 000' }],
  };
  const html = renderToStaticMarkup(React.createElement(SchedulePreview, {
    upload,
    preview: {
      ...preview,
      notes: [note],
      summary: { ...preview.summary, open_question: note },
    },
    sheets,
    previewError: null,
    onChange: () => {},
    mappingOpen: false,
  }));
  assert.match(html, /role="dialog"/);
  assert.match(html, /Which length unit\?/);
  assert.match(html, /Choose the unit before planning/);
});

test('attention errors use an actionable modal with the catalogued detail', () => {
  const error = new ApiError('E1001', 'The upload was refused.', 'Choose an Excel or CSV schedule.', 'correlation-1');
  const html = renderToStaticMarkup(React.createElement(ErrorModal, {
    error,
    title: 'Schedule import needs attention',
    onClose: () => {},
  }));
  assert.match(html, /role="dialog"/);
  assert.match(html, /Schedule import needs attention/);
  assert.match(html, /Choose an Excel or CSV schedule/);
  assert.match(html, /E1001/);
});

test('edit mode labels the chosen result as an update, not a new plan', () => {
  const html = renderToStaticMarkup(React.createElement(RunForm, {
    upload,
    preview: longCutPreview,
    engineReady: true,
    params: { ...DEFAULT_PARAMS, stock: 15000, stockLengths: [15000] },
    onParamsChange: () => {},
    onPlan: () => {},
    onCancel: () => {},
    planId: 'plan-1',
  }));
  assert.match(html, /Editing project/);
  assert.match(html, /Update plan with 15 m/);
  assert.doesNotMatch(html, /Create plan with 15 m/);
});

test('the project editor uses PUT on the existing plan URL', async () => {
  const originalFetch = globalThis.fetch;
  let request;
  globalThis.fetch = async (input, init) => {
    request = { url: String(input), init };
    return new Response(JSON.stringify({ data: { plan: { id: 'plan-1' } } }), {
      status: 200,
      headers: { 'content-type': 'application/json' },
    });
  };
  try {
    await updateOptimisation('plan-1', optimisationRequest(
      upload,
      longCutPreview,
      { ...DEFAULT_PARAMS, stock: 15000, stockLengths: [15000] },
      15000,
      true,
    ));
    assert.equal(request.url, '/api/optimisations/plan-1');
    assert.equal(request.init.method, 'PUT');
    assert.equal(JSON.parse(request.init.body).stock_len_mm, 15000);
  } finally {
    globalThis.fetch = originalFetch;
  }
});

test('plan warnings live in a dedicated checks panel rather than full-width banners', () => {
  const plan = {
    id: 'plan-1', upload_id: 'upload-1', filename: 'BBS.xlsx',
    created_at: '2026-12-28T10:00:00Z', stock_len_mm: 12000,
    bars_needed: 0, pieces: 0, utilisation_pct: 0, waste_pct: 0,
    weight_kg: 0, reusable_offcut_mm: 0, scrap_mm: 0, stock_weight_kg: 0,
    answer: 'No bars planned', optimality: ['PROVEN_OPTIMAL'],
    verification: { calculation: 'checked', optimisation: 'proven', engineering_input: 'not_checked' },
    coverage: {
      rows: 0, flagged_rows: 0, blocks_unread: 1, tables: 1, pieces: 0,
      totals_agree: false,
      totals_expected: { label: 'Schedule total', value: 10, read: 5, source_row: 2 },
    },
    params: { trim_mm: 20, kerf_mm: 5 },
    preview: { rows: 0 },
    groups: [],
    totals: {
      bars_needed: 0, pieces: 0, useful_mm: 0, kerf_loss_mm: 0, trim_loss_mm: 0,
      reusable_offcut_mm: 0, reusable_offcuts: 0, scrap_mm: 0, total_consumption_mm: 1,
      utilisation_pct: 0, waste_pct: 0, weight_kg: 0, stock_weight_kg: 0,
    },
    fingerprint: 'abc123',
  };
  const html = renderToStaticMarkup(React.createElement(PlanView, { plan, onEdit: () => {} }));
  assert.match(html, /Plan checks/);
  assert.match(html, /Schedule is partially covered/);
  assert.match(html, /Sheet total does not match/);
  assert.match(html, /Edit project/);
  assert.doesNotMatch(html, /banner banner--warn/);

  const readOnlyHtml = renderToStaticMarkup(React.createElement(PlanView, {
    plan: { ...plan, source_available: false }, onEdit: () => {},
  }));
  assert.doesNotMatch(readOnlyHtml, /Edit project/);
  assert.match(readOnlyHtml, /View only/);
});

test('the dashboard keeps each saved plan and exposes open, edit, and draft actions', () => {
  const upload = {
    id: 'upload-1', filename: 'BBS.xlsx', bytes: 100, uploaded_at: '2026-12-28T10:00:00Z',
    sheet: { index: 0, name: 'Schedule' }, stats: { pieces: 104, total_length_mm: 261180 },
    copies: 1, copy_ids: ['upload-1'],
  };
  const draftUpload = {
    id: 'upload-2', filename: 'Draft.xlsx', bytes: 100, uploaded_at: '2026-12-27T10:00:00Z',
    stats: null, copies: 1, copy_ids: ['upload-2'],
  };
  const unavailableDraft = {
    ...draftUpload, id: 'upload-3', filename: 'Missing.xlsx', source_available: false,
    copy_ids: ['upload-3'],
  };
  const plan = {
    id: 'plan-1', upload_id: 'upload-1', filename: 'BBS.xlsx', created_at: '2026-12-28T10:00:00Z',
    stock_len_mm: 12000, bars_needed: 23, pieces: 104, utilisation_pct: 94.6,
    optimality: ['PROVEN_OPTIMAL'],
  };
  const secondPlan = { ...plan, id: 'plan-2', bars_needed: 19, utilisation_pct: 91.2 };
  const orphanedPlan = { ...plan, id: 'plan-3', upload_id: 'missing', filename: 'Old.xlsx' };
  const jobs = jobsFrom([upload, draftUpload, unavailableDraft], [plan, secondPlan, orphanedPlan]);
  assert.equal(jobs.filter((job) => job.plan).length, 3, 'multiple plans are not collapsed into one upload');
  assert.equal(jobs.find((job) => job.plan?.id === 'plan-3').sourceAvailable, false);
  assert.equal(jobs.find((job) => job.key === 'upload-upload-2').plan, null);
  assert.equal(jobs.find((job) => job.key === 'upload-upload-3').sourceAvailable, false);

  const html = renderToStaticMarkup(React.createElement(ProjectDashboard, {
    jobs, busy: null, loading: false, error: null,
    onOpen: () => {}, onEdit: () => {}, onNew: () => {}, onRetry: () => {},
  }));
  assert.match(html, /Your projects, in one place/);
  assert.match(html, /Open/);
  assert.match(html, /Edit/);
  assert.match(html, /Plan this/);
  assert.match(html, /The original schedule is no longer available/);
  assert.match(html, /Source unavailable/);
});

test('a copy cannot make an orphaned saved plan editable', () => {
  const copy = {
    id: 'copy-1', filename: 'Copy.xlsx', bytes: 100, uploaded_at: '2026-12-28T10:00:00Z',
    stats: { pieces: 1 }, copies: 1, copy_ids: ['original-1', 'copy-1'], source_available: true,
  };
  const plan = {
    id: 'plan-1', upload_id: 'original-1', filename: 'Original.xlsx', created_at: '2026-12-28T10:00:00Z',
    updated_at: '', source_available: true, bars_needed: 1, pieces: 1, utilisation_pct: 100,
  };
  const jobs = jobsFrom([copy], [plan]);
  assert.equal(jobs.length, 1);
  assert.equal(jobs[0].sourceAvailable, false, 'the original upload is absent');

  const original = { ...copy, id: 'original-1', filename: 'Original.xlsx', source_available: true };
  assert.equal(jobsFrom([original, copy], [plan])[0].sourceAvailable, true);
});
