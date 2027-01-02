<?php

declare(strict_types=1);

namespace App\Http\Controllers\Passport;

use Laravel\Passport\Http\Controllers\AccessTokenController;
use League\OAuth2\Server\Exception\OAuthServerException as LeagueOAuthServerException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;

/** Expose only authorization-code and refresh-token grants. */
final class TokenController extends AccessTokenController
{
    public function issueToken(ServerRequestInterface $psrRequest, ResponseInterface $psrResponse): Response
    {
        $body = $psrRequest->getParsedBody();
        $grantType = is_array($body) ? ($body['grant_type'] ?? null) : null;
        if (is_string($grantType) && !in_array($grantType, ['authorization_code', 'refresh_token'], true)) {
            $this->withErrorHandling(static function (): never {
                throw LeagueOAuthServerException::unsupportedGrantType();
            });
        }

        return parent::issueToken($psrRequest, $psrResponse);
    }
}
