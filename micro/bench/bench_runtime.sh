#!/usr/bin/env bash
# 压测 think-webworker 常驻运行时
# 用法: BIN=./dist/think-webworker APP=/tmp/tw_bench_app bash bench_runtime.sh
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
BIN="${BIN:-$HERE/../dist/think-webworker}"
APP="${APP:-/tmp/tw_bench_app}"
PORT="${PORT:-18200}"
WORKERS="${WORKERS:-8}"
PATH_UNDER_TEST="${PATH_UNDER_TEST:-/bench}"

clean(){ fuser -k "${PORT}/tcp" >/dev/null 2>&1 || true; pkill -9 -f "dist/think-webworker start" >/dev/null 2>&1 || true; pkill -9 -f "name=twbench" >/dev/null 2>&1 || true; sleep 0.6; }
clean
rm -rf "$APP"/runtime/* 2>/dev/null || true

echo "#### think-webworker (workers=$WORKERS) ####"
setsid "$BIN" start -d --app-dir="$APP" --port="$PORT" --count="$WORKERS" --name=twbench >/tmp/bench_runtime.out 2>&1
sleep 3
python3 "$HERE/loadgen.py" 127.0.0.1 "$PORT" "$PATH_UNDER_TEST" 8 2 >/dev/null 2>&1 || true   # warmup
for c in 8 32 64 128; do
  python3 "$HERE/loadgen.py" 127.0.0.1 "$PORT" "$PATH_UNDER_TEST" "$c" 8
done
"$BIN" stop --app-dir="$APP" --name=twbench >/dev/null 2>&1 || true
sleep 1
clean
