#!/usr/bin/env bash
BIN=/mnt/e/workspace/think-webworker-1.0.4/micro/dist/think-webworker
APPDIR=/mnt/e/workspace/think-webworker-1.0.4/.microtmp/tp6test
PORT=18991
chmod +x "$BIN"
cleanup() { fuser -k "$PORT/tcp" >/dev/null 2>&1; pkill -9 -f twmgmt >/dev/null 2>&1; pkill -9 -f "micro/dist/think-webworker" >/dev/null 2>&1; sleep 0.5; }
cleanup
rm -rf "$APPDIR/runtime"/*

echo "=== start daemon count=4 ==="
"$BIN" start -d --app-dir="$APPDIR" --port="$PORT" --count=4 --name=twmgmt
sleep 3

echo "=== processes (expect master + 4 workers) ==="
pgrep -af twmgmt | grep -v pgrep | wc -l
pgrep -af "worker process" | grep -c twmgmt

echo "=== status ==="
"$BIN" status --app-dir="$APPDIR" 2>&1 | head -20

echo "=== 20 concurrent requests (distributed across workers) ==="
for i in $(seq 1 20); do curl -s --max-time 5 "http://127.0.0.1:$PORT/hello/w$i" & done; wait; echo

echo "=== reload ==="
"$BIN" reload --app-dir="$APPDIR" 2>&1 | tail -3
sleep 2
echo -n "after reload -> "; curl -s --max-time 5 "http://127.0.0.1:$PORT/think"; echo

echo "=== stop ==="
"$BIN" stop --app-dir="$APPDIR" 2>&1 | tail -3
sleep 2
echo "=== remaining procs (expect 0) ==="
pgrep -af twmgmt | grep -v pgrep | wc -l
cleanup
echo done
