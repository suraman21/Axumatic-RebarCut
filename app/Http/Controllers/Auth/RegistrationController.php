<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Auth\Otp\OtpService;
use App\Notifications\OtpNotification;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use Laravel\Fortify\Contracts\RegisterResponse;

final class RegistrationController extends Controller
{
    public function __construct(private readonly OtpService $otps)
    {
    }

    public function store(Request $request, CreatesNewUsers $creator): RegisterResponse
    {
        $user = $creator->create($request->all());
        event(new \Illuminate\Auth\Events\Registered($user));

        $code = $this->otps->issue($user, OtpService::SIGNUP);
        $user->notify(new OtpNotification($code, OtpService::SIGNUP));

        // Unlike Fortify's default registration controller, do not log in
        // before the email sign-up challenge has been verified.
        return app(RegisterResponse::class, ['email' => (string) $user->getAttribute('email')]);
    }
}
