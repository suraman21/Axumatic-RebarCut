# ADR-0014: Engine failures report what actually failed

**Status:** accepted
**Date:** 2026-12-28
**Affects:** `app/Process/ProcessException.php`, `app/Http/ApiResponse.php`, `app/Http/Json.php`, `app/Job/OptimisationService.php`, `docs/API.md` §4.4

## Context

Every error the browser sees comes from a catalogue matched to an exception type
(`ApiResponse::guard()`). The order of those `catch` blocks was:

```
ImportException → RequestException → RuntimeException → Throwable
```

`ProcessException extends RuntimeException`, so it fell into the **storage**
branch: a missing `PYTHON_BIN`, a disabled `proc_open` or a failed spawn was
reported as `E4001` — HTTP 507, "the workspace is out of space" — with a
correlation id and no detail. The person reading that screen goes and checks the
disk, which is not the problem, and the actual sentence ("The Python interpreter
is not configured. Set PYTHON_BIN in .env") never left the server.

The same shape of mistake sat inside `OptimisationService::solve()`. It mapped
timeouts to `E3003` and "no readable payload" to `E3004`, but it judged the exit
code only *after* failing to decode, so a real exit path of `optimizer/cli.py`
was misreported:

| What the engine did | Exit | What the user was told |
|---|---|---|
| Refused the job: a cut does not fit the chosen stock | `2` | `E3004` "the optimiser returned an unusable result. This has been logged." |
| Crashed / was OOM-killed | `4` / `137` | `E3004` — same, blaming the data |

Both are wrong in the same direction: they say *the data or the result is bad*
when the truth is *the engine could not do its job*. The first case in particular
is the operator's to fix — choose a longer bar — and the engine had already
written the sentence that says so.

## Decision

**The code names the failing layer, and the engine's own message survives.**

1. `ProcessException` carries a catalogue code (default `E3005`), not just a
   message.
2. `ApiResponse` catches `ProcessException` **before** the `RuntimeException`
   storage catch-all, in both `guard()` and `guardDownload()`, and returns the
   catalogue sentence with the exception message as `detail`.
3. `OptimisationService::solve()` decodes the payload **first**, then judges the
   exit code, so `{"ok": false, "error": "…"}` is never thrown away:

| Exit | Code | Why |
|---|---|---|
| our own deadline (`proc_terminate`) | `E3003` (504) | "took too long and was stopped" is literally true |
| `2` — job refused | `E3001` (422) with the engine's message | the operator can fix it by choosing longer stock |
| `4`, `137`, any unfinished child | `E3005` (503) with the exit code and stderr excerpt | the engine is unavailable; `E3004` would blame the data, `E3003` would lie about the cause |
| `0` with unreadable, truncated or non-object stdout | `E3004` (500) | the run finished but produced nothing trustworthy |

4. A truncated stream is never parsed. Half a cutting list looks plausible, which
   is worse than none.

## Consequences

* The three engine failures are now distinguishable by code alone: *you asked for
  something impossible* (`E3001`), *the server cannot run the engine* (`E3005`),
  *the engine ran and its answer is unusable* (`E3004`), *it ran too long*
  (`E3003`).
* The operator's fix is in the message: `PYTHON_BIN`, the exit code, or the
  engine's own sentence.
* `E3003`'s documented meaning is narrowed to *our* deadline. A signal kill from
  the hosting watchdog is `E3005`, because "took too long" would send the user to
  shrink a schedule that was never too big.
* Both failure paths are exercised with a fake runner replaying the real exit
  codes of `optimizer/cli.py`, and through `ApiResponse` for both the JSON and the
  download envelope.
* Still unverified in the sandbox: the actual `proc_open` boundary that produces
  these exit codes. The mapping is asserted; the syscalls are not.

## Alternatives rejected

* **One generic `E3000` for everything engine-related.** Simple, and useless: it
  erases the difference between "choose a 15 m bar" and "call your host".
* **Surface `stderr` to the browser.** It is a path-laden Python traceback. The
  catalogue sentence plus a short excerpt is the most a site engineer can act on;
  the full text goes to the log with the correlation id.
* **Retry a failed engine automatically.** A refused job will be refused again,
  and a crash loop on a two-vCPU box is worse than one honest 503 (ADR-0002).
