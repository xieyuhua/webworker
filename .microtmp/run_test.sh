#!/usr/bin/env bash
BIN=/mnt/e/workspace/think-webworker-1.0.4/micro/dist/think-webworker
APPDIR=${APPDIR:-/tmp/tp8test}
PORT=${PORT:-18989}
chmod +x "$BIN"

cleanup() {
  fuser -k "$PORT/tcp" >/dev/null 2>&1
  pkill -9 -f twtest >/dev/null 2>&1
  pkill -9 -f "micro/dist/think-webworker" >/dev/null 2>&1
  sleep 0.5
}

cleanup
rm -f /tmp/tw.out /tmp/tp8test/runtime/webworker/*.pid

echo "=== start ==="
setsid "$BIN" start --app-dir="$APPDIR" --port="$PORT" --static --name=twtest </dev/null >/tmp/tw.out 2>&1 &
sleep 3

echo "=== startup log ==="
head -14 /tmp/tw.out

echo "=== requests ==="
echo -n "GET /hello?name=abc -> "; curl -s --max-time 5 "http://127.0.0.1:$PORT/hello?name=abc"; echo
echo -n "GET /idx -> "; curl -s --max-time 5 "http://127.0.0.1:$PORT/idx"; echo
echo -n "GET /index/info -> "; curl -s --max-time 5 "http://127.0.0.1:$PORT/index/info?x=1&y=2" -H "Cookie: foo=bar"; echo
echo -n "GET /hello.txt -> "; curl -s --max-time 5 "http://127.0.0.1:$PORT/hello.txt"; echo
echo -n "GET /nope -> "; curl -s -o /dev/null -w "status=%{http_code}" --max-time 5 "http://127.0.0.1:$PORT/nope/x"; echo
echo -n "route param -> "; curl -s --max-time 5 "http://127.0.0.1:$PORT/hello?name=zzz"; echo
echo -n "keep-alive(req2) -> "; curl -s --max-time 5 "http://127.0.0.1:$PORT/hello?name=ka" "http://127.0.0.1:$PORT/idx"; echo

echo "=== log tail ==="
tail -12 /tmp/tw.out

echo "=== stop ==="
"$BIN" stop --app-dir="$APPDIR" >/dev/null 2>&1
cleanup
echo done
