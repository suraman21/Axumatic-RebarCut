# ADR-0002: On-demand Python CLI; no resident worker, queue or Cron

**Status:** accepted
**Date:** 2026-12-28
**Affects:** `app/Process/`, `optimizer/cli.py`, deployment

## Context

Shared cPanel hosting gives no root, no ability to install services, and no
reliable way to keep a daemon alive. CloudLinux LVE limits CPU, memory and
process count per account. A resident worker or Passenger app would add a
process to supervise, a port to protect, and a failure mode the operator cannot
diagnose without shell access.

Measured solve times are 0.1–3 s for realistic schedules, and under 3 s for
10,000 pieces in one group.

## Decision

We will run the optimiser as a request-scoped subprocess: PHP validates and
parses the workbook once, writes a job JSON, starts the Python CLI with
`proc_open` (argv array, no shell), waits for the result file with a 60 s
deadline, validates it, stores it, and the process exits. No worker, no Flask,
no Passenger application, no Cron, no listening port.

## Consequences

**Positive:** nothing runs between requests; no supervision, no port, no
stranded state; failures are visible in the request that caused them; the
simplest deployable shape on shared hosting.

**Negative / accepted costs:** the solve must fit inside the request timeout; two
concurrent users contend for one lock; no retry-after-crash beyond the user
retrying. If a future schedule cannot fit, queued processing becomes necessary
— deliberately deferred, not designed now.

**Neutral:** `proc_open` must be available. That is gate G1 in the hosting test;
if it fails, the escalation ladder in `TECHNICAL-PROPOSAL.md` §7.4 applies and
this ADR is superseded by a new one.

## Alternatives considered

| Alternative | Why rejected |
|---|---|
| Cron + queue table | Adds a moving part that cannot be observed from the browser; unnecessary at 0.1–3 s per solve |
| Flask/FastAPI + Passenger | A permanent server to keep alive and secure; violates "avoid unnecessary infrastructure" |
| Long-polling background PHP process | Same as a worker with worse reliability |
| Client-side WebAssembly solver | Makes the user's machine do optimisation, explicitly rejected by the product owner |

## Evidence

`TECHNICAL-PROPOSAL.md` §3, §6; `docs/BENCHMARKS.md`; `tools/hosting_check.php`
gates G1, G8, G9.
