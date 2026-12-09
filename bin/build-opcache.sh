#!/usr/bin/env bash
# +----------------------------------------------------------------------
# | 构建「含 opcache」的 micro.sfx（常驻运行时推荐），然后打包成本项目二进制
# +----------------------------------------------------------------------
# | 在 Linux x86_64 构建机上运行(需 gcc/make/autoconf/pkg-config 等)。
# | opcache 配置通过 --with-hardcoded-ini 硬编码进 micro.sfx, 无需外部 php.ini。
# |
# | 用法:
# |   bash bin/build-opcache.sh                            # PHP 8.3 + opcache(推荐)
# |   EXTS="$EXTS,swoole" bash bin/build-opcache.sh        # 额外加 swoole
# |   POSTFIX=_opcache bash bin/build-opcache.sh           # 产物命名 micro_opcache.sfx
# |   SKIP_REBUILD=1 bash bin/build-opcache.sh             # 只生成 micro.sfx
# +----------------------------------------------------------------------
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
MICRO_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"
BUILD_DIR="$MICRO_DIR/build"
SPC_DIR="$BUILD_DIR/spc"
SFX_FILE="$BUILD_DIR/micro${POSTFIX:-}.sfx"

PHP_VER="${PHP_VER:-8.3}"
SPC_URL="${SPC_URL:-https://dl.static-php.dev/static-php-cli/spc-bin/nightly/spc-linux-x86_64.tar.gz}"

# 默认扩展(当前运行时所需 + opcache)
DEF_EXTS="bcmath,bz2,calendar,ctype,curl,dom,exif,fileinfo,filter,ftp,gd,gmp,iconv,mbstring,mysqli,mysqlnd,opcache,openssl,pdo,pdo_mysql,pdo_pgsql,pdo_sqlite,pgsql,redis,session,simplexml,sockets,sqlite3,tokenizer,xml,xmlreader,xmlwriter,zip"
EXTS="${EXTS:-$DEF_EXTS}"

# opcache 常驻相关 ini(硬编码进 micro.sfx)
HARDCODE_INIS=(
  "opcache.enable=1"
  "opcache.enable_cli=1"
  "opcache.memory_consumption=128"
  "opcache.interned_strings_buffer=16"
  "opcache.max_accelerated_files=20000"
  "opcache.validate_timestamps=0"
  "opcache.save_comments=1"
)

log(){ echo "[build-opcache] $*"; }
die(){ echo "[build-opcache] 错误: $*" >&2; exit 1; }

command -v curl >/dev/null 2>&1 || die "需要 curl"
command -v tar  >/dev/null 2>&1 || die "需要 tar"

# 1. 准备 spc
mkdir -p "$SPC_DIR"
if [ ! -x "$SPC_DIR/spc" ]; then
    log "下载 static-php-cli(spc)..."
    curl -fsSL --max-time 120 -o "$SPC_DIR/spc.tar.gz" "$SPC_URL" || die "spc 下载失败"
    tar xzf "$SPC_DIR/spc.tar.gz" -C "$SPC_DIR" || die "spc 解压失败"
    if [ ! -x "$SPC_DIR/spc" ]; then
        found="$(find "$SPC_DIR" -maxdepth 2 -type f -name spc | head -1)"
        [ -n "$found" ] && cp "$found" "$SPC_DIR/spc" && chmod +x "$SPC_DIR/spc"
    fi
fi
[ -x "$SPC_DIR/spc" ] || die "未得到可执行的 spc"
log "spc: $("$SPC_DIR/spc" --version 2>/dev/null | head -1)"

# 2. 组装 hardcoded ini 参数
INI_ARGS=()
for kv in "${HARDCODE_INIS[@]}"; do
    INI_ARGS+=("-I" "$kv")
done

# 3. 编译
log "编译 PHP $PHP_VER (micro SAPI)"
log "扩展: $EXTS"
"$SPC_DIR/spc" build "$EXTS" --build-micro \
    --with-libs=libcares \
    "${INI_ARGS[@]}" || die "spc build 失败(可先运行 spc doctor 检查环境)"

# 4. 定位产物
PRODUCED=""
for p in "$PWD/buildroot/bin/micro.sfx" "$MICRO_DIR/buildroot/bin/micro.sfx"; do
    [ -f "$p" ] && PRODUCED="$p" && break
done
if [ -z "$PRODUCED" ]; then
    PRODUCED="$(find / -name 'micro.sfx' -newermt '-20 minutes' 2>/dev/null | head -1 || true)"
fi
[ -n "$PRODUCED" ] && [ -f "$PRODUCED" ] || die "未找到 spc 产出的 micro.sfx"

cp "$PRODUCED" "$SFX_FILE"
chmod +x "$SFX_FILE"
log "已生成: $SFX_FILE ($(du -h "$SFX_FILE" | cut -f1))"

# 5. 校验 opcache
CHK="$(mktemp)"
cat > "$CHK" <<'PHP'
<?php
echo "opcache_loaded=", extension_loaded('Zend OPcache') ? '1' : '0', "\n";
echo "opcache.enable=", ini_get('opcache.enable'), "\n";
echo "opcache.enable_cli=", ini_get('opcache.enable_cli'), "\n";
echo "opcache.validate_timestamps=", ini_get('opcache.validate_timestamps'), "\n";
echo "opcache.memory_consumption=", ini_get('opcache.memory_consumption'), "\n";
echo "swoole=", extension_loaded('swoole') ? '1' : '0', "\n";
PHP
cat "$SFX_FILE" "$CHK" > "$CHK.bin" && chmod +x "$CHK.bin" && "$CHK.bin" 2>&1 | sed 's/^/[verify] /' || true
rm -f "$CHK" "$CHK.bin"

# 6. 重新打包二进制
if [ "${SKIP_REBUILD:-0}" = "1" ]; then
    log "SKIP_REBUILD=1, 跳过打包。稍后: php -d phar.readonly=0 bin/build.php"
else
    if command -v php >/dev/null 2>&1; then
        log "重新打包二进制..."
        php -d phar.readonly=0 "$SCRIPT_DIR/build.php"
        log "完成: dist/think-webworker"
    else
        log "未找到 php, 请自行执行: php -d phar.readonly=0 bin/build.php"
    fi
fi
