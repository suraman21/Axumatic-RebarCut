<?php

declare(strict_types=1);

namespace App\Http;

final class RouteMatch
{
    /**
     * @param callable|null $handler null only when the path matched but the
     *                               method did not (status 405)
     * @param array<string,string> $params
     */
    public function __construct(
        public readonly mixed $handler,
        public readonly array $params = [],
        public readonly string $method = 'GET',
        public readonly int $status = 200,
    ) {
    }

    public function methodNotAllowed(): bool
    {
        return $this->status === Router::METHOD_NOT_ALLOWED;
    }
}
