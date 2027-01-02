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

const { optimisationRequest } = await server.ssrLoadModule('/components/RunForm.tsx');
const { mappingPreviewRequest } = await server.ssrLoadModule('/components/MappingForm.tsx');
const { SchedulePreview, SourceRowModal } = await server.ssrLoadModule('/components/SchedulePreview.tsx');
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

test('API writes use same-origin browser CSRF headers', async () => {
  const { previewSchedule } = await server.ssrLoadModule('/api/client.ts');
  const originalFetch = globalThis.fetch;
  const originalDocument = globalThis.document;
  let request;
  globalThis.document = { cookie: 'XSRF-TOKEN=encrypted%2Ftoken' };
  globalThis.fetch = async (path, init) => {
    request = { path, init };
    return new Response(JSON.stringify({ data: { preview: {}, upload: {} } }), {
      status: 200,
      headers: { 'content-type': 'application/json' },
    });
  };
  try {
    await previewSchedule('upload-1', {});
    assert.equal(request.path, '/api/uploads/upload-1/preview');
    assert.equal(request.init.credentials, 'same-origin');
    assert.equal(request.init.headers['X-XSRF-TOKEN'], 'encrypted/token');
    assert.equal(request.init.headers.authorization, undefined);
  } finally {
    globalThis.fetch = originalFetch;
    if (originalDocument === undefined) delete globalThis.document;
    else globalThis.document = originalDocument;
  }
});

test('the first unsafe API write bootstraps the anonymous XSRF session', async () => {
  const { previewSchedule } = await server.ssrLoadModule('/api/client.ts');
  const originalFetch = globalThis.fetch;
  const originalDocument = globalThis.document;
  const paths = [];
  let uploadRequest;
  globalThis.document = { cookie: '' };
  globalThis.fetch = async (path, init) => {
    paths.push(path);
    if (path === '/api/csrf') {
      globalThis.document.cookie = 'XSRF-TOKEN=encrypted%2Ftoken';
      return new Response(JSON.stringify({ data: { ready: true } }), {
        status: 200,
        headers: { 'content-type': 'application/json' },
      });
    }
    uploadRequest = { path, init };
    return new Response(JSON.stringify({ data: { preview: {}, upload: {} } }), {
      status: 200,
      headers: { 'content-type': 'application/json' },
    });
  };
  try {
    await previewSchedule('upload-1', {});
    assert.deepEqual(paths, ['/api/csrf', '/api/uploads/upload-1/preview']);
    assert.equal(uploadRequest.init.credentials, 'same-origin');
    assert.equal(uploadRequest.init.headers['X-XSRF-TOKEN'], 'encrypted/token');
  } finally {
    globalThis.fetch = originalFetch;
    if (originalDocument === undefined) delete globalThis.document;
    else globalThis.document = originalDocument;
  }
});
