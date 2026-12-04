#!/usr/bin/env bash
set -e
SRC=/mnt/e/workspace/biaoge/jdvop/jdvop-tp
rm -rf /tmp/tp8test
mkdir -p /tmp/tp8test
cp -r "$SRC/vendor" /tmp/tp8test/vendor
cp -r "$SRC/config" /tmp/tp8test/config
mkdir -p /tmp/tp8test/app/controller /tmp/tp8test/route /tmp/tp8test/public

cat > /tmp/tp8test/app/controller/Index.php <<'EOF'
<?php
declare(strict_types=1);
namespace app\controller;
class Index
{
    public function index()
    {
        return "HELLO_TP8 index";
    }
    public function info()
    {
        return json_encode([
            "version" => \think\facade\App::version(),
            "method"  => request()->method(),
            "query"   => request()->get(),
            "cookie"  => request()->cookie(),
        ]);
    }
}
EOF

cat > /tmp/tp8test/route/app.php <<'EOF'
<?php
use think\facade\Route;
Route::get("hello", function () {
    return "HELLO_ROUTE " . request()->param("name", "world");
});
Route::get("idx", "Index/index");
EOF

echo "STATIC_OK" > /tmp/tp8test/public/hello.txt
printf 'APP_DEBUG=true\n' > /tmp/tp8test/.env
echo "--- assembled ---"
ls /tmp/tp8test
