#!/usr/bin/env bash
BIN=/mnt/e/workspace/think-webworker-1.0.4/micro/dist/think-webworker
APPDIR=${APPDIR:-/mnt/e/workspace/think-webworker-1.0.4/.microtmp/tp6test}
PORT=${PORT:-18990}
chmod +x "$BIN"

cleanup() {
  fuser -k "$PORT/tcp" >/dev/null 2>&1
  pkill -9 -f twtest6 >/dev/null 2>&1
  pkill -9 -f "micro/dist/think-webworker" >/dev/null 2>&1
  sleep 0.5
}

cleanup
rm -f /tmp/tw6.out
rm -rf "$APPDIR/runtime"/*

echo "=== start ==="
setsid "$BIN" start --app-dir="$APPDIR" --port="$PORT" --name=twtest6 </dev/null >/tmp/tw6.out 2>&1 &
sleep 3

echo "=== startup log ==="
head -14 /tmp/tw6.out

echo "=== requests ==="
echo -n "GET /think -> "; curl -s --max-time 5 "http://127.0.0.1:$PORT/think"; echo
echo -n "GET /hello/world -> "; curl -s --max-time 5 "http://127.0.0.1:$PORT/hello/world"; echo
echo -n "GET /hello/:name(中文) -> "; curl -s --max-time 5 "http://127.0.0.1:$PORT/hello/张三"; echo
echo -n "GET / (Index) -> "; curl -s --max-time 5 "http://127.0.0.1:$PORT/" | grep -o "ThinkPHP V[0-9.]*" | head -1; echo
echo -n "GET /nope -> "; curl -s -o /dev/null -w "status=%{http_code}" --max-time 5 "http://127.0.0.1:$PORT/nope/x"; echo

echo "=== log tail ==="
tail -15 /tmp/tw6.out

echo "=== stop ==="
"$BIN" stop --app-dir="$APPDIR" >/dev/null 2>&1
cleanup
echo done
