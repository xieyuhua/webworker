#!/usr/bin/env bash
BIN=/mnt/e/workspace/think-webworker-1.0.4/micro/dist/think-webworker
APPDIR=/mnt/e/workspace/think-webworker-1.0.4/.microtmp/tp6test
clean(){ fuser -k 18992/tcp 18993/tcp >/dev/null 2>&1; pkill -9 -f twmgmt >/dev/null 2>&1; pkill -9 -f "micro/dist/think-webworker" >/dev/null 2>&1; sleep 0.6; }
clean

echo "===== (A) count=4 foreground ====="
timeout 4 "$BIN" start --app-dir="$APPDIR" --port=18992 --count=4 --name=twmgmt >/tmp/A.out 2>&1
grep -icE "Fatal error" /tmp/A.out | sed 's/^/fatal_lines=/'
grep -iE "Select.php|success" /tmp/A.out | head -3
echo "--- A request ---"
( setsid "$BIN" start --app-dir="$APPDIR" --port=18992 --count=4 --name=twmgmt </dev/null >/tmp/A2.out 2>&1 & ) ; sleep 3
curl -s --max-time 5 "http://127.0.0.1:18992/think"; echo
clean

echo "===== (B) count=1 daemon ====="
"$BIN" start -d --app-dir="$APPDIR" --port=18993 --count=1 --name=twmgmt >/tmp/B.out 2>&1
sleep 2
grep -icE "Fatal error" /tmp/B.out | sed 's/^/fatal_lines=/'
echo -n "B req -> "; curl -s --max-time 5 "http://127.0.0.1:18993/think"; echo
"$BIN" stop --app-dir="$APPDIR" >/dev/null 2>&1
clean
echo done
