<?php

declare(strict_types=1);

use App\Support\MigrationSet;
use Tests\Assert;

return [
    'accepts the project naming convention' => static function (): void {
        Assert::true(MigrationSet::isValidName('0001_uploads_and_schedule.sql'));
        Assert::true(MigrationSet::isValidName('0002_optimisations.sql'));
    },

    'rejects names that would break ordering' => static function (): void {
        foreach (['uploads.sql', '1_uploads.sql', '0001-Uploads.sql', '0001_Uploads.sql',
                  '0001_uploads_and_schedule.SQL', '0001_uploads or drop.sql', '../0001_x.sql'] as $bad) {
            Assert::false(MigrationSet::isValidName($bad), 'accepted invalid name: ' . $bad);
        }
    },

    'plans pending files in numeric order' => static function (): void {
        // Deliberately supplied out of order and with a gap in the middle.
        $plan = MigrationSet::plan([
            '0010_third.sql' => 'SELECT 3;',
            '0002_first.sql' => 'SELECT 1;',
            '0005_second.sql' => 'SELECT 2;',
        ], []);

        Assert::same(['0002_first.sql', '0005_second.sql', '0010_third.sql'], array_column($plan['steps'], 'name'));
        Assert::same(['pending', 'pending', 'pending'], array_column($plan['steps'], 'state'));
        Assert::same(3, $plan['pending']);
        Assert::false($plan['blocked']);
        Assert::same([], $plan['problems']);
    },

    'recognises applied files by checksum' => static function (): void {
        $sql = "CREATE TABLE t (id INT);\n";
        $plan = MigrationSet::plan(['0001_a.sql' => $sql], ['0001_a.sql' => MigrationSet::checksum($sql)]);

        Assert::same('applied', $plan['steps'][0]['state']);
        Assert::same(0, $plan['pending']);
        Assert::false($plan['blocked']);
    },

    'blocks the run when an applied file changed' => static function (): void {
        $plan = MigrationSet::plan(
            ['0001_a.sql' => "CREATE TABLE t (id INT, extra INT);\n"],
            ['0001_a.sql' => MigrationSet::checksum("CREATE TABLE t (id INT);\n")]
        );

        Assert::same('changed', $plan['steps'][0]['state']);
        Assert::true($plan['blocked'], 'a modified applied migration must block the run');
        Assert::contains('add a new migration', $plan['problems'][0]);
    },

    'blocks the run on an invalid file name' => static function (): void {
        $plan = MigrationSet::plan(['bad name.sql' => 'SELECT 1;'], []);
        Assert::same('invalid', $plan['steps'][0]['state']);
        Assert::true($plan['blocked']);
    },

    'checksums differ for whitespace-only changes' => static function (): void {
        // Line endings are not normalised: CRLF and LF must not look identical,
        // otherwise a Windows edit could silently pass the immutability check.
        Assert::false(
            hash_equals(MigrationSet::checksum("SELECT 1;\n"), MigrationSet::checksum("SELECT 1;\r\n")),
            'checksum ignored a line-ending change'
        );
        Assert::same(MigrationSet::checksum('SELECT 1;'), MigrationSet::checksum('SELECT 1;'));
    },

    'every shipped migration plans cleanly' => static function (): void {
        $dir = dirname(__DIR__, 2) . '/database/migrations';
        $paths = glob($dir . '/*.sql') ?: [];
        Assert::true(count($paths) >= 3, 'expected the three shipped migrations');

        $contents = [];
        foreach ($paths as $path) {
            $contents[basename($path)] = (string) file_get_contents($path);
        }

        $plan = MigrationSet::plan($contents, []);
        Assert::false($plan['blocked'], 'shipped migrations have plan problems: ' . implode('; ', $plan['problems']));
        Assert::same(count($paths), $plan['pending']);

        // Re-planning after a successful run must be a pure no-op.
        $applied = [];
        foreach ($plan['steps'] as $step) {
            $applied[$step['name']] = $step['checksum'];
        }
        $second = MigrationSet::plan($contents, $applied);
        Assert::same(0, $second['pending']);
        Assert::same(['applied', 'applied', 'applied'], array_slice(array_column($second['steps'], 'state'), 0, 3));
    },
];
