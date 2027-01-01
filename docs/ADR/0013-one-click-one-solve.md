# ADR-0013: One click, one solve — a per-schedule lock and a repeat-request window

> **Validation note:** [ADR-0038](0038-pc-independent-hosted-targets.md)
> removes the local-PC prerequisite. Run the remaining real concurrency check
> on an available target; it is not a Windows-PC gate.

**Status:** accepted
**Date:** 2026-12-28
**Affects:** `app/Storage/FileStore.php`, `app/Http/SchedulesApi.php`, `app/Http/Json.php`, `tests/php/SchedulesApiTest.php`, `tests/php/ApiRequestTest.php`

## Context

A solve costs a Python process, up to 30 s of CPU and up to a minute of the
visitor's patience. Nothing in the product prevented either of these:

1. **The double click.** `POST /api/optimisations` is a POST that starts work, and
   a person who does not see a response within a second or two clicks again. Two
   engines then solve the same schedule on a two-vCPU server, both finish, and the
   history holds two identical plans — one of which the user will delete by hand.
2. **The browser retry.** Same problem from the other side: a slow response, a
   reload, a retried request from a flaky connection.

There is no queue and no worker by design ([ADR-0002](0002-on-demand-cli-no-resident-worker.md)),
so there is nothing upstream to absorb or de-duplicate the second request. The
storage layer is filesystem JSON — PDO may not be configured at all
(`docs/STATUS.md` §4), so a database-based lock cannot be the only mechanism.

The backlog already named the answer (P2-05): *second concurrent request gets
`429` with `retry_after_s`; identical params within 10 minutes return the previous
result.*

## Decision

**A request is identified by what it asks for, not by when it was sent; and one
schedule is solved by one process at a time.**

1. **Canonical request key.** `SchedulesApi::requestKey()` builds a string from
   everything that can change the answer — `upload_id`, `sheet_index`, `mapping`
   (keys sorted), `default_grade`, `length_unit`, stock, kerf, trim, minimum
   reusable offcut, and `accept_source_rows` (sorted) — and hashes it with SHA-256.
   Built from the request only, never from the result, so it exists *before* the
   engine runs. `upload_id` is part of it, so two different workbooks can never
   collide.
2. **Repeat window.** `FileStore::findPlanByRequest()` looks for a stored plan with
   the same key (`request` field on the plan record) whose `created_ms` is within
   **10 minutes**. If found, that plan is returned with `reused: true` and the
   engine is not started. A different question — 6 m instead of 12 m — hashes
   differently and does solve.
3. **Lock.** `FileStore::acquireLock('solve:' . $uploadId)` creates
   `storage/locks/<sha256(key)>.lock` with `fopen(…, 'x')`, which is atomic on
   every filesystem shared hosting actually uses. A second caller that fails to
   create it gets **`E3002` → HTTP 429** instead of starting a second engine. The
   lock is released in a `finally`, so a failed or timed-out run cannot wedge a
   schedule.
4. **Crash safety.** A lock file older than 120 s is treated as abandoned (the PHP
   process died mid-solve) and is stolen. A lock nobody can remove would take a
   schedule out of service until someone logged in with SSH — far worse than a
   theoretical double solve.
5. **`retry_after_s`.** `Json::error()` adds `"retry_after_s": 15` to every
   `E3002`, in one place, so no caller can produce a 429 without a wait hint.
6. **The key never reaches a path.** Only `hash('sha256', $key)` is used as a file
   name, so user input cannot escape `storage/locks/`.

## Consequences

* A second click costs nothing: one engine run, one stored plan, the same plan id
  returned twice. The response says which it was (`reused: true|false`) so a
  client could label it without guessing.
* Two *different* schedules can still solve at once. Deliberate: this is a small
  single-tenant installation, and blocking one upload behind another would be a
  worse failure than two 10 s solves on a quiet box. The 429 is per schedule.
* The lock is a file, not a row, so the feature does not depend on PDO being
  configured — the same reason plans are JSON today.
* The 10-minute window is a repeat filter, not a cache: once it lapses, the same
  request solves again and stores a new plan. Old plans are never re-used across
  an edit, because editing a schedule produces a new `upload_id`.
* Two spellings of the same request — `kerf_mm` omitted (default 5) versus
  `kerf_mm: 5` — hash differently and so solve twice. That produces a duplicate
  plan, never a wrong one; normalising the key against `JobRequest`'s defaults
  would cost more plumbing than the duplicate is worth.
* Tested without a real concurrency race (the sandbox has no fork): the lock is
  asserted by taking it in the test, then calling `optimise()` and expecting
  `E3002`, and by releasing it and expecting success. The remaining gap — two real
  concurrent HTTP requests — needs the user's PC.

## Alternatives rejected

* **A full result cache** keyed by request, forever. Two problems: an edited
  workbook keeps the same `upload_id`? No — but a *re-uploaded* file does not, so
  the cache would mostly miss; and a cache hides a code change from the user, who
  would then be looking at a plan produced by last week's solver.
* **`flock()` on a lock file.** Works, but `flock` is advisory and released by the
  OS on process death, which sounds better than a stale file — except that it is
  unavailable on some network filesystems and gives no timestamp to explain
  *why* a request was refused. `O_EXCL` + a timestamp is easier to reason about and
  to show in a support conversation.
* **A MariaDB lock row.** The TTL lock table already exists in the schema, but the
  optimise path must work when PDO is absent (`docs/STATUS.md` §4). A lock that
  disappears with the storage driver is not a lock.
* **Letting the second click queue.** There is no queue by design (ADR-0002);
  adding one to fix a double click would be a much larger decision than the
  problem.
