<?php

declare(strict_types=1);

namespace App\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Resolve an existing legacy identity without creating or linking anything. */
final class LegacyEmailMigration
{
    public function user(Request $request): User
    {
        try {
            $verifier = app(TokenVerifier::class);
        } catch (Throwable) {
            throw new AuthException('E1102', 'The legacy identity verifier is not configured.');
        }

        $authorization = $request->header('Authorization');
        if (!is_string($authorization)
            || preg_match('/^Bearer\s+([^\s]+)$/i', trim($authorization), $matches) !== 1) {
            throw new AuthException('E1100', 'Sign in with the existing legacy session to migrate this account.');
        }

        try {
            $claims = $verifier->verify($matches[1]);
        } catch (AuthException $error) {
            throw $error;
        } catch (Throwable) {
            throw new AuthException('E1101', 'The legacy session could not be verified.');
        }
        $externalId = $claims['sub'] ?? null;
        if (!is_string($externalId) || trim($externalId) === '' || strlen($externalId) > 191) {
            throw new AuthException('E1101', 'The legacy session has no usable identity.');
        }

        // Deliberately do not call UserRepository::findOrCreate here. Migration
        // requires an already existing external identity and internal user.
        $identity = DB::table('auth_identities')
            ->where('provider', 'clerk')
            ->where('external_id', $externalId)
            ->first();
        if ($identity === null) {
            throw new AuthException('E1104', 'No existing legacy identity was found; nothing was created.');
        }
        $user = User::query()->where('id', $identity->user_id)->first();
        if (!$user instanceof User) {
            throw new AuthException('E1104', 'The legacy account no longer exists.');
        }

        return $user;
    }
}
