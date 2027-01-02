<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Auth\GoogleAccountException;
use App\Auth\GoogleIdentityManager;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;
use Throwable;

final class GoogleController extends Controller
{
    public function redirect(Request $request)
    {
        if (!$this->configured()) {
            return redirect()->route('auth.sign-in')->withErrors([
                'google' => 'Google sign-in is not configured.',
            ]);
        }

        return Socialite::driver('google')->redirect();
    }

    public function link(Request $request)
    {
        $user = Auth::guard('web')->user();
        if (!$user instanceof User || !$user->hasVerifiedEmail()) {
            return redirect()->route('auth.sign-in')->withErrors([
                'google' => 'Verify this account email before explicitly linking Google.',
            ]);
        }
        $request->session()->put('google_link_intent', true);

        return $this->redirect($request);
    }

    public function callback(Request $request, GoogleIdentityManager $manager)
    {
        $linkIntent = (bool) $request->session()->pull('google_link_intent', false);
        try {
            $google = Socialite::driver('google')->user();
        } catch (Throwable) {
            return $this->error('Google sign-in could not be verified. Please try again.');
        }

        try {
            // This must run before an existing-identity lookup as well as before
            // creation/linking; otherwise a stale unverified claim could log in.
            $manager->validate($google);
            if ($linkIntent) {
                $user = Auth::guard('web')->user();
                if (!$user instanceof User) {
                    throw new GoogleAccountException('Sign in to the account you want to link, then try again.');
                }
                $user = $manager->link($user, $google);
            } else {
                if (Auth::guard('web')->check()) {
                    throw new GoogleAccountException('Use the explicit Google link action instead of switching accounts.');
                }
                $user = $manager->findLinkedUser((string) $google->getId());
                $user ??= $manager->createAccount($google);
            }
            if (!$user->hasVerifiedEmail()) {
                throw new GoogleAccountException('Verify the account email before using Fortify sign-in.');
            }
        } catch (GoogleAccountException $error) {
            return $this->error($error->getMessage());
        }

        Auth::guard('web')->login($user, false);
        $request->session()->regenerate();

        return redirect()->intended('/app');
    }

    private function configured(): bool
    {
        return filled(config('services.google.client_id'))
            && filled(config('services.google.client_secret'))
            && filled(config('services.google.redirect'));
    }

    private function error(string $message)
    {
        return redirect()->route('auth.sign-in')->withErrors(['google' => $message]);
    }
}
