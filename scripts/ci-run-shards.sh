#!/usr/bin/env bash
set -euo pipefail

mode=${1:-}
if [[ "$mode" != tests && "$mode" != writer ]]; then
  echo 'Usage: bash scripts/ci-run-shards.sh tests|writer' >&2
  exit 2
fi

scratch=$(mktemp -d -p "$PWD" _ci-run-XXXXXX)
pids=()
for shard in 0 1 2 3; do
  if [[ "$mode" == tests ]]; then
    php scripts/ci-test-shard.php "$shard" 4 > "$scratch/$shard.log" 2>&1 &
  else
    (
      php scripts/writer-gates.php tokens 3 "$shard/4"
      php scripts/writer-gates.php lines 2 "$shard/4"
      php scripts/writer-gates.php random 20000 1 "$shard/4"
    ) > "$scratch/$shard.log" 2>&1 &
  fi
  pids+=("$!")
done

failed=0
for shard in 0 1 2 3; do
  if ! wait "${pids[$shard]}"; then
    failed=1
  fi
  echo "=== $mode shard $shard ==="
  cat "$scratch/$shard.log"
done
exit "$failed"
