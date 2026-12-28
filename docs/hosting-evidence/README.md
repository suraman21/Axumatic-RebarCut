# Hosting evidence

Raw output from the Phase 0 probe, one file per run. This is the evidence behind
the GO/NO-GO decision, so it is committed even though it is generated.

Naming: `YYYY-MM-DD-<reason>.json` — e.g. `2026-12-30-initial-probe.json`,
`2027-01-14-after-proc_open-enabled.json`.

Each file must contain the probe's full JSON payload (the PHP page prints it at
the bottom, "Raw JSON"), and nothing hand-edited. If a gate was re-tested after a
hosting change, add a **new** file rather than editing the old one.

Also record, in the same directory, a one-paragraph note
(`YYYY-MM-DD-decision.md`) with:

* the verdict (GO / conditional / NO-GO),
* the recommended interpreter path and measured worst-case solve time,
* any gate that failed and what the host said about it,
* a reminder that the probe files were deleted from the server afterwards.

**After the probe runs, delete `tools/hosting_check.php` and
`tools/hosting_check.py` from the server.** They disclose paths and limits, and
they are not part of the application.
