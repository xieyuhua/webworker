#!/usr/bin/env bash
BIN=/mnt/e/workspace/think-webworker-1.0.4/micro/dist/think-webworker
APPDIR=/mnt/e/workspace/think-webworker-1.0.4/.microtmp/tp6test
PORT=18990
fuser -k $PORT/tcp >/dev/null 2>&1; pkill -9 -f twtest6 >/dev/null 2>&1; pkill -9 -f "micro/dist/think-webworker" >/dev/null 2>&1; sleep 0.5
rm -rf "$APPDIR/runtime"/*
setsid "$BIN" start --app-dir="$APPDIR" --port=$PORT --name=twtest6 </dev/null >/tmp/tw6.out 2>&1 &
sleep 3
curl -s --max-time 5 -X POST "http://127.0.0.1:$PORT/test/post?a=1" -d "b=2&c=3" -o /tmp/post.html
echo "--- exception snippet ---"
sed -e 's/<[^>]*>/ /g' /tmp/post.html | tr -s ' \n' ' \n' | grep -iE "exception|error|undefined|call to|not found|TypeError|method" | head -12
echo "--- runtime logs ---"
find "$APPDIR/runtime" -name "*.log" 2>/dev/null | while read f; do echo "[$f]"; tail -n 40 "$f"; done | grep -iE "error|exception|undefined|call to|TypeError|\[[0-9]+\]" | head -12
"$BIN" stop --app-dir="$APPDIR" >/dev/null 2>&1
fuser -k $PORT/tcp >/dev/null 2>&1; pkill -9 -f twtest6 >/dev/null 2>&1
