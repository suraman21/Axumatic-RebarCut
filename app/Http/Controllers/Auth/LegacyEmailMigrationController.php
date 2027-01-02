<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Actions\Fortify\PasswordValidationRules;
use App\Auth\AuthException;
use App\Auth\LegacyEmailMigration;
use App\Auth\Otp\OtpService;
use App\Models\User;
use App\Notifications\OtpNotification;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

final class LegacyEmailMigrationController extends Controller
{
    use PasswordValidationRules;

    public function __construct(private readonly OtpService $otps)
    {
    }

    public function start(Request $request, LegacyEmailMigration $migration)
    {
        try {
            $user = $migration->user($request);
        } catch (AuthException $error) {
            return $this->error($request, $error->getMessage(), 401);
        }

        $data = $request->validate([
            'first_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
            'email' => [
                'required',
                'email',
                'max:190',
                Rule::unique(User::class),
            ],
            'password' => $this->passwordRules(),
        ]);
        if ($user->getAttribute('email') !== null) {
            return $this->error($request, 'This account already has an email and does not need migration.', 409);
        }

        $email = strtolower(trim($data['email']));
        DB::transaction(function () use ($user, $data, $email): void {
            $user->forceFill([
                'first_name' => $data['first_name'] ?? $user->getAttribute('first_name'),
                'last_name' => $data['last_name'] ?? $user->getAttribute('last_name'),
                'email' => $email,
                'email_verified_at' => null,
                'password' => Hash::make($data['password']),
            ])->save();
            $code = $this->otps->issue($user, OtpService::SIGNUP);
            $user->notify(new OtpNotification($code, OtpService::SIGNUP));
        });

        if ($request->expectsJson() || $request->header('Authorization')) {
            return response()->json([
                'message' => 'Check your email for a six-digit verification code.',
                'verification_required' => true,
            ], 202);
        }

        return redirect()->route('auth.verify-email', ['email' => $email])
            ->with('status', 'Check your email for a six-digit verification code.');
    }

    private function error(Request $request, string $message, int $status)
    {
        if ($request->expectsJson() || $request->header('Authorization')) {
            return response()->json(['message' => $message], $status);
        }

        return redirect()->route('auth.sign-in')->withErrors(['email' => $message]);
    }
}
