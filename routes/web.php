<?php

/**
 * Laravel serves the React SPA and the anonymous workspace. The Fortify/Passport
 * routes below are retained only for explicit legacy compatibility/rollback;
 * current React and Flutter clients do not call them. The previous implementation
 * remains available through the explicit LEGACY_FRONT_CONTROLLER rollback setting.
 */

declare(strict_types=1);

use App\Http\Html;
use App\Http\Controllers\Auth\AccountController;
use App\Http\Controllers\Passport\MobileAuthorizationController;
use App\Http\Controllers\Passport\TokenManagementController;
use App\Http\Middleware\EnsureVerifiedEmail;
use App\Http\Controllers\Auth\LegacyEmailMigrationController;
use App\Http\Controllers\Auth\OtpController;
use App\Http\Controllers\Auth\RegistrationController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController;
use Laravel\Passport\Http\Controllers\DenyAuthorizationController;

$spa = static function () {
    $result = Html::spa(public_path());

    return response($result['body'], $result['status'], $result['headers']);
};

Route::get('/', $spa);
Route::get('/app/{section?}', $spa)->where('section', '.*');
foreach (['sign-in', 'sign-up', 'account'] as $prefix) {
    // Retired account bookmarks go straight to the anonymous workspace.
    Route::get('/' . $prefix . '/{section?}', static fn () => redirect('/app'))
        ->where('section', '.*');
}

Route::prefix('auth')->group(function (): void {
    Route::get('/sign-in', static fn () => redirect('/app'))->name('auth.sign-in');
    Route::get('/login', static fn () => redirect('/app'))->name('auth.login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])
        ->middleware(['guest:web', 'throttle:login'])
        ->name('auth.login.store');
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
        ->middleware('auth:web')
        ->name('auth.logout');

    Route::get('/account', static fn () => redirect('/app'))->name('auth.account');
    Route::get('/me', [AccountController::class, 'me'])
        ->middleware(['auth:web', EnsureVerifiedEmail::class])
        ->name('auth.me');
    Route::get('/csrf', [AccountController::class, 'csrf'])->name('auth.csrf');
    Route::patch('/profile', [AccountController::class, 'updateProfile'])
        ->middleware(['auth:web', EnsureVerifiedEmail::class])
        ->name('auth.profile.update');
    Route::put('/password', [AccountController::class, 'updatePassword'])
        ->middleware(['auth:web', EnsureVerifiedEmail::class])
        ->name('auth.password.update');

    Route::get('/sign-up', static fn () => redirect('/app'))->name('auth.sign-up');
    Route::post('/register', [RegistrationController::class, 'store'])
        ->middleware('guest:web')
        ->name('auth.register.store');

    Route::get('/verify-email', static fn () => redirect('/app'))->name('auth.verify-email');
    Route::post('/verify-email', [OtpController::class, 'verify'])
        ->middleware(['guest:web', 'throttle:otp'])
        ->name('auth.verify-email.store');
    Route::post('/verify-email/resend', [OtpController::class, 'resend'])
        ->middleware(['guest:web', 'throttle:otp'])
        ->name('auth.verify-email.resend');

    Route::get('/forgot-password', static fn () => redirect('/app'))->name('auth.forgot-password');
    Route::post('/password/email', [OtpController::class, 'passwordEmail'])
        ->middleware(['guest:web', 'throttle:otp'])
        ->name('auth.password.email');
    Route::get('/reset-password', static fn () => redirect('/app'))->name('auth.reset-password');
    Route::post('/password/reset', [OtpController::class, 'reset'])
        ->middleware(['guest:web', 'throttle:otp'])
        ->name('auth.password.reset');

    Route::get('/google/redirect', static fn () => redirect('/app'))->name('auth.google.redirect');
    Route::get('/google/callback', static fn () => redirect('/app'))->name('auth.google.callback');
    Route::get('/google/link', static fn () => redirect('/app'))->name('auth.google.link');

    // This endpoint authenticates an existing legacy Bearer identity. It never
    // creates an identity/user and therefore cannot use a browser CSRF token.
    Route::post('/migrate-email', [LegacyEmailMigrationController::class, 'start'])
        ->middleware('throttle:otp')
        ->withoutMiddleware(PreventRequestForgery::class)
        ->name('auth.migrate-email');
});

// Only the reviewed Passport browser flow is exposed. The package's client
// management, personal-access-token and device-code routes remain suppressed.
Route::prefix('oauth')->group(function (): void {
    Route::get('/authorize', [MobileAuthorizationController::class, 'authorize'])
        ->middleware(EnsureVerifiedEmail::class)
        ->name('passport.authorizations.authorize');
    Route::post('/authorize', [ApproveAuthorizationController::class, 'approve'])
        ->middleware(['auth:web', EnsureVerifiedEmail::class])
        ->name('passport.authorizations.approve');
    Route::delete('/authorize', [DenyAuthorizationController::class, 'deny'])
        ->middleware(['auth:web', EnsureVerifiedEmail::class])
        ->name('passport.authorizations.deny');

    Route::get('/tokens', [TokenManagementController::class, 'index'])
        ->middleware(['auth:web', EnsureVerifiedEmail::class])
        ->name('passport.tokens.index');
    Route::delete('/tokens/{token}', [TokenManagementController::class, 'destroy'])
        ->middleware(['auth:web', EnsureVerifiedEmail::class])
        ->name('passport.tokens.destroy');
});
