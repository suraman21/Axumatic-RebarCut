<?php

/**
 * Render the cutting-plan PDF from the recorded fixtures, without a browser and
 * without the HTTP layer.
 *
 *   php tools/export_pdf.php --out cutting-plan.pdf
 *   php tools/export_pdf.php --stock 6m --out cutting-plan-6m.pdf
 *   php tools/export_pdf.php --out -                 # base64 on stdout, for checks
 *   php tools/export_pdf.php --bars 2000 --out big.pdf   # layout stress, see below
 *   php tools/export_pdf.php --no-grade --out plain.pdf  # a schedule with no grade column
 *
 * Why this exists: the PDF writer is pure PHP with no extensions and no Composer
 * (Dompdf could not be installed), so it can be exercised anywhere PHP runs. The
 * sandbox then opens the result with `pypdf` (`tools/pdf_check.py`) to prove a
 * real PDF reader accepts it, not just that our own bytes look tidy.
 *
 * `--bars N` duplicates the recorded bars up to N so the page-break logic and the
 * memory cost of a large schedule can be measured. It is a layout stress input,
 * not a real plan: the totals are not recomputed.
 */

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap/autoload.php';
require_once __DIR__ . '/fixture_plan.php';

use App\Pdf\CuttingPlanPdf;

/** @return array<string,string|null> */
function arguments(array $argv): array
{
    $options = ['out' => null, 'stock' => '12m', 'bars' => null, 'no-grade' => null];

    for ($index = 1; $index < count($argv); $index++) {
        $argument = $argv[$index];
        if (!str_starts_with($argument, '--')) {
            continue;
        }
        $name = substr($argument, 2);
        if ($name === 'no-grade') {
            // A flag, not an option: it reproduces a BBS that has no grade
            // column, which is what the customer's own file looks like.
            $options['no-grade'] = '1';
            continue;
        }
        $value = $argv[$index + 1] ?? null;
        if ($value === null || str_starts_with($value, '--')) {
            fwrite(STDERR, "Missing value for --{$name}\n");
            exit(2);
        }
        $options[$name] = $value;
        $index++;
    }

    return $options;
}

/**
 * Grow a plan to `$bars` stock bars by repeating the bars it already has, so the
 * page-break logic is exercised at a realistic size.
 *
 * @param array<string,mixed> $plan
 * @return array<string,mixed>
 */
function with_bars(array $plan, int $bars): array
{
    $existing = 0;
    foreach ($plan['groups'] ?? [] as $group) {
        $existing += count($group['bars'] ?? []);
    }
    if ($existing === 0 || $bars <= $existing) {
        return $plan;
    }

    $multiplier = (int) ceil($bars / $existing);
    $groups = [];
    foreach ($plan['groups'] ?? [] as $group) {
        $source = $group['bars'] ?? [];
        $barsOut = [];
        for ($copy = 0; $copy < $multiplier; $copy++) {
            foreach ($source as $bar) {
                $barsOut[] = $bar;
            }
        }
        $group['bars'] = $barsOut;
        $group['bars_needed'] = count($barsOut);
        $groups[] = $group;
    }
    $plan['groups'] = $groups;
    $plan['totals']['bars_needed'] = array_sum(array_map(
        static fn (array $group): int => (int) ($group['bars_needed'] ?? 0),
        $groups
    ));
    $plan['answer'] = sprintf(
        '[layout stress: %s bars] %s',
        number_format((int) $plan['totals']['bars_needed'], 0, '.', ' '),
        (string) ($plan['answer'] ?? '')
    );

    return $plan;
}

$options = arguments($argv);
$out = $options['out'];
if ($out === null) {
    fwrite(STDERR, "Usage: php tools/export_pdf.php --out <file|-> [--stock 6m|12m] [--bars N] [--no-grade]\n");
    exit(2);
}

$plan = fixture_plan((string) $options['stock']);
if ($options['no-grade'] !== null) {
    foreach ($plan['groups'] as $index => $group) {
        $plan['groups'][$index]['grade'] = '';
    }
}
if ($options['bars'] !== null) {
    $plan = with_bars($plan, (int) $options['bars']);
}

$startedAt = microtime(true);
$bytes = CuttingPlanPdf::build($plan);
$elapsedMs = (microtime(true) - $startedAt) * 1000;

if ($out === '-') {
    echo base64_encode($bytes), "\n";
    exit(0);
}

if (file_put_contents($out, $bytes) === false) {
    fwrite(STDERR, "Could not write {$out}\n");
    exit(1);
}

$peakMb = memory_get_peak_usage(true) / 1048576;
printf(
    "wrote %s (%d bytes, %d KB) in %.0f ms%s\n",
    $out,
    strlen($bytes),
    (int) round(strlen($bytes) / 1024),
    $elapsedMs,
    // php-wasm reports 0 for this; saying "0.0 MB" would be a lie.
    $peakMb > 0 ? sprintf(', peak memory %.1f MB', $peakMb) : ', peak memory not reported by this runtime'
);
