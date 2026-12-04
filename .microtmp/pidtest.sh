#!/usr/bin/env bash
BIN=/mnt/e/workspace/think-webworker-1.0.4/micro/dist/think-webworker
APPDIR=/mnt/e/workspace/think-webworker-1.0.4/.microtmp/tp6test
PORT=18994
clean(){ fuser -k "$PORT/tcp" >/dev/null 2>&1; pkill -9 -f twpid >/dev/null 2>&1; pkill -9 -f "micro/dist/think-webworker" >/dev/null 2>&1; sleep 0.6; }
clean
rm -f "$APPDIR"/runtime/webworker/*.pid

"$BIN" start -d --app-dir="$APPDIR" --port="$PORT" --count=2 --name=twpid >/tmp/p.out 2>&1
sleep 2

echo "=== pid files under runtime ==="
ls -la "$APPDIR/runtime/webworker/" 2>&1
echo "=== pid content ==="
for f in "$APPDIR"/runtime/webworker/*.pid; do echo "$f => $(cat "$f" 2>/dev/null)"; done
echo "=== master procs (twpid) ==="
pgrep -af twpid | grep -v pgrep
echo "=== is pid alive? ==="
P=$(cat "$APPDIR"/runtime/webworker/twpid.pid 2>/dev/null)
echo "pidfile=$P"; if [ -n "$P" ]; then if kill -0 "$P" 2>/dev/null; then echo "ALIVE"; else echo "DEAD"; fi; fi
echo "=== run status again (direct) ==="
"$BIN" status --app-dir="$APPDIR" 2>&1 | tail -6
clean
echo done
