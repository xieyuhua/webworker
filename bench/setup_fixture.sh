#!/usr/bin/env bash
# 生成一个零业务开销的 ThinkPHP 测试项目(用于压测)
# 用法: TP_SRC=/path/to/any/tp8-project bash setup_fixture.sh [输出目录]
#   TP_SRC 需指向一个已 composer install 的 TP8 项目(借其 vendor/ 与 config/)
set -euo pipefail

TP_SRC="${TP_SRC:-}"
OUT="${1:-/tmp/tw_bench_app}"

if [ -z "$TP_SRC" ] || [ ! -d "$TP_SRC/vendor" ]; then
  echo "错误: 请设置 TP_SRC 指向一个已 composer install 的 ThinkPHP 8 项目根目录" >&2
  exit 1
fi

rm -rf "$OUT"
mkdir -p "$OUT/app/controller" "$OUT/route" "$OUT/public"
cp -r "$TP_SRC/vendor" "$OUT/vendor"
cp -r "$TP_SRC/config" "$OUT/config"

cat > "$OUT/app/controller/Index.php" <<'PHP'
<?php
namespace app\controller;
class Index
{
    public function index()
    {
        return "OK";
    }
}
PHP

cat > "$OUT/route/app.php" <<'PHP'
<?php
use think\facade\Route;
// 零业务路由: 直接返回固定字符串, 便于测量框架/handler 开销
Route::get("bench", fn () => "OK");
PHP

echo '<?php echo "OK";' > "$OUT/public/bench.php"
echo "fixture 已生成: $OUT"
