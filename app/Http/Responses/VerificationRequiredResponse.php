<?php

declare(strict_types=1);

namespace App\Http\Responses;

use Laravel\Fortify\Contracts\RegisterResponse;

final class VerificationRequiredResponse implements RegisterResponse
{
    public function __construct(private string $email = '')
    {
    }

    public function toResponse($request)
    {
        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Check your email for a six-digit verification code.',
                'verification_required' => true,
            ], 201);
        }

        return redirect()->route('auth.verify-email', ['email' => $this->email])
            ->with('status', 'Check your email for a six-digit verification code.');
    }
}
