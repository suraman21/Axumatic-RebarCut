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
