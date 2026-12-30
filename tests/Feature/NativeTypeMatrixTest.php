<?php

namespace ClickHouse\Laravel\Tests\Feature;

use ClickHouse\Driver\Exception\ValidationException;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
class NativeTypeMatrixTest extends FeatureTestCase
{
    public function test_typed_blocks_round_trip_through_buffered_and_streaming_queries(): void
    {
        $db = $this->clickhouse();
        $types = [
            'id' => 'UInt64',
            'session' => 'UUID',
            'enabled' => 'Bool',
            'amount' => 'Decimal(38, 4)',
            'created' => "DateTime64(3, 'UTC')",
            'day' => 'Date',
            'note' => 'Nullable(String)',
            'scores' => 'Array(Nullable(Int32))',
            'labels' => 'Map(String, Array(UInt16))',
            'item' => 'Tuple(String, UInt8)',
            'category' => 'LowCardinality(String)',
        ];
        $columns = [];
        foreach ($types as $column => $type) {
            $columns[] = "`{$column}` {$type}";
        }
        $db->statement('CREATE TEMPORARY TABLE _typed_rows ('.implode(', ', $columns).') ENGINE = Memory');

        $first = [
            'id' => 1,
            'session' => '00112233-4455-6677-8899-aabbccddeeff',
            'enabled' => true,
            'amount' => '9999999999999999999999999999999999.9999',
            'created' => '2025-01-01 00:00:00.123',
            'day' => '2025-01-01',
            'note' => "a\0b",
            'scores' => [null, -1, 42],
            'labels' => ['empty' => [], 'sizes' => [1, 65535]],
            'item' => ['one', 1],
            'category' => 'active',
        ];
        $last = array_replace($first, [
            'id' => '18446744073709551615',
            'enabled' => false,
            'amount' => '-123',
            'note' => null,
            'scores' => [],
            'labels' => [],
            'item' => ['last', 255],
            'category' => 'inactive',
        ]);
        $rows = (static function () use ($first, $last) {
            yield $first;
            yield array_reverse($last, true);
        })();

        try {
            $this->assertTrue($db->table('_typed_rows')->insertNative($rows, $types, 1));
            $this->assertSame(1, $db->lastQueryStats()['written_rows']);
            $last['amount'] = '-123.0000';
            $query = $db->table('_typed_rows')->orderBy('id');
            $this->assertSame([$first, $last], $query->get()->map(fn ($row) => (array) $row)->all());
            $this->assertSame([$first, $last], $query->cursor()->map(fn ($row) => (array) $row)->all());
        } finally {
            $db->statement('DROP TEMPORARY TABLE _typed_rows');
        }
    }

    public function test_type_errors_do_not_write_partial_blocks(): void
    {
        $db = $this->clickhouse();
        $db->statement('CREATE TEMPORARY TABLE _typed_amount (price Decimal(9, 2)) ENGINE = Memory');
        try {
            foreach (['Decimal(9, 2)' => '1.234', 'Decimal(39, 2)' => '1', 'UInt64' => 1] as $type => $invalid) {
                try {
                    $db->table('_typed_amount')->insertNative([['price' => 1], ['price' => $invalid]], ['price' => $type]);
                    $this->fail("Unexpected success for {$type}");
                } catch (QueryException $exception) {
                    $this->assertInstanceOf(
                        $type === 'UInt64' ? \PDOException::class : ValidationException::class,
                        $exception->getPrevious(),
                    );
                }
                $this->assertSame(0, $db->table('_typed_amount')->count());
            }
        } finally {
            $db->statement('DROP TEMPORARY TABLE _typed_amount');
        }
    }
}
