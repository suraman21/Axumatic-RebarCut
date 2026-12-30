import assert from 'node:assert/strict';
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
const { SchedulePreview } = await server.ssrLoadModule('/components/SchedulePreview.tsx');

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

test('flagged rows expose their worksheet, source row, and a working view action', () => {
  const html = renderToStaticMarkup(React.createElement(SchedulePreview, {
    upload, preview, sheets, previewError: null, onChange: () => {}, mappingOpen: false,
  }));
  assert.match(html, /Annex/);
  assert.match(html, /row 3/);
  assert.match(html, /View source row/);
  assert.match(html, /aria-label="View source row 3 on Annex"/);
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
