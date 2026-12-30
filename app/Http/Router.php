<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Minimal path router with `{param}` segments.
 *
 * Resolution is exact-match first, then parameterised patterns in registration
 * order, so a literal route always wins over a placeholder. Returns a
 * RouteMatch, or null when nothing matched, and distinguishes "path unknown"
 * (404) from "path known, method not allowed" (405).
 */
final class Router
{
    /** @var list<array{method:string,segments:list<string>,handler:callable}> */
    private array $routes = [];

    public function get(string $path, callable $handler): self
    {
        return $this->add('GET', $path, $handler);
    }

    public function post(string $path, callable $handler): self
    {
        return $this->add('POST', $path, $handler);
    }

    public function put(string $path, callable $handler): self
    {
        return $this->add('PUT', $path, $handler);
    }

    public function delete(string $path, callable $handler): self
    {
        return $this->add('DELETE', $path, $handler);
    }

    public function add(string $method, string $path, callable $handler): self
    {
        $this->routes[] = [
            'method' => strtoupper($method),
            'segments' => self::segments($path),
            'handler' => $handler,
        ];
        return $this;
    }

    public function resolve(string $method, string $uri): ?RouteMatch
    {
        $method = strtoupper($method);
        $path = parse_url($uri, PHP_URL_PATH);
        $segments = self::segments(is_string($path) ? $path : '/');
        $pathMatched = false;

        // Two passes so a literal route always beats a placeholder, no matter
        // which was registered first: pass 0 = no parameters, pass 1 = any.
        for ($pass = 0; $pass < 2; $pass++) {
            foreach ($this->routes as $route) {
                $params = self::matchSegments($route['segments'], $segments);
                if ($params === null) {
                    continue;
                }
                if ($pass === 0 && $params !== []) {
                    continue;
                }
                $pathMatched = true;
                if ($route['method'] === $method) {
                    return new RouteMatch($route['handler'], $params, $route['method']);
                }
            }
        }

        return $pathMatched
            ? new RouteMatch(null, [], $method, self::METHOD_NOT_ALLOWED)
            : null;
    }

    public const METHOD_NOT_ALLOWED = 405;

    /** @return list<string> */
    private static function segments(string $path): array
    {
        $trimmed = trim($path, '/');
        return $trimmed === '' ? [] : explode('/', $trimmed);
    }

    /**
     * @param list<string> $pattern
     * @param list<string> $actual
     * @return array<string,string>|null
     */
    private static function matchSegments(array $pattern, array $actual): ?array
    {
        if (count($pattern) !== count($actual)) {
            return null;
        }
        $params = [];
        foreach ($pattern as $i => $segment) {
            if (str_starts_with($segment, '{') && str_ends_with($segment, '}')) {
                if ($actual[$i] === '') {
                    return null;
                }
                $params[substr($segment, 1, -1)] = $actual[$i];
                continue;
            }
            if ($segment !== $actual[$i]) {
                return null;
            }
        }
        return $params;
    }
}
