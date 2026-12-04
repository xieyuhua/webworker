#!/usr/bin/env bash
# +----------------------------------------------------------------------
# | ThinkPHP Webworker Micro Runtime — build wrapper
# +----------------------------------------------------------------------
# | 在 Linux / WSL / macOS 上运行, 产物为 Linux x86_64 单文件二进制。
# | 用法: bash micro/bin/build.sh
# +----------------------------------------------------------------------
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
MICRO_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"

echo "[build] micro 目录: $MICRO_DIR"

# 检查 PHP
if ! command -v php >/dev/null 2>&1; then
    echo "[build] 错误: 未找到 php 命令" >&2
    exit 1
fi
php -r 'exit(version_compare(PHP_VERSION, "8.0.0", ">=") ? 0 : 1);' || {
    echo "[build] 错误: 需要 PHP >= 8.0" >&2
    exit 1
}

# 确保内置 Workerman 存在(源码已内置于 src/Workerman, 无需 vendor/composer)
if [ ! -d "$MICRO_DIR/src/Workerman" ]; then
    echo "[build] 错误: 缺少内置 Workerman 源码(src/Workerman)" >&2
    exit 1
fi

# 构建
php -d phar.readonly=0 "$SCRIPT_DIR/build.php"
