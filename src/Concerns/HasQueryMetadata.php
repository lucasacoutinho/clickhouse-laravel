<?php

namespace ClickHouse\Laravel\Concerns;

use Closure;
use LogicException;
use PDO;
use RuntimeException;
use SplObjectStorage;
use Throwable;
use WeakReference;

trait HasQueryMetadata
{
    /** @var WeakReference<PDO>|null */
    private ?WeakReference $lastQueryPdo = null;

    /** @var (Closure(PDO): void)|null */
    private ?Closure $queryIdScope = null;

    /**
     * Apply the ID lazily to each PDO used by the callback, including any
     * replacement handles opened during failover. Nested scopes restore
     * the ID they found on each handle.
     *
     * @template TResult
     *
     * @param  Closure(static): TResult  $callback
     * @return TResult
     */
    public function withQueryId(string $queryId, Closure $callback): mixed
    {
        $attribute = self::nativeAttribute('PDO::CLICKHOUSE_ATTR_QUERY_ID');
        $previous = $this->queryIdScope;
        /** @var SplObjectStorage<PDO, string> $originals */
        $originals = new SplObjectStorage;
        $this->queryIdScope = static function (PDO $pdo) use ($originals, $attribute, $queryId): void {
            if (isset($originals[$pdo])) {
                return;
            }

            $id = $pdo->getAttribute($attribute);
            if (! is_string($id)) {
                throw new RuntimeException('Could not read the current ClickHouse query ID.');
            }

            $originals[$pdo] = $id;
            self::setQueryId($pdo, $attribute, $queryId);
        };

        try {
            $result = $callback($this);
        } finally {
            $this->queryIdScope = $previous;
            $restoreFailure = self::restoreQueryIds($originals, $attribute);
        }

        if ($restoreFailure !== null) {
            throw $restoreFailure;
        }

        return $result;
    }

    /**
     * @return array{query_id: string, rows: int|string, bytes: int|string, total_rows: int|string, written_rows: int|string, written_bytes: int|string}
     */
    public function lastQueryStats(): array
    {
        $attribute = self::nativeAttribute('PDO::CLICKHOUSE_ATTR_QUERY_STATS');
        $pdo = $this->lastQueryPdo?->get() ?? $this->getPdo();

        /** @var array{query_id: string, rows: int|string, bytes: int|string, total_rows: int|string, written_rows: int|string, written_bytes: int|string} $stats */
        $stats = $pdo->getAttribute($attribute);

        return $stats;
    }

    private function trackQueryPdo(PDO $pdo): void
    {
        if ($this->queryIdScope !== null) {
            ($this->queryIdScope)($pdo);
        }

        $this->lastQueryPdo = WeakReference::create($pdo);
    }

    /** @param SplObjectStorage<PDO, string> $originals */
    private static function restoreQueryIds(SplObjectStorage $originals, int $attribute): ?Throwable
    {
        $failure = null;
        foreach ($originals as $pdo) {
            try {
                self::setQueryId($pdo, $attribute, $originals[$pdo]);
            } catch (Throwable $exception) {
                $failure ??= $exception;
            }
        }

        return $failure;
    }

    private static function setQueryId(PDO $pdo, int $attribute, string $queryId): void
    {
        if (! $pdo->setAttribute($attribute, $queryId)) {
            throw new RuntimeException('Could not set the ClickHouse query ID.');
        }
    }

    private static function nativeAttribute(string $name): int
    {
        if (! defined($name)) {
            throw new LogicException("This operation requires ext-pdo_clickhouse with {$name} support.");
        }

        /** @var int $attribute */
        $attribute = constant($name);

        return $attribute;
    }
}
