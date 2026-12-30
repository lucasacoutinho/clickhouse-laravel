# ClickHouse PHP benchmarks

**1.6.4 source build** · PHP 8.5.14 · ClickHouse 26.8.81.5 · Laravel 13.50.0

[PHP drivers](#php-drivers) · [Laravel](#laravel) · [Typed queries](#typed-reads-and-writes) · [Streaming memory](#streaming-memory) · [Run locally](#run-the-benchmarks)

The native extension, PDO driver and Laravel package ran in Docker on
WSL2 with an AMD Ryzen 9 9900X. PHP used one logical CPU. ClickHouse used
four others on separate cores.

Times are in **milliseconds**. Each time is the median of the round
medians. The timer includes the query, network transfer and PHP result
conversion. It excludes setup, warmups and validation.

## PHP drivers

Each [driver](drivers.php) ran first in one of five rounds. The
[dataset](setup.sql) has one million rows ordered by ID. The two fetch
queries return a 64-byte string with each row.

| Workload | Native | PDO ClickHouse | one-ck | smi2 | PDO MySQL |
| --- | ---: | ---: | ---: | ---: | ---: |
| Connect and run `SELECT 1` | 2.15 | 1.94 | 1.93 | 2.74 | 1.74 |
| Reuse a connection for `SELECT 1` | 1.05 | 1.09 | 0.85 | 2.87 | 0.50 |
| Look up one ID | 1.97 | 1.99 | 1.68 | 4.57 | 1.29 |
| Group 1 million rows | 7.34 | 7.36 | 6.52 | 11.61 | 5.94 |
| Fetch 1,000 rows | 3.53 | 3.76 | 3.29 | 7.88 | 3.79 |
| Fetch 100,000 rows | 21.72 | 20.07 | 86.85 | 151.54 | 52.76 |
| Insert 100 rows | 1.72 | 1.75 | 1.42 | 2.55 | 1.44 |
| Insert 10,000 rows | 6.95 | 6.46 | 9.59 | 18.46 | 4.70 |
| Peak PHP process RSS (MiB) | 81.0 | 91.3 | 84.1 | 163.9 | 89.9 |

The native extension, PDO ClickHouse and `lizhichao/one-ck` 0.2.9 use
ClickHouse's TCP protocol. `smi2/phpclickhouse` 1.26.1230 uses HTTP.
PDO MySQL connects to ClickHouse's MySQL port. The clients use their own
insert APIs. Both PDO drivers send multi-row SQL statements.

**Timings varied between rounds.** For 100,000 rows, the native client's
round medians ranged from 16.59 to 29.84 ms and PDO ClickHouse ranged
from 15.98 to 28.03 ms. The difference between these two drivers is
smaller than the variation within each driver.

Across all 40 driver and workload pairs, the median spread was 50%.
Spread is the difference between the slowest and fastest round medians
divided by the median across rounds.

## Laravel

The [Laravel benchmark](benchmark.php) alternated which client ran first
over four rounds. The native client uses PDO ClickHouse. The HTTP client
uses `laravel-clickhouse/laravel-clickhouse` 1.5.2 with Guzzle 8.9.1.

| Workload | Native TCP | HTTP |
| --- | ---: | ---: |
| Connect and run `SELECT 1` | 2.32 | 2.17 |
| Reuse a connection for `SELECT 1` | 0.99 | 2.22 |
| Look up one ID | 1.47 | 2.81 |
| Group 1 million rows | 5.56 | 7.00 |
| Fetch 1,000 rows | 3.04 | 4.94 |
| Insert 100 rows | 1.60 | 2.63 |

Both the PHP and Laravel comparisons use synchronous inserts into a
`Null` table. ClickHouse counts the rows and discards them. The runner
verified 4,325,900 inserted rows in `system.query_log`, including warmups.

## Typed reads and writes

Each [typed query](client-workloads.php) returns 16,384 rows. The runner
checks every ID and value after each sample. Each of the three rounds
includes 25 timed samples per read and 15 per insert method.

| Column values | Native | PDO ClickHouse | Laravel |
| --- | ---: | ---: | ---: |
| Decimal64 | 2.29 | 2.17 | 3.02 |
| Array of 32 UInt32 values | 6.01 | 6.07 | 6.30 |
| Map with eight entries | 4.66 | 4.14 | 4.98 |
| Invoice subtotal, tax and total | 3.65 | 3.55 | 4.56 |

The Laravel write test inserts 10,000 rows into a temporary `Memory` table.
The last two cases use identical data. After each write the runner checks
all fields and the number of distinct IDs, then truncates the table.

| Insert method | Median (ms) |
| --- | ---: |
| SQL, four columns | 7.82 |
| SQL, including a boolean | 8.09 |
| Typed block with `insertNative()`, including a boolean | 7.13 |

## Streaming memory

The [memory test](streaming.php) reads a million rows with a block size
of 4,096. It checks each ID and 128-byte string, then discards the row.
The table shows the median peak resident memory of three fresh PHP
processes, including native allocations. Only the buffered PDO test
raises its byte limit to 256 MiB.

| Read method | Peak RSS (MiB) |
| --- | ---: |
| Native `nextBlock()` and `toArray()` | 32.8 |
| PDO, buffered | 177.6 |
| PDO, streaming | 31.6 |
| Laravel `cursor()` | 31.7 |

## Run the benchmarks

From the root of [clickhouse-php](https://github.com/lucasacoutinho/clickhouse-php),
use Docker with Compose and Bash. The runner builds both extensions from
the checkout, starts an isolated ClickHouse server and removes it on exit.

```bash
git submodule update --init --recursive
cd packages/laravel/laravel-clickhouse
BENCHMARK_RESULTS_DIR="$PWD/benchmark-results" ./benchmarks/run.sh all
```

Use `drivers`, `laravel` or `clients` in place of `all` to run one suite.
`clients` includes typed queries, inserts and streaming memory.

To repeat the CPU placement, export `BENCHMARK_CLIENT_CPUS=12` and
`BENCHMARK_SERVER_CPUS=4,6,8,10` before running the command. Choose CPU
IDs available to Docker on your machine. Without those variables, Docker
schedules both containers normally.

Set `BENCHMARK_ROUNDS` to override the default round counts or
`BENCHMARK_BASE_IMAGE` to supply an image with both extensions installed.
Without `BENCHMARK_RESULTS_DIR`, the runner removes the JSON files after
printing the results.
