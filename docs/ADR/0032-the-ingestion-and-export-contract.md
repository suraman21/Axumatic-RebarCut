# 0032 — Align schedule ingestion with the workbook and PDF exports

**Date:** 2026-12-28 · **Status:** accepted · **Supersedes:** the format/export portions of [ADR-0007](0007-no-cad-dxf-in-mvp.md), [ADR-0009](0009-python-reads-the-workbook.md), [ADR-0011](0011-three-verification-levels.md), [ADR-0015](0015-the-printed-plan.md), [ADR-0017](0017-a-plan-names-what-the-schedule-did-not.md), [ADR-0022](0022-a-plan-says-what-it-covers.md) and [ADR-0025](0025-the-sheets-own-total-is-a-checksum.md)

## Context

The schedule importer and the export surface had drifted apart: documentation advertised legacy
Excel input while the main reporting deliverables were OOXML XLSX and PDF, and a
removed CSV cutting-list export still appeared in separate tooling and documentation. Keeping that
prototype also presented a second, conflicting CSV export surface.

The supported schedule formats are now deliberately explicit: `.xlsx` and `.xlsm` workbooks are
read as data only; `.csv` and delimited `.txt` schedules are accepted; legacy binary `.xls` and
`.tsv` are not accepted. The existing 10 MB, 20 000-row, 8-sheet and 40-column limits remain in
force. CSV remains an import format, not an export format.

## Decision

The main application accepts exactly `.xlsx`, `.xlsm`, `.csv` and `.txt` for schedule ingestion.
The picker, drop validation, stored-file allowlist and Python reader share that contract, and
unsupported extensions receive `E1001`. The main application exposes only the OOXML `.xlsx`
workbook, PDF and browser-print deliverables; the CSV export route, UI action, implementation and
tests are removed. The standalone `phone-tester/` prototype is removed rather than retained as a
separate historical tool with a conflicting export surface.

OOXML `.xlsx` is the interoperable workbook deliverable: it contains data, styles and drawing
parts, not macros, and it is neither legacy binary `.xls` nor macro-enabled `.xlsm`. Independent
readers verify workbook cells and package structure; visual rendering in Excel, LibreOffice and
Google Sheets remains a separate application-level verification.

## Consequences

**Positive:** one ingestion contract across browser validation, storage and parsing; no competing
CSV download implementation; XLSX, PDF and print remain available.

**Negative / accepted costs:** legacy `.xls` schedules must be converted to `.xlsx` before upload;
TXT must carry a delimited schedule despite having the same extension as other text files.

**Neutral:** historical ADR bodies stay unchanged as append-only decision records; only
supersession pointers were added. Current behavior is specified in `docs/API.md`,
`docs/SYSTEM-DESIGN.md` and `docs/TESTING.md`. Real macro execution is not part of XLSM ingestion.

## Alternatives considered

| Alternative | Why rejected |
|---|---|
| Accept legacy `.xls` as well | It would require another reader and blur the OOXML/data-only contract |
| Keep CSV as an export | It would add a second deliverable that loses workbook sheets, styling and drawings |
| Retain the standalone prototype | It would preserve the conflicting CSV export surface the user asked to remove |
| Treat `.xlsm` as macro execution | The reader uses cached cell values with `data_only=True`; no macros are executed |

## Evidence

`tests/e2e/import_formats.php` exercises the real PHP → Python reader: XLSX/XLSM parse the fixture
as 8 rows / 104 pieces, CSV/TXT parse as 2 / 28, and XLS/TSV return `E1001`. The PHP API tests cover
storage allowlisting and rejection; frontend tests cover picker/drop validation; the real export
routes were probed so `/export.csv` returns `E9000` while `/export.xlsx` and `/export.pdf` remain
registered. `tools/export_check.py`, pandas/Calamine and `tools/pdf_check.py` independently inspect
the generated deliverables without replacing visual application checks.
