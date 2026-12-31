<?php

namespace ClickHouse\Laravel\Support;

use Generator;
use InvalidArgumentException;

/** @internal */
final class InsertRows
{
    /**
     * Check every row of an array before sending even the first chunk.
     *
     * @param  array<array-key, mixed>  $values
     * @param  array<string, string>|null  $types
     * @return array<array-key, array<array-key, mixed>>
     *
     * @psalm-suppress MixedAssignment Rows are validated below.
     */
    public static function normalize(array $values, ?array $types = null): array
    {
        if ($values === []) {
            return [];
        }

        // A single native row can itself start with an Array, Tuple or Map.
        if (! is_array($values[array_key_first($values)]) || ($types !== null && self::sameKeys($values, $types))) {
            $values = [$values];
        }

        $columns = $types;
        foreach ($values as $row) {
            self::validate($row, $columns, $types !== null);
            $columns ??= $row;
        }

        /** @var array<array-key, array<array-key, mixed>> $values */
        return $values;
    }

    /**
     * A stream can only be checked as it arrives. Earlier chunks may already
     * have been written when a later row fails validation.
     *
     * @param  iterable<array-key, mixed>  $values
     * @param  array<string, string>|null  $types
     * @return Generator<int, list<array<array-key, mixed>>>
     *
     * @psalm-suppress MixedAssignment Rows are validated before buffering.
     */
    public static function chunks(iterable $values, int $chunkSize, ?array $types = null): Generator
    {
        if ($chunkSize < 1) {
            throw new InvalidArgumentException('ClickHouse insert chunk size must be at least 1.');
        }

        $streaming = ! is_array($values);
        if (is_array($values)) {
            $values = self::normalize($values, $types);
        }

        $columns = $types;
        $chunk = [];
        foreach ($values as $row) {
            if ($streaming) {
                self::validate($row, $columns, $types !== null);
                $columns ??= $row;
            }

            /** @var array<array-key, mixed> $row */
            $chunk[] = $row;
            if (count($chunk) === $chunkSize) {
                yield $chunk;
                $chunk = [];
            }
        }

        if ($chunk !== []) {
            yield $chunk;
        }
    }

    /**
     * @param  array<array-key, mixed>|null  $columns
     *
     * @phpstan-assert array<array-key, mixed> $row
     *
     * @psalm-assert array<array-key, mixed> $row
     */
    private static function validate(mixed $row, ?array $columns, bool $native): void
    {
        if (! is_array($row) || $row === []) {
            throw new InvalidArgumentException('ClickHouse insert rows must be non-empty arrays.');
        }

        if ($columns === null) {
            foreach (array_keys($row) as $name) {
                if (! is_string($name)) {
                    throw new InvalidArgumentException('ClickHouse insert columns must be named.');
                }
            }
        } elseif (! self::sameKeys($row, $columns)) {
            throw new InvalidArgumentException('ClickHouse insert rows must have the same column names.');
        }

        if ($native) {
            /** @psalm-suppress MixedAssignment Each cell is validated before encoding. */
            foreach ($row as $value) {
                if (is_array($value)) {
                    array_walk_recursive($value, self::validateNativeValue(...));
                } else {
                    self::validateNativeValue($value);
                }
            }
        }
    }

    private static function validateNativeValue(mixed $value): void
    {
        if ($value !== null && ! is_scalar($value)) {
            throw new InvalidArgumentException(
                'ClickHouse native inserts require scalar, array or null values.'
            );
        }
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @param  array<array-key, mixed>  $columns
     */
    private static function sameKeys(array $row, array $columns): bool
    {
        return count($row) === count($columns) && array_diff_key($row, $columns) === [];
    }
}
