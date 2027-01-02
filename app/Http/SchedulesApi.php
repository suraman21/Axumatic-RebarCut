<?php

declare(strict_types=1);

namespace App\Http;

use App\Import\BbsReader;
use App\Import\ImportException;
use App\Import\ImportPreview;
use App\Import\RowValidator;
use App\Job\OptimisationService;
use App\Job\PlanSummary;
use App\Storage\FileStore;
use App\Support\Text;

/**
 * The four things the workspace can do, in one place:
 *
 *   upload   → store the schedule, read it, return sheets + a preview
 *   preview  → re-read one sheet with the operator's column mapping
 *   optimise → job → solve → verify → a plan with its bar count, stored
 *   history  → list the stored schedules and plans
 *
 * Deliberately free of superglobals: `$file`, `$body` and the "was this really
 * an upload" check are passed in, so every path — including the failures — is
 * testable without a web server. `public/index.php` is the only place that
 * touches `$_FILES`, `php://input` and headers.
 */
final class SchedulesApi
{
    /**
     * @param \Closure(string):bool|null $isUploadedFile defaults to is_uploaded_file();
     *        injected by tests, which run outside a request
     */
    public function __construct(
        private readonly FileStore $store,
        private readonly BbsReader $reader,
        private readonly OptimisationService $service,
        private readonly RowValidator $rowValidator = new RowValidator(),
        private readonly int $maxUploadBytes = 10_485_760,
        private readonly ?\Closure $isUploadedFile = null,
    ) {
    }

    /**
     * @param array{name?:string,tmp_name?:string,size?:int,error?:int}|null $file one entry of $_FILES
     * @return array<string,mixed> payload for the browser
     */
    public function upload(?array $file, string $defaultGrade = ''): array
    {
        if ($file === null || !isset($file['tmp_name'])) {
            throw new ImportException('E1001', 'No file was uploaded. Choose a .xlsx, .xlsm, .csv or .txt schedule.');
        }

        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            throw new ImportException(
                in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'E1002' : 'E1001',
                self::uploadErrorMessage($error)
            );
        }

        $filename = self::safeFilename((string) ($file['name'] ?? 'schedule.xlsx'));
        if (FileStore::extensionOf($filename) === '') {
            throw new ImportException('E1001', 'Only .xlsx, .xlsm, .csv and .txt files are supported.');
        }

        $size = (int) ($file['size'] ?? 0);
        if ($size > $this->maxUploadBytes) {
            throw new ImportException('E1002', sprintf(
                'This file is %s MB; the limit is %s MB.',
                number_format($size / 1_048_576, 1),
                number_format($this->maxUploadBytes / 1_048_576, 1)
            ));
        }

        $tmpPath = (string) $file['tmp_name'];
        $isUpload = $this->isUploadedFile ?? static fn (string $path): bool => is_uploaded_file($path);
        if (!$isUpload($tmpPath) || !is_file($tmpPath)) {
            throw new ImportException('E1001', 'The upload did not arrive complete. Try again.');
        }

        $sha256 = (string) @hash_file('sha256', $tmpPath);
        $record = $this->store->createUpload($tmpPath, $filename, $sha256);
        $source = $this->store->sourcePath($record);
        if ($source === null) {
            throw new ImportException('E1005', 'The file was stored but cannot be read back. Upload it again.');
        }

        $inspect = $this->reader->inspect($source);

        // A sheet whose header cannot be found is not a failed upload: the file
        // is stored, the sheets are listed, and the operator maps the columns by
        // hand through the preview endpoint. Only a file we cannot open fails here.
        // No sheet, no mapping, no unit: the whole point of the upload is that
        // the reader works that out. Uncertainties come back as questions on the
        // preview, not as an error that sends the operator to a form.
        $preview = null;
        $previewError = null;
        try {
            $preview = $this->readPreview($source, null, [], $defaultGrade, null);
            $record = $this->store->patchUpload((string) $record['id'], [
                'sheet' => $preview->sheet,
                'stats' => $preview->summary(),
            ]) ?? $record;
        } catch (ImportException $error) {
            $previewError = [
                'code' => $error->errorCode,
                'detail' => $error->detail,
                'context' => $error->context,
            ];
        }

        return [
            'upload' => $this->uploadView($record),
            'format' => (string) ($inspect['format'] ?? ''),
            'sheets' => is_array($inspect['sheets'] ?? null) ? $inspect['sheets'] : [],
            'best_sheet' => (int) ($inspect['best_sheet'] ?? 0),
            'preview' => $preview?->toArray(),
            'preview_error' => $previewError,
        ];
    }

    /**
     * @param array<string,mixed> $body sheet_index, mapping, default_grade, length_unit
     * @return array<string,mixed>
     */
    public function preview(string $uploadId, array $body): array
    {
        $record = $this->requireUpload($uploadId);
        $source = $this->store->sourcePath($record);
        if ($source === null) {
            throw new ImportException('E1005', 'The stored schedule is missing. Upload it again.');
        }

        $preview = $this->readPreview(
            $source,
            self::sheetOrNull($body['sheet_index'] ?? null),
            self::mapping($body['mapping'] ?? []),
            self::stringOr($body['default_grade'] ?? ''),
            self::unitOrNull($body['length_unit'] ?? null),
            self::dedupeOrNull($body['dedupe'] ?? null),
            self::incompleteAnswerOrNull($body['incomplete'] ?? null),
        );

        return ['preview' => $preview->toArray(), 'upload' => $this->uploadView($record)];
    }

    /**
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function optimise(array $body): array
    {
        $record = $this->requireUpload(self::stringOr($body['upload_id'] ?? ''));
        $source = $this->store->sourcePath($record);
        if ($source === null) {
            throw new ImportException('E1005', 'The stored schedule is missing. Upload it again.');
        }

        $options = self::optionsFromBody($body);

        // Comparisons are temporary: the UI can evaluate several candidate
        // stock lengths without filling the project's plan history with every
        // draft. The normal request keeps its existing idempotent behaviour.
        $savePlan = $body['save_plan'] ?? true;
        if (!is_bool($savePlan)) {
            throw new ImportException('E2008', 'save_plan must be true or false.');
        }

        // Idempotency: the same request twice returns the plan that already
        // exists instead of solving again. Two clicks, or a browser retry after
        // a slow response, must not cost another engine run. A dry comparison
        // deliberately bypasses stored plans because it is not a stored answer.
        $requestKey = self::requestKey((string) $record['id'], $options);
        if ($savePlan) {
            $existing = $this->store->findPlanByRequest((string) $record['id'], $requestKey);
            if ($existing !== null) {
                return ['plan' => $this->planView($existing, true), 'reused' => true];
            }
        }

        $run = $this->solve($record, $source, $options);
        $planData = self::planData($record, $run, $requestKey, $options);

        if (!$savePlan) {
            // planView only needs the same fields as a stored record. Leave the
            // id and timestamp empty: this draft must never become a downloadable
            // plan or appear in history.
            $planData += ['id' => '', 'kind' => 'plan', 'created_at' => ''];
            return ['plan' => $this->planView($planData, true), 'reused' => false, 'saved' => false];
        }

        $plan = $this->store->savePlan($planData);
        return ['plan' => $this->planView($plan, true), 'reused' => false];
    }

    /**
     * Re-optimise an existing project and replace its stored answer.
     *
     * Unlike the create endpoint, this never looks for another matching plan:
     * the URL identifies the exact project being edited. Import answers are
     * inherited when the client only changes cutting rules; newer plans carry
     * those answers explicitly so a manual mapping survives the round trip.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function update(string $id, array $body): array
    {
        $existing = $this->store->findPlan($id);
        if ($existing === null) {
            throw new ImportException('E1006', 'That plan does not exist. Import the schedule again.');
        }

        $record = $this->requireUpload(self::stringOr($existing['upload_id'] ?? ''));
        $source = $this->store->sourcePath($record);
        if ($source === null) {
            throw new ImportException('E1005', 'The stored schedule is missing. Upload it again before editing this plan.');
        }

        $currentOptions = self::storedOptions($existing);
        $options = self::optionsFromBody($body, $currentOptions);
        $uploadId = (string) $record['id'];
        $requestKey = self::requestKey($uploadId, $options);
        // Older records may have omitted default cutting-rule fields from their
        // original request key. Compare the effective options as well, so an
        // unchanged edit really is a no-op instead of solving once more.
        $currentRequestKey = self::requestKey($uploadId, $currentOptions);
        if (($existing['request'] ?? '') === $requestKey || $currentRequestKey === $requestKey) {
            return ['plan' => $this->planView($existing, true), 'reused' => true, 'saved' => true];
        }

        $run = $this->solve($record, $source, $options);
        $planData = self::planData($record, $run, $requestKey, $options);
        $plan = $this->store->updatePlan($id, $planData);

        return ['plan' => $this->planView($plan, true), 'reused' => false, 'saved' => true];
    }

    /**
     * Read request options, optionally overlaid on the answers stored with a
     * project. Explicit null sheet/unit answers remain meaningful and are not
     * replaced by defaults.
     *
     * @param array<string,mixed> $body
     * @param array<string,mixed> $defaults
     * @return array<string,mixed>
     */
    private static function optionsFromBody(array $body, array $defaults = []): array
    {
        $value = static fn (string $key): mixed =>
            array_key_exists($key, $body) ? $body[$key] : ($defaults[$key] ?? null);

        $options = [
            'sheet_index' => self::sheetOrNull($value('sheet_index')),
            'mapping' => self::mapping($value('mapping')),
            'default_grade' => self::stringOr($value('default_grade')),
            'length_unit' => self::unitOrNull($value('length_unit')),
            'dedupe' => self::dedupeOrNull($value('dedupe')),
            'incomplete' => self::incompleteAnswerOrNull($value('incomplete')),
        ];
        foreach (['stock_len_mm', 'kerf_mm', 'trim_mm', 'min_reusable_offcut_mm'] as $key) {
            $candidate = $value($key);
            if (is_int($candidate) || is_string($candidate)) {
                $options[$key] = $candidate;
            }
        }
        $accepted = $value('accept_source_rows');
        if (is_array($accepted)) {
            $options['accept_source_rows'] = array_values(array_filter(
                $accepted,
                static fn ($row): bool => is_int($row)
            ));
        }

        return $options;
    }

    /** @param array<string,mixed> $record @return array<string,mixed> */
    private static function storedOptions(array $record): array
    {
        // request_options is the exact canonical input used for the current
        // answer. import remains a friendly, smaller representation for the
        // editor; params is the fallback for plans written by older versions.
        $saved = is_array($record['request_options'] ?? null)
            ? $record['request_options']
            : (is_array($record['import'] ?? null) ? $record['import'] : null);
        $params = is_array($record['params'] ?? null) ? $record['params'] : [];
        $sheet = is_array($params['sheet'] ?? null) ? $params['sheet'] : [];
        $hasSavedSheet = $saved !== null && array_key_exists('sheet_index', $saved);
        $legacySheet = ($sheet['auto_selected'] ?? false) === true ? null : ($sheet['index'] ?? null);
        $options = [
            // Plans written before import answers were persisted used the
            // reader's selected sheet. Keep that sheet rather than silently
            // switching worksheets on the first edit. An explicit null in a
            // newer record still means automatic worksheet selection.
            'sheet_index' => $hasSavedSheet
                ? self::sheetOrNull($saved['sheet_index'])
                : self::sheetOrNull($legacySheet),
            'mapping' => self::mapping($saved['mapping'] ?? []),
            'default_grade' => self::stringOr($saved['default_grade'] ?? ''),
            'length_unit' => self::unitOrNull($saved['length_unit'] ?? null),
            'dedupe' => self::dedupeOrNull($saved['dedupe'] ?? null),
            'incomplete' => self::incompleteAnswerOrNull($saved['incomplete'] ?? null),
        ];
        foreach (['stock_len_mm', 'kerf_mm', 'trim_mm', 'min_reusable_offcut_mm'] as $key) {
            $candidate = $saved[$key] ?? $params[$key] ?? null;
            if (is_int($candidate) || is_string($candidate)) {
                $options[$key] = $candidate;
            }
        }
        if (is_array($saved['accept_source_rows'] ?? null)) {
            $options['accept_source_rows'] = array_values($saved['accept_source_rows']);
        }
        return $options;
    }

    /**
     * @param array<string,mixed> $record
     * @param string $sourceRecord stored schedule path
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    private function solve(array $record, string $sourceRecord, array $options): array
    {
        // One solve per upload at a time, including edits. The lock is released
        // on both success and solver failure.
        if (!$this->store->acquireLock('solve:' . $record['id'])) {
            throw new ImportException('E3002', 'Another optimisation for this schedule is already running.');
        }
        try {
            return $this->service->plan($sourceRecord, $options);
        } finally {
            $this->store->releaseLock('solve:' . $record['id']);
        }
    }

    /**
     * @param array<string,mixed> $record
     * @param array<string,mixed> $run
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    private static function planData(array $record, array $run, string $requestKey, array $options): array
    {
        $import = [
            'sheet_index' => $options['sheet_index'] ?? null,
            'mapping' => $options['mapping'] ?? [],
            'default_grade' => $options['default_grade'] ?? '',
            'length_unit' => $options['length_unit'] ?? null,
            'dedupe' => $options['dedupe'] ?? null,
            'incomplete' => $options['incomplete'] ?? null,
        ];
        if (array_key_exists('accept_source_rows', $options)) {
            $import['accept_source_rows'] = $options['accept_source_rows'];
        }

        return [
            'upload_id' => (string) $record['id'],
            'filename' => (string) $record['filename'],
            'fingerprint' => (string) $run['job_fingerprint'],
            'request' => $requestKey,
            'request_options' => $options,
            'params' => [
                'stock_len_mm' => (int) $run['job']['stock_len_mm'],
                'kerf_mm' => (int) $run['job']['kerf_mm'],
                'trim_mm' => (int) $run['job']['trim_mm'],
                'min_reusable_offcut_mm' => (int) $run['job']['min_reusable_offcut_mm'],
                'sheet' => $run['preview']['sheet'] ?? [],
            ],
            'import' => $import,
            'preview' => $run['preview']['summary'] ?? [],
            // What the plan covers: how much of the workbook it actually read. A
            // plan built over part of a schedule is a legitimate answer to a
            // question the operator answered — it is never a silent one.
            'coverage' => self::coverage($run['preview'] ?? []),
            'summary' => $run['summary'],
        ];
    }

    /**
     * Everything that can change the answer, in one canonical string.
     *
     * Built from the request only — not from the result — so it can be computed
     * before the engine runs. `accept_source_rows` is sorted and mapping keys
     * are sorted by column, so two logically identical requests hash the same.
     *
     * @param array<string,mixed> $options
     */
    private static function requestKey(string $uploadId, array $options): string
    {
        $mapping = is_array($options['mapping'] ?? null) ? $options['mapping'] : [];
        ksort($mapping);

        $accepted = is_array($options['accept_source_rows'] ?? null) ? $options['accept_source_rows'] : [];
        sort($accepted);

        $canonical = [
            'upload' => $uploadId,
            // Null means automatic reader selection/inference. It is a
            // different question from an explicit sheet 0 or an explicit mm
            // override; collapsing both to defaults could reuse the wrong plan.
            'sheet_index' => $options['sheet_index'] ?? null,
            'mapping' => $mapping,
            'default_grade' => $options['default_grade'] ?? '',
            'length_unit' => $options['length_unit'] ?? null,
            // Both answers change which rows reach the solver, so they change the
            // plan: two requests that differ only here are two questions, and
            // reusing one plan for the other would hand back a partial plan to
            // someone who never agreed to a partial one (or the reverse).
            'dedupe' => $options['dedupe'] ?? null,
            'incomplete' => $options['incomplete'] ?? null,
            'stock_len_mm' => $options['stock_len_mm'] ?? null,
            'kerf_mm' => $options['kerf_mm'] ?? null,
            'trim_mm' => $options['trim_mm'] ?? null,
            'min_reusable_offcut_mm' => $options['min_reusable_offcut_mm'] ?? null,
            'accept_source_rows' => $accepted,
        ];

        return hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
    }

    /** @return array<string,mixed> */
    public function uploads(): array
    {
        // One row per file, not per upload: the same bytes uploaded again is the
        // same schedule, and a list that shows it three times makes the operator
        // wonder which copy the quotes came from. The copies are counted, not
        // hidden, and every id stays reachable.
        $groups = [];
        foreach ($this->store->listUploads() as $record) {
            $content = (string) ($record['sha256'] ?? '');
            $key = $content !== '' ? 'sha:' . $content : 'id:' . (string) ($record['id'] ?? '');
            if (!isset($groups[$key])) {
                $groups[$key] = ['record' => $record, 'ids' => []];
            }
            $groups[$key]['ids'][] = (string) $record['id'];
        }

        $uploads = [];
        foreach ($groups as $group) {
            // The plan may belong to any of the copies — the operator ran it on one
            // of them — so the bar count is looked for across the whole file, not
            // just the copy that happens to be first in the list.
            $bars = null;
            foreach ($group['ids'] as $id) {
                $plans = $this->store->listPlans($id, 1);
                if (isset($plans[0]['summary']['bars_needed'])) {
                    $bars = (int) $plans[0]['summary']['bars_needed'];
                    break;
                }
            }
            $sourceAvailable = false;
            foreach ($group['ids'] as $id) {
                $upload = $this->store->findUpload($id);
                if ($upload !== null && $this->store->sourcePath($upload) !== null) {
                    $sourceAvailable = true;
                    break;
                }
            }
            $uploads[] = array_merge($this->uploadView($group['record']), [
                'source_available' => $sourceAvailable,
                'bars_needed' => $bars,
                'copies' => count($group['ids']),
                'copy_ids' => $group['ids'],
            ]);
        }
        return ['uploads' => $uploads];
    }

    /** @return array<string,mixed> */
    public function plans(?string $uploadId = null): array
    {
        $plans = [];
        foreach ($this->store->listPlans($uploadId) as $record) {
            $plans[] = $this->planView($record, false);
        }
        return ['plans' => $plans];
    }

    /** @return array<string,mixed> */
    public function plan(string $id): array
    {
        $record = $this->store->findPlan($id);
        if ($record === null) {
            throw new ImportException('E1006', 'That plan does not exist. Import the schedule again.');
        }
        return ['plan' => $this->planView($record, true)];
    }

    /** @return array<string,mixed> */
    private function requireUpload(string $id): array
    {
        $record = $this->store->findUpload($id);
        if ($record === null) {
            throw new ImportException('E1005', 'That schedule is not in the workspace any more. Upload it again.');
        }
        return $record;
    }

    /**
     * @param array<string,int> $mapping
     */
    private function readPreview(
        string $path,
        ?int $sheetIndex,
        array $mapping,
        string $defaultGrade,
        ?string $lengthUnit,
        ?string $dedupe = null,
        ?string $incomplete = null,
    ): ImportPreview {
        return $this->rowValidator->review(
            $this->reader->parse(
                $path,
                $sheetIndex,
                $mapping,
                $defaultGrade,
                $lengthUnit,
                $dedupe,
                $incomplete,
            )
        );
    }

    /** "Import the repeats once" is an answer, so only a real answer is passed. */
    private static function dedupeOrNull(mixed $value): ?string
    {
        return is_string($value) && in_array($value, ['drop', 'keep'], true) ? $value : null;
    }

    /**
     * How much of the workbook the plan was built from.
     *
     * @param array<string,mixed> $preview
     * @return array{rows:int,flagged_rows:int,blocks_unread:int,tables:int,pieces:int}
     */
    private static function coverage(array $preview): array
    {
        $summary = is_array($preview['summary'] ?? null) ? $preview['summary'] : [];
        return [
            'rows' => (int) ($summary['rows'] ?? 0),
            'flagged_rows' => (int) ($summary['flagged_rows'] ?? 0),
            'blocks_unread' => (int) ($summary['blocks_unread'] ?? 0),
            'tables' => (int) ($summary['tables'] ?? 0),
            'pieces' => (int) ($summary['pieces'] ?? 0),
            // Did the rows add up to the total the sheet prints? `null` is
            // "nothing to compare", `false` is the one warning a per-row check
            // cannot give: a row that never became a row.
            'totals_agree' => is_bool($summary['totals_agree'] ?? null) ? $summary['totals_agree'] : null,
            'totals_expected' => is_array($summary['totals_expected'] ?? null)
                ? $summary['totals_expected']
                : null,
        ];
    }

    /** "Plan the rest of the schedule" is an answer too; nothing else is. */
    private static function incompleteAnswerOrNull(mixed $value): ?string
    {
        return $value === 'include_rest' ? 'include_rest' : null;
    }

    /** Whether the source bytes needed to re-optimise this record still exist. */
    private function sourceAvailable(array $record): bool
    {
        $uploadId = (string) ($record['upload_id'] ?? $record['id'] ?? '');
        $upload = $this->store->findUpload($uploadId);
        return $upload !== null && $this->store->sourcePath($upload) !== null;
    }

    /**
     * What the UI is allowed to see about an upload. No filesystem paths.
     *
     * @param array<string,mixed> $record
     * @return array<string,mixed>
     */
    private function uploadView(array $record): array
    {
        $preview = is_array($record['preview'] ?? null) ? $record['preview'] : [];
        return [
            'id' => (string) ($record['id'] ?? ''),
            'filename' => (string) ($record['filename'] ?? ''),
            'bytes' => (int) ($record['bytes'] ?? 0),
            'uploaded_at' => (string) ($record['uploaded_at'] ?? ''),
            'source_available' => $this->sourceAvailable($record),
            'sheet' => is_array($record['sheet'] ?? null) ? $record['sheet'] : null,
            'stats' => is_array($record['stats'] ?? null) ? $record['stats'] : null,
        ];
    }

    /**
     * @param array<string,mixed> $record
     * @return array<string,mixed>
     */
    private function planView(array $record, bool $full): array
    {
        $summary = is_array($record['summary'] ?? null) ? $record['summary'] : [];
        $totals = is_array($summary['totals'] ?? null) ? $summary['totals'] : [];
        $groups = is_array($summary['groups'] ?? null) ? $summary['groups'] : [];

        $view = [
            'id' => (string) ($record['id'] ?? ''),
            'upload_id' => (string) ($record['upload_id'] ?? ''),
            'filename' => (string) ($record['filename'] ?? ''),
            'created_at' => (string) ($record['created_at'] ?? ''),
            'updated_at' => (string) ($record['updated_at'] ?? ''),
            'source_available' => $this->sourceAvailable($record),
            'stock_len_mm' => (int) ($summary['stock_len_mm'] ?? 0),
            'bars_needed' => (int) ($summary['bars_needed'] ?? 0),
            'pieces' => (int) ($totals['pieces'] ?? 0),
            'utilisation_pct' => (float) ($totals['utilisation_pct'] ?? 0),
            'waste_pct' => (float) ($totals['waste_pct'] ?? 0),
            'weight_kg' => (float) ($totals['weight_kg'] ?? 0),
            'stock_weight_kg' => self::stockWeightKg($summary, $totals, $groups),
            'reusable_offcut_mm' => (int) ($totals['reusable_offcut_mm'] ?? 0),
            'scrap_mm' => (int) ($totals['scrap_mm'] ?? 0),
            'answer' => (string) ($summary['answer'] ?? ''),
            // Zero on a complete schedule; anything else means the plan covers
            // part of the workbook and every screen and export says so.
            'coverage' => is_array($record['coverage'] ?? null)
                ? $record['coverage']
                : ['rows' => 0, 'flagged_rows' => 0, 'blocks_unread' => 0, 'tables' => 0, 'pieces' => 0,
                   'totals_agree' => null, 'totals_expected' => null],
            'optimality' => array_values(array_unique(array_map(
                static fn ($group): string => (string) ($group['optimality'] ?? ''),
                $groups
            ))),
            // Three levels, kept apart on purpose: a plan can be arithmetically
            // perfect and still be built on a wrong drawing (see ADR-0011).
            'verification' => self::verification($groups),
        ];

        if (!$full) {
            return $view;
        }

        $view['params'] = is_array($record['params'] ?? null) ? $record['params'] : [];
        $view['import_options'] = is_array($record['request_options'] ?? null)
            ? $record['request_options']
            : (is_array($record['import'] ?? null) ? $record['import'] : []);
        $view['preview'] = is_array($record['preview'] ?? null) ? $record['preview'] : [];
        $view['groups'] = $groups;          // includes the bar-by-bar cutting list
        $view['totals'] = $totals;
        $view['fingerprint'] = (string) ($record['fingerprint'] ?? '');

        return $view;
    }

    /**
     * Mass of the bars actually bought, not just of the pieces cut out of them.
     *
     * The engine records the mass of the pieces; a customer buys the whole bar,
     * so the two differ by everything left over. Derived here (d²/162 kg per
     * metre, the conventional nominal mass) so that plans stored before this
     * field existed still report the right number.
     *
     * @param array<string,mixed> $summary
     * @param array<string,mixed> $totals
     * @param array<int,mixed> $groups
     */
    private static function stockWeightKg(array $summary, array $totals, array $groups): float
    {
        if (isset($totals['stock_weight_kg']) && (float) $totals['stock_weight_kg'] > 0) {
            return (float) $totals['stock_weight_kg'];
        }

        $stock = (int) ($summary['stock_len_mm'] ?? 0);
        $total = 0.0;
        foreach ($groups as $group) {
            if (!is_array($group)) {
                continue;
            }
            $total += PlanSummary::weightKg((int) ($group['diameter'] ?? 0), (int) ($group['bars_needed'] ?? 0) * $stock);
        }

        return round($total, 1);
    }

    /**
     * @param array<int,mixed> $groups
     * @return array<string,string>
     */
    private static function verification(array $groups): array
    {
        $labels = [];
        foreach ($groups as $group) {
            if (is_array($group)) {
                $labels[] = (string) ($group['optimality'] ?? '');
            }
        }
        $proven = $labels !== [] && !array_diff($labels, ['PROVEN_OPTIMAL']);

        return [
            'calculation' => 'checked',
            'optimisation' => $proven ? 'proven' : 'best_found',
            // No amount of arithmetic proves the cut lengths are the right ones.
            'engineering_input' => 'not_checked',
        ];
    }

    private static function safeFilename(string $name): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $base = preg_replace('/[^A-Za-z0-9._ ()-]/', '_', $base) ?? 'schedule';
        return Text::cut(trim($base), 120) ?: 'schedule';
    }

    private static function uploadErrorMessage(int $error): string
    {
        return match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is larger than the server allows. Raise upload_max_filesize or split the schedule.',
            UPLOAD_ERR_PARTIAL => 'The upload stopped before it finished. Try again on a stable connection.',
            UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'The server could not write the upload to disk.',
            default => 'The upload failed before it reached the application.',
        };
    }

    /** @return array<string,int> */
    private static function mapping(mixed $value): array
    {
        $mapping = [];
        if (!is_array($value)) {
            return $mapping;
        }
        foreach ($value as $field => $column) {
            if (is_string($field) && (is_int($column) || (is_string($column) && ctype_digit($column)))) {
                $mapping[$field] = (int) $column;
            }
        }
        return $mapping;
    }

    private static function intOr(mixed $value, int $default): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }
        return $default;
    }

    private static function stringOr(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    private static function unitOr(mixed $value): string
    {
        return self::unitOrNull($value) ?? 'mm';
    }

    /** null means "nobody said", so the reader infers the unit itself. */
    private static function unitOrNull(mixed $value): ?string
    {
        return is_string($value) && in_array($value, ['mm', 'cm', 'm'], true) ? $value : null;
    }

    /** null means "pick the sheet that holds the schedule". */
    private static function sheetOrNull(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }
        return null;
    }
}
