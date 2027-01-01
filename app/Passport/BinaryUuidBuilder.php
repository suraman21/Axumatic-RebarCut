<?php

declare(strict_types=1);

namespace App\Passport;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Eloquent query adapter for RebarCut rows with BINARY(16) UUID columns.
 *
 * Passport models use the default user_id column. The user model opts into id
 * and user_id explicitly. Model mutators handle forceFill/save writes, but they
 * do not rewrite query bindings; this builder converts only the selected
 * columns and leaves token IDs, client IDs and every other column untouched.
 */
final class BinaryUuidBuilder extends Builder
{
    /** @param list<string> $uuidColumns */
    public function __construct($query, private array $uuidColumns = ['user_id'])
    {
        parent::__construct($query);
    }

    public function where($column, $operator = null, $value = null, $boolean = 'and')
    {
        return parent::where(...BinaryUuidConverter::whereArguments(func_get_args(), $this->uuidColumns));
    }

    public function whereNot($column, $operator = null, $value = null, $boolean = 'and')
    {
        return parent::whereNot(...BinaryUuidConverter::whereArguments(func_get_args(), $this->uuidColumns));
    }

    /**
     * Laravel's multi-key whereKey() calls the base query builder directly.
     * Convert only when the model's actual primary key is one of the configured
     * binary UUID columns. Token and client primary keys remain strings;
     * scalar keys still flow through the overridden where().
     */
    public function whereKey($id)
    {
        return parent::whereKey($this->convertKey($id));
    }

    public function whereKeyNot($id)
    {
        return parent::whereKeyNot($this->convertKey($id));
    }

    private function convertKey(mixed $id): mixed
    {
        if ($id instanceof Model) {
            $id = $id->getKey();
        } elseif ((is_array($id) || $id instanceof Arrayable) && $this->isBinaryUuidPrimaryKey()) {
            $id = BinaryUuidConverter::list($id);
        }

        return $id;
    }

    private function isBinaryUuidPrimaryKey(): bool
    {
        if (!isset($this->model)) {
            return false;
        }

        return BinaryUuidConverter::isColumn($this->model->getKeyName(), $this->uuidColumns)
            || BinaryUuidConverter::isColumn($this->model->getQualifiedKeyName(), $this->uuidColumns);
    }

    public function update(array $values)
    {
        return parent::update(BinaryUuidConverter::row($values, $this->uuidColumns));
    }

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        return parent::upsert(BinaryUuidConverter::rows($values, $this->uuidColumns), $uniqueBy, $update);
    }

    public function __call($method, $parameters)
    {
        $normalized = strtolower($method);

        if (in_array($normalized, ['wherein', 'orwherein', 'wherenotin', 'orwherenotin', 'wherebetween', 'orwherebetween', 'wherenotbetween', 'orwherenotbetween'], true)) {
            if (isset($parameters[0], $parameters[1]) && is_string($parameters[0]) && BinaryUuidConverter::isColumn($parameters[0], $this->uuidColumns)) {
                $parameters[1] = BinaryUuidConverter::list($parameters[1]);
            }
        }

        if (in_array($normalized, ['insert', 'insertgetid', 'insertorignore', 'insertreturning', 'insertorignorereturning'], true) && isset($parameters[0]) && is_array($parameters[0])) {
            $parameters[0] = BinaryUuidConverter::rows($parameters[0], $this->uuidColumns);
        }

        return parent::__call($method, $parameters);
    }
}
