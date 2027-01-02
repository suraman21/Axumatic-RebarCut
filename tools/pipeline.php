<?php

/**
 * Run the real import → optimise → verify chain from the command line.
 *
 *   php tools\pipeline.php --file tests\fixtures\bbs\footing-schedule.xlsx
 *   php tools\pipeline.php --file schedule.xlsx --stock 6000 --json
 *
 * This is the smallest honest end-to-end check on a machine that has PHP,
 * Python and the venv: it uses the same classes the web endpoints will use,
 * including the real PythonRunner (proc_open). The sandbox can exercise that
 * boundary through its host-spawn test bridge; a native Windows run after
 * scripts\setup.ps1 remains the deployment check.
 *
 * Exit codes: 0 plan produced, 1 refused with a user-facing error, 2 bad usage.
 */

declare(strict_types=1);

require __DIR__ . '/../bootstrap/autoload.php';

use App\Import\ImportException;
use App\Import\PythonBbsReader;
use App\Import\RowValidator;
use App\Job\JobBuilder;
use App\Job\OptimisationService;
use App\Job\PlanReport;
use App\Job\ResultValidator;
use App\Process\ProcessException;
use App\Process\PythonRunner;
use App\Support\Config;
use App\Support\Env;
use App\Support\ErrorCatalog;

/**
 * Write to stderr where a CLI defines it. php-wasm's SAPI does not, and this
 * script must stay loadable outside a real terminal (the test harness runs it).
 */
function err(string $text): void
{
    if (defined('STDERR')) {
        fwrite(STDERR, $text);
        return;
    }
    // php-wasm and some SAPIs have no STDERR stream: keep the message visible
    // rather than losing it, since this tool's whole job is to explain failures.
    echo $text;
}

function usage(): void
{
    err(<<<TXT
        Usage: php tools/pipeline.php --file <schedule.xlsx|xlsm|csv|txt> [options]

          --file <path>        BBS to read: .xlsx, .xlsm, .csv or .txt (required)
          --sheet <n>          sheet index, 0-based (default 0)
          --stock <mm>         stock bar length (default 12000)
          --kerf <mm>          saw kerf (default 5)
          --trim <mm>          end trim per bar (default 20)
          --offcut <mm>        minimum reusable offcut (default 1000)
          --grade <text>       grade applied where the sheet has none
          --json               print the full JSON payload instead of a summary

        TXT);
}

/** @return array<string,string> */
function parse_args(array $argv): array
{
    $options = [];
    $count = count($argv);
    for ($i = 1; $i < $count; $i++) {
        $arg = $argv[$i];
        if (!str_starts_with($arg, '--')) {
            continue;
        }
        $name = substr($arg, 2);
        if ($name === 'json' || $name === 'help') {
            $options[$name] = '1';
            continue;
        }
        $options[$name] = $argv[++$i] ?? '';
    }
    return $options;
}

$options = parse_args($argv ?? []);
if (isset($options['help']) || !isset($options['file'])) {
    usage();
    exit(2);
}

// Same boot order as public/index.php: .env first, then config.
Env::load(__DIR__ . '/../.env');
$config = Config::load(__DIR__ . '/../config/app.php');

$service = new OptimisationService(
    new PythonBbsReader(PythonRunner::fromConfig($config), 60.0),
    PythonRunner::fromConfig($config),
    RowValidator::fromConfig($config),
    new JobBuilder($config->getInt('limits.max_groups', 20), $config->getInt('limits.max_pieces', 20000)),
    new ResultValidator(),
    $config->getString('paths.jobs', dirname(__DIR__) . '/storage/jobs'),
    (float) $config->getInt('python.time_budget_s', 30),
    (float) $config->getInt('python.wall_deadline_s', 60),
    $config->getInt('defaults.kerf_mm', 5),
    $config->getInt('defaults.trim_mm', 20),
    $config->getInt('defaults.min_reusable_offcut_mm', 1000),
);

$input = [
    'sheet_index' => (int) ($options['sheet'] ?? 0),
    'stock_len_mm' => (int) ($options['stock'] ?? 12000),
];
// Only pass a setting the operator actually gave: --kerf 0 is a valid choice and
// must not be replaced by the default.
foreach (['kerf' => 'kerf_mm', 'trim' => 'trim_mm', 'offcut' => 'min_reusable_offcut_mm'] as $flag => $key) {
    if (isset($options[$flag])) {
        $input[$key] = (int) $options[$flag];
    }
}
if (isset($options['grade'])) {
    $input['default_grade'] = $options['grade'];
}

try {
    $run = $service->plan((string) $options['file'], $input);
} catch (ProcessException $error) {
    err("ENGINE: " . $error->getMessage() . "\n");
    exit(1);
} catch (ImportException $error) {
    err(sprintf(
        "REFUSED %s: %s\n  %s\n",
        $error->errorCode,
        ErrorCatalog::message($error->errorCode),
        $error->detail
    ));
    exit(1);
}

if (isset($options['json'])) {
    echo json_encode($run, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
}

echo PlanReport::render($run['preview']['summary'], $run['summary'], $run['job_fingerprint']);
exit(0);
