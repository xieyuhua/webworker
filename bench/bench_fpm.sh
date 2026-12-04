#!/usr/bin/env bash
# 压测 "php-fpm 等效": 每请求冷启动一个 php 进程并引导 TP 全栈
# 需要: 一个静态 php CLI(与运行时同源构建最公平), 可用 static-php-cli 下载
# 用法: PHP=/path/to/php APP=/tmp/tw_bench_app bash bench_fpm.sh
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
PHP="${PHP:-php}"
APP="${APP:-/tmp/tw_bench_app}"
PORT="${PORT:-18300}"
MAX_CHILDREN="${MAX_CHILDREN:-64}"

# 生成每请求冷启动脚本
cat > "$APP/_cli_run.php" <<PHP
<?php
require '$APP/vendor/autoload.php';
\$app = new think\App('$APP/');
\$_SERVER['REQUEST_METHOD']='GET'; \$_SERVER['REQUEST_URI']='/bench';
\$_SERVER['SCRIPT_NAME']='/index.php'; \$_SERVER['PATH_INFO']='/bench'; \$_SERVER['HTTP_HOST']='127.0.0.1';
\$req = \$app->make('request', [], true); \$app->instance('request', \$req);
echo \$app->http->run(\$req)->getContent();
PHP

echo "---- 单次冷启动耗时(php + TP 引导) ----"
for i in 1 2 3; do /usr/bin/time -f "%e s" "$PHP" "$APP/_cli_run.php" >/dev/null 2>/tmp/tw_cold.txt; cat /tmp/tw_cold.txt; done

pkill -9 -f "fpm_sim.py" >/dev/null 2>&1 || true; fuser -k "${PORT}/tcp" >/dev/null 2>&1 || true; sleep 0.5
echo "---- fpm 等效压测(max_children=$MAX_CHILDREN) ----"
setsid python3 "$HERE/fpm_sim.py" "$PORT" "$MAX_CHILDREN" "$PHP" "$APP/_cli_run.php" >/tmp/fpm_sim.out 2>&1 &
sleep 1
for c in 8 32 64; do
  python3 "$HERE/loadgen.py" 127.0.0.1 "$PORT" /bench "$c" 8
done
pkill -9 -f "fpm_sim.py" >/dev/null 2>&1 || true; fuser -k "${PORT}/tcp" >/dev/null 2>&1 || true
