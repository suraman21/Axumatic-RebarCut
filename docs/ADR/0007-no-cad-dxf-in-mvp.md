# ADR-0007: No CAD/DXF input or output in the MVP

**Status:** accepted — ingestion scope superseded in part by [ADR-0032](0032-the-ingestion-and-export-contract.md)
**Date:** 2026-12-28
**Affects:** scope, import module, exports

## Context

Detailing tools (Tekla, Revit) can export bar data, and CAD integration is
technically interesting. But the product owner's users work from Excel-based Bar
Bending Schedules, and the confirmed requirement is Excel/CSV in, Excel/PDF out.
CAD support would add a parser, a coordinate model, and a mapping problem far
larger than the BBS importer.

## Decision

The MVP accepts `.xlsx`, `.xls` and `.csv` only, and exports Excel and PDF. No
DXF/DWG parsing, no CAD-style drawings. BVBS (a bar-data exchange format) is V2.

## Consequences

**Positive:** scope stays on the import problem that actually blocks users; no
geometry engine; the exporter renders what a fabricator reads on paper.

**Negative / accepted costs:** users with model-based workflows must export a
BBS first; that is the documented workflow in P4-07.

**Neutral:** the schema stores no geometry, so adding a geometry source later
would be an additive change, not a rewrite.

## Alternatives considered

| Alternative | Why rejected |
|---|---|
| DXF import in MVP | Large scope, no confirmed user demand, competing importer risk |
| Drawing export (SVG cutting sheets) | Pattern diagrams in the report already serve the need |
| BVBS now | Deferred to V2 by decision; format handling is additive |

## Evidence

`TECHNICAL-PROPOSAL.md` §2 (confirmed input scope); `docs/TASKS.md` V2-01.
