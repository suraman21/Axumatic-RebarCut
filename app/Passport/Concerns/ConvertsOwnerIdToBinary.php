<?php

declare(strict_types=1);

namespace App\Passport\Concerns;

use App\Auth\Uuid;
use App\Passport\BinaryUuidBuilder;
use InvalidArgumentException;

/**
 * Store Passport's polymorphic client owner as the existing BINARY(16) UUID.
 *
 * Client primary keys remain canonical UUID strings. Only owner_id is converted
 * at the database boundary; client_id and token identifiers are untouched.
 */
trait ConvertsOwnerIdToBinary
{
    public function newEloquentBuilder($query)
    {
        return new BinaryUuidBuilder($query, ['owner_id']);
    }

    public function setOwnerIdAttribute(mixed $value): void
    {
        if ($value === null) {
            $this->attributes['owner_id'] = null;
            return;
        }
        if (!is_string($value)) {
            throw new InvalidArgumentException('Passport owner IDs must be UUID strings, binary UUIDs, or null.');
        }
        if (strlen($value) === 16) {
            $this->attributes['owner_id'] = $value;
            return;
        }
        if (!Uuid::isValid($value)) {
            throw new InvalidArgumentException('Invalid Passport owner UUID.');
        }

        $this->attributes['owner_id'] = Uuid::toBytes($value);
    }

    /** Keep binary owner identifiers out of JSON responses. */
    public function attributesToArray()
    {
        $attributes = parent::attributesToArray();
        if (isset($attributes['owner_id']) && is_string($attributes['owner_id']) && strlen($attributes['owner_id']) === 16) {
            $attributes['owner_id'] = Uuid::fromBytes($attributes['owner_id']);
        }

        return $attributes;
    }
}
