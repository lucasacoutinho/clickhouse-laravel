# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

## [1.6.4] - 2026-12-30

### Added

- Stream results with `cursor()` and send typed blocks with `insertNative()`
  over the active PDO session.
- Scope query IDs with `withQueryId()`, inspect `lastQueryStats()` and set
  separate receive and send timeouts in milliseconds.

### Fixed

- Reject insert rows with mismatched column names, apply Eloquent scopes
  once in parallel queries and distinguish server errors from lost connections.
- Check decimal precision and scale against native driver limits.

### Changed

- Align the Laravel package version with `ext-clickhouse` and
  `ext-clickhouse-pdo`, moving from 1.4.3 directly to 1.6.4.
- Require both extensions at 1.6.4 or later within 1.6.x. Test each Laravel
  release against the matching extension tags.
- Compile booleans directly in literal inserts and accept generators in
  `insertChunked()`.
- Validate scalar fields in `insertNative()` directly and reserve recursive
  validation for nested arrays.

## [1.4.3] - 2026-11-26

### Changed

- Support PHP 8.6 with the paired 1.6.3 native and PDO extensions.
- Compile bulk inserts of strings, numbers and nulls in one pass when the rows
  have matching columns.

## [1.4.2] - 2026-10-31

### Changed

- Test against the 1.6.2 releases of `ext-clickhouse` and `ext-pdo_clickhouse`,
  which connect faster and convert results and insert columns with less CPU.
- Send Query Builder inserts as SQL literals instead of emulated bindings. Floats
  no longer force ClickHouse off its fast `VALUES` parser, and each row no longer
  costs a client binding. Query listeners receive inserts with the values in the
  SQL and an empty bindings array.

## [1.4.1] - 2026-10-31

### Changed

- Test against the 1.6.1 releases of `ext-clickhouse` and `ext-pdo_clickhouse`,
  which reject malformed and excessively nested type names, read ProfileInfo
  flags as bytes, and report the failing CA path when TLS setup cannot load it.
- Move the benchmark fixtures to Laravel 13.39.0, because Composer refuses
  13.22.0 under its security advisory, and disable async inserts on the
  benchmark server so insert results measure the client.

### Added

- Add a framework-free driver benchmark covering `ext-clickhouse`,
  `pdo_clickhouse`, `smi2/phpclickhouse`, `lizhichao/one-ck`, and `pdo_mysql`.

## [1.4.0] - 2026-10-23

### Changed

- Require matching 1.6.x releases of `ext-clickhouse` and
  `ext-pdo_clickhouse`, including fixes for idle handshakes, premature socket
  EOF, compressed block validation, array element types, and DateTime timezones.

## [1.3.1] - 2026-09-12

### Fixed

- Allow nullable buffer limits in connection configuration and use ordinary
  optional environment entries in the published config. Unset or `null` limits
  use the PDO defaults.

## [1.3.0] - 2026-09-12

### Added

- Configure PDO result limits through `max_buffered_rows` and
  `max_buffered_bytes`, including optional environment variables and cluster
  connection inheritance.

### Changed

- Require matching 1.5.x native and PDO extensions, which reject unsupported
  transactions and cancel oversized buffered results without leaving unread
  query responses on the connection.

## [1.2.0] - 2026-09-12

### Changed

- Require matching 1.4.x releases of `ext-clickhouse` and
  `ext-pdo_clickhouse`, starting at 1.4.1.
- Run native integration CI against ClickHouse 26.3, 26.6, and 26.8.

## [1.1.0] - 2026-08-16

### Changed

- Require matching 1.3.x releases of `ext-clickhouse` and
  `ext-pdo_clickhouse`.
- Run native integration CI and the benchmark fixture against the v1.3.0
  drivers.
- Rework the README around a shorter install path and explicit native version
  pairing.

## [1.0.0] - 2026-07-26

### Added

- Published package configuration with automatic, non-destructive connection
  registration.
- TLS, custom CA, mutual-TLS, compression, persistent-connection, retry, and
  backoff configuration.
- Safe sequential endpoint failover.
- Native `Bool`, `Date32`, `Time`, and `Time64` schema types, PDO-safe
  `json()`/`jsonb()` String columns, and explicit native `JSON` opt-in.
- Table sampling, TTLs, comments, column expressions, column TTLs, comments,
  skip indexes, projections, rename-column, and change-column schema support.
- `ClickHouseValue` helpers for `Array`, `Map`, `Tuple`, and `JSON` values.
- Synchronous-mutation and asynchronous-insert query helpers.
- Laravel-style `Eloquent\Model`, named `final` table queries, SAMPLE offsets,
  array-based `LIMIT BY`, key/value settings, and the complete PREWHERE
  predicate family.
- Multiple scalar, subquery, raw, and recursive CTEs with correctly ordered
  bindings.
- `GLOBAL IN` / `GLOBAL NOT IN`, empty / not-empty predicates, and explicit
  `UNION`, `INTERSECT`, and `EXCEPT` `ALL` / `DISTINCT` operations.
- Lightweight and partition-scoped deletes for the query builder and Eloquent.
- A ClickHouse-compatible Laravel migration repository.
- Parallel query-builder and Eloquent selects through Laravel's concurrency
  drivers.
- Typed ClickHouse column definitions with fluent codec, TTL, materialized,
  alias, ephemeral, and low-cardinality modifiers.
- PHPStan at level `max`, Psalm at error level 1, Pint, current PHPUnit
  support, and live ClickHouse 26.3/26.6 CI.
- A reproducible native TCP/PDO versus default Guzzle HTTP performance
  comparison with version-pinned fixtures and measured reference results.

### Changed

- Require PHP 8.2+, maintained Laravel 12/13, and version 1.2.0+ of both native
  extensions.
- Preserve SQL binding order across PREWHERE, JOIN subqueries, WHERE, and
  mutation clauses.
- Preserve expression placeholders in PREWHERE and INSERT-select settings.
- Validate or quote ClickHouse identifiers, tokens, settings, table functions,
  schema expressions, and literals.
- Execute cluster writes once on the active node. Replication is delegated to
  ClickHouse engines instead of client-side fan-out.
- Retry read-only operations after lost connections; write retries require
  explicit opt-in.
- Use PDO affected-row accounting for inserts and mutations.
- Keep Eloquent mass assignment guarded until a concrete model declares
  `$fillable` or `$guarded`.
- Refresh `updated_at` on every save when using `HasClickHouseTimestamps`.
- Accept arrays as well as variadic values for schema primary and ordering keys.
- Preserve Laravel Eloquent delete callbacks for ordinary deletes while
  exposing explicit physical ClickHouse delete modes.

### Fixed

- PREWHERE binding order when methods are called after WHERE.
- Duplicate JOIN-subquery bindings after repeated query compilation.
- Quoting of `remote()` and `merge()` table-function arguments.
- Placement of INSERT settings before `VALUES` or `FORMAT`.
- Mutation settings and synchronous mutation execution.
- Initial cluster failover when the first endpoint is unavailable.
- Nullable low-cardinality columns now compile as
  `LowCardinality(Nullable(...))`.
- Schema metadata now returns Laravel's normalized table shape and validates
  column metadata returned by the driver.
- Schema ALTER commands that previously emitted every blueprint column.
- Laravel 12/13 grammar and blueprint constructor compatibility.
- Global ordering, limits, offsets, FORMAT, and SETTINGS placement on compound
  ClickHouse set queries.
- Migration repository replacement for every migration command, rather than
  only the install command.

### Security

- Reject unsafe format, setting, sample, JOIN, interval, DSN, TLS, and schema
  inputs instead of interpolating them into SQL.
- Reject non-finite numeric literals, malformed ports/timeouts, and unsafe
  multi-statement convenience expressions.
- Require explicit predicates for UPDATE/DELETE and reject query clauses that
  ClickHouse mutations cannot honor.
- Validate PREWHERE operators and JOIN keys, and conservatively avoid replaying
  ambiguous `WITH` statements as read-only queries.

### Breaking

- Laravel 10 and 11 are no longer supported because both are beyond Laravel's
  security-support window.
- Transactions throw by default instead of silently running without atomicity.
- Cluster writes are no longer fanned out by the Laravel client.
- `ClickHouseModel` no longer disables Laravel mass-assignment protection.

[Unreleased]: https://github.com/lucasacoutinho/clickhouse-laravel/compare/v1.6.4...HEAD
[1.6.4]: https://github.com/lucasacoutinho/clickhouse-laravel/compare/v1.4.3...v1.6.4
[1.4.3]: https://github.com/lucasacoutinho/clickhouse-laravel/compare/v1.4.2...v1.4.3
[1.4.2]: https://github.com/lucasacoutinho/clickhouse-laravel/compare/v1.4.1...v1.4.2
[1.4.1]: https://github.com/lucasacoutinho/clickhouse-laravel/compare/v1.4.0...v1.4.1
[1.4.0]: https://github.com/lucasacoutinho/clickhouse-laravel/compare/v1.3.1...v1.4.0
[1.3.1]: https://github.com/lucasacoutinho/clickhouse-laravel/compare/v1.3.0...v1.3.1
[1.3.0]: https://github.com/lucasacoutinho/clickhouse-laravel/compare/v1.2.0...v1.3.0
[1.2.0]: https://github.com/lucasacoutinho/clickhouse-laravel/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/lucasacoutinho/clickhouse-laravel/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/lucasacoutinho/clickhouse-laravel/releases/tag/v1.0.0
