# ADR-0008: PHP parses the spreadsheet once; Python only solves

**Status:** superseded by [ADR-0009](0009-python-reads-the-workbook.md) (the reader moved to Python; PHP still owns validation, grouping and storage)
**Date:** 2026-12-28
**Affects:** `app/Spreadsheet/`, `optimizer/cli.py`, deployment footprint

## Context

Both PHPPresentation-side options exist: parse workbooks in PHP with
PhpSpreadsheet, or hand the file to Python and parse there (openpyxl/pandas). The
stack decision names PhpSpreadsheet for import/export, but it is worth recording
why the parsing does not move into the Python process that already runs.

## Decision

PHP validates, parses and normalises the workbook exactly once per upload, stores
the normalised rows in MariaDB, and passes the solver only grouped integer
demands. Python's responsibilities stop at optimisation: no spreadsheet parsing,
no database access, no file discovery beyond the job/result paths it is given.

## Consequences

**Positive:** one parser to test and fix (the import problem is the largest risk,
so it should not be duplicated); the solver process needs no spreadsheet
dependency, keeping the venv at ~267 MB; re-solving never re-parses, so a
mapping error is fixed once and every optimisation benefits; results can be
re-rendered years later without Python.

**Negative / accepted costs:** PHP holds the parsing memory cost (hence the
`memory_limit ≥ 256M` gate); the mapping logic must be tested in PHP rather than
in a more convenient Python data stack.

**Neutral:** the job contract becomes a clean numeric interface, which is why it
can be versioned and validated strictly.

## Alternatives considered

| Alternative | Why rejected |
|---|---|
| Python parses the workbook | Duplicate parser, larger venv (openpyxl/pandas), re-parse on every solve, and the solver process would need filesystem trust |
| Both parse, cross-check | Two sources of truth for imported lengths, violating I6's spirit |
| Parse in the browser | Untrusted environment, and the requirement says optimisation is server-side |

## Evidence

`docs/API.md` §4 (numeric-only job contract); `docs/SYSTEM-DESIGN.md` §4.1/§4.3;
venv size measured at 267 MB (`TECHNICAL-PROPOSAL.md` §5.1).
