<?php

declare(strict_types=1);

namespace App\Passport;

use App\Auth\Uuid;
use Traversable;

/**
 * Convert canonical UUID values at RebarCut's BINARY(16) boundaries.
 *
 * Passport's user_id columns default to this adapter. The user model can opt
 * into its own id column as well; token and client primary keys remain strings.
 * Invalid values are left alone for normal query validation/error handling.
 */
final class BinaryUuidConverter
{
    /**
     * @param array<int, mixed> $arguments
     * @param list<string> $columns binary UUID columns to convert
     */
    public static function whereArguments(array $arguments, array $columns = ['user_id']): array
    {
        if (!array_key_exists(0, $arguments)) {
            return $arguments;
        }

        $column = $arguments[0];
        if (is_array($column)) {
            $arguments[0] = self::whereArray($column, $columns);
        } elseif (is_string($column) && self::isColumn($column, $columns)) {
            // where('user_id', $value) has two arguments; the explicit-operator
            // form where('user_id', '=', $value) has its value at index two.
            if (count($arguments) === 2) {
                $arguments[1] = self::value($arguments[1]);
            } elseif (array_key_exists(2, $arguments)) {
                $arguments[2] = self::value($arguments[2]);
            }
        }

        return $arguments;
    }

    /**
     * Convert associative conditions and nested [column, operator, value] lists.
     *
     * @param list<string> $columns
     */
    public static function whereArray(array $conditions, array $columns = ['user_id']): array
    {
        // Associative forms include where(['user_id' => $uuid]) and qualified
        // forms such as where(['users.id' => $uuid]).
        foreach ($conditions as $key => $condition) {
            if (is_string($key) && self::isColumn($key, $columns)) {
                $conditions[$key] = self::value($condition);
            }
        }

        if (isset($conditions[0]) && is_string($conditions[0]) && self::isColumn($conditions[0], $columns)) {
            if (count($conditions) === 2) {
                $conditions[1] = self::value($conditions[1]);
            } elseif (array_key_exists(2, $conditions)) {
                $conditions[2] = self::value($conditions[2]);
            }
        }

        foreach ($conditions as $key => $condition) {
            if (is_array($condition)) {
                $conditions[$key] = self::whereArray($condition, $columns);
            }
        }

        return $conditions;
    }

    /**
     * @param list<string> $columns
     */
    public static function row(array $row, array $columns = ['user_id']): array
    {
        foreach ($row as $key => $value) {
            if (is_string($key) && self::isColumn($key, $columns)) {
                $row[$key] = self::value($value);
            }
        }

        return $row;
    }

    /**
     * @param list<string> $columns
     */
    public static function rows(array $values, array $columns = ['user_id']): array
    {
        if (!array_is_list($values)) {
            return self::row($values, $columns);
        }

        return array_map(
            fn (mixed $row): mixed => is_array($row) ? self::row($row, $columns) : $row,
            $values,
        );
    }

    public static function list(mixed $values): mixed
    {
        if (is_object($values) && method_exists($values, 'toArray')) {
            $values = $values->toArray();
        } elseif ($values instanceof Traversable) {
            $values = iterator_to_array($values);
        }

        if (!is_array($values)) {
            return $values;
        }

        return array_map(fn (mixed $value): mixed => self::value($value), $values);
    }

    public static function value(mixed $value): mixed
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = self::value($item);
            }
            return $value;
        }
        if (!is_string($value) || strlen($value) === 16) {
            return $value;
        }

        return Uuid::isValid($value) ? Uuid::toBytes($value) : $value;
    }

    /**
     * Match a binary UUID column without rewriting similarly named columns.
     *
     * user_id and owner_id retain Passport's qualified-column support. For the
     * user model's primary key, only id and users.id are accepted so tokens.id,
     * clients.id, and other unrelated id columns are never changed.
     *
     * @param list<string> $columns
     */
    public static function isColumn(string $column, array $columns = ['user_id']): bool
    {
        foreach ($columns as $candidate) {
            if ($column === $candidate) {
                return true;
            }
            if (in_array($candidate, ['user_id', 'owner_id'], true)
                && str_ends_with($column, '.' . $candidate)) {
                return true;
            }
            if ($candidate === 'id' && $column === 'users.id') {
                return true;
            }
        }

        return false;
    }

    public static function isUserIdColumn(string $column): bool
    {
        return self::isColumn($column);
    }
}
