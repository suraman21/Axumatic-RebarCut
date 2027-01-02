<?php

declare(strict_types=1);

namespace App\Http\Controllers\Passport;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Laravel\Passport\Contracts\AuthorizationViewResponse;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use League\OAuth2\Server\Exception\OAuthServerException as LeagueOAuthServerException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;

/** Authorization-code + S256 PKCE only for the public mobile client. */
final class MobileAuthorizationController extends AuthorizationController
{
    public function authorize(
        ServerRequestInterface $psrRequest,
        Request $request,
        ResponseInterface $psrResponse,
        AuthorizationViewResponse $viewResponse
    ): Response|AuthorizationViewResponse {
        $this->assertMobileRequest($psrRequest);

        return parent::authorize($psrRequest, $request, $psrResponse, $viewResponse);
    }

    /** Never send a guest to a login screen; current clients use guest capabilities. */
    protected function promptForLogin(Request $request): never
    {
        $request->session()->put('promptedForLogin', true);
        $request->session()->put('url.intended', $request->getRequestUri());

        throw new HttpResponseException(redirect('/app'));
    }

    private function assertMobileRequest(ServerRequestInterface $request): void
    {
        $query = $request->getQueryParams();
        if (($query['response_type'] ?? null) !== 'code') {
            $this->invalid('response_type');
        }
        if (!is_string($query['state'] ?? null) || trim($query['state']) === '') {
            $this->invalid('state');
        }
        if (!is_string($query['code_challenge'] ?? null)
            || preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $query['code_challenge']) !== 1) {
            $this->invalid('code_challenge');
        }
        if (($query['code_challenge_method'] ?? null) !== 'S256') {
            $this->invalid('code_challenge_method');
        }
    }

    private function invalid(string $parameter): never
    {
        $this->withErrorHandling(static function () use ($parameter): never {
            throw LeagueOAuthServerException::invalidRequest($parameter);
        });
    }
}
