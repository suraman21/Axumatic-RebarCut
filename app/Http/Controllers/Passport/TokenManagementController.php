<?php

declare(strict_types=1);

namespace App\Http\Controllers\Passport;

use App\Models\User;
use App\Passport\Token;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** List and immediately revoke only tokens owned by the authenticated user. */
final class TokenManagementController
{
    public function index(Request $request)
    {
        $user = $request->user();
        if (!$user instanceof User) {
            return $this->unauthenticated();
        }

        $tokens = Token::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->with(['client', 'refreshToken'])
            ->orderByDesc('created_at')
            ->get()
            ->map(static fn (Token $token): array => [
                'id' => $token->getKey(),
                'client' => $token->client?->name,
                'scopes' => $token->scopes ?? [],
                'created_at' => $token->created_at?->toIso8601String(),
                'expires_at' => $token->expires_at?->toIso8601String(),
                'revoked' => (bool) $token->revoked,
                'has_refresh_token' => $token->refreshToken !== null && !$token->refreshToken->revoked,
            ])
            ->values();

        return response()->json(['data' => ['tokens' => $tokens]]);
    }

    /** Revoke only the access token presented by the mobile client. */
    public function revokeCurrent(Request $request)
    {
        $user = $request->user();
        if (!$user instanceof User) {
            return $this->unauthenticated();
        }

        $accessToken = $user->currentAccessToken();
        $tokenId = $accessToken?->oauth_access_token_id;
        if (!is_string($tokenId) || $tokenId === '') {
            return response()->json([
                'error' => ['code' => 'E1100', 'message' => 'No revocable access token was presented.'],
            ], 401);
        }

        $model = Token::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->whereKey($tokenId)
            ->first();
        if ($model === null) {
            return response()->json([
                'error' => ['code' => 'E1103', 'message' => 'Token not found.'],
            ], 404);
        }

        $model->revoke();
        $model->refreshToken?->revoke();

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    public function destroy(Request $request, string $token)
    {
        $user = $request->user();
        if (!$user instanceof User) {
            return $this->unauthenticated();
        }

        $model = Token::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->whereKey($token)
            ->first();
        if ($model === null) {
            return response()->json([
                'error' => ['code' => 'E1103', 'message' => 'Token not found.'],
            ], 404);
        }

        $model->revoke();
        $model->refreshToken?->revoke();

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    private function unauthenticated()
    {
        return response()->json([
            'error' => ['code' => 'E1100', 'message' => 'Sign in to continue.'],
        ], 401);
    }
}
