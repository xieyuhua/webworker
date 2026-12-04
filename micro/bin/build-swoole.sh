#!/usr/bin/env bash
# +----------------------------------------------------------------------
# | 构建「含 swoole 扩展」的 micro.sfx，然后打包成本项目二进制
# +----------------------------------------------------------------------
# | 在 Linux x86_64 构建机上运行(需 gcc/make/autoconf/pkg-config 等, spc 会提示)。
# | 产物: micro/build/micro.sfx(含 swoole) + micro/dist/think-webworker
# |
# | 用法:
# |   bash micro/bin/build-swoole.sh                # 默认 PHP 8.3 + swoole(自动匹配 5.x)
# |   PHP_VER=8.3 EXTS="...,swoole" bash micro/bin/build-swoole.sh
# |   SKIP_REBUILD=1 bash micro/bin/build-swoole.sh # 只生成 micro.sfx, 不重打包二进制
# +----------------------------------------------------------------------
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
MICRO_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"
BUILD_DIR="$MICRO_DIR/build"
SPC_DIR="$BUILD_DIR/spc"
SFX_FILE="$BUILD_DIR/micro.sfx"

PHP_VER="${PHP_VER:-8.3}"
SPC_URL="${SPC_URL:-https://dl.static-php.dev/static-php-cli/spc-bin/nightly/spc-linux-x86_64.tar.gz}"

# 默认扩展集合(与当前运行时保持一致 + swoole)。可按需增删。
DEF_EXTS="bcmath,bz2,calendar,ctype,curl,dom,exif,fileinfo,filter,ftp,gd,gmp,iconv,mbstring,mysqli,mysqlnd,openssl,pdo,pdo_mysql,pdo_pgsql,pdo_sqlite,pgsql,redis,session,simplexml,sockets,sqlite3,tokenizer,xml,xmlreader,xmlwriter,zip,swoole"
EXTS="${EXTS:-$DEF_EXTS}"

log(){ echo "[build-swoole] $*"; }
die(){ echo "[build-swoole] 错误: $*" >&2; exit 1; }

# 基本环境检查
command -v curl >/dev/null 2>&1 || die "需要 curl"
command -v tar  >/dev/null 2>&1 || die "需要 tar"

# 1. 准备 spc(static-php-cli)
mkdir -p "$SPC_DIR"
if [ ! -x "$SPC_DIR/spc" ]; then
    log "下载 static-php-cli(spc)..."
    curl -fsSL --max-time 120 -o "$SPC_DIR/spc.tar.gz" "$SPC_URL" || die "spc 下载失败: $SPC_URL"
    tar xzf "$SPC_DIR/spc.tar.gz" -C "$SPC_DIR" || die "spc 解压失败"
    # 解压后可能为 spc 或子目录内 spc
    if [ ! -x "$SPC_DIR/spc" ]; then
        found="$(find "$SPC_DIR" -maxdepth 2 -type f -name spc | head -1)"
        [ -n "$found" ] && cp "$found" "$SPC_DIR/spc" && chmod +x "$SPC_DIR/spc"
    fi
fi
[ -x "$SPC_DIR/spc" ] || die "未得到可执行的 spc"
log "spc 版本: $("$SPC_DIR/spc" --version 2>/dev/null | head -1)"

# 2. 编译含 swoole 的 micro.sfx
log "开始编译 PHP $PHP_VER + swoole (micro SAPI)..."
log "扩展: $EXTS"
log "提示: 首次编译会下载 PHP/swoole 源码与依赖, 耗时较长。"
# spc 会按 PHP 版本自动拉取兼容的 swoole(8.3 => 5.x)
"$SPC_DIR/spc" build "$EXTS" --build-micro --with-libs=libcares || die "spc build 失败, 请查看上方日志(或先运行 spc doctor 修复环境)"

# 3. 定位产出的 micro.sfx
PRODUCED=""
for p in \
    "$PWD/buildroot/bin/micro.sfx" \
    "$MICRO_DIR/buildroot/bin/micro.sfx" \
    "$(find . -maxdepth 4 -name micro.sfx 2>/dev/null | head -1)" ; do
    [ -n "$p" ] && [ -f "$p" ] && PRODUCED="$p" && break
done
# spc 也可能输出到 ~/.cache 或 ./buildroot
if [ -z "$PRODUCED" ]; then
    PRODUCED="$(find / -name 'micro.sfx' -newermt '-15 minutes' 2>/dev/null | head -1 || true)"
fi
[ -n "$PRODUCED" ] && [ -f "$PRODUCED" ] || die "未找到 spc 产出的 micro.sfx"

cp "$PRODUCED" "$SFX_FILE"
chmod +x "$SFX_FILE"
log "已生成含 swoole 的 micro.sfx: $SFX_FILE ($(du -h "$SFX_FILE" | cut -f1))"

# 4. 校验 swoole 是否真的在内
CHK="$(mktemp)"
cat > "$CHK" <<'PHP'
<?php
echo "swoole=", extension_loaded('swoole') ? '1' : '0', "\n";
echo "swoole_version=", defined('SWOOLE_VERSION') ? SWOOLE_VERSION : '-', "\n";
echo "has_event=", class_exists('Swoole\\Event') ? '1' : '0', "\n";
echo "has_runtime=", class_exists('Swoole\\Runtime') ? '1' : '0', "\n";
PHP
cat "$SFX_FILE" "$CHK" > "$CHK.bin" && chmod +x "$CHK.bin" && "$CHK.bin" 2>&1 | sed 's/^/[verify] /' || true
rm -f "$CHK" "$CHK.bin"

# 5. 重新打包二进制(除非 SKIP_REBUILD=1)
if [ "${SKIP_REBUILD:-0}" = "1" ]; then
    log "SKIP_REBUILD=1, 跳过二进制打包。稍后可执行: php -d phar.readonly=0 micro/bin/build.php"
else
    if command -v php >/dev/null 2>&1; then
        log "重新打包二进制..."
        php -d phar.readonly=0 "$SCRIPT_DIR/build.php"
        log "完成: micro/dist/think-webworker(含 swoole)。启动时用 --event-loop=swoole 启用。"
    else
        log "未找到 php, 跳过打包。请在本机执行: php -d phar.readonly=0 micro/bin/build.php"
    fi
fi
