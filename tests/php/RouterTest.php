<?php

declare(strict_types=1);

use App\Http\Router;
use Tests\Assert;

return [
    'matches a literal route' => static function (): void {
        $router = new Router();
        $router->get('/api/health', static fn (): string => 'health');
        $match = $router->resolve('GET', '/api/health');
        Assert::notNull($match);
        Assert::same('health', ($match->handler)());
        Assert::same([], $match->params);
    },

    'captures path parameters' => static function (): void {
        $router = new Router();
        $router->get('/api/optimisations/{id}', static fn (): string => 'one');
        $match = $router->resolve('GET', '/api/optimisations/abc-123');
        Assert::notNull($match);
        Assert::same(['id' => 'abc-123'], $match->params);
    },

    'ignores the query string' => static function (): void {
        $router = new Router();
        $router->get('/api/health', static fn (): string => 'ok');
        Assert::notNull($router->resolve('GET', '/api/health?verbose=1'));
    },

    'tolerates trailing slashes and the root path' => static function (): void {
        $router = new Router();
        $router->get('/', static fn (): string => 'root');
        $router->get('/api/health', static fn (): string => 'ok');
        Assert::notNull($router->resolve('GET', '/'));
        Assert::notNull($router->resolve('GET', '/api/health/'));
    },

    'returns null for an unknown path' => static function (): void {
        $router = new Router();
        $router->get('/api/health', static fn (): string => 'ok');
        Assert::null($router->resolve('GET', '/api/nope'));
    },

    'distinguishes method not allowed from not found' => static function (): void {
        $router = new Router();
        $router->get('/api/optimisations', static fn (): string => 'list');
        $match = $router->resolve('POST', '/api/optimisations');
        Assert::notNull($match);
        Assert::true($match->methodNotAllowed(), 'expected 405 for wrong method');
        Assert::same(405, $match->status);
    },

    'a literal route wins over a placeholder' => static function (): void {
        $router = new Router();
        $router->get('/api/optimisations/{id}', static fn (): string => 'param');
        $router->get('/api/optimisations/latest', static fn (): string => 'literal');
        $match = $router->resolve('GET', '/api/optimisations/latest');
        Assert::notNull($match);
        Assert::same('literal', ($match->handler)());
    },
];
