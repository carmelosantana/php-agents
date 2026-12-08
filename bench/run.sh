#!/usr/bin/env bash
# Runs bench/run.php in the pinned PHP image, pinned to one CPU, with JIT off and on.
#   bench/run.sh [out-dir] [extra run.php args]      (CPU from BENCH_CPU, default 12)
set -euo pipefail
ROOT=$(cd "$(dirname "$0")/.." && pwd)
IMAGE=${BENCH_IMAGE:-php:8.5-cli@sha256:e33c9c494e41d56e18c4e9609b98dbdeac68682916cd7d2917582492a6e15618}
OUT=${1:-$ROOT/bench/results}; shift || true
CPU=${BENCH_CPU:-12}
mkdir -p "$OUT"
for jit in off on; do
  ini=(-d opcache.enable_cli=1 -d memory_limit=1G)
  [[ $jit == on ]] && ini+=(-d opcache.jit=tracing -d opcache.jit_buffer_size=64M) || ini+=(-d opcache.jit=disable)
  docker run --rm --cpuset-cpus "$CPU" -e BENCH_GIT="$(git -C "$ROOT" rev-parse --short=12 HEAD)$([[ -n $(git -C "$ROOT" status --porcelain) ]] && echo -dirty)" -u "$(id -u):$(id -g)" -v "$ROOT:/app" -v "$OUT:/out" -w /app "$IMAGE" \
    php "${ini[@]}" bench/run.php --out=/out --label="php85-jit-$jit" "$@"
done
