<?php

declare(strict_types=1);

use App\Http\SchedulesApi;
use App\Import\ImportException;
use App\Import\RowValidator;
use App\Job\JobBuilder;
use App\Job\OptimisationService;
use App\Job\ResultValidator;
use App\Process\ProcessResult;
use App\Storage\FileStore;
use Tests\Assert;

require_once __DIR__ . '/Support/Fakes.php';

use function Tests\Support\fixture;

/** A throwaway store root, cleaned up when the suite ends. */
function test_store(): FileStore
{
    $root = sys_get_temp_dir() . '/axumatic-store-' . bin2hex(random_bytes(4));
    @mkdir($root, 0o777, true);
    register_shutdown_function(static function () use ($root): void {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($root);
    });
    return new FileStore($root);
}

/** An upload as PHP presents it once the bytes have landed in a temp file. */
function uploaded_schedule(string $filename = 'footing-schedule.xlsx'): array
{
    $tmp = sys_get_temp_dir() . '/upload-' . bin2hex(random_bytes(4)) . '.' . pathinfo($filename, PATHINFO_EXTENSION);
    copy(__DIR__ . '/../fixtures/bbs/footing-schedule.xlsx', $tmp);
    return [
        'name' => $filename,
        'tmp_name' => $tmp,
        'size' => (int) filesize($tmp),
        'error' => UPLOAD_ERR_OK,
    ];
}

function api(
    FileStore $store,
    \Tests\Support\FakeRunner $runner,
    ?\Tests\Support\FakeBbsReader $reader = null,
    array $overrides = [],
): SchedulesApi {
    $reader ??= new \Tests\Support\FakeBbsReader(
        ['format' => 'xlsx', 'sheets' => [[
            'index' => 0,
            'name' => 'Reinforcement Schedule',
            'detected_rows' => 12,
            'header' => ['row_index' => 2, 'columns' => ['length_mm' => 6], 'headers' => ['Footing ID'], 'missing' => []],
            'sample_rows' => [['F1', '2350']],
        ]]],
        fixture('parsed.json'),
    );

    $service = new OptimisationService(
        $reader,
        $runner,
        new RowValidator(),
        new JobBuilder(),
        new ResultValidator(),
        sys_get_temp_dir() . '/axumatic-api-jobs',
    );

    return new SchedulesApi(
        $store,
        $reader,
        $service,
        new RowValidator(),
        $overrides['maxUploadBytes'] ?? 10_485_760,
        static fn (string $path): bool => is_file($path),
    );
}

function engine_runner(): \Tests\Support\FakeRunner
{
    return new \Tests\Support\FakeRunner([
        new ProcessResult(0, json_encode(fixture('engine-12m.json'), JSON_THROW_ON_ERROR)),
    ]);
}

return [
    'uploading a workbook stores it and returns sheets plus a preview' => static function (): void {
        $store = test_store();
        $result = api($store, engine_runner())->upload(uploaded_schedule());

        Assert::same(32, strlen($result['upload']['id']));
        Assert::same('footing-schedule.xlsx', $result['upload']['filename']);
        Assert::same('xlsx', $result['format']);
        Assert::same(1, count($result['sheets']));
        Assert::same(104, $result['preview']['summary']['pieces']);
        Assert::same(8, $result['preview']['summary']['rows']);
        Assert::null($result['preview_error']);

        // The bytes and the record are on disk, and the record knows its sheet.
        $stored = $store->findUpload($result['upload']['id']);
        Assert::notNull($stored);
        Assert::same(104, $stored['stats']['pieces']);
        Assert::same('Reinforcement Schedule', $stored['sheet']['name']);
        Assert::notNull($store->sourcePath($stored));
        Assert::true(str_starts_with((string) $store->sourcePath($stored), $store->root()), 'source lives inside the store');
    },

    'delimited text is stored under the extension the parser can read' => static function (): void {
        $store = test_store();
        $result = api($store, engine_runner())->upload(uploaded_schedule('footing-schedule.txt'));

        Assert::same('footing-schedule.txt', $result['upload']['filename']);
        $stored = $store->findUpload($result['upload']['id']);
        Assert::notNull($stored);
        Assert::same('txt', $stored['extension']);
        Assert::true(str_ends_with((string) $store->sourcePath($stored), 'source.txt'));
    },

    'the upload is refused for every unusable file' => static function (): void {
        $store = test_store();
        $api = api($store, engine_runner());

        $cases = [
            'no file' => [null, 'E1001'],
            'wrong extension' => [['name' => 'plan.pdf', 'tmp_name' => '/tmp/x.pdf', 'size' => 10, 'error' => UPLOAD_ERR_OK], 'E1001'],
            'legacy binary Excel' => [['name' => 'plan.xls', 'tmp_name' => '/tmp/x.xls', 'size' => 10, 'error' => UPLOAD_ERR_OK], 'E1001'],
            'unadvertised delimiter' => [['name' => 'plan.tsv', 'tmp_name' => '/tmp/x.tsv', 'size' => 10, 'error' => UPLOAD_ERR_OK], 'E1001'],
            'partial upload' => [['name' => 'a.xlsx', 'tmp_name' => '/tmp/a.xlsx', 'size' => 1, 'error' => UPLOAD_ERR_PARTIAL], 'E1001'],
            'no tmp dir' => [['name' => 'a.xlsx', 'tmp_name' => '/tmp/a.xlsx', 'size' => 1, 'error' => UPLOAD_ERR_NO_TMP_DIR], 'E1001'],
            'php size limit' => [['name' => 'a.xlsx', 'tmp_name' => '/tmp/a.xlsx', 'size' => 1, 'error' => UPLOAD_ERR_INI_SIZE], 'E1002'],
            'file not really uploaded' => [['name' => 'a.xlsx', 'tmp_name' => '/nope/a.xlsx', 'size' => 1, 'error' => UPLOAD_ERR_OK], 'E1001'],
        ];

        foreach ($cases as $label => [$file, $expected]) {
            $thrown = Assert::throws(static fn () => $api->upload($file), $label);
            Assert::same($expected, $thrown->errorCode, $label);
        }

        Assert::same([], $store->listUploads(), 'a refused upload must not be stored');
    },

    'an oversize file is refused before it is read' => static function (): void {
        $store = test_store();
        $api = api($store, engine_runner(), null, ['maxUploadBytes' => 1024]);
        $file = uploaded_schedule();

        $thrown = Assert::throws(static fn () => $api->upload($file), 'expected E1002');
        Assert::same('E1002', $thrown->errorCode);
        Assert::contains('0.0 MB', $thrown->detail);
    },

    'a sheet with no findable header is stored with a mapping prompt, not lost' => static function (): void {
        $store = test_store();
        $reader = new \Tests\Support\FakeBbsReader(
            ['format' => 'xlsx', 'sheets' => [['index' => 0, 'name' => 'Sheet1']]],
            [],
            null,
            new ImportException('E2001', 'no row looks like a schedule header'),
        );

        $result = api($store, engine_runner(), $reader)->upload(uploaded_schedule());

        Assert::null($result['preview']);
        Assert::same('E2001', $result['preview_error']['code']);
        Assert::notNull($store->findUpload($result['upload']['id']), 'the file is still stored');
    },

    'the upload reads the workbook without being told which sheet or unit' => static function (): void {
        $store = test_store();
        $reader = new \Tests\Support\FakeBbsReader([], fixture('parsed.json'));
        $result = api($store, engine_runner(), $reader)->upload(uploaded_schedule());

        $call = $reader->calls[count($reader->calls) - 1];
        Assert::same('parse', $call['method']);
        Assert::null($call['sheet'], 'the reader picks the worksheet');
        Assert::null($call['unit'], 'the reader infers the unit');
        Assert::same([], $call['mapping'], 'no hand mapping on the automatic path');
        Assert::notNull($result['preview']);
    },

    'answering the unit question re-reads with that answer' => static function (): void {
        $store = test_store();
        $reader = new \Tests\Support\FakeBbsReader([], fixture('parsed.json'));
        $api = api($store, engine_runner(), $reader);
        $id = $api->upload(uploaded_schedule())['upload']['id'];

        $api->preview($id, ['length_unit' => 'cm']);

        $call = $reader->calls[count($reader->calls) - 1];
        Assert::same('cm', $call['unit']);
        Assert::null($call['sheet'], 'answering the unit does not pin the sheet');
    },

    'preview carries an unread-block answer into the reader' => static function (): void {
        $store = test_store();
        $reader = new \Tests\Support\FakeBbsReader([], fixture('parsed.json'));
        $api = api($store, engine_runner(), $reader);
        $id = $api->upload(uploaded_schedule())['upload']['id'];

        $api->preview($id, ['incomplete' => 'include_rest']);

        $call = $reader->calls[count($reader->calls) - 1];
        Assert::same('include_rest', $call['incomplete']);
        Assert::null($call['sheet'], 'carrying this answer does not pin a worksheet');
    },

    'preview re-reads one sheet with the operator mapping' => static function (): void {
        $store = test_store();
        $reader = new \Tests\Support\FakeBbsReader([], fixture('parsed.json'));
        $api = api($store, engine_runner(), $reader);
        $id = $api->upload(uploaded_schedule())['upload']['id'];

        $result = $api->preview($id, [
            'sheet_index' => 0,
            'mapping' => ['length_mm' => 6, 'quantity' => 5],
            'default_grade' => 'B500BWR',
            'length_unit' => 'm',
        ]);

        Assert::same(104, $result['preview']['summary']['pieces']);
        $call = $reader->calls[count($reader->calls) - 1];
        Assert::same('parse', $call['method']);
        Assert::same(['length_mm' => 6, 'quantity' => 5], $call['mapping']);
        Assert::same('B500BWR', $call['grade']);
        Assert::same('m', $call['unit']);
    },

    'optimising returns and stores a plan with the bar count' => static function (): void {
        $store = test_store();
        $api = api($store, engine_runner());
        $id = $api->upload(uploaded_schedule())['upload']['id'];

        $result = $api->optimise(['upload_id' => $id, 'stock_len_mm' => 12000]);

        Assert::same(23, $result['plan']['bars_needed']);
        Assert::same(104, $result['plan']['pieces']);
        Assert::same(12000, $result['plan']['stock_len_mm']);
        Assert::same(['PROVEN_OPTIMAL'], $result['plan']['optimality']);
        Assert::contains('23 bars of 12 000 mm', $result['plan']['answer']);
        Assert::same($id, $result['plan']['upload_id']);
        Assert::same('footing-schedule.xlsx', $result['plan']['filename']);

        // The cutting list travels with the plan (the UI draws bars from it).
        Assert::same(2, count($result['plan']['groups']));
        Assert::true(count($result['plan']['groups'][0]['bars']) === 16);

        $stored = $store->findPlan($result['plan']['id']);
        Assert::notNull($stored);
        Assert::same(23, $stored['summary']['bars_needed']);
        Assert::same(64, strlen((string) $stored['fingerprint']));
    },

    'editing a plan replaces the same project and retains its import answers' => static function (): void {
        $store = test_store();
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode(fixture('engine-12m.json'), JSON_THROW_ON_ERROR)),
            new ProcessResult(0, json_encode(fixture('engine-6m.json'), JSON_THROW_ON_ERROR)),
        ]);
        $reader = new \Tests\Support\FakeBbsReader([], fixture('parsed.json'));
        $api = api($store, $runner, $reader);
        $id = $api->upload(uploaded_schedule())['upload']['id'];
        $first = $api->optimise([
            'upload_id' => $id,
            'stock_len_mm' => 12000,
            'mapping' => ['length_mm' => 6],
            'length_unit' => 'mm',
        ])['plan'];
        $created = $store->findPlan($first['id']);

        $unchanged = $api->update($first['id'], ['stock_len_mm' => 12000]);
        Assert::true($unchanged['reused'], 'defaults omitted at creation do not cause a second solve');
        Assert::same(1, count($runner->calls));

        $updated = $api->update($first['id'], ['stock_len_mm' => 6000])['plan'];

        Assert::same($first['id'], $updated['id'], 'editing keeps the project identity');
        Assert::same(6000, $updated['stock_len_mm']);
        Assert::same(52, $updated['bars_needed']);
        Assert::same(1, count($store->listPlans()), 'an edit does not add a second project');
        $stored = $store->findPlan($first['id']);
        Assert::notNull($stored);
        Assert::same($created['created_at'], $stored['created_at']);
        Assert::same(['length_mm' => 6], $stored['import']['mapping']);
        Assert::same('mm', $stored['import']['length_unit']);
        Assert::same(6000, $stored['params']['stock_len_mm']);
        Assert::notNull($updated['updated_at']);
        $call = $reader->calls[count($reader->calls) - 1];
        Assert::same(['length_mm' => 6], $call['mapping'], 'the stored mapping is reused');
        Assert::same('mm', $call['unit'], 'the stored unit answer is reused');

        $again = $api->update($first['id'], ['stock_len_mm' => 6000]);
        Assert::true($again['reused'], 'an unchanged edit does not run the solver again');
        Assert::same(2, count($runner->calls));

        $thrown = Assert::throws(static fn () => $api->update(str_repeat('a', 32), []));
        Assert::same('E1006', $thrown->errorCode);
    },

    'a missing source keeps the saved plan readable but refuses to edit it' => static function (): void {
        $store = test_store();
        $api = api($store, engine_runner());
        $uploadId = $api->upload(uploaded_schedule())['upload']['id'];
        $plan = $api->optimise(['upload_id' => $uploadId, 'stock_len_mm' => 12000])['plan'];
        $upload = $store->findUpload($uploadId);
        Assert::notNull($upload);
        $source = $store->sourcePath($upload);
        Assert::notNull($source);
        unlink($source);

        Assert::false($api->plan($plan['id'])['plan']['source_available']);
        Assert::false($api->uploads()['uploads'][0]['source_available']);
        Assert::same(1, count($store->listPlans()), 'the saved answer remains available');

        $thrown = Assert::throws(static fn () => $api->update($plan['id'], ['stock_len_mm' => 6000]));
        Assert::same('E1005', $thrown->errorCode);
        Assert::notNull($store->findPlan($plan['id']), 'a refused edit must not delete the project');
    },

    'a stock-length comparison is temporary until the operator chooses a plan' => static function (): void {
        $store = test_store();
        $runner = engine_runner();
        $runner->queue(new ProcessResult(0, json_encode(fixture('engine-12m.json'), JSON_THROW_ON_ERROR)));
        $api = api($store, $runner);
        $id = $api->upload(uploaded_schedule())['upload']['id'];

        $comparison = $api->optimise(['upload_id' => $id, 'stock_len_mm' => 12000, 'save_plan' => false]);
        Assert::false($comparison['saved']);
        Assert::same('', $comparison['plan']['id']);
        Assert::same([], $store->listPlans());

        $selected = $api->optimise(['upload_id' => $id, 'stock_len_mm' => 12000]);
        Assert::same(23, $selected['plan']['bars_needed']);
        Assert::same(1, count($store->listPlans()));
        Assert::notNull($store->findPlan($selected['plan']['id']));
    },

    'a plan reports three verification levels and both masses' => static function (): void {
        $api = api(test_store(), engine_runner());
        $id = $api->upload(uploaded_schedule())['upload']['id'];

        $plan = $api->optimise(['upload_id' => $id, 'stock_len_mm' => 12000])['plan'];

        // Arithmetic is checked, the minimum is proven, the drawing is not this
        // tool's claim to make (ADR-0011).
        Assert::same(
            ['calculation' => 'checked', 'optimisation' => 'proven', 'engineering_input' => 'not_checked'],
            $plan['verification']
        );

        // What is cut and what is bought are different numbers, and both travel.
        Assert::true(abs($plan['weight_kg'] - 284.3) < 0.2, 'pieces mass, got ' . $plan['weight_kg']);
        Assert::true(abs($plan['stock_weight_kg'] - 303.4) < 0.2, 'bought mass, got ' . $plan['stock_weight_kg']);
    },

    'optimising an unknown schedule is a 404-style catalogue error' => static function (): void {
        $api = api(test_store(), engine_runner());
        $thrown = Assert::throws(static fn () => $api->optimise(['upload_id' => str_repeat('a', 32)]));
        Assert::same('E1005', $thrown->errorCode);

        $thrown = Assert::throws(static fn () => $api->optimise(['upload_id' => '../../etc/passwd']));
        Assert::same('E1005', $thrown->errorCode, 'ids never reach the filesystem');
    },

    'the plan list and the schedule list are newest-first and join filenames' => static function (): void {
        $store = test_store();
        $runner = engine_runner();
        // The 6 m plan is a real engine run for the same schedule (52 bars).
        $runner->queue(new ProcessResult(0, json_encode(fixture('engine-6m.json'), JSON_THROW_ON_ERROR)));
        $api = api($store, $runner);
        $id = $api->upload(uploaded_schedule('site-a.xlsx'))['upload']['id'];
        $first = $api->optimise(['upload_id' => $id, 'stock_len_mm' => 12000])['plan'];
        $second = $api->optimise(['upload_id' => $id, 'stock_len_mm' => 6000])['plan'];

        $plans = $api->plans()['plans'];
        Assert::same(2, count($plans));
        Assert::same($second['id'], $plans[0]['id'], 'newest first');
        Assert::same('site-a.xlsx', $plans[0]['filename']);
        Assert::same(52, $plans[0]['bars_needed'], 'the newest plan is the 6 m one');
        Assert::same(6000, $plans[0]['stock_len_mm']);
        Assert::false(isset($plans[0]['groups']), 'the list view stays small');

        $uploads = $api->uploads()['uploads'];
        Assert::same(1, count($uploads));
        Assert::same($id, $uploads[0]['id']);
        Assert::notNull($uploads[0]['bars_needed'], 'the list shows the latest bar count');

        $full = $api->plan($first['id'])['plan'];
        Assert::true(isset($full['groups'][0]['bars'][0]['pieces_mm']), 'the detail view carries the cutting list');
    },

    'the same file imported twice is one row in the list, and says so' => static function (): void {
        $store = test_store();
        $api = api($store, engine_runner());

        $first = $api->upload(uploaded_schedule('messy-import.xlsx'))['upload']['id'];
        $second = $api->upload(uploaded_schedule('messy-import.xlsx'))['upload']['id'];
        // Same bytes, different name: still the same schedule.
        $third = $api->upload(uploaded_schedule('messy-import-copy.xlsx'))['upload']['id'];

        $uploads = $api->uploads()['uploads'];
        Assert::same(1, count($uploads), 'one file is one row');
        Assert::same(3, $uploads[0]['copies']);
        $ids = $uploads[0]['copy_ids'];
        sort($ids);
        $expected = [$first, $second, $third];
        sort($expected);
        Assert::same($expected, $ids, 'every copy stays reachable');
        Assert::true(in_array($uploads[0]['id'], $ids, true), 'the row is one of the copies');

        // A plan made on any copy shows on the one row.
        api($store, engine_runner())->optimise(['upload_id' => $third, 'stock_len_mm' => 12000]);
        Assert::notNull($api->uploads()['uploads'][0]['bars_needed']);

        // The same bytes under another name are still one row.
        $api->upload(uploaded_schedule('dark-copy.xlsx'));
        $uploads = $api->uploads()['uploads'];
        Assert::same(1, count($uploads));
        Assert::same(4, $uploads[0]['copies']);

        // A file with different content is a different row.
        $csv = sys_get_temp_dir() . '/other-' . bin2hex(random_bytes(4)) . '.csv';
        file_put_contents($csv, "Mark,Length\nA1,2400\n");
        $api->upload([
            'name' => 'other-schedule.csv',
            'tmp_name' => $csv,
            'size' => (int) filesize($csv),
            'error' => UPLOAD_ERR_OK,
        ]);
        $uploads = $api->uploads()['uploads'];
        Assert::same(2, count($uploads));
        Assert::same('other-schedule.csv', $uploads[0]['filename']);
        Assert::same(1, $uploads[0]['copies']);
    },

    'a partly-read workbook cannot be planned until the operator says so' => static function (): void {
        $store = test_store();

        // The reader found a block it could not read: no quantity column, two
        // rows inside it, 76 pieces that are not in the payload.
        $half = fixture('parsed.json');
        $half['tables_incomplete'] = [
            ['sheet_index' => 0, 'sheet_name' => 'Reinforcement Schedule', 'header_row' => 7,
             'missing' => ['quantity'], 'has' => ['diameter_mm', 'length_mm'], 'inferred' => [], 'segment' => null],
        ];
        $half['attention'] = [[
            'code' => 'table_incomplete',
            'kind' => 'tables',
            'severity' => 'action',
            'tables' => $half['tables_incomplete'],
            'question' => 'Nothing can be planned from a block that could not be read. '
                . 'Plan the rest of the schedule without it?',
            'options' => [['value' => 'include_rest', 'label' => 'Plan the rest of the schedule']],
        ]];
        $half['stats']['blocks_unread'] = 1;

        $reader = new \Tests\Support\FakeBbsReader(
            ['format' => 'xlsx', 'sheets' => [[
                'index' => 0,
                'name' => 'Reinforcement Schedule',
                'detected_rows' => 8,
                'header' => ['row_index' => 2, 'columns' => ['length_mm' => 6], 'headers' => ['Footing ID'], 'missing' => []],
                'sample_rows' => [],
            ]]],
            $half,
        );
        $api = api($store, engine_runner(), $reader);
        $id = $api->upload(uploaded_schedule('half.xlsx'))['upload']['id'];

        // Unanswered, the plan is refused — with the reader's own question, not a
        // generic sentence. Planning the readable half would look like a plan for
        // the whole workbook.
        $thrown = Assert::throws(static fn () => $api->optimise(['upload_id' => $id]));
        Assert::same('E2009', $thrown->errorCode);
        Assert::contains('could not be read', $thrown->getMessage());

        // Answered, the plan is built and the record says what it covers.
        $plan = $api->optimise(['upload_id' => $id, 'incomplete' => 'include_rest'])['plan'];
        Assert::same(1, $plan['coverage']['blocks_unread']);
        Assert::notNull($plan['coverage']['pieces'], 'what the plan covers travels with it');
        Assert::same(1, $plan['coverage']['blocks_unread'], 'and the view keeps it');

        // The answer reached the reader as an answer, and nothing else did.
        $calls = array_values(array_filter($reader->calls, static fn ($call): bool => $call['method'] === 'parse'));
        Assert::same('include_rest', $calls[array_key_last($calls)]['incomplete']);

        // The stored plan keeps it too, so the PDF and the workbook can say it.
        $stored = $api->plan($plan['id'])['plan'];
        Assert::same(1, $stored['coverage']['blocks_unread']);
    },

    'a workbook whose own total does not add up carries the warning into the plan' => static function (): void {
        // The sheet prints "GRAND TOTAL 104 pcs"; the rows that were read hold 28.
        // Nothing in the plan is wrong — the optimiser did exactly what it was
        // asked — but the plan covers a quarter of the schedule, and every surface
        // that shows it has to say so.
        $store = test_store();
        $short = fixture('parsed.json');
        $short['totals'] = [
            'agree' => false,
            'checked' => 1,
            'figures' => [[
                'source_row' => 12, 'label' => 'GRAND TOTAL', 'value' => 208.0, 'diameter_mm' => null,
                'state' => 'disagree', 'unit' => 'pcs', 'read' => 104.0, 'expected_pieces' => 104,
            ]],
            'mismatches' => [[
                'source_row' => 12, 'label' => 'GRAND TOTAL', 'value' => 208.0, 'diameter_mm' => null,
                'state' => 'disagree', 'unit' => 'pcs', 'read' => 104.0, 'expected_pieces' => 104,
            ]],
        ];
        $short['stats']['totals_agree'] = false;
        $short['stats']['totals_checked'] = 1;

        $api = api($store, engine_runner(), new \Tests\Support\FakeBbsReader(
            ['format' => 'xlsx', 'sheets' => []],
            $short,
        ));
        $id = $api->upload(uploaded_schedule('short.xlsx'))['upload']['id'];

        $plan = $api->optimise(['upload_id' => $id])['plan'];

        Assert::same(false, $plan['coverage']['totals_agree']);
        Assert::same('GRAND TOTAL', $plan['coverage']['totals_expected']['label']);
        Assert::same(208.0, $plan['coverage']['totals_expected']['value']);
        Assert::same(104.0, $plan['coverage']['totals_expected']['read']);

        // Stored with the plan, so the PDF, workbook and screen can present it.
        $stored = $api->plan($plan['id'])['plan'];
        Assert::same(false, $stored['coverage']['totals_agree']);
        Assert::contains('the sheet says 208 pieces', \App\Job\PlanText::coverageNote($stored));
    },

    'a plan that does not exist is E1006' => static function (): void {
        $api = api(test_store(), engine_runner());
        $thrown = Assert::throws(static fn () => $api->plan(str_repeat('b', 32)));
        Assert::same('E1006', $thrown->errorCode);
    },

    'an engine failure inside a run surfaces as E3004 and stores nothing' => static function (): void {
        $store = test_store();
        $api = api($store, new \Tests\Support\FakeRunner([new ProcessResult(0, '')]));
        $id = $api->upload(uploaded_schedule())['upload']['id'];

        $thrown = Assert::throws(static fn () => $api->optimise(['upload_id' => $id]));
        Assert::same('E3004', $thrown->errorCode);
        Assert::same([], $store->listPlans(), 'a failed run is not history');
    },

    'the same request twice solves once and hands back the same plan' => static function (): void {
        $store = test_store();
        $runner = engine_runner();   // exactly one result queued
        $api = api($store, $runner);
        $id = $api->upload(uploaded_schedule())['upload']['id'];

        $first = $api->optimise(['upload_id' => $id, 'stock_len_mm' => 12000]);
        $second = $api->optimise(['upload_id' => $id, 'stock_len_mm' => 12000]);

        Assert::same($first['plan']['id'], $second['plan']['id'], 'the same request must not create a second plan');
        Assert::same(false, $first['reused']);
        Assert::same(true, $second['reused']);
        Assert::same(1, count($runner->calls), 'a second click must not start the engine again');
        Assert::same(1, count($store->listPlans()), 'one request, one stored plan');
    },

    'automatic and explicitly scoped imports do not share a cached plan' => static function (): void {
        $store = test_store();
        $result = static fn () => new ProcessResult(
            0,
            json_encode(fixture('engine-12m.json'), JSON_THROW_ON_ERROR)
        );
        $runner = new \Tests\Support\FakeRunner([$result(), $result(), $result()]);
        $api = api($store, $runner);
        $id = $api->upload(uploaded_schedule())['upload']['id'];

        $automatic = $api->optimise(['upload_id' => $id, 'stock_len_mm' => 12000]);
        // Each of these changes only one part of the reader scope. Neither is
        // the same question as the automatic, workbook-wide import.
        $unit = $api->optimise([
            'upload_id' => $id, 'stock_len_mm' => 12000, 'length_unit' => 'mm',
        ]);
        $sheet = $api->optimise([
            'upload_id' => $id, 'stock_len_mm' => 12000, 'sheet_index' => 0,
        ]);

        Assert::false($unit['reused'], 'an explicit unit is not an inferred unit');
        Assert::false($sheet['reused'], 'an explicit sheet is not workbook-wide import');
        Assert::same(3, count($runner->calls));
        Assert::same(3, count($store->listPlans()));

        $automaticAgain = $api->optimise(['upload_id' => $id, 'stock_len_mm' => 12000]);
        Assert::true($automaticAgain['reused']);
        Assert::same($automatic['plan']['id'], $automaticAgain['plan']['id']);
        Assert::same(3, count($runner->calls), 'the automatic request still caches normally');
    },

    'a different request still solves again' => static function (): void {
        $store = test_store();
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode(fixture('engine-12m.json'), JSON_THROW_ON_ERROR)),
            new ProcessResult(0, json_encode(fixture('engine-6m.json'), JSON_THROW_ON_ERROR)),
        ]);
        $api = api($store, $runner);
        $id = $api->upload(uploaded_schedule())['upload']['id'];

        $twelve = $api->optimise(['upload_id' => $id, 'stock_len_mm' => 12000]);
        // Same schedule, different bar length: a genuinely different question.
        $six = $api->optimise(['upload_id' => $id, 'stock_len_mm' => 6000]);

        Assert::false($twelve['plan']['id'] === $six['plan']['id']);
        Assert::same(false, $six['reused']);
        Assert::same(2, count($runner->calls));
        Assert::same(2, count($store->listPlans()));
    },

    'answering the unread-block question is a different request, not a cache hit' => static function (): void {
        // The answer decides whether a block is in the plan. Reusing the plan
        // solved without it would hand an operator who never agreed to a partial
        // plan exactly that — or hand the partial plan to someone who expects the
        // whole schedule.
        $store = test_store();
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode(fixture('engine-12m.json'), JSON_THROW_ON_ERROR)),
            new ProcessResult(0, json_encode(fixture('engine-12m.json'), JSON_THROW_ON_ERROR)),
        ]);
        $api = api($store, $runner);
        $id = $api->upload(uploaded_schedule())['upload']['id'];

        $plain = $api->optimise(['upload_id' => $id, 'stock_len_mm' => 12000]);
        $answered = $api->optimise([
            'upload_id' => $id,
            'stock_len_mm' => 12000,
            'incomplete' => 'include_rest',
        ]);

        Assert::false($plain['plan']['id'] === $answered['plan']['id']);
        Assert::same(false, $answered['reused']);
        Assert::same(2, count($runner->calls), 'a different answer is a different question');
        Assert::same(2, count($store->listPlans()));
    },

    'a second click while the first is still solving is E3002' => static function (): void {
        $store = test_store();
        $api = api($store, engine_runner());
        $id = $api->upload(uploaded_schedule())['upload']['id'];

        // Somebody else holds the solve lock for this upload.
        Assert::true($store->acquireLock('solve:' . $id));

        $thrown = Assert::throws(static fn () => $api->optimise(['upload_id' => $id]));
        Assert::same('E3002', $thrown->errorCode, 'two engines must not run at once');
        Assert::same([], $store->listPlans(), 'a refused run is not history');

        // Once the lock is gone the same request goes through.
        $store->releaseLock('solve:' . $id);
        Assert::same(23, $api->optimise(['upload_id' => $id])['plan']['bars_needed']);
    },

    'the lock is released even when the run fails' => static function (): void {
        $store = test_store();
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(137, '', 'Killed'),
            new ProcessResult(0, json_encode(fixture('engine-12m.json'), JSON_THROW_ON_ERROR)),
        ]);
        $api = api($store, $runner);
        $id = $api->upload(uploaded_schedule())['upload']['id'];

        $thrown = Assert::throws(static fn () => $api->optimise(['upload_id' => $id]));
        Assert::same('E3005', $thrown->errorCode);

        // A dead engine must not wedge the schedule for the next try.
        Assert::true($store->acquireLock('solve:' . $id), 'the failed run must have released its lock');
        $store->releaseLock('solve:' . $id);
        Assert::same(23, $api->optimise(['upload_id' => $id])['plan']['bars_needed']);
    },

    'an abandoned lock is stolen so a crashed run cannot wedge a schedule' => static function (): void {
        $store = test_store();

        Assert::true($store->acquireLock('solve:test'));
        Assert::false($store->acquireLock('solve:test'), 'a held lock must refuse a second holder');

        // Simulate a PHP process that died mid-solve: the file stays, untouched.
        $files = glob($store->root() . '/locks/*.lock') ?: [];
        Assert::same(1, count($files));
        touch($files[0], time() - 600);

        Assert::true($store->acquireLock('solve:test', 120), 'a stale lock must be stolen');
        $store->releaseLock('solve:test');
        Assert::true($store->acquireLock('solve:test'), 'release makes the lock takeable again');
        $store->releaseLock('solve:test');
        Assert::false(is_file($files[0]), 'releasing removes the file');
    },
];
