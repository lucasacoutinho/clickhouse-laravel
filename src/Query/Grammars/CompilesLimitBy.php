<?php

namespace ClickHouse\Laravel\Query\Grammars;

use Illuminate\Database\Query\Builder;

trait CompilesLimitBy
{
    /**
     * @param  array{}|array{count: int, columns: list<string>}  $limitBy
     */
    protected function compileLimitby(Builder $query, array $limitBy): string
    {
        if (empty($limitBy)) {
            return '';
        }

        $columns = implode(', ', array_map(
            fn (string $column): string => $this->wrap($column),
            $limitBy['columns'],
        ));

        return "LIMIT {$limitBy['count']} BY {$columns}";
    }
}
