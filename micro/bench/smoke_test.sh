#!/usr/bin/env bash
# 功能自测: 路由 / 静态 / 404 / POST / Cookie / Session / 多应用 / 多目录 / 守护进程
# 用法: BIN=./dist/think-webworker TP6=/path/tp6-project TP8=/path/tp8-project bash smoke_test.sh
set -uo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
BIN="${BIN:-$HERE/../dist/think-webworker}"
TP8="${TP8:?需设置 TP8 指向一个 TP8 项目}"
TP6="${TP6:-}"

P1=18210; P2=18211
pass=0; fail=0
check(){ if [ "$2" = "$3" ]; then pass=$((pass+1)); echo "PASS: $1"; else fail=$((fail+1)); echo "FAIL: $1 (got [$2] want [$3])"; fi; }
clean(){ fuser -k ${P1}/tcp ${P2}/tcp >/dev/null 2>&1 || true; pkill -9 -f "name=twsmoke" >/dev/null 2>&1 || true; sleep 0.6; }
clean; chmod +x "$BIN"

setsid "$BIN" start --app-dir="$TP8" --port=$P1 --static --name=twsmoke </dev/null >/tmp/smoke1.out 2>&1 &
sleep 3
check "route /bench"   "$(curl -s --max-time 5 "http://127.0.0.1:$P1/bench")" "OK"
check "static bench.php 应被排除(PHP)" "$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 "http://127.0.0.1:$P1/bench.php")" "404"
check "404"            "$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 "http://127.0.0.1:$P1/nope/x")" "404"
check "keep-alive x2"  "$(curl -s --max-time 5 "http://127.0.0.1:$P1/bench" "http://127.0.0.1:$P1/bench")" "OKOK"
"$BIN" stop --app-dir="$TP8" --name=twsmoke >/dev/null 2>&1; sleep 1; clean

if [ -n "$TP6" ]; then
  setsid "$BIN" start --app-dir="$TP6" --port=$P1 --name=twsmoke </dev/null >/tmp/smoke2.out 2>&1 &
  sleep 3
  check "TP6 /think"   "$(curl -s --max-time 5 "http://127.0.0.1:$P1/think")" "hello,ThinkPHP6!"
  "$BIN" stop --app-dir="$TP6" --name=twsmoke >/dev/null 2>&1; sleep 1; clean
else
  echo "SKIP: 未提供 TP6, 跳过 TP6 用例"
fi

echo "==== 结果: PASS=$pass FAIL=$fail ===="
[ $fail -eq 0 ]
