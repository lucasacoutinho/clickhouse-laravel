<?php

namespace ClickHouse\Laravel\Tests\Feature;

use ClickHouse\Laravel\ClickHouseConnection;
use ClickHouse\Laravel\Connectors\ClickHouseConnector;
use ClickHouse\Laravel\Exceptions\TransactionsNotSupportedException;
use ClickHouse\Laravel\Query\ClickHouseQueryBuilder;
use Generator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDO;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
class ConnectionTest extends FeatureTestCase
{
    /** @var array<string, mixed> */
    private array $defaultConnectionConfig;

    protected function setUp(): void
    {
        parent::setUp();

        $config = $this->app['config']->get('database.connections.clickhouse');
        if (! is_array($config)) {
            throw new \LogicException('The ClickHouse test connection must be configured as an array.');
        }

        /** @var array<string, mixed> $config */
        $this->defaultConnectionConfig = $config;
    }

    protected function tearDown(): void
    {
        DB::purge('clickhouse');
        $this->app['config']->set(
            'database.connections.clickhouse',
            $this->defaultConnectionConfig,
        );

        parent::tearDown();
    }

    /** @param array<string, mixed> $overrides */
    protected function connectionWithConfig(array $overrides): ClickHouseConnection
    {
        DB::purge('clickhouse');
        $this->app['config']->set(
            'database.connections.clickhouse',
            array_merge($this->defaultConnectionConfig, $overrides),
        );

        return DB::connection('clickhouse');
    }

    public function test_connection_resolves(): void
    {
        $this->assertInstanceOf(ClickHouseConnection::class, DB::connection('clickhouse'));
    }

    public function test_driver_name(): void
    {
        $this->assertSame('clickhouse', DB::connection('clickhouse')->getDriverName());
    }

    public function test_query_returns_click_house_builder(): void
    {
        $this->assertInstanceOf(ClickHouseQueryBuilder::class, DB::connection('clickhouse')->query());
    }

    public function test_table_returns_click_house_builder(): void
    {
        $this->assertInstanceOf(ClickHouseQueryBuilder::class, DB::connection('clickhouse')->table('system.one'));
    }

    public function test_select_one(): void
    {
        $result = DB::connection('clickhouse')->select('SELECT 1 AS value');
        $this->assertNotEmpty($result);
        $this->assertEquals(1, $result[0]->value);
    }

    public function test_select_expression(): void
    {
        $result = DB::connection('clickhouse')->select('SELECT toTypeName(1) AS type_name');
        $this->assertSame('UInt8', $result[0]->type_name);
    }

    public function test_row_buffer_limit_rejects_large_results_and_recovers(): void
    {
        $connection = $this->connectionWithConfig(['max_buffered_rows' => 2]);

        try {
            $connection->select('SELECT number FROM numbers(3)');
            $this->fail('A result over max_buffered_rows should be rejected.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('max_buffered_rows', $exception->getMessage());
        }

        $first = $connection->selectOne('SELECT 42 AS expected');
        $second = $connection->selectOne('SELECT 43 AS expected');

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertEquals(42, $first->expected);
        $this->assertEquals(43, $second->expected);
    }

    public function test_byte_buffer_limit_rejects_large_results_and_recovers(): void
    {
        $connection = $this->connectionWithConfig(['max_buffered_bytes' => 256]);

        try {
            $connection->select("SELECT repeat('x', 1000) AS payload");
            $this->fail('A result over max_buffered_bytes should be rejected.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('max_buffered_bytes', $exception->getMessage());
        }

        $result = $connection->selectOne('SELECT 42 AS expected');

        $this->assertNotNull($result);
        $this->assertEquals(42, $result->expected);
    }

    public function test_small_results_fit_configured_buffer_limits(): void
    {
        $connection = $this->connectionWithConfig([
            'max_buffered_rows' => 2,
            'max_buffered_bytes' => 4096,
        ]);

        $results = $connection->select('SELECT number FROM numbers(2)');

        $this->assertCount(2, $results);
        $this->assertEquals(0, $results[0]->number);
        $this->assertEquals(1, $results[1]->number);
    }

    public function test_cursor_streams_past_buffer_limits_and_releases_on_early_exit(): void
    {
        $connection = $this->connectionWithConfig(['max_buffered_rows' => 1]);
        $rows = $connection->cursor('SELECT number FROM numbers(5) SETTINGS max_block_size = 2');

        $this->assertSame([0, 1, 2, 3, 4], array_map(
            fn ($row) => (int) $row->number,
            iterator_to_array($rows),
        ));

        $first = $connection->query()->fromRaw('numbers(10000)')->cursor()->first();

        $this->assertEquals(0, $first->number);
        $this->assertEquals(42, $connection->selectOne('SELECT 42 AS value')->value);
    }

    public function test_scoped_query_ids_follow_read_and_replacement_handles_and_restore_after_errors(): void
    {
        $connection = $this->clickhouse();
        $writer = $connection->getPdo();
        $reader = (new ClickHouseConnector)->connect($this->defaultConnectionConfig);
        $connection->setReadPdo($reader);
        $writer->setAttribute(PDO::CLICKHOUSE_ATTR_QUERY_ID, 'original-writer');
        $reader->setAttribute(PDO::CLICKHOUSE_ATTR_QUERY_ID, 'original-reader');

        $stats = $connection->withQueryId('outer', function (ClickHouseConnection $connection) use ($reader): array {
            $connection->selectOne('SELECT 1');
            $this->assertSame('outer', $connection->lastQueryStats()['query_id']);

            try {
                $connection->withQueryId('inner', function () use ($connection): void {
                    $connection->selectOne('SELECT 2');
                    $this->assertSame('inner', $connection->lastQueryStats()['query_id']);
                    throw new \RuntimeException('Inside query ID scope');
                });
                $this->fail('The scope swallowed a callback exception.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Inside query ID scope', $exception->getMessage());
            }

            $this->assertSame('outer', $reader->getAttribute(PDO::CLICKHOUSE_ATTR_QUERY_ID));
            $connection->selectFromWriteConnection('SELECT 3');
            $this->assertSame('outer', $connection->lastQueryStats()['query_id']);

            $connection->disconnect();
            $connection->reconnect();
            $connection->selectOne('SELECT 4');

            return $connection->lastQueryStats();
        });

        $this->assertSame('outer', $stats['query_id']);
        foreach (['rows', 'bytes', 'total_rows', 'written_rows', 'written_bytes'] as $counter) {
            $this->assertIsNumeric($stats[$counter]);
        }
        $this->assertSame('original-reader', $reader->getAttribute(PDO::CLICKHOUSE_ATTR_QUERY_ID));
        $this->assertSame('original-writer', $writer->getAttribute(PDO::CLICKHOUSE_ATTR_QUERY_ID));
        $this->assertSame('', $connection->getPdo()->getAttribute(PDO::CLICKHOUSE_ATTR_QUERY_ID));
    }

    public function test_native_insert_uses_the_active_session_and_writes_whole_decimal_units(): void
    {
        $connection = $this->connectionWithConfig(['prefix' => '_test_']);
        $connection->statement(
            'CREATE TEMPORARY TABLE _test_native_events (id UInt64, amount Decimal(9, 2)) ENGINE = Memory'
        );
        $rows = (function (): Generator {
            yield ['amount' => 123, 'id' => 1];
            yield ['id' => 2, 'amount' => '-42'];
            yield ['id' => 3, 'amount' => '13.09'];
        })();

        $inserted = $connection->withQueryId('native-events', fn () => $connection
            ->table('native_events')
            ->settings('max_threads', 1)
            ->insertNative($rows, ['id' => 'UInt64', 'amount' => 'Decimal(9, 2)'], 2));

        $this->assertTrue($inserted);
        $this->assertSame('native-events', $connection->lastQueryStats()['query_id']);
        $this->assertSame([12300, -4200, 1309], array_map(
            fn ($row) => (int) $row->cents,
            $connection->select('SELECT toInt64(amount * 100) AS cents FROM _test_native_events ORDER BY id'),
        ));
    }

    public function test_transactions_fail_loudly_by_default(): void
    {
        $this->expectException(TransactionsNotSupportedException::class);
        DB::connection('clickhouse')->transaction(fn () => 'ok');
    }

    public function test_transaction_level_always_zero(): void
    {
        $this->assertSame(0, DB::connection('clickhouse')->transactionLevel());
    }
}
