<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The single source of error codes, their HTTP status and their user-facing
 * message (docs/SYSTEM-DESIGN.md §7). Anything that shows a message to a user
 * takes it from here — never from an exception.
 */
final class ErrorCatalog
{
    /** @var array<string,array{status:int,message:string}> */
    private const CODES = [
        'E1001' => ['status' => 422, 'message' => 'Only .xlsx, .xlsm, .csv and .txt files are supported.'],
        'E1002' => ['status' => 413, 'message' => 'This file is larger than 10 MB. Split the schedule by structure or storey.'],
        'E1003' => ['status' => 422, 'message' => 'This file could not be read as a schedule.'],
        'E1004' => ['status' => 422, 'message' => 'Remove the password protection and upload again.'],
        'E1010' => ['status' => 422, 'message' => 'That is a cutting plan this app wrote, not a bar bending schedule. Upload the schedule it was made from.'],
        'E2001' => ['status' => 422, 'message' => 'Could not find a header row. Choose the row that contains the column titles.'],
        'E2002' => ['status' => 422, 'message' => 'Map at least one length column and one quantity column.'],
        'E2003' => ['status' => 422, 'message' => 'Some rows have errors. Fix them or exclude them to continue.'],
        'E2004' => ['status' => 422, 'message' => 'No rows are selected for optimisation.'],
        'E1005' => ['status' => 404, 'message' => 'That schedule is not in the workspace any more. Upload it again.'],
        'E1006' => ['status' => 404, 'message' => 'That plan does not exist. Import the schedule again.'],
        'E2005' => ['status' => 422, 'message' => 'The bar length, kerf, end trim or minimum offcut is not a valid setting.'],
        'E2008' => ['status' => 422, 'message' => 'The request was not understood. Reload the page and try again.'],
        'E2009' => ['status' => 422, 'message' => 'Answer the question the import is asking before building the plan.'],
        'E2007' => ['status' => 422, 'message' => 'This schedule is too big for one run. Split it by structure or storey.'],
        'E3001' => ['status' => 422, 'message' => 'A cut does not fit the chosen bar length with kerf and end trim. Choose a longer bar.'],
        'E3002' => ['status' => 429, 'message' => 'Another optimisation is running. Try again shortly.'],
        'E3003' => ['status' => 504, 'message' => 'The optimisation took too long and was stopped. Try a smaller schedule or a single diameter group.'],
        'E3004' => ['status' => 500, 'message' => 'The optimiser returned an unusable result. This has been logged.'],
        'E3005' => ['status' => 503, 'message' => 'The optimisation engine is not available on this server.'],
        'E4001' => ['status' => 507, 'message' => 'Storage is full. Remove old schedules and try again.'],
        'E4101' => ['status' => 401, 'message' => 'Connect this device before using the saved-project workspace.'],
        'E4102' => ['status' => 401, 'message' => 'The device credential is invalid, expired or revoked.'],
        'E4103' => ['status' => 403, 'message' => 'Device pairing is disabled on this server.'],
        'E4104' => ['status' => 422, 'message' => 'The pairing code is invalid, expired, already used, or belongs to another device.'],
        'E4105' => ['status' => 429, 'message' => 'Too many device pairing attempts. Wait a few minutes and try again.'],
        'E5001' => ['status' => 500, 'message' => 'The report could not be generated. Try again or download the Excel version.'],
    ];

    public const GENERIC = 'E9000';

    public static function has(string $code): bool
    {
        return array_key_exists($code, self::CODES);
    }

    public static function httpStatus(string $code): int
    {
        return self::CODES[$code]['status'] ?? 500;
    }

    public static function message(string $code): string
    {
        return self::CODES[$code]['message'] ?? 'Something went wrong. This has been logged.';
    }

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(self::CODES);
    }
}
