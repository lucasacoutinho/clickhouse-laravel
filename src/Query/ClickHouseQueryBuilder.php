<?php

namespace ClickHouse\Laravel\Query;

use ClickHouse\Laravel\ClickHouseConnection;
use ClickHouse\Laravel\Query\Concerns\HasArrayJoin;
use ClickHouse\Laravel\Query\Concerns\HasClickHouseJoin;
use ClickHouse\Laravel\Query\Concerns\HasClickHousePredicates;
use ClickHouse\Laravel\Query\Concerns\HasCommonTableExpressions;
use ClickHouse\Laravel\Query\Concerns\HasFinal;
use ClickHouse\Laravel\Query\Concerns\HasFormat;
use ClickHouse\Laravel\Query\Concerns\HasLimitBy;
use ClickHouse\Laravel\Query\Concerns\HasOnCluster;
use ClickHouse\Laravel\Query\Concerns\HasPreWhere;
use ClickHouse\Laravel\Query\Concerns\HasRemote;
use ClickHouse\Laravel\Query\Concerns\HasSample;
use ClickHouse\Laravel\Query\Concerns\HasSetOperations;
use ClickHouse\Laravel\Query\Concerns\HasSettings;
use ClickHouse\Laravel\Query\Concerns\HasWithFill;
use ClickHouse\Laravel\Support\ClickHouseSql;
use ClickHouse\Laravel\Support\InsertRows;
use DateTimeInterface;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use UnitEnum;

/**
 * @api
 *
 * @psalm-suppress PropertyNotSetInConstructor Laravel initializes inherited query state.
 */
class ClickHouseQueryBuilder extends Builder
{
    use HasArrayJoin;
    use HasClickHouseJoin;
    use HasClickHousePredicates;
    use HasCommonTableExpressions;
    use HasFinal;
    use HasFormat;
    use HasLimitBy;
    use HasOnCluster;
    use HasPreWhere;
    use HasRemote;
    use HasSample;
    use HasSetOperations;
    use HasSettings;
    use HasWithFill;

    /**
     * Keep bindings in the same order as ClickHouse emits SQL clauses.
     *
     * PREWHERE must have its own bucket because it is compiled before WHERE,
     * regardless of the order in which the fluent methods were called.
     */
    public $bindings = [
        'with' => [],
        'select' => [],
        'from' => [],
        'clickhouseJoin' => [],
        'join' => [],
        'prewhere' => [],
        'partition' => [],
        'where' => [],
        'groupBy' => [],
        'having' => [],
        'order' => [],
        'union' => [],
        'unionOrder' => [],
    ];

    // Properties used by Grammar::compileComponents() dispatch.
    // Declared explicitly to avoid PHP 8.2 dynamic property deprecation.
    /** @var list<array<string, mixed>> */
    public array $arrayjoin = [];

    /** @var list<array<string, mixed>> */
    public array $withqueries = [];

    /** @var array<string, bool|float|int|string|null> */
    public array $settings = [];

    /** @var list<array<string, mixed>> */
    public array $prewhere = [];

    /** @var array{}|array{count: int, columns: list<string>} */
    public array $limitby = [];

    /** @var list<array<string, mixed>> */
    public array $clickhousejoin = [];

    public ?string $format = null;

    /**
     * Add a binding, including ClickHouse-specific binding buckets.
     *
     * @param  mixed  $value
     * @param  string  $type
     *
     * @psalm-suppress MixedArgument Laravel's binding map is extended with ClickHouse buckets.
     * @psalm-suppress MixedArrayAccess Laravel's binding map is extended with ClickHouse buckets.
     * @psalm-suppress MixedArrayAssignment Laravel's binding map is extended with ClickHouse buckets.
     * @psalm-suppress MixedAssignment Laravel's binding map is extended with ClickHouse buckets.
     */
    public function addBinding($value, $type = 'where')
    {
        if (! array_key_exists($type, $this->bindings)) {
            throw new InvalidArgumentException("Invalid binding type: {$type}.");
        }

        if (is_array($value)) {
            $this->bindings[$type] = array_values(array_map(
                $this->castBinding(...),
                array_merge($this->bindings[$type], $value),
            ));
        } else {
            $this->bindings[$type][] = $this->castBinding($value);
        }

        return $this;
    }

    /**
     * Set bindings, including ClickHouse-specific binding buckets.
     *
     * @param  list<mixed>  $bindings
     * @param  string  $type
     *
     * @psalm-suppress MixedArgument Laravel's binding map is extended with ClickHouse buckets.
     * @psalm-suppress MixedArrayAssignment Laravel's binding map is extended with ClickHouse buckets.
     * @psalm-suppress MixedAssignment Laravel's binding map is extended with ClickHouse buckets.
     */
    public function setBindings(array $bindings, $type = 'where')
    {
        if (! array_key_exists($type, $this->bindings)) {
            throw new InvalidArgumentException("Invalid binding type: {$type}.");
        }

        $this->bindings[$type] = array_map(
            $this->castBinding(...),
            $bindings,
        );

        return $this;
    }

    /**
     * Send plain values as SQL literals. PDO emulation would quote floats, which pushes the server
     * from its fast VALUES parser to evaluating expressions, and adds a client cost per binding.
     *
     * @param  array<array-key, mixed>  $values
     */
    public function insert(array $values): bool
    {
        if (empty($values)) {
            return true;
        }

        // Custom builders, grammars and connections may override how bindings are prepared.
        if (
            $this->beforeQueryCallbacks === []
            && $this::class === self::class
            && $this->connection::class === ClickHouseConnection::class
            && $this->grammar::class === ClickHouseQueryGrammar::class
        ) {
            // The literal compiler already checks every row's keys while encoding it.
            $rows = is_array($values[array_key_first($values)]) ? $values : [$values];
            $sql = $this->grammar->compileLiteralInsert($this, $rows);
            if ($sql !== null) {
                return $this->connection->insert($sql);
            }
        }

        $rows = InsertRows::normalize($values);
        foreach ($rows as $key => $row) {
            ksort($row);
            $rows[$key] = $row;
        }

        $this->applyBeforeQueryCallbacks();

        $grammar = $this->grammar;

        if (! $grammar instanceof ClickHouseQueryGrammar) {
            throw new \LogicException('ClickHouse inserts require ClickHouseQueryGrammar.');
        }

        $sql = $grammar->compileInsert($this, $rows);
        $bindings = $this->connection->prepareBindings(
            $this->cleanBindings(Arr::flatten($rows, 1))
        );
        $inlined = $grammar->inlineInsertBindings($sql, $bindings);

        return $inlined === null
            ? $this->connection->insert($sql, $bindings)
            : $this->connection->insert($inlined);
    }

    /**
     * Validate arrays up front and consume streams one chunk at a time.
     *
     * @param  iterable<array-key, mixed>  $values
     */
    public function insertChunked(iterable $values, int $chunkSize = 10000): bool
    {
        foreach (InsertRows::chunks($values, $chunkSize) as $chunk) {
            if (! $this->insert($chunk)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Send typed blocks on the active PDO connection, in the declared column order.
     *
     * @param  iterable<array-key, mixed>  $rows
     * @param  array<array-key, mixed>  $types  Column name => ClickHouse type
     *
     * @psalm-suppress MixedAssignment Column names and types are checked before use.
     */
    public function insertNative(iterable $rows, array $types, int $chunkSize = 10000): bool
    {
        if ($types === []) {
            throw new InvalidArgumentException('ClickHouse native inserts require column types.');
        }

        $columns = [];
        foreach ($types as $name => $type) {
            if (! is_string($name) || ! is_string($type)) {
                throw new InvalidArgumentException('ClickHouse column names and types must be strings.');
            }

            $columns[ClickHouseSql::token($name, 'native column name')] = ClickHouseSql::nonEmpty(
                $type, 'native column type',
            );
        }

        foreach (InsertRows::chunks($rows, $chunkSize, $columns) as $chunk) {
            $this->applyBeforeQueryCallbacks();
            $connection = $this->clickHouseConnection();
            $grammar = $this->grammar;

            if (! $grammar instanceof ClickHouseQueryGrammar) {
                throw new \LogicException('ClickHouse inserts require ClickHouseQueryGrammar.');
            }

            $table = $grammar->nativeInsertTable($this, $connection->getTablePrefix());
            $sql = $grammar->compileInsertFormat($this, 'Native', array_keys($columns));

            if (! $connection->insertNativeBlock($sql, $table, $columns, $chunk, $this->querySettings)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Delete rows using either a classic ALTER mutation or lightweight DELETE.
     */
    public function delete(
        $id = null,
        ?bool $lightweight = null,
        mixed $partition = null,
    ): int {
        if ($id !== null) {
            if (! is_string($this->from)) {
                throw new \LogicException(
                    'Deleting a ClickHouse row by ID requires a string table name.'
                );
            }

            $this->where($this->from.'.id', '=', $id);
        }

        $lightweight ??= $this->usesLightweightDeletesByDefault();
        $this->validateDeletePartition($partition);

        if ($partition !== null && ! $partition instanceof Expression) {
            $this->addBinding($partition, 'partition');
        }

        try {
            $this->applyBeforeQueryCallbacks();
            $grammar = $this->grammar;
            $connection = $this->clickHouseConnection();
            /** @var array<array-key, mixed> $bindings */
            $bindings = $this->bindings;

            if (! $grammar instanceof ClickHouseQueryGrammar) {
                throw new \LogicException('ClickHouse deletes require ClickHouseQueryGrammar.');
            }

            return $connection->delete(
                $grammar->compileDelete($this, $lightweight, $partition),
                $this->cleanBindings(
                    $grammar->prepareBindingsForDelete($bindings),
                ),
            );
        } finally {
            $this->setBindings([], 'partition');
        }
    }

    public function deleteLightweight(mixed $partition = null): int
    {
        return $this->delete(lightweight: true, partition: $partition);
    }

    public function deleteMutation(mixed $partition = null): int
    {
        return $this->delete(lightweight: false, partition: $partition);
    }

    private function usesLightweightDeletesByDefault(): bool
    {
        $configured = filter_var(
            $this->clickHouseConnection()->getConfig('use_lightweight_delete') ?? false,
            FILTER_VALIDATE_BOOL,
            FILTER_NULL_ON_FAILURE,
        );

        if ($configured === null) {
            throw new InvalidArgumentException(
                'ClickHouse use_lightweight_delete must be a boolean.'
            );
        }

        return $configured;
    }

    private function clickHouseConnection(): ClickHouseConnection
    {
        if (! $this->connection instanceof ClickHouseConnection) {
            throw new \LogicException(
                'ClickHouse queries require a ClickHouse connection.'
            );
        }

        return $this->connection;
    }

    private function validateDeletePartition(mixed $partition): void
    {
        if (
            $partition !== null
            && ! is_scalar($partition)
            && ! $partition instanceof DateTimeInterface
            && ! $partition instanceof Expression
            && ! $partition instanceof UnitEnum
        ) {
            throw new InvalidArgumentException(
                'ClickHouse delete partitions must be scalar values, dates, enums, or expressions.'
            );
        }
    }
}
