<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Reads the parts of an HTTP request the API needs, with limits.
 *
 * Only JSON bodies are accepted on the write endpoints. That is not pedantry:
 * requiring `application/json` means a cross-site HTML form cannot trigger an
 * optimisation (it would send urlencoded data), so the endpoints stay safe until
 * sessions and CSRF tokens land with accounts.
 */
final class Request
{
    /** 256 KB is far more than any mapping payload; anything bigger is abuse. */
    public const MAX_BODY_BYTES = 262_144;

    /**
     * Decode a JSON request body.
     *
     * @param resource|null $stream defaults to php://input
     * @return array<string,mixed>
     *
     * @throws RequestException
     */
    public static function jsonBody(?string $contentType = null, $stream = null): array
    {
        $type = strtolower(trim(explode(';', $contentType ?? ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
        if ($type !== 'application/json') {
            throw new RequestException(
                'E2008',
                'Send this request as application/json.'
            );
        }

        $handle = $stream ?? fopen('php://input', 'rb');
        if (!is_resource($handle)) {
            return [];
        }
        $raw = stream_get_contents($handle, self::MAX_BODY_BYTES + 1) ?: '';
        if ($stream === null) {
            fclose($handle);
        }

        if (strlen($raw) > self::MAX_BODY_BYTES) {
            throw new RequestException('E2008', 'The request body is too large.');
        }
        if (trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || (array_is_list($decoded) && $decoded !== [])) {
            throw new RequestException('E2008', 'The request body must be a JSON object.');
        }
        return $decoded;
    }

    /**
     * True when the request looks like a browser cross-site form post. Cheap
     * defence for the upload endpoint, which cannot require JSON.
     */
    public static function sameOrigin(?string $origin, ?string $host): bool
    {
        if ($origin === null || trim($origin) === '' || $host === null || trim($host) === '') {
            return true; // curl, PowerShell and the test suite send no Origin
        }

        $parts = parse_url($origin);
        if (!is_array($parts) || !isset($parts['host'])) {
            return false; // "null" origin: a sandboxed frame
        }

        $originHost = strtolower((string) $parts['host']);
        $originPort = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        $requestAuthority = strtolower(trim($host));

        if ($originHost . $originPort === $requestAuthority) {
            return true;
        }

        // Behind a proxy the Host header may omit the port; same host is enough.
        return $originPort === '' && $originHost === strtolower(explode(':', $requestAuthority)[0]);
    }
}
