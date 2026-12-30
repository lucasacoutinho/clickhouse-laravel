<?php

declare(strict_types=1);

use ClickHouse\Driver\Client;
use ClickHouse\Driver\ClientOptions;
use ClickHouse\Laravel\ClickHouseConnection;
use ClickHouse\Laravel\Connectors\ClickHouseConnector;

require __DIR__.'/support.php';
require environment('BENCHMARK_AUTOLOAD', __DIR__.'/../vendor/autoload.php');

$mode = $argv[1] ?? '';
$output = $argv[2] ?? '';
if (! in_array($mode, ['blocks', 'buffered', 'streaming', 'cursor'], true) || $output === '') {
    throw new InvalidArgumentException('Usage: streaming.php <blocks|buffered|streaming|cursor> <output.json>');
}

$host = environment('BENCHMARK_CLICKHOUSE_HOST', '127.0.0.1');
$port = (int) environment('BENCHMARK_CLICKHOUSE_NATIVE_PORT', '9000');
$sql = "SELECT number AS id, repeat('x', 128) AS payload FROM numbers(1000000)
        SETTINGS max_block_size = 4096, max_threads = 1";

function readBlocks(Client $client, string $sql): Generator
{
    $client->beginSelect($sql);
    try {
        while (($block = $client->nextBlock()) !== null) {
            yield from $block->toArray();
        }
    } finally {
        $client->cancel();
    }
}

if ($mode === 'blocks') {
    $client = new Client(new ClientOptions($host, $port));
    $rows = readBlocks($client, $sql);
} else {
    $config = ['host' => $host, 'port' => $port, 'database' => 'default', 'username' => 'default', 'password' => ''];
    if ($mode === 'buffered') {
        $config['max_buffered_bytes'] = 256 * 1024 * 1024;
    }
    $pdo = (new ClickHouseConnector)->connect($config);
    if ($mode === 'cursor') {
        $connection = new ClickHouseConnection($pdo, 'default', '', $config);
        $rows = $connection->cursor($sql);
    } else {
        $rows = $pdo->prepare($sql, [PDO::CLICKHOUSE_ATTR_STREAMING => $mode === 'streaming']);
        $rows->setFetchMode(PDO::FETCH_ASSOC);
        $rows->execute();
    }
}

$count = 0;
$payload = str_repeat('x', 128);
foreach ($rows as $row) {
    if (field($row, 'id') !== $count || field($row, 'payload') !== $payload) {
        throw new RuntimeException("Incorrect {$mode} result at row {$count}.");
    }
    $count++;
}
if ($count !== 1_000_000) {
    throw new RuntimeException("Expected one million rows, received {$count}.");
}

$result = ['mode' => $mode, 'rows' => $count, 'peak_rss_kb' => peakRssKilobytes()];
if (file_put_contents($output, json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL) === false) {
    throw new RuntimeException("Could not write {$output}.");
}
printf("%s: %.1f MiB peak RSS\n", $mode, $result['peak_rss_kb'] / 1024);
