<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Actions\Fortify\PasswordValidationRules;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Events\PasswordUpdatedViaController;

/** Verified-session account management without remember-token or role changes. */
final class AccountController extends Controller
{
    use PasswordValidationRules;

    public function show(Request $request)
    {
        return view('auth.account', ['user' => $this->user($request)]);
    }

    public function me(Request $request)
    {
        $source = $request->attributes->get('project_identity_source');
        if (in_array($source, ['guest_browser', 'guest_mobile'], true)) {
            // The compatibility endpoint is safe to call from the anonymous
            // workspace too. There is no account profile to disclose; the
            // project middleware has already resolved the private owner.
            return response()->json(['data' => ['user' => null]]);
        }

        return response()->json(['data' => ['user' => $this->profile($this->user($request), $request)]]);
    }

    public function csrf(Request $request)
    {
        // The web middleware also sets the non-HttpOnly XSRF-TOKEN cookie.
        // This endpoint gives a same-origin SPA an explicit JSON fallback.
        return response()->json(['data' => ['token' => $request->session()->token()]]);
    }

    public function updateProfile(Request $request)
    {
        $user = $this->user($request);
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
        ]);

        // Email and role are deliberately not writable here. Email changes
        // require a new verified-address flow; roles are server-managed.
        $user->forceFill([
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'] ?? null,
        ])->save();

        return $this->messageResponse($request, $user, 'Profile updated.');
    }

    public function updatePassword(Request $request)
    {
        $user = $this->user($request);
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => $this->passwordRules(),
            'password_confirmation' => ['required', 'string'],
        ]);

        if (!is_string($user->getAuthPassword()) || !Hash::check($data['current_password'], $user->getAuthPassword())) {
            throw ValidationException::withMessages([
                'current_password' => ['The current password is incorrect.'],
            ]);
        }

        $user->forceFill(['password' => Hash::make($data['password'])])->save();
        $request->session()->regenerate();
        event(new PasswordUpdatedViaController($user));

        return $this->messageResponse($request, $user, 'Password updated. You remain signed in on this device.');
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        if (!$user instanceof User) {
            throw new AuthenticationException('Unauthenticated.', ['web']);
        }

        return $user;
    }

    /** @return array<string,mixed> */
    private function profile(User $user, ?Request $request = null): array
    {
        $source = $request?->attributes->get('project_identity_source', 'fortify');
        $provider = match ($source) {
            'clerk' => 'clerk',
            'passport' => 'passport',
            default => 'fortify',
        };
        $createdAt = $user->getAttribute('created_at');

        return [
            'id' => $user->getAuthIdentifier(),
            'email' => $user->getAttribute('email'),
            'first_name' => $user->getAttribute('first_name'),
            'last_name' => $user->getAttribute('last_name'),
            'role' => $user->getAttribute('role'),
            'provider' => $provider,
            'created_at' => $createdAt instanceof \DateTimeInterface
                ? $createdAt->format(DATE_ATOM)
                : (is_string($createdAt) && $createdAt !== '' ? $createdAt : null),
            'email_verified_at' => $user->getAttribute('email_verified_at')?->toIso8601String(),
        ];
    }

    private function messageResponse(Request $request, User $user, string $message)
    {
        if ($request->expectsJson()) {
            return response()->json([
                'data' => ['user' => $this->profile($user, $request)],
                'message' => $message,
            ]);
        }

        return redirect()->route('auth.account')->with('status', $message);
    }
}
