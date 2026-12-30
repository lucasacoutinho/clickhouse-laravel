#!/usr/bin/env bash
set -euo pipefail

suite="${1:-laravel}"
case "$suite" in
    laravel|drivers|clients|all) ;;
    *) echo "Usage: run.sh [laravel|drivers|clients|all]" >&2; exit 2 ;;
esac

if [[ -n "${BENCHMARK_ROUNDS:-}" && ! "$BENCHMARK_ROUNDS" =~ ^[1-9][0-9]*$ ]]; then
    echo "BENCHMARK_ROUNDS must be a positive integer." >&2
    exit 2
fi

benchmark_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
package_dir="$(cd "$benchmark_dir/.." && pwd)"
project="clickhouse-bench-$$"
temporary_results=0
if [[ -z "${BENCHMARK_RESULTS_DIR:-}" ]]; then
    BENCHMARK_RESULTS_DIR="$(mktemp -d /tmp/clickhouse-bench.XXXXXXXX)"
    temporary_results=1
fi
mkdir -p "$BENCHMARK_RESULTS_DIR"
BENCHMARK_RESULTS_DIR="$(cd "$BENCHMARK_RESULTS_DIR" && pwd)"
export BENCHMARK_RESULTS_DIR

compose() {
    docker compose --project-name "$project" --file "$benchmark_dir/compose.yaml" "$@"
}

cleanup() {
    compose down --volumes --remove-orphans >/dev/null 2>&1 || true
    if ((temporary_results)); then
        rm -rf -- "$BENCHMARK_RESULTS_DIR"
    fi
}
trap cleanup EXIT

run_php() {
    compose run --rm --no-TTY --no-deps --user "$(id -u):$(id -g)" benchmark php -d memory_limit=-1 "$@"
}

# In the monorepo the two extensions can be tested before a release image exists.
root="$(git -C "$package_dir" rev-parse --show-toplevel 2>/dev/null || true)"
if [[ -z "${BENCHMARK_BASE_IMAGE:-}" && -n "$root" && -f "$root/tools/benchmark.Dockerfile" ]]; then
    export BENCHMARK_BASE_IMAGE=clickhouse-php-benchmark-base:local
    docker build -f "$root/tools/benchmark.Dockerfile" -t "$BENCHMARK_BASE_IMAGE" "$root/native"
fi
if [[ -n "$root" ]]; then
    NATIVE_SOURCE_REF="$(git -C "$root" rev-parse --short=12 HEAD)"
    if ! git -C "$package_dir" diff --quiet HEAD -- composer.json src; then
        NATIVE_SOURCE_REF="$NATIVE_SOURCE_REF-dirty"
    fi
    export NATIVE_SOURCE_REF
fi

expected_rows=0
run_drivers() {
    local rounds="$1" round index driver path
    local -a drivers results=()
    read -r -a drivers <<< "${BENCHMARK_DRIVERS:-ext-clickhouse pdo-clickhouse one-ck smi2 pdo-mysql}"
    for ((round = 1; round <= rounds; round++)); do
        for ((index = 0; index < ${#drivers[@]}; index++)); do
            driver="${drivers[$(((index + round - 1) % ${#drivers[@]}))]}"
            path="/results/driver-$driver-$round.json"
            run_php drivers.php "$driver" "$path"
            results+=("$path")
        done
    done
    # Include warmups for both insert workloads.
    expected_rows=$((expected_rows + rounds * ${#drivers[@]} * (23 * 100 + 17 * 10000)))
    run_php drivers-report.php "${results[@]}"
}

run_laravel() {
    local rounds="$1" round stack suffix
    local -a stacks
    read -r -a stacks <<< "${BENCHMARK_STACK_ORDER:-http native}"
    if [[ "${stacks[*]}" != 'http native' && "${stacks[*]}" != 'native http' ]]; then
        echo "BENCHMARK_STACK_ORDER must contain 'native' and 'http' exactly once." >&2
        exit 2
    fi

    for ((round = 1; round <= rounds; round++)); do
        suffix=""
        if ((rounds > 1)); then suffix="-$round"; fi
        for stack in "${stacks[@]}"; do
            run_php benchmark.php "$stack" "/results/$stack$suffix.json"
        done
        run_php report.php "/results/native$suffix.json" "/results/http$suffix.json"
        stacks=("${stacks[1]}" "${stacks[0]}")
    done
    expected_rows=$((expected_rows + rounds * 2 * 23 * 100))
}

run_clients() {
    local rounds="$1" round driver mode
    local -a clients=(ext-clickhouse pdo-clickhouse laravel)
    for ((round = 1; round <= rounds; round++)); do
        for driver in "${clients[@]}"; do
            run_php client-workloads.php "$driver" "/results/typed-$driver-$round.json"
        done
        clients=("${clients[1]}" "${clients[2]}" "${clients[0]}")
        # Measure the process high-water mark in a fresh PHP process for each mode.
        for mode in blocks buffered streaming cursor; do
            run_php streaming.php "$mode" "/results/memory-$mode-$round.json"
        done
    done
}

compose build benchmark
compose up --detach --wait clickhouse
compose exec --no-TTY clickhouse clickhouse-client --multiquery < "$benchmark_dir/setup.sql"
case "$suite" in
    drivers) run_drivers "${BENCHMARK_ROUNDS:-3}" ;;
    laravel) run_laravel "${BENCHMARK_ROUNDS:-1}" ;;
    clients) run_clients "${BENCHMARK_ROUNDS:-3}" ;;
    all)
        run_drivers "${BENCHMARK_ROUNDS:-5}"
        run_laravel "${BENCHMARK_ROUNDS:-4}"
        run_clients "${BENCHMARK_ROUNDS:-3}"
        ;;
esac

if ((expected_rows)); then
    actual_rows="$(compose exec --no-TTY clickhouse clickhouse-client --multiquery --query "
        SYSTEM FLUSH LOGS;
        SELECT sum(written_rows) FROM system.query_log
        WHERE type = 'QueryFinish' AND query_kind = 'Insert' AND has(tables, 'default.benchmark_sink')")"
    if [[ "$actual_rows" != "$expected_rows" ]]; then
        echo "Inserted $actual_rows rows, expected $expected_rows." >&2
        exit 1
    fi
    echo "Verified $actual_rows inserted rows."
fi
