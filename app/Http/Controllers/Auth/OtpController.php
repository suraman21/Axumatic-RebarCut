<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Actions\Fortify\PasswordValidationRules;
use App\Auth\Otp\OtpService;
use App\Models\User;
use App\Notifications\OtpNotification;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\CompletePasswordReset;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

final class OtpController extends Controller
{
    use PasswordValidationRules;

    public function __construct(private readonly OtpService $otps)
    {
    }

    public function showVerification(Request $request)
    {
        return view('auth.verify-email', ['email' => (string) $request->query('email', '')]);
    }

    public function showForgotPassword()
    {
        return view('auth.forgot-password');
    }

    public function showResetPassword(Request $request)
    {
        return view('auth.reset-password', ['email' => (string) $request->query('email', '')]);
    }

    public function verify(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'code' => ['required', 'digits:6'],
        ]);
        $user = $this->findUser($data['email']);
        if (!$user || !$this->otps->consume($user, OtpService::SIGNUP, $data['code'])) {
            throw ValidationException::withMessages([
                'code' => ['This verification code is invalid, expired, or already used.'],
            ]);
        }

        $user->forceFill(['email_verified_at' => now()])->save();
        Auth::guard('web')->login($user, false);
        $request->session()->regenerate();

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Email verified. You are now signed in.']);
        }

        return redirect()->to('/app')->with('status', 'Email verified. You are now signed in.');
    }

    public function resend(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:190']]);
        $user = $this->findUser($data['email']);
        if ($user && !$user->hasVerifiedEmail()) {
            $code = $this->otps->issue($user, OtpService::SIGNUP);
            $user->notify(new OtpNotification($code, OtpService::SIGNUP));
        }

        return $this->messageResponse(
            $request,
            'If the account needs verification, a new code has been sent.',
            'auth.verify-email',
            ['email' => strtolower(trim($data['email']))],
        );
    }

    public function passwordEmail(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:190']]);
        $user = $this->findUser($data['email']);
        // Do not reveal whether an email is registered. Only a verified account
        // can receive a password-reset challenge.
        if ($user && $user->hasVerifiedEmail()) {
            $code = $this->otps->issue($user, OtpService::PASSWORD_RESET);
            $user->notify(new OtpNotification($code, OtpService::PASSWORD_RESET));
        }

        return $this->messageResponse(
            $request,
            'If the account is eligible, a password reset code has been sent.',
            'auth.reset-password',
            ['email' => strtolower(trim($data['email']))],
        );
    }

    public function reset(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'code' => ['required', 'digits:6'],
            'password' => $this->passwordRules(),
            'password_confirmation' => ['required', 'string'],
        ]);
        $user = $this->findUser($data['email']);

        DB::transaction(function () use ($user, $data): void {
            if (!$user || !$user->hasVerifiedEmail()
                || !$this->otps->consume($user, OtpService::PASSWORD_RESET, $data['code'])) {
                throw ValidationException::withMessages([
                    'code' => ['This reset code is invalid, expired, or already used.'],
                ]);
            }

            app(ResetsUserPasswords::class)->reset($user, $data);
            // Fortify fires its PasswordReset event and performs its normal
            // completion hook. User's remember-token hook is a deliberate no-op.
            app(CompletePasswordReset::class)(Auth::guard('web'), $user);
        });

        return $this->messageResponse($request, 'Password reset. You can now sign in.', 'auth.sign-in');
    }

    private function findUser(string $email): ?User
    {
        return User::query()->where('email', strtolower(trim($email)))->first();
    }

    private function messageResponse(Request $request, string $message, string $route, array $parameters = [])
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message]);
        }

        return redirect()->route($route, $parameters)->with('status', $message);
    }
}
