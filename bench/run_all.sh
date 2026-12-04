#!/usr/bin/env bash
# 一键压测: 准备 fixture -> 压测运行时 -> 压测 fpm 等效 -> 汇总
# 用法:
#   TP_SRC=/path/to/tp8-project PHP=/path/to/static/php bash run_all.sh
# 说明: PHP 需为静态 php CLI(与运行时同源构建最公平), 仅 fpm 对照需要。
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
APP="${APP:-/tmp/tw_bench_app}"

if [ ! -d "$APP/vendor" ]; then
  TP_SRC="${TP_SRC:?请设置 TP_SRC 指向已 composer install 的 TP8 项目}" bash "$HERE/setup_fixture.sh" "$APP"
fi

echo "========== 运行时(常驻) =========="
APP="$APP" bash "$HERE/bench_runtime.sh"   | tee /tmp/tw_bench_runtime.txt

if [ -n "${PHP:-}" ] && command -v "$PHP" >/dev/null 2>&1; then
  echo "========== php-fpm 等效(每请求冷启动) =========="
  PHP="$PHP" APP="$APP" bash "$HERE/bench_fpm.sh" | tee /tmp/tw_bench_fpm.txt
else
  echo "(未提供 PHP, 跳过 fpm 对照。设置 PHP=/path/to/static/php 可启用)"
fi

echo "========== 结果文件 =========="
echo "/tmp/tw_bench_runtime.txt  /tmp/tw_bench_fpm.txt"
