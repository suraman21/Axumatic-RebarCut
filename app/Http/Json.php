<?php

declare(strict_types=1);

namespace App\Http;

use App\Support\ErrorCatalog;

/**
 * Response envelopes. Every JSON response the API emits is built here so the
 * shape is identical everywhere and the error catalog is the only source of
 * messages (docs/API.md §1).
 */
final class Json
{
    private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /** E3002: another optimisation already holds the lock for this schedule. */
    private const BUSY_CODE = 'E3002';
    private const BUSY_RETRY_AFTER_S = 15;

    /** @return array{status:int,headers:array<string,string>,body:string} */
    public static function success(mixed $data, int $status = 200): array
    {
        $payload = ['data' => $data];
        return self::build($payload, $status);
    }

    /** @return array{status:int,headers:array<string,string>,body:string} */
    public static function error(
        string $code,
        ?string $message = null,
        array $details = [],
        ?string $correlationId = null,
    ): array {
        if ($code === self::BUSY_CODE) {
            // E3002 is the only "come back later" answer the API gives, so it
            // says how long to wait instead of leaving the browser to guess.
            $details += ['retry_after_s' => self::BUSY_RETRY_AFTER_S];
        }

        $payload = ['error' => [
            'code' => $code,
            'message' => $message ?? ErrorCatalog::message($code),
            'details' => (object) $details,
            'correlation_id' => $correlationId ?? self::correlationId(),
        ]];
        return self::build($payload, ErrorCatalog::httpStatus($code));
    }

    /** @return array{status:int,headers:array<string,string>,body:string} */
    public static function raw(array $payload, int $status = 200): array
    {
        return self::build($payload, $status);
    }

    /** Short, loggable id that ties a user-visible error to a log line. */
    public static function correlationId(): string
    {
        try {
            return bin2hex(random_bytes(6));
        } catch (\Throwable) {
            return substr((string) hrtime(true), -12);
        }
    }

    /** @return array{status:int,headers:array<string,string>,body:string} */
    private static function build(array $payload, int $status): array
    {
        $body = json_encode($payload, self::FLAGS);
        if ($body === false) {
            $body = '{"error":{"code":"E9000","message":"Response encoding failed."}}';
            $status = 500;
        }
        return [
            'status' => $status,
            'headers' => ['Content-Type' => 'application/json; charset=utf-8'],
            'body' => $body,
        ];
    }
}
