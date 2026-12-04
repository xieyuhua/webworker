#!/usr/bin/env bash
BIN=/mnt/e/workspace/think-webworker-1.0.4/micro/dist/think-webworker
APPDIR=/mnt/e/workspace/think-webworker-1.0.4/.microtmp/tp6test
PORT=18990
chmod +x "$BIN"
cleanup() { fuser -k "$PORT/tcp" >/dev/null 2>&1; pkill -9 -f twtest6 >/dev/null 2>&1; pkill -9 -f "micro/dist/think-webworker" >/dev/null 2>&1; sleep 0.5; }
cleanup
rm -f /tmp/tw6.out /tmp/cookies.txt
rm -rf "$APPDIR/runtime"/*

setsid "$BIN" start --app-dir="$APPDIR" --port="$PORT" --name=twtest6 </dev/null >/tmp/tw6.out 2>&1 &
sleep 3

echo "=== POST form ==="
curl -s --max-time 5 -X POST "http://127.0.0.1:$PORT/test/post?a=1" -d "b=2&c=3"; echo

echo "=== POST json ==="
curl -s --max-time 5 -X POST "http://127.0.0.1:$PORT/test/post" -H "Content-Type: application/json" -d '{"k":"v"}'; echo

echo "=== cookie set/get ==="
curl -s --max-time 5 -c /tmp/cookies.txt "http://127.0.0.1:$PORT/test/setcookie" >/dev/null
curl -s --max-time 5 -b /tmp/cookies.txt "http://127.0.0.1:$PORT/test/getcookie"; echo

echo "=== session set/get (same jar) ==="
curl -s --max-time 5 -b /tmp/cookies.txt -c /tmp/cookies.txt "http://127.0.0.1:$PORT/test/setsession"; echo
curl -s --max-time 5 -b /tmp/cookies.txt "http://127.0.0.1:$PORT/test/getsession"; echo

echo "=== log tail ==="
tail -8 /tmp/tw6.out

"$BIN" stop --app-dir="$APPDIR" >/dev/null 2>&1
cleanup
echo done
