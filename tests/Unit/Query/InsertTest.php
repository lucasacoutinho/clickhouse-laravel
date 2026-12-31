<?php

namespace ClickHouse\Laravel\Tests\Unit\Query;

use ClickHouse\Laravel\ClickHouseConnection;
use ClickHouse\Laravel\Exceptions\ClickHouseGrammarException;
use ClickHouse\Laravel\Tests\TestCase;
use Generator;
use Illuminate\Database\Query\Expression;
use InvalidArgumentException;
use PDO;

class InsertTest extends TestCase
{
    public function test_invalid_array_rows_are_rejected_before_writing_any_chunk(): void
    {
        $connection = $this->clickhouse();
        $connection->beforeExecuting(fn () => $this->fail('A chunk was sent before validation.'));

        foreach ([[['id' => 1], ['other' => 2]], [['id' => 1], ['id' => 2, 'extra' => 3]], [['id' => 1], 2]] as $rows) {
            $query = $connection->table('events');
            foreach ([
                fn () => $query->insert($rows),
                fn () => $query->insertChunked($rows, 1),
                fn () => $query->insertNative($rows, ['id' => 'UInt64'], 1),
            ] as $write) {
                try {
                    $write();
                    $this->fail('Invalid rows were accepted.');
                } catch (InvalidArgumentException $exception) {
                    $this->assertStringContainsString('insert rows', $exception->getMessage());
                }
            }
        }
    }

    public function test_insert_chunked_accepts_a_single_associative_row(): void
    {
        $log = $this->clickhouse()->pretend(fn () => $this->clickhouse()->table('events')->insertChunked([
            'id' => 1,
            'enabled' => true,
        ], 1));

        $this->assertSame(['insert into `events` (`enabled`, `id`) values (1, 1)'], array_column($log, 'query'));
    }

    public function test_streamed_chunks_are_sent_before_reading_ahead_and_preserve_duplicate_iterator_keys(): void
    {
        $connection = $this->clickhouse();
        $rows = (function () use ($connection): Generator {
            yield 3 => ['id' => 1, 'name' => null];
            yield 3 => ['name' => 'two', 'id' => 2];
            $this->assertCount(1, $connection->getQueryLog());
            yield 3 => ['id' => 3, 'name' => 'three'];
        })();

        $log = $connection->pretend(fn () => $connection->table('events')->insertChunked($rows, 2));

        $this->assertSame([
            "insert into `events` (`id`, `name`) values (1, NULL), (2, 'two')",
            "insert into `events` (`id`, `name`) values (3, 'three')",
        ], array_column($log, 'query'));
    }

    public function test_streamed_rows_use_the_first_chunks_columns_and_skip_the_entire_invalid_chunk(): void
    {
        $connection = $this->clickhouse();
        $rows = (function (): Generator {
            yield ['id' => 1];
            yield ['id' => 2];
            yield ['other' => 3];
            yield ['other' => 4];
        })();

        $log = $connection->pretend(function () use ($connection, $rows): void {
            try {
                $connection->table('events')->insertChunked($rows, 2);
                $this->fail('Columns changed between chunks.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('same column names', $exception->getMessage());
            }
        });

        $this->assertSame(['insert into `events` (`id`) values (1), (2)'], array_column($log, 'query'));
    }

    public function test_invalid_chunk_size_is_rejected_before_consuming_the_stream(): void
    {
        $rows = (function (): Generator {
            $this->fail('Consumed an invalid insert.');
            yield ['id' => 1];
        })();

        $this->expectException(InvalidArgumentException::class);
        $this->clickhouse()->table('events')->insertChunked($rows, 0);
    }

    public function test_native_insert_pretend_uses_type_order_prefix_settings_and_callbacks(): void
    {
        $connection = new ClickHouseConnection($this->createStub(PDO::class), 'default', 'app_');
        $calls = 0;
        $query = $connection->table('original')->beforeQuery(function ($query) use (&$calls): void {
            $calls++;
            $query->from('analytics.events')->settings('max_threads', 2);
        });
        $rows = (function (): Generator {
            yield ['id' => 1, 'tags' => ['one']];
            yield ['tags' => [], 'id' => 2];
        })();

        $log = $connection->pretend(fn () => $query->insertNative($rows, ['tags' => 'Array(String)', 'id' => 'UInt32'], 1));

        $sql = 'INSERT INTO `analytics`.`app_events` (`tags`, `id`) SETTINGS max_threads = 2 FORMAT Native';
        $this->assertSame(1, $calls);
        $this->assertSame([$sql, $sql], array_column($log, 'query'));
        $this->assertSame([[], []], array_column($log, 'bindings'));
        $this->assertFalse($connection->hasModifiedRecords());
        $this->assertSame('analytics.app_events', $query->getGrammar()->nativeInsertTable($query, 'app_'));
    }

    public function test_native_insert_rejects_unrepresentable_query_clauses(): void
    {
        $connection = $this->clickhouse();
        foreach ([
            $connection->table('events', 'alias'),
            $connection->table('events; SELECT 1'),
            $connection->query()->fromRaw('events'),
            $connection->table('events')->onCluster('cluster'),
            $connection->table('events')->format('JSON'),
            $connection->table('events')->where('id', 2),
            $connection->table('events')->beforeQuery(fn ($query) => $query->final()),
        ] as $query) {
            try {
                $query->insertNative([['id' => 1]], ['id' => 'UInt32']);
                $this->fail('Unsupported native insert query was accepted.');
            } catch (ClickHouseGrammarException|InvalidArgumentException $exception) {
                $this->assertStringContainsString('ClickHouse', $exception->getMessage());
            }
        }
    }

    public function test_native_values_are_checked_in_later_columns_and_nested_arrays_before_writing(): void
    {
        $connection = $this->clickhouse();
        $connection->beforeExecuting(fn () => $this->fail('A chunk was sent before validation.'));
        $types = ['id' => 'UInt32', 'tags' => 'Array(Nullable(String))', 'enabled' => 'Bool'];
        $first = ['id' => 1, 'tags' => ['web', null], 'enabled' => true];

        foreach ([
            ['id' => 2, 'tags' => [], 'enabled' => new Expression('1')],
            ['id' => 2, 'tags' => ['web', [new Expression('now()')]], 'enabled' => false],
        ] as $invalid) {
            try {
                $connection->table('events')->insertNative([$first, $invalid], $types, 1);
                $this->fail('Invalid native value was accepted.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('scalar, array or null', $exception->getMessage());
            }
        }
    }

    public function test_native_inserts_require_a_type_map_and_plain_values(): void
    {
        $query = $this->clickhouse()->table('events');
        foreach ([
            [[], 1],
            [['UInt32'], 1],
            [['id' => ''], 1],
            [['id' => 'UInt32'], new Expression('now()')],
            [['id' => 'Array(UInt32)'], [new Expression('now()')]],
        ] as [$types, $value]) {
            try {
                $query->insertNative([['id' => $value]], $types);
                $this->fail('Invalid native insert was accepted.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('ClickHouse', $exception->getMessage());
            }
        }
    }
}
