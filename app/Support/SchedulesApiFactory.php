<?php

declare(strict_types=1);

namespace App\Support;

use App\Http\SchedulesApi;
use App\Import\BbsReader;
use App\Import\PythonBbsReader;
use App\Import\RowValidator;
use App\Job\JobBuilder;
use App\Job\OptimisationService;
use App\Job\ResultValidator;
use App\Process\PythonRunner;
use App\Storage\FileStore;
use Closure;

/**
 * Build the existing schedule service for one resolved private owner.
 *
 * This accepts the dependency-free Config used by public/index.php. The
 * Laravel route layer loads the same config/app.php file, so limits, storage
 * paths, Python settings and defaults do not drift between the two entry
 * points. No service is constructed until authentication has succeeded.
 */
final class SchedulesApiFactory
{
    public function __construct(private readonly ?BbsReader $reader = null)
    {
    }

    public function make(
        Config $config,
        string $ownerId,
        ?Closure $isUploadedFile = null,
    ): SchedulesApi {
        $base = dirname(__DIR__, 2);
        $runner = PythonRunner::fromConfig($config);
        $reader = $this->reader ?? new PythonBbsReader(
            $runner,
            (float) $config->getInt('python.wall_deadline_s', 60),
        );
        $validator = static fn (): RowValidator => RowValidator::fromConfig($config);

        $service = new OptimisationService(
            $reader,
            $runner,
            $validator(),
            new JobBuilder(
                $config->getInt('limits.max_groups', 20),
                $config->getInt('limits.max_pieces', 20000),
            ),
            new ResultValidator(),
            $config->getString('paths.jobs', $base.'/storage/jobs'),
            (float) $config->getInt('python.time_budget_s', 30),
            (float) $config->getInt('python.wall_deadline_s', 60),
            $config->getInt('defaults.kerf_mm', 5),
            $config->getInt('defaults.trim_mm', 20),
            $config->getInt('defaults.min_reusable_offcut_mm', 1000),
        );

        return new SchedulesApi(
            new FileStore($config->getString('paths.storage', $base.'/storage')),
            $reader,
            $service,
            $validator(),
            $config->getInt('limits.max_upload_bytes', 10_485_760),
            $isUploadedFile,
            $ownerId,
        );
    }
}
