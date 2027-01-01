<?php

declare(strict_types=1);

namespace App\Passport\Concerns;

use App\Auth\Uuid;
use App\Passport\BinaryUuidBuilder;
use InvalidArgumentException;

/**
 * Store Passport's user_id as the existing BINARY(16) application UUID.
 *
 * The League entity and JWT still receive the canonical UUID from
 * Authenticatable::getAuthIdentifier(). Only the database representation is
 * converted here. Client IDs are separate Passport UUID strings and are not
 * touched by this trait.
 */
trait ConvertsUserIdToBinary
{
    /** Use the query adapter as well as the model mutator below. */
    public function newEloquentBuilder($query)
    {
        return new BinaryUuidBuilder($query);
    }

    public function setUserIdAttribute(mixed $value): void
    {
        if ($value === null) {
            $this->attributes['user_id'] = null;
            return;
        }
        if (!is_string($value)) {
            throw new InvalidArgumentException('Passport user IDs must be UUID strings, binary UUIDs, or null.');
        }
        if (strlen($value) === 16) {
            $this->attributes['user_id'] = $value;
            return;
        }
        if (!Uuid::isValid($value)) {
            throw new InvalidArgumentException('Invalid Passport user UUID.');
        }

        $this->attributes['user_id'] = Uuid::toBytes($value);
    }

    /** Keep binary database attributes out of JSON responses. */
    public function attributesToArray()
    {
        $attributes = parent::attributesToArray();
        if (isset($attributes['user_id']) && is_string($attributes['user_id']) && strlen($attributes['user_id']) === 16) {
            $attributes['user_id'] = Uuid::fromBytes($attributes['user_id']);
        }

        return $attributes;
    }
}
