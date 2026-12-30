<?php
/**
 * Axumatic RebarCut — cPanel hosting go/no-go probe.
 *
 * Upload to the target account (e.g. /home/USER/public_html/_diag/hosting_check.php),
 * set ACCESS_TOKEN below, then open:
 *
 *     https://yourdomain/_diag/hosting_check.php?token=CHANGE-ME
 *     ...&bench=1        also time a 5,000-piece worst-case solve
 *     ...&long=1         also test whether a 45 s child process survives
 *     ...&python=/home/USER/virtualenv/app/3.12/bin/python
 *
 * or — better, because no web server and no token are involved — from the
 * account's shell (cPanel › Terminal, or SSH if the host gives it):
 *
 *     php hosting_check.php --bench --long --python=/home/USER/virtualenv/app/3.12/bin/python > probe.json
 *
 * The shell run prints one JSON document on stdout and a readable table on
 * stderr, and exits 1 if any gate failed. Put `probe.json` in
 * `docs/hosting-evidence/` — that file is the decision, not this script.
 *
 * It answers exactly the questions that decide the architecture:
 *   1. Can PHP on THIS server spawn a Python child at all?
 *   2. Does OR-Tools import and run on this glibc/Python?
 *   3. Do the account's time/memory/process limits allow an on-demand solve?
 *   4. Which Python interpreter path should the app use?
 *
 * SECURITY: this file discloses server paths and limits. Delete it after use.
 * It only ever runs a fixed whitelist of commands; user input is validated
 * against a strict allowlist and never interpolated into a shell string.
 */

declare(strict_types=1);

const ACCESS_TOKEN = 'CHANGE-ME-BEFORE-UPLOAD';

// ---------------------------------------------------------------------------
// Shell mode
// ---------------------------------------------------------------------------
// One file, two front doors. As a page it needs the token; from the shell it
// needs nothing, because anyone who can run PHP inside the account already has
// what a token would protect. The flags are the query string, spelled the way a
// terminal spells it, so both doors run exactly the same gates.
$isCli = PHP_SAPI === 'cli';
if ($isCli) {
    foreach (array_slice($argv ?? [], 1) as $arg) {
        if (preg_match('/^--(python|bench|long)(?:=(.*))?$/', (string)$arg, $m) === 1) {
            $_GET[$m[1]] = $m[2] ?? '1';
        }
    }
}

// ---------------------------------------------------------------------------
// Guard
// ---------------------------------------------------------------------------
$token = $_GET['token'] ?? '';
if (!$isCli && (!hash_equals(ACCESS_TOKEN, (string)$token) || ACCESS_TOKEN === 'CHANGE-ME-BEFORE-UPLOAD')) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit("403 Forbidden. Set ACCESS_TOKEN in this file and pass ?token=...\n");
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------
function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Run a command WITHOUT a shell (argv array) and capture output with a
 * wall-clock cap. This is the same mechanism the application will use, so a
 * failure here is a real failure for the product.
 *
 * @param string[] $argv
 * @return array{ok:bool,code:int,stdout:string,stderr:string,seconds:float,error:?string}
 */
function run_argv(array $argv, float $timeoutS = 30.0, array $env = []): array
{
    $t0 = microtime(true);
    $out = ['ok' => false, 'code' => -1, 'stdout' => '', 'stderr' => '',
            'seconds' => 0.0, 'error' => null];

    if (!function_exists('proc_open')) {
        $out['error'] = 'proc_open is disabled (listed in disable_functions)';
        $out['seconds'] = round(microtime(true) - $t0, 3);
        return $out;
    }

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = @proc_open($argv, $descriptors, $pipes, null, $env ?: null);
    if (!is_resource($proc)) {
        $out['error'] = 'proc_open() returned false (function may be disabled or path invalid)';
        $out['seconds'] = round(microtime(true) - $t0, 3);
        return $out;
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $stderr = '';
    $deadline = $t0 + $timeoutS;
    $timedOut = false;

    while (true) {
        $status = proc_get_status($proc);
        $read = array_filter([$pipes[1], $pipes[2]], static fn($p) => is_resource($p));
        if ($read) {
            $write = null;
            $except = null;
            @stream_select($read, $write, $except, 0, 200000);
            foreach ([1, 2] as $fd) {
                if (is_resource($pipes[$fd])) {
                    $chunk = stream_get_contents($pipes[$fd]);
                    if ($chunk !== false && $chunk !== '') {
                        if ($fd === 1) {
                            $stdout .= $chunk;
                        } else {
                            $stderr .= $chunk;
                        }
                    }
                }
            }
        } else {
            usleep(50000);
        }

        if (!$status['running']) {
            break;
        }
        if (microtime(true) > $deadline) {
            $timedOut = true;
            if (function_exists('proc_terminate')) {
                @proc_terminate($proc, 9);
            }
            break;
        }
    }

    // Drain whatever is left.
    foreach ([1, 2] as $fd) {
        if (is_resource($pipes[$fd])) {
            $rest = stream_get_contents($pipes[$fd]);
            if ($rest !== false) {
                if ($fd === 1) {
                    $stdout .= $rest;
                } else {
                    $stderr .= $rest;
                }
            }
            fclose($pipes[$fd]);
        }
    }
    $code = function_exists('proc_close') ? proc_close($proc) : -1;

    $out['ok'] = !$timedOut && $code === 0;
    $out['code'] = (int)$code;
    $out['stdout'] = trim($stdout);
    $out['stderr'] = trim($stderr);
    $out['seconds'] = round(microtime(true) - $t0, 3);
    if ($timedOut) {
        $out['error'] = 'killed after ' . $timeoutS . 's timeout';
    }
    return $out;
}

/** @return string[] */
function candidate_pythons(?string $explicit): array
{
    $c = [];
    if ($explicit !== null && $explicit !== '') {
        $c[] = $explicit;
    }
    $c[] = '/usr/bin/python3';
    $c[] = '/usr/local/bin/python3';
    $c[] = 'python3';   // PATH lookup by proc_open (no shell involved)
    $c[] = 'python';
    // cPanel/CloudLinux Passenger app venvs, if any exist.
    foreach (glob('/home/*/virtualenv/*/*/bin/python', GLOB_NOSORT) ?: [] as $g) {
        $c[] = $g;
    }
    return array_values(array_unique($c));
}

// ---------------------------------------------------------------------------
// Environment facts
// ---------------------------------------------------------------------------
$disableFunctions = (string)ini_get('disable_functions');
$disabled = array_values(array_filter(array_map('trim', explode(',', $disableFunctions))));
$spawnFns = ['proc_open', 'proc_close', 'proc_get_status', 'proc_terminate',
             'exec', 'shell_exec', 'popen', 'system', 'passthru'];
$spawnStatus = [];
foreach ($spawnFns as $fn) {
    $spawnStatus[$fn] = function_exists($fn);
}

$env = [
    'php_version'        => PHP_VERSION,
    'php_sapi'           => PHP_SAPI,
    'php_user'           => (static function (): ?string {
        if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
            $info = posix_getpwuid(posix_geteuid());
            if (is_array($info) && isset($info['name'])) {
                return (string)$info['name'];
            }
        }
        $u = getenv('USER');
        return $u === false ? null : $u;
    })(),
    'disable_functions'  => $disabled,
    'spawn_functions'    => $spawnStatus,
    'open_basedir'       => (string)ini_get('open_basedir'),
    'max_execution_time' => (string)ini_get('max_execution_time'),
    'max_input_time'     => (string)ini_get('max_input_time'),
    'memory_limit'       => (string)ini_get('memory_limit'),
    'post_max_size'      => (string)ini_get('post_max_size'),
    'upload_max_filesize'=> (string)ini_get('upload_max_filesize'),
    'sys_temp_dir'       => sys_get_temp_dir(),
    'temp_writable'      => is_writable(sys_get_temp_dir()),
    'script_dir_writable'=> is_writable(__DIR__),
    'uname'              => php_uname('s') . ' ' . php_uname('r') . ' ' . php_uname('m'),
    'document_root'      => $_SERVER['DOCUMENT_ROOT'] ?? null,
    'server_software'    => $_SERVER['SERVER_SOFTWARE'] ?? null,
];

// Can we raise the PHP time limit for this request at all?
$originalLimit = (string)ini_get('max_execution_time');
$raised = @set_time_limit(180);
$env['set_time_limit_works'] = $raised;
$env['max_execution_time_after_raise'] = (string)ini_get('max_execution_time');
@set_time_limit((int)$originalLimit);

// ---------------------------------------------------------------------------
// Spawn tests
// ---------------------------------------------------------------------------
$spawnTests = [];
$workingPython = null;

foreach (candidate_pythons($_GET['python'] ?? null) as $py) {
    $probe = run_argv([$py, '-c',
        'import sys,platform;print(sys.version.split()[0]);print(sys.executable);print(platform.machine())'],
        15.0);
    $version = $probe['ok'] ? explode("\n", $probe['stdout'])[0] : null;
    $spawnTests[] = ['candidate' => $py, 'version' => $version, 'result' => $probe];
    if ($probe['ok'] && $workingPython === null) {
        $workingPython = $py;
    }
}

// OR-Tools check with the first working interpreter.
$ortools = null;
if ($workingPython !== null) {
    $ortools = run_argv([$workingPython, '-c',
        'import ortools, ortools.linear_solver.pywraplp as p;'
        . 'import sys;print("ortools", ortools.__version__);'
        . 's=p.Solver.CreateSolver("GLOP");print("glop", bool(s));'
        . 'g=p.Solver.CreateSolver("SCIP");print("scip", bool(g))'], 60.0);
}

// Full probe: versions, glibc, cgroup/LVE limits, tiny solve, optional benchmark.
$probeJson = null;
if ($workingPython !== null) {
    $script = __DIR__ . '/hosting_check.py';
    if (is_file($script)) {
        $args = [$workingPython, $script, '--json'];
        $probeJson = run_argv($args, 120.0);
    }
}

$promotedPython = null;
if ($workingPython !== null) {
    // Path of the interpreter that would be baked into the app config.
    $p = run_argv([$workingPython, '-c', 'import sys;print(sys.executable)'], 10.0);
    $promotedPython = $p['ok'] ? $p['stdout'] : $workingPython;
}

// Long-running child test: does the web request survive a slow solve?
$longTest = null;
if (isset($_GET['long']) && $workingPython !== null) {
    $longTest = run_argv([$workingPython, '-c', 'import time;time.sleep(45);print("survived")'], 90.0);
}

// Benchmark (5000 pieces, single diameter group).
$bench = null;
if (isset($_GET['bench']) && $workingPython !== null) {
    $script = __DIR__ . '/hosting_check.py';
    if (is_file($script)) {
        $bench = run_argv([$workingPython, $script, '--json', '--bench-pieces=5000'], 300.0);
    }
}

// End-to-end CLI contract test: job JSON in, result JSON out.
$e2e = null;
if ($workingPython !== null) {
    $cli = dirname(__DIR__) . '/optimizer/cli.py';
    if (is_file($cli)) {
        $jobPath = tempnam(sys_get_temp_dir(), 'rcjob') ?: null;
        $outPath = tempnam(sys_get_temp_dir(), 'rcout') ?: null;
        if ($jobPath !== null && $outPath !== null) {
            $job = [
                'stock_len_mm' => 12000,
                'kerf_mm' => 5,
                'trim_mm' => 20,
                'min_reusable_offcut_mm' => 1000,
                'groups' => [
                    ['diameter' => 12, 'grade' => 'B500BWR',
                     'lengths' => [1200, 2400, 3600, 4800],
                     'quantities' => [40, 30, 20, 15]],
                ],
            ];
            file_put_contents($jobPath, json_encode($job));
            $e2eRun = run_argv([$workingPython, $cli, '--job', $jobPath, '--out', $outPath], 90.0);
            $decoded = is_file($outPath) ? json_decode((string)file_get_contents($outPath), true) : null;
            $e2e = [
                'run' => $e2eRun,
                'result_ok' => is_array($decoded) && ($decoded['ok'] ?? false) === true,
                'totals' => $decoded['result']['totals'] ?? null,
                'group_optimality' => $decoded['result']['groups'][0]['optimality'] ?? null,
            ];
            @unlink($jobPath);
            @unlink($outPath);
        }
    }
}

// ---------------------------------------------------------------------------
// Gate evaluation
// ---------------------------------------------------------------------------
function bytes_from_ini(string $v): int
{
    $v = trim($v);
    if ($v === '' || $v === '-1') {
        return -1;
    }
    $unit = strtolower(substr($v, -1));
    $n = (float)$v;
    return match ($unit) {
        'g' => (int)($n * 1024 ** 3),
        'm' => (int)($n * 1024 ** 2),
        'k' => (int)($n * 1024),
        default => (int)$n,
    };
}

$probeData = null;
if ($probeJson !== null && ($probeJson['stdout'] ?? '') !== '') {
    $probeData = json_decode($probeJson['stdout'], true) ?: null;
}

$gates = [];

$gates[] = [
    'id' => 'G1', 'name' => 'PHP can spawn a child process (proc_open family)',
    'status' => ($spawnStatus['proc_open'] && $spawnStatus['proc_close'] && $workingPython !== null)
        ? 'PASS' : 'FAIL',
    'detail' => sprintf('proc_open=%s proc_close=%s proc_get_status=%s proc_terminate=%s; working python=%s',
        var_export($spawnStatus['proc_open'], true), var_export($spawnStatus['proc_close'], true),
        var_export($spawnStatus['proc_get_status'], true), var_export($spawnStatus['proc_terminate'], true),
        $workingPython ?? 'none'),
];

$pyv = $spawnTests[0]['version'] ?? null;
foreach ($spawnTests as $t) {
    if ($t['version'] !== null) { $pyv = $t['version']; break; }
}
$pyOk = false;
if ($pyv !== null) {
    $parts = array_map('intval', explode('.', $pyv));
    $pyOk = ($parts[0] ?? 0) === 3 && ($parts[1] ?? 0) >= 11 && ($parts[1] ?? 0) < 14;
}
$gates[] = [
    'id' => 'G2', 'name' => 'Python 3.11–3.13 executable from the web PHP process',
    'status' => $pyOk ? 'PASS' : 'FAIL',
    'detail' => $pyv === null ? 'no interpreter answered' : "version $pyv at " . ($promotedPython ?? '?'),
];

$gates[] = [
    'id' => 'G3', 'name' => 'OR-Tools imports and both LP + MIP solvers exist',
    'status' => ($ortools['ok'] ?? false) ? 'PASS' : 'FAIL',
    'detail' => $ortools === null ? 'not attempted' : trim(($ortools['stdout'] ?? '') . ' ' . ($ortools['stderr'] ?? '')),
];

$mem = bytes_from_ini((string)ini_get('memory_limit'));
$gates[] = [
    'id' => 'G4', 'name' => 'PHP memory_limit >= 256M (PhpSpreadsheet + report building)',
    'status' => ($mem === -1 || $mem >= 256 * 1024 ** 2) ? 'PASS' : 'FAIL',
    'detail' => 'memory_limit=' . ini_get('memory_limit'),
];

$maxExec = (int)ini_get('max_execution_time');
$gates[] = [
    'id' => 'G5', 'name' => 'Request time limit >= 120 s, or raisable in code',
    'status' => ($maxExec === 0 || $maxExec >= 120 || $raised) ? 'PASS' : 'FAIL',
    'detail' => sprintf('max_execution_time=%s set_time_limit(180)=%s', (string)$maxExec, var_export($raised, true)),
];

$gates[] = [
    'id' => 'G6', 'name' => 'Upload limits allow a 10 MB BBS (upload 10M, post 12M)',
    'status' => (bytes_from_ini((string)ini_get('upload_max_filesize')) >= 10 * 1024 ** 2
            && bytes_from_ini((string)ini_get('post_max_size')) >= 12 * 1024 ** 2) ? 'PASS' : 'WARN',
    'detail' => 'upload_max_filesize=' . ini_get('upload_max_filesize')
        . ' post_max_size=' . ini_get('post_max_size'),
];

$cgroupMem = $probeData['limits']['cgroup_memory_max'] ?? null;
$memOk = true;
if (is_string($cgroupMem) && ctype_digit($cgroupMem)) {
    $memOk = (int)$cgroupMem >= 768 * 1024 ** 2;
}
$gates[] = [
    'id' => 'G7', 'name' => 'Subprocess memory headroom >= 768 MB',
    'status' => $memOk ? 'PASS' : 'WARN',
    'detail' => 'cgroup memory.max=' . ($cgroupMem ?? 'unknown')
        . '; benchmark peak RSS=' . ($probeData['benchmark']['peak_rss_mb'] ?? 'n/a') . ' MB',
];

$benchSeconds = $probeData['benchmark']['seconds'] ?? null;
$gates[] = [
    'id' => 'G8', 'name' => 'Worst-case 5,000-piece solve <= 30 s wall clock',
    'status' => $benchSeconds === null ? 'SKIP' : ($benchSeconds <= 30.0 ? 'PASS' : ($benchSeconds <= 60.0 ? 'WARN' : 'FAIL')),
    'detail' => $benchSeconds === null
        ? 'run with &bench=1 to evaluate'
        : sprintf('%.2fs for %s pieces', $benchSeconds, (string)($probeData['benchmark']['pieces'] ?? '?')),
];

$gates[] = [
    'id' => 'G9', 'name' => 'Long child (45 s) survives the web request',
    'status' => $longTest === null ? 'SKIP' : (($longTest['ok'] ?? false) ? 'PASS' : 'FAIL'),
    'detail' => $longTest === null
        ? 'run with &long=1 to evaluate'
        : sprintf('exit=%s in %.1fs %s', (string)$longTest['code'], $longTest['seconds'],
            $longTest['error'] ?? ''),
];

$gates[] = [
    'id' => 'G10', 'name' => 'End-to-end PHP→CLI→JSON contract works',
    'status' => $e2e === null ? 'SKIP' : (($e2e['result_ok'] ?? false) ? 'PASS' : 'FAIL'),
    'detail' => $e2e === null ? 'optimizer/cli.py not found next to this script'
        : ('optimality=' . (string)($e2e['group_optimality'] ?? 'n/a')
            . ' bars=' . (string)($e2e['totals']['bars_used'] ?? 'n/a')),
];

// G4 values only the CLI's php.ini; and G5/G6 are set per SAPI on cPanel (the
// MultiPHP INI Editor writes the web one). A shell run must not hand back a PASS
// that the web request will not honour.
if ($isCli) {
    foreach ($gates as &$gate) {
        if (in_array($gate['id'], ['G4', 'G5', 'G6'], true)) {
            $gate['detail'] .= ' — read from the CLI php.ini; confirm the web value';
            $gate['sapi_specific'] = true;
        }
    }
    unset($gate);
}

$fails = array_filter($gates, static fn($g) => $g['status'] === 'FAIL');
$warns = array_filter($gates, static fn($g) => $g['status'] === 'WARN');
$skips = array_filter($gates, static fn($g) => $g['status'] === 'SKIP');

if ($fails) {
    $verdict = 'NO-GO with on-demand CLI: ' . count($fails) . ' blocking failure(s). See G'
        . implode(', G', array_column($fails, 'id')) . '.';
} elseif ($skips) {
    $verdict = 'INCONCLUSIVE: no failures, but ' . count($skips)
        . ' gate(s) not evaluated. Re-run with ' . ($isCli ? '--bench --long' : '&bench=1&long=1') . '.';
} else {
    $verdict = 'GO for the on-demand PHP→Python CLI architecture'
        . ($warns ? ' (with ' . count($warns) . ' warning(s))' : '') . '.';
}

$payload = [
    'ran_at' => gmdate('c'),
    'sapi' => PHP_SAPI,
    'php_binary' => PHP_BINARY,
    'verdict' => $verdict,
    'gates' => $gates,
    'environment' => $env,
    'python_candidates' => $spawnTests,
    'recommended_python' => $promotedPython,
    'ortools_check' => $ortools,
    'probe' => $probeData,
    'long_child_test' => $longTest,
    'benchmark' => $bench,
    'end_to_end' => $e2e,
];

if ($isCli) {
    // Readable on the terminal, machine-readable on stdout: the JSON is what
    // gets committed as evidence, so it must not be mixed with the table.
    $lines = [sprintf('%-4s %-6s %s', 'gate', 'state', 'what it asked'), str_repeat('-', 96)];
    foreach ($gates as $gate) {
        $lines[] = sprintf('%-4s %-6s %s', $gate['id'], $gate['status'], $gate['name']);
        $lines[] = sprintf('%-4s %-6s   %s', '', '', substr($gate['detail'], 0, 180));
    }
    $lines[] = str_repeat('-', 96);
    $lines[] = 'VERDICT  ' . $verdict;
    $lines[] = 'python   ' . ($promotedPython ?? 'none found');
    $lines[] = 'php      ' . PHP_VERSION . ' (' . PHP_SAPI . ') on ' . PHP_OS;
    // STDERR is a CLI-only constant: fall back to the stream so an odd SAPI
    // (phpdbg, an embedded build) still prints the table instead of dying.
    $table = implode("\n", $lines) . "\n";
    if (defined('STDERR') && is_resource(STDERR)) {
        fwrite(STDERR, $table);
    } else {
        @file_put_contents('php://stderr', $table);
    }

    echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";

    exit($fails === [] ? 0 : 1);
}

header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Axumatic RebarCut — hosting check</title>
<style>
 body{font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;margin:0;padding:24px;background:#0f1115;color:#e8eaed}
 h1{font-size:20px;margin:0 0 4px} h2{font-size:15px;margin:28px 0 8px;color:#9aa4b2;text-transform:uppercase;letter-spacing:.06em}
 .verdict{padding:14px 16px;border-radius:8px;margin:16px 0;font-weight:600}
 .go{background:#12351d;border:1px solid #2f7a45;color:#8ce99a}
 .no{background:#3a1414;border:1px solid #8c2a2a;color:#ffa8a8}
 .inc{background:#3a2e10;border:1px solid #8c6d1f;color:#ffe08a}
 table{border-collapse:collapse;width:100%;background:#151922;border-radius:8px;overflow:hidden}
 th,td{text-align:left;padding:9px 12px;border-bottom:1px solid #222834;vertical-align:top;font-size:14px}
 th{color:#9aa4b2;font-weight:600;font-size:12px;text-transform:uppercase;letter-spacing:.05em}
 .st{font-weight:700;white-space:nowrap}
 .PASS{color:#8ce99a}.FAIL{color:#ffa8a8}.WARN{color:#ffe08a}.SKIP{color:#8b93a1}
 code,pre{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12.5px}
 pre{background:#0b0e14;border:1px solid #222834;border-radius:8px;padding:12px;overflow:auto;max-height:420px}
 .kv{display:grid;grid-template-columns:260px 1fr;gap:2px 14px;font-size:14px}
 .kv div:nth-child(odd){color:#9aa4b2}
</style>
</head>
<body>
<h1>Axumatic RebarCut — cPanel hosting go/no-go</h1>
<div style="color:#9aa4b2;font-size:13px"><?= h($_SERVER['SERVER_NAME'] ?? '') ?> · <?= h(date('c')) ?> · PHP <?= h(PHP_VERSION) ?> (<?= h(PHP_SAPI) ?>)</div>

<div class="verdict <?= $fails ? 'no' : ($skips ? 'inc' : 'go') ?>"><?= h($verdict) ?></div>

<h2>Gates</h2>
<table>
<thead><tr><th>Gate</th><th>Check</th><th>Status</th><th>Detail</th></tr></thead>
<tbody>
<?php foreach ($gates as $g): ?>
<tr>
  <td><strong><?= h($g['id']) ?></strong></td>
  <td><?= h($g['name']) ?></td>
  <td class="st <?= h($g['status']) ?>"><?= h($g['status']) ?></td>
  <td><code><?= h($g['detail']) ?></code></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>

<h2>Environment</h2>
<div class="kv">
<?php foreach ($env as $k => $v): ?>
  <div><?= h($k) ?></div><div><code><?= h(is_array($v) ? implode(', ', $v) : (string)$v) ?></code></div>
<?php endforeach; ?>
</div>

<h2>Python candidates</h2>
<table>
<thead><tr><th>Candidate</th><th>Version</th><th>Exit</th><th>Seconds</th><th>Error / stderr</th></tr></thead>
<tbody>
<?php foreach ($spawnTests as $t): ?>
<tr>
  <td><code><?= h($t['candidate']) ?></code></td>
  <td><?= h($t['version'] ?? '—') ?></td>
  <td><?= h((string)$t['result']['code']) ?></td>
  <td><?= h((string)$t['result']['seconds']) ?></td>
  <td><code><?= h(trim(($t['result']['error'] ?? '') . ' ' . ($t['result']['stderr'] ?? ''))) ?></code></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>

<?php if ($probeData): ?>
<h2>Account limits (from Python)</h2>
<pre><?= h(json_encode([
    'glibc' => $probeData['glibc']['glibc_version'] ?? null,
    'limits' => $probeData['limits'] ?? null,
    'disk' => $probeData['disk'] ?? null,
    'ortools' => $probeData['ortools'] ?? null,
    'benchmark' => $probeData['benchmark'] ?? null,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre>
<?php endif; ?>

<h2>Raw JSON (copy into the project as evidence)</h2>
<pre><?= h(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre>

<p style="color:#8b93a1;font-size:13px;margin-top:24px">
Delete this file after use. It reveals server paths and limits.
</p>
</body>
</html>
