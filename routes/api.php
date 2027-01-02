<?php

// Laravel owns the existing /api URLs after the approved cutover. These adapters
// retain the legacy JSON envelopes and owner checks. Current browser and mobile
// clients use anonymous private workspaces; earlier identity paths remain only
// for explicit compatibility/rollback.

declare(strict_types=1);

use App\Http\Controllers\Auth\AccountController;
use App\Http\Controllers\Passport\TokenController;
use App\Http\Controllers\Passport\TokenManagementController;
use App\Http\Controllers\ProjectController;
use App\Http\Health;
use App\Http\Json;
use App\Support\ErrorCatalog;
use App\Http\Middleware\AuthenticateProjectRequest;
use App\Http\Middleware\EnsureVerifiedEmail;
use App\Process\ProcessException;
use App\Process\PythonRunner;
use App\Support\Config;
use App\Support\Database;
use Illuminate\Support\Facades\Route;

Route::get('/api/health', static function () {
    $config = Config::load(base_path('config/app.php'));
    $snapshot = Health::snapshot(
        $config,
        static function () use ($config): array {
            if (!function_exists('proc_open')) {
                return Health::pythonExists($config->getString('python.bin'));
            }

            $runner = PythonRunner::fromConfig($config);
            try {
                $result = $runner->run(
                    [$runner->scriptPath(['optimizer', 'health_probe.py'])],
                    (float) $config->getInt('python.health_timeout_s', 15),
                );
            } catch (ProcessException $error) {
                return ['ok' => false, 'executed' => false, 'detail' => $error->getMessage()];
            }

            return Health::parseProbe($result, $config->getString('python.bin'));
        },
        static fn (): array => Database::ping($config),
    );

    return response()->json($snapshot, $snapshot['status'] === 'ok' ? 200 : 503);
});

Route::get('/api', static function () {
    $result = Json::raw([
        'status' => 'ok',
        'message' => 'Axumatic RebarCut API. The interface is at /.',
        'endpoints' => [
            '/api/health',
            '/api/error-catalog',
            '/api/csrf',
            '/api/uploads',
            '/api/uploads/{id}/preview',
            '/api/optimisations',
            '/api/optimisations/{id}',
        ],
    ]);

    return response($result['body'], $result['status'], $result['headers']);
})->name('api.index');

Route::get('/api/error-catalog', static function () {
    $catalog = [];
    foreach (ErrorCatalog::codes() as $code) {
        $catalog[$code] = [
            'status' => ErrorCatalog::httpStatus($code),
            'message' => ErrorCatalog::message($code),
        ];
    }
    $result = Json::success($catalog);

    return response($result['body'], $result['status'], $result['headers']);
})->name('api.error-catalog');

// Bootstrap the same session/XSRF cookie used by the anonymous React workspace.
// This is not a login or account endpoint; it only prepares the first safe write.
Route::get('/api/csrf', static function () {
    return response()->json(['data' => ['ready' => true]]);
})->middleware(['project', AuthenticateProjectRequest::class])->name('api.csrf');

// Legacy mobile compatibility only: authorization-code + PKCE or refresh-token
// grants. Current Flutter guests use opaque guest capabilities instead. No
// session or CSRF middleware belongs on this machine-to-machine endpoint.
Route::post('/oauth/token', [TokenController::class, 'issueToken'])
    ->middleware('throttle:6,1')
    ->name('passport.token');

// Legacy Bearer-token management. Current guests do not use these routes; both
// require the dedicated scope and the controller constrains queries by owner.
Route::get('/api/oauth/tokens', [TokenManagementController::class, 'index'])
    ->middleware(['auth:api', 'scope:tokens:manage'])
    ->name('passport.api.tokens.index');
Route::delete('/api/oauth/tokens/{token}', [TokenManagementController::class, 'destroy'])
    ->middleware(['auth:api', 'scope:tokens:manage'])
    ->name('passport.api.tokens.destroy');
Route::post('/api/oauth/revoke', [TokenManagementController::class, 'revokeCurrent'])
    ->middleware(['auth:api', 'scope.any:workspace,tokens:manage'])
    ->name('passport.api.tokens.revoke-current');

// Existing schedule endpoints use the same owner-scoped service through
// Laravel. Anonymous browser sessions and guest mobile capabilities resolve a
// private owner; existing Passport/Clerk compatibility remains separate.
$projectMiddleware = [
    'project',
    AuthenticateProjectRequest::class,
    EnsureVerifiedEmail::class,
];

Route::get('/api/auth/me', [AccountController::class, 'me'])
    ->middleware($projectMiddleware)
    ->name('api.auth.me');

Route::get('/api/uploads', [ProjectController::class, 'uploads'])
    ->middleware($projectMiddleware)
    ->name('project.uploads.index');
Route::post('/api/uploads', [ProjectController::class, 'upload'])
    ->middleware($projectMiddleware)
    ->name('project.uploads.store');
Route::post('/api/uploads/{id}/preview', [ProjectController::class, 'preview'])
    ->middleware($projectMiddleware)
    ->name('project.uploads.preview');
Route::post('/api/optimisations', [ProjectController::class, 'optimise'])
    ->middleware($projectMiddleware)
    ->name('project.optimisations.store');
Route::get('/api/optimisations', [ProjectController::class, 'plans'])
    ->middleware($projectMiddleware)
    ->name('project.optimisations.index');
Route::get('/api/optimisations/{id}', [ProjectController::class, 'plan'])
    ->middleware($projectMiddleware)
    ->name('project.optimisations.show');
Route::get('/api/optimisations/{id}/export.xlsx', [ProjectController::class, 'exportWorkbook'])
    ->middleware($projectMiddleware)
    ->name('project.optimisations.export.xlsx');
Route::get('/api/optimisations/{id}/export.pdf', [ProjectController::class, 'exportPdf'])
    ->middleware($projectMiddleware)
    ->name('project.optimisations.export.pdf');
Route::get('/api/optimisations/{id}/export.csv', [ProjectController::class, 'exportCsv'])
    ->middleware($projectMiddleware)
    ->name('project.optimisations.export.csv');
