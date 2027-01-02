# Hosting evidence

Raw output from the hosting probe, one file per run. This is the evidence behind
the GO/NO-GO decision, so it is committed even though it is generated.

No agent-executed server evidence has been committed yet, so **0 of the 10
hosting gates have been measured** (`STATUS.md` §2). User-reported runtime results
are recorded in `STATUS.md`; they are not a substitute for raw probe output. The
code is built to survive a shared host; that is a design claim until a probe run
lands here.

## What goes in this directory

| File | What it is |
|---|---|
| `YYYY-MM-DD-<reason>.json` | The probe's full JSON payload, exactly as printed. e.g. `2026-12-30-initial-probe.json`, `2027-01-14-after-proc_open-enabled.json`. Never hand-edited; if a gate is re-tested after a hosting change, add a **new** file rather than editing the old one |
| `YYYY-MM-DD-decision.md` | One paragraph: the verdict (GO / conditional / NO-GO), the recommended interpreter path and measured worst-case solve time, any gate that failed and what the host said about it, and confirmation that the probe files were deleted from the server |

## Laravel target gate

Run the canonical target probe from the deployed application root on PHP 8.2+
with the locked Laravel 12 dependencies and save its unedited JSON output here:

```sh
php tools/target_check.php > YYYY-MM-DD-target-check.json
echo "exit=$?"
```

The former `tools/laravel13_check.php` command is only a deprecated compatibility
alias. The canonical probe's JSON covers PHP, configured extensions, and storage;
it does **not** by itself prove Apache routing,
Composer/vendor deployment, email delivery, or `proc_open`. Record those gates
separately using the procedure in [`../LARAVEL-UPGRADE.md`](../LARAVEL-UPGRADE.md).
Do not create a `PASS` evidence file without an actual target run.

## How to run the probe — two doors, no browser needed

`tools/hosting_check.php` runs either as a page or **from the account's shell**.
The shell is the better door: nothing is uploaded to `public_html`, no token is
involved, and the output is a file you can commit instead of a page you copy by
hand.

**A. From the deployed app — preferred, because it is the only door that can
evaluate G10 (the PHP→CLI→JSON contract).** In cPanel › Terminal, or over SSH:

```sh
cd ~/axumatic-rebarcut            # the app root, where tools/ lives
php tools/hosting_check.php --bench --long \
    --python="$(grep -E '^PYTHON_BIN=' .env | cut -d= -f2-)" > ~/probe.json
echo "exit=$?"
```

A readable table goes to **stderr**; `~/probe.json` is the JSON document, and
nothing else is written to stdout. Exit code 0 means no gate failed, 1 means at
least one did — so it is usable in a script.

**B. Probe only, before the app is deployed.** Put `hosting_check.php` and
`hosting_check.py` in one directory and run:

```sh
mkdir -p ~/rcprobe && cd ~/rcprobe      # both files here
php hosting_check.php --bench --long --python="$(command -v python3)" > probe.json
```

G10 reports `SKIP` here (it needs `optimizer/cli.py` beside the probe), so the
number of evaluated gates is 9, not 10. Every other gate is measured the same
way as in A.

**C. No Terminal on the plan.** Upload the two files under
`public_html/_diag/`, set `ACCESS_TOKEN`, open
`https://yourdomain/_diag/hosting_check.php?token=…&bench=1&long=1`, and copy the
block labelled **Raw JSON**.

Then, either way:

1. Commit the JSON here, unedited.
2. Write the one-paragraph decision note described above.
3. **Delete the probe from the server** (`rm -rf ~/rcprobe`, or the `_diag`
   folder). It discloses paths and limits, and it is not part of the app.

### What a shell run cannot settle

`G4`, `G5` and `G6` are read from the php.ini in force, and cPanel keeps a
**separate** php.ini for the CLI SAPI (cPanel › MultiPHP INI Editor writes the
web one). A shell run therefore marks those three gates `sapi_specific: true` in
the JSON and says so in their `detail`, rather than handing back a PASS the web
request will not honour. Confirm them with the page door, or read the values off
the MultiPHP INI Editor and note them in the decision paragraph.

## Why the agent cannot simply log in and run it

It has been offered an SSH key, and it would not help. The agent's sandbox has
outbound network access to exactly five hosts — `github.com`,
`codeload.github.com`, `api.github.com`, `registry.npmjs.org`, `pypi.org` — and
port 22 is reset even to those; `curl https://example.com` returns nothing while
`curl https://api.github.com` returns 200. Your cPanel host is not on that list,
so the only channel between the agent and a running server is **this
repository**: the probe writes a file, you commit it, and the agent reads it.
That is also why the evidence lives here rather than in a chat message.
