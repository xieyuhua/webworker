#!/usr/bin/env bash
BIN=/mnt/e/workspace/think-webworker-1.0.4/micro/dist/think-webworker
APPDIR=/mnt/e/workspace/think-webworker-1.0.4/.microtmp/tp6test
PORT=18990
cleanup() { fuser -k "$PORT/tcp" >/dev/null 2>&1; pkill -9 -f twtest6 >/dev/null 2>&1; pkill -9 -f "micro/dist/think-webworker" >/dev/null 2>&1; sleep 0.5; }
cleanup
rm -f /tmp/tw6.out
rm -rf "$APPDIR/runtime"/*
setsid "$BIN" start --app-dir="$APPDIR" --port="$PORT" --name=twtest6 </dev/null >/tmp/tw6.out 2>&1 &
sleep 3
echo "=== POST form raw ==="
curl -s --max-time 5 -X POST "http://127.0.0.1:$PORT/test/post?a=1" -d "b=2&c=3" -o /tmp/post.html
grep -oE "<h1>[^<]*</h1>|<div class=\"info\">[^<]*|错误位置|LINE[^<]*" /tmp/post.html | head -5
echo "--- title/message ---"
grep -oE "\[[0-9]+\][^<]+|[A-Za-z\\\\]+Exception[^<]*|Call to[^<]*|Undefined[^<]*" /tmp/post.html | head -5
"$BIN" stop --app-dir="$APPDIR" >/dev/null 2>&1
cleanup
