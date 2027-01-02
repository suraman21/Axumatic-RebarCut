<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Uuid;
use App\Http\ApiResponse;
use App\Http\Request as LegacyRequest;
use App\Http\SchedulesApi;
use App\Job\PlanCsv;
use App\Models\User;
use App\Pdf\CuttingPlanPdf;
use App\Spreadsheet\CuttingPlanWorkbook;
use App\Support\Config;
use App\Support\SchedulesApiFactory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Laravel-side adapter for the existing schedule API contract.
 *
 * These routes run through Laravel's active front controller; the legacy
 * implementation remains only for the explicit rollback setting. They reuse
 * SchedulesApi and its owner checks instead of introducing a second data model.
 */
final class ProjectController extends Controller
{
    public function __construct(private readonly SchedulesApiFactory $apiFactory)
    {
    }

    public function uploads(Request $request): Response
    {
        return $this->respond(fn (): array => $this->api($request)->uploads());
    }

    public function upload(Request $request): Response
    {
        if (!LegacyRequest::sameOrigin($request->headers->get('Origin'), $request->getHttpHost())) {
            return $this->response(ApiResponse::refuse('E2008', 'Cross-site upload refused.'));
        }

        $file = $request->file('file');
        $payload = $file instanceof UploadedFile ? [
            'name' => $file->getClientOriginalName(),
            'tmp_name' => $file->getPathname(),
            'size' => $file->getSize(),
            'error' => $file->getError(),
        ] : null;
        $uploadCheck = $file instanceof UploadedFile
            ? static fn (string $path): bool => $file->isValid() && $file->getPathname() === $path
            : null;

        return $this->respond(
            fn (): array => $this->api($request, $uploadCheck)->upload($payload),
            201,
        );
    }

    public function preview(Request $request, string $id): Response
    {
        return $this->respond(
            fn (): array => $this->api($request)->preview($id, $this->jsonBody($request)),
        );
    }

    public function optimise(Request $request): Response
    {
        return $this->respond(
            fn (): array => $this->api($request)->optimise($this->jsonBody($request)),
            201,
        );
    }

    public function plans(Request $request): Response
    {
        $uploadId = $request->query('upload_id');

        return $this->respond(
            fn (): array => $this->api($request)->plans(is_string($uploadId) && $uploadId !== '' ? $uploadId : null),
        );
    }

    public function plan(Request $request, string $id): Response
    {
        return $this->respond(fn (): array => $this->api($request)->plan($id));
    }

    public function exportWorkbook(Request $request, string $id): Response
    {
        return $this->download(
            fn (): array => $this->api($request)->plan($id)['plan'],
            static fn (array $plan): array => [
                'content-type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'content-disposition' => 'attachment; filename="cutting-plan-'.$plan['id'].'.xlsx"',
            ],
            static fn (array $plan): string => CuttingPlanWorkbook::build($plan),
        );
    }

    public function exportPdf(Request $request, string $id): Response
    {
        return $this->download(
            fn (): array => $this->api($request)->plan($id)['plan'],
            static fn (array $plan): array => [
                'content-type' => 'application/pdf',
                'content-disposition' => 'attachment; filename="cutting-plan-'.$plan['id'].'.pdf"',
            ],
            static fn (array $plan): string => CuttingPlanPdf::build($plan),
        );
    }

    public function exportCsv(Request $request, string $id): Response
    {
        return $this->download(
            fn (): array => $this->api($request)->plan($id)['plan'],
            static fn (array $plan): array => [
                'content-type' => 'text/csv; charset=utf-8',
                'content-disposition' => 'attachment; filename="cutting-plan-'.$plan['id'].'.csv"',
            ],
            static fn (array $plan): string => PlanCsv::render($plan),
        );
    }

    private function api(Request $request, ?\Closure $isUploadedFile = null): SchedulesApi
    {
        // The middleware resolves either an anonymous private owner or an
        // existing account owner. Never fall back to a global owner: a missing
        // identity must remain fail-closed for direct controller use.
        $ownerId = $request->attributes->get('project_owner_id');
        if (is_string($ownerId) && Uuid::isValid($ownerId)) {
            return $this->apiFactory->make(
                Config::load(base_path('config/app.php')),
                Uuid::normalize($ownerId),
                $isUploadedFile,
            );
        }

        $user = $request->user();
        if (!$user instanceof User) {
            abort(401, 'Workspace access is unavailable.');
        }

        return $this->apiFactory->make(
            Config::load(base_path('config/app.php')),
            $user->getAuthIdentifier(),
            $isUploadedFile,
        );
    }

    /** @return array<string,mixed> */
    private function jsonBody(Request $request): array
    {
        // Reuse the legacy parser so content type, object shape and the 256 KiB
        // limit remain identical. Laravel's getContent() also works in tests,
        // where php://input is not a reliable request stream.
        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            abort(500, 'The request body could not be read.');
        }
        fwrite($stream, $request->getContent());
        rewind($stream);

        try {
            return LegacyRequest::jsonBody($request->headers->get('Content-Type'), $stream);
        } finally {
            fclose($stream);
        }
    }

    /** @param callable():array<string,mixed> $handler */
    private function respond(callable $handler, int $status = 200): Response
    {
        return $this->response(ApiResponse::guard($handler, $status));
    }

    /**
     * @param callable():array<string,mixed> $plan
     * @param callable(array<string,mixed>):array<string,string> $headers
     * @param callable(array<string,mixed>):string $body
     */
    private function download(callable $plan, callable $headers, callable $body): Response
    {
        $result = ApiResponse::guardDownload(static function () use ($plan, $headers, $body): array {
            $record = $plan();
            return [
                'status' => 200,
                'headers' => $headers($record) + ['cache-control' => 'no-store'],
                'body' => $body($record),
            ];
        });

        return $this->response($result);
    }

    /** @param array{status:int,headers:array<string,string>,body:string} $result */
    private function response(array $result): Response
    {
        return response($result['body'], $result['status'], $result['headers']);
    }
}
