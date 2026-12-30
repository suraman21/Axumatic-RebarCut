# Axumatic phone BBS tester

A standalone, mobile-friendly preview for testing the project's Python BBS
reader and cutting-stock solver from a phone. It is **not** the production
React/PHP application and does not replace the hosting spike in
`docs/RESEARCH_AND_ANALYSIS.md`.

## Use

1. Open the live preview labelled **BBS Phone Tester**.
2. Download a BBS file from the Google Drive folder linked on the page.
3. Choose the file, review the detected columns and warnings, set the stock
   settings, and run the optimiser.
4. Download the cut list as CSV or the complete result as JSON.

The page uses relative `/api/...` URLs and listens on `0.0.0.0`; it does not make
browser calls to localhost or another service.

## Run locally

```bash
python3 -m venv .venv
. .venv/bin/activate
pip install -r phone-tester/requirements.txt
python3 phone-tester/server.py --host 0.0.0.0 --port 8000
```

Uploads are stored under the system temporary directory, not in Git. The
in-memory session is cleared when the server restarts, so upload again after a
restart.

## Hosted Vercel version

`vercel/` is a separate FastAPI deployment. Its root `app.py` serves the mobile
page and `/api/index`; the browser keeps the selected file and sends it again
with the solve request because serverless instances do not guarantee shared
memory. CSV and JSON downloads are generated in the browser after a hosted solve.
The Vercel project uses the native Python preset and the dependencies in
`vercel/requirements.txt`.

## Engine source

`optimizer/bbs.py` and `optimizer/solver.py` are copies of the project's Python
parser and solver from `origin/main`, included so this preview is self-contained.
The generated files in `bbs-test-data/files/` are test inputs, not part of this
server. They should be tested by the user from the phone preview, not run as part
of the preview's health check.

## Solver and export contract

The default request settings match the PC request contract: 12,000 mm stock,
5 mm kerf, 20 mm total trim per bar, and a 1,000 mm reusable-offcut threshold.
Kerf is charged for every piece; trim is charged once per bar. Request ranges are
validated by the API. The mathematical result validator intentionally accepts
other feasible custom settings when called directly.

Both optimizer and heuristic modes run through `optimizer/validation.py`.
Validation rebuilds demand, bar geometry, offcut classification, waste totals,
and nominal masses from the bar list. Supplied volume, dual, and exact-DP proofs
are checked by the separate `optimizer/proofcheck.py` implementation. A malformed
or unverifiable proof makes the result non-exportable; an LP value alone is not
an optimality certificate.

A checked export is not an engineering approval. The payload and CSV carry
`calculation: checked`, an optimisation state (`proven`, `best_found`, or
`feasible`), and `engineering_input: not_checked`. `BEST_FOUND` and `FEASIBLE`
plans retain their gap and are labelled for review. Nominal masses use the PC
summary convention `d²/162 kg/m`; piece mass and bought-bar mass are shown
separately. The generated BBS test files also contain source-spreadsheet unit
weight formulas using `d²/162.2 kg/m`; that is input metadata, not the PC
`PlanSummary`/`ResultValidator` mass convention. The cut-list CSV deliberately
has no mass column, so the two formulas are not mixed in an export. The local
CSV/JSON endpoints revalidate immediately before download, and the hosted
browser disables downloads for a result without a checked, exportable
validation envelope.

## Tests

With the dependencies installed:

```bash
PYTHONPATH=phone-tester python3 -m unittest discover -s phone-tester/tests -v
```

The tests cover exact small-instance solving, accounting, zero remainders,
independent proof verification, request defaults, CSV status labels, and
download guards. Tamper regressions include float-for-integer fields, NaN and
infinity, out-of-tolerance percentages, malformed labels, and false-like engine
envelopes. They do not claim that the
standalone phone harness is the production React/PHP application.
