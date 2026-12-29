<?php

declare(strict_types=1);

namespace App\Job;

use App\Import\BbsReader;
use App\Import\ImportException;
use App\Import\ImportPreview;
use App\Import\RowValidator;
use App\Import\ScheduleRow;
use App\Process\ProcessException;
use App\Process\ProcessRunner;

/**
 * The one path from "here is a spreadsheet" to "buy this many bars":
 *
 *   reader → RowValidator → ImportPreview → JobBuilder → engine → ResultValidator → PlanSummary
 *
 * Every step is injected, so the chain can be exercised end to end with recorded
 * engine output (tests) or for real (scripts\serve.ps1 on the user's PC). The
 * engine is started on demand and never kept running: no worker, no cron, which
 * is what makes cPanel hosting possible (docs/ADR/0002-*).
 */
final class OptimisationService
{
    public function __construct(
        private readonly BbsReader $reader,
        private readonly ProcessRunner $engine,
        private readonly RowValidator $rowValidator,
        private readonly JobBuilder $jobBuilder,
        private readonly ResultValidator $resultValidator,
        private readonly string $workDir,
        private readonly float $engineTimeBudgetS = 30.0,
        private readonly float $wallDeadlineS = 60.0,
        private readonly int $defaultKerfMm = 5,
        private readonly int $defaultTrimMm = 20,
        private readonly int $defaultMinReusableMm = 1000,
    ) {
    }

    /**
     * Mapping-screen data: sheets, detected header, and the rows as understood.
     *
     * @param array<string,mixed> $options sheet_index, mapping, default_grade, length_unit
     * @return array<string,mixed>
     */
    public function inspect(string $path, array $options = []): array
    {
        $sheets = $this->reader->inspect($path);

        $preview = null;
        $sheetIndex = self::sheetOption($options);
        if ($sheetIndex === null || $sheetIndex >= 0) {
            $preview = $this->readSheet($path, $sheetIndex, $options);
        }

        return [
            'format' => $sheets['format'],
            'sheets' => $sheets['sheets'],
            'preview' => $preview?->toArray(),
        ];
    }

    /**
     * Full run: parse, validate, build the job, solve, verify, summarise.
     *
     * @param array<string,mixed> $options sheet_index, mapping, default_grade, length_unit,
     *                                     stock_len_mm, kerf_mm, trim_mm,
     *                                     min_reusable_offcut_mm, accept_source_rows
     * @return array<string,mixed>
     */
    public function plan(string $path, array $options = []): array
    {
        $preview = $this->readSheet($path, self::sheetOption($options), $options);
        // Two kinds of uncertainty stop the plan, and only two: an answer the
        // operator has not given yet. A bare "2.45" is 2 mm or 2 450 mm; a column
        // of 12, 16, 20 is a diameter, a spacing or a count. Either way the
        // difference is every bar in the plan, so the reader asks, and the plan
        // waits instead of quietly picking one.
        $question = $preview->openQuestion();
        if ($question !== null) {
            throw new ImportException(
                'E2009',
                is_string($question['question'] ?? null) && $question['question'] !== ''
                    ? (string) $question['question']
                    : 'Answer the question the import is asking before building the plan.'
            );
        }
        $rows = $this->acceptedRows($preview, $options);

        $request = JobRequest::fromInput(
            $options,
            $this->defaultKerfMm,
            $this->defaultTrimMm,
            $this->defaultMinReusableMm,
        );
        $job = $this->jobBuilder->build($rows, $request);

        $result = $this->solve($job);
        $summary = $this->resultValidator->validate($job, $result);

        return [
            'preview' => $preview->toArray(),
            'job' => $job,
            'job_fingerprint' => JobBuilder::fingerprint($job),
            'summary' => $summary->toArray(),
        ];
    }

    /**
     * Rows the operator kept. Explicitly accepted rows win; otherwise every row
     * that passed validation is used, so a schedule with a couple of odd cells
     * still produces a plan for the rows that are unambiguous.
     *
     * @param array<string,mixed> $options
     * @return list<ScheduleRow>
     */
    private function acceptedRows(ImportPreview $preview, array $options): array
    {
        $accepted = $options['accept_source_rows'] ?? null;
        if (!is_array($accepted)) {
            return $preview->importableRows();
        }

        $allowed = [];
        foreach ($accepted as $rowNumber) {
            if (is_int($rowNumber)) {
                $allowed[$rowNumber] = true;
            }
        }

        $rows = [];
        foreach ($preview->importableRows() as $row) {
            if (isset($allowed[$row->sourceRow])) {
                $rows[] = $row;
            }
        }

        if ($rows === []) {
            throw new ImportException('E2004', 'No rows are selected for optimisation.');
        }
        return $rows;
    }

    /**
     * ``sheet_index`` is optional on purpose: when the caller does not name a
     * sheet the reader picks the one that holds the schedule. Only an explicit
     * index is obeyed.
     *
     * @param array<string,mixed> $options
     */
    private function readSheet(string $path, ?int $sheetIndex, array $options): ImportPreview
    {
        $mapping = [];
        if (is_array($options['mapping'] ?? null)) {
            foreach ($options['mapping'] as $field => $column) {
                if (is_string($field) && is_int($column) && $column >= 0) {
                    $mapping[$field] = $column;
                }
            }
        }

        $payload = $this->reader->parse(
            $path,
            $sheetIndex,
            $mapping,
            is_string($options['default_grade'] ?? null) ? $options['default_grade'] : '',
            // A unit is only passed when a human answered the question; the
            // reader infers it otherwise (per column, per cell).
            is_string($options['length_unit'] ?? null) && in_array($options['length_unit'], ['mm', 'cm', 'm'], true)
                ? $options['length_unit']
                : null,
            // "Import the repeats on two worksheets once" is an answer to a
            // question, so it is only ever passed when the operator gave it.
            is_string($options['dedupe'] ?? null) && in_array($options['dedupe'], ['drop', 'keep'], true)
                ? $options['dedupe']
                : null,
            // "Plan the rest of the schedule without the block you could not read."
            // Only an answer; unanswered, the block is still a question and the
            // plan is refused before it gets this far.
            ($options['incomplete'] ?? null) === 'include_rest' ? 'include_rest' : null,
        );

        return $this->rowValidator->review($payload);
    }

    /**
     * Write the job, run the engine once, read the result.
     *
     * @param array<string,mixed> $job
     * @return array<string,mixed>
     */
    private function solve(array $job): array
    {
        $directory = rtrim($this->workDir, "/\\");
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new ImportException('E4001', 'The job directory could not be created: ' . $directory);
        }
        if (!is_writable($directory)) {
            throw new ImportException('E4001', 'The job directory is not writable: ' . $directory);
        }

        $token = bin2hex(random_bytes(8));
        $jobPath = $directory . DIRECTORY_SEPARATOR . 'job-' . $token . '.json';
        $resultPath = $directory . DIRECTORY_SEPARATOR . 'result-' . $token . '.json';

        try {
            $written = @file_put_contents($jobPath, JobBuilder::toJson($job));
            if ($written === false) {
                throw new ImportException('E4001', 'The job file could not be written.');
            }

            // A wrong interpreter, a disabled proc_open or a failed spawn throws
            // ProcessException (E3005) straight out of the runner — it must not be
            // converted into anything else on the way up.
            $process = $this->engine->run(
                [
                    '-m', 'optimizer.cli',
                    '--job', $jobPath,
                    '--out', $resultPath,
                    '--time-budget', sprintf('%.3f', $this->engineTimeBudgetS),
                ],
                $this->wallDeadlineS,
            );

            if ($process->timedOut) {
                throw new ImportException('E3003', 'The optimiser was stopped at the wall-clock deadline.');
            }

            // Decode first, even on a failed exit: the engine writes
            // {"ok": false, "error": "..."} and exits 2 or 4, so its own sentence
            // is available to show the operator (docs/API.md §4.4).
            $payload = $process->json();
            if ($payload === null) {
                // The engine writes its result to --out; stdout is a fallback.
                $raw = is_file($resultPath) ? (string) @file_get_contents($resultPath) : '';
                $decoded = json_decode($raw, true);
                $payload = is_array($decoded) ? $decoded : null;
            }

            if (!$process->ok()) {
                $reason = is_array($payload) && is_string($payload['error'] ?? null) && $payload['error'] !== ''
                    ? $payload['error']
                    : $process->describe();

                if ($process->exitCode === 2) {
                    // The job asks for something impossible (a cut that does not
                    // fit the chosen stock). The operator can fix that, so it is
                    // E3001 with the engine's own words, not a server fault.
                    throw new ImportException('E3001', $reason);
                }

                // Anything else means the child did not finish its work: a
                // traceback, a missing module, an out-of-memory kill. That is
                // the engine being unavailable (E3005), not a corrupt result
                // (E3004) and certainly not our disk (E4001).
                throw new ProcessException(sprintf(
                    'The optimisation engine failed (exit %d): %s',
                    $process->exitCode,
                    $reason
                ));
            }

            if ($payload === null) {
                throw new ImportException(
                    'E3004',
                    sprintf('the engine produced no readable result (%s)', $process->describe())
                );
            }

            return $payload;
        } finally {
            @unlink($jobPath);
            @unlink($resultPath);
        }
    }

    /** @param array<string,mixed> $options */
    /** @param array<string,mixed> $options */
    private static function sheetOption(array $options): ?int
    {
        foreach (['sheet_index', 'sheet'] as $key) {
            $value = $options[$key] ?? null;
            if (is_int($value)) {
                return $value;
            }
            if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
                return (int) trim($value);
            }
        }
        return null;
    }

    private static function intOption(array $options, string $key, int $default): int
    {
        $value = $options[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }
        return $default;
    }
}
