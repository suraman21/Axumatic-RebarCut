<?php

declare(strict_types=1);

namespace App\Auth;

use InvalidArgumentException;

/** UUIDv4 generation and lossless conversion to the schema's BINARY(16) keys. */
final class Uuid
{
    public static function v4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return self::fromBytes($bytes);
    }

    public static function fromBytes(string $bytes): string
    {
        if (strlen($bytes) !== 16) {
            throw new InvalidArgumentException('A UUID binary value must contain 16 bytes.');
        }
        return self::normalize(bin2hex($bytes));
    }

    public static function toBytes(string $uuid): string
    {
        $bytes = hex2bin(str_replace('-', '', self::normalize($uuid)));
        if ($bytes === false || strlen($bytes) !== 16) {
            throw new InvalidArgumentException('The UUID could not be converted to bytes.');
        }
        return $bytes;
    }

    /** Accept either the canonical form or the 32-hex form used by older records. */
    public static function normalize(string $uuid): string
    {
        $value = strtolower(trim($uuid));
        if (preg_match('/^[a-f0-9]{32}$/', $value) === 1) {
            $value = sprintf(
                '%s-%s-%s-%s-%s',
                substr($value, 0, 8),
                substr($value, 8, 4),
                substr($value, 12, 4),
                substr($value, 16, 4),
                substr($value, 20, 12),
            );
        }
        if (preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/', $value) !== 1) {
            throw new InvalidArgumentException('Invalid UUID.');
        }
        return $value;
    }

    public static function isValid(string $uuid): bool
    {
        try {
            self::normalize($uuid);
            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
