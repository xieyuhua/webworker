# 事件循环驱动与 Swoole 支持

本文说明运行时底层（基于 Workerman 5.2）如何选择网络事件循环驱动，以及如何启用 Swoole 驱动。

## 1. 概念澄清

- 运行时底层用 **事件循环（event loop）** 处理网络 IO，**默认是 `Select`**（`stream_select`，跨平台、零依赖）。
- 所谓「Workerman 支持 Swoole」指的是：可以**把事件循环换成 Swoole 的事件循环**（`Swoole\Event`），从而获得基于 epoll 的高效 IO 与协程能力。
- **它不是**「Swoole 直接接管 HTTP 请求」——HTTP 协议解析、路由、ThinkPHP 请求处理仍由本运行时 + ThinkPHP 完成。

## 2. 支持的驱动

| 驱动(`--event-loop`) | 依赖扩展 | 说明 |
| --- | --- | --- |
| `select` | 无 | 默认，`stream_select`，最稳，跨平台 |
| `event` | `ext-event` | libevent，高性能 |
| `ev` | `ext-ev` | libev，高性能 |
| `libevent` | `ext-libevent` | 传统 libevent |
| `swoole` | `ext-swoole` | Swoole 事件循环 + 可开启协程 hook |
| `auto`（默认） | — | 依次探测 swoole→event→ev→libevent，都没有则用 select |

> 选择逻辑见 `src/Runtime/Worker.php::getEventLoopName()` 与本项目 `src/Bootstrap.php::configureEventLoop()`。
> 注意：Workerman 5.x 已内置 `Events/Swoole.php`、`Events/Ev.php`、`Events/Fiber.php`、`Events/Swow.php`，本项目显式指定 `--event-loop=swoole` 即可选中（v4 时代上游默认列表缺少 swoole，本项目曾补齐）。

## 3. Swoole 版本如何选择（按代码判断）

适配器 `src/Runtime/Events/Swoole.php` 使用的 API：
`Swoole\Event::{add,del,set,wait,exit}`、`Swoole\Coroutine::{cancel,listCoroutines}`、`Swoole\Timer::{tick,clear}`、`SWOOLE_EVENT_READ/WRITE`、`pcntl_signal`。

- 这些 API 自 **Swoole 4.0** 起就存在 ⇒ 代码最低适配 **Swoole 4.0**。
- 但 **Swoole 4.x 无法在 PHP 8.x 上编译运行**；本项目内嵌 **PHP 8.3** ⇒ 必须用 **Swoole 5.x**。
- **结论（当前 PHP 8.3 运行时）：使用 Swoole 5.x（建议 5.1.x）。** 适配器代码无需改动。

| 内嵌 PHP | 可用 Swoole |
| --- | --- |
| 8.0 / 8.1 | 4.8.x（或 5.x） |
| 8.2 / 8.3 / 8.4 | **5.x** |

## 4. 前提：内嵌 PHP 必须包含 swoole 扩展

官方预编译的 `micro.sfx` **默认不含 swoole**。使用前请确认：

```bash
# 用一个检测脚本判断当前二进制是否含 swoole
cat > /tmp/chk.php <<'PHP'
<?php echo "swoole=", extension_loaded('swoole') ? '1' : '0', "\n";
PHP
cat build/micro.sfx /tmp/chk.php > /tmp/chk.bin && chmod +x /tmp/chk.bin && /tmp/chk.bin
```

若输出 `swoole=0`，需用 [static-php-cli](https://static-php.dev)（`spc`）自行编译**含 swoole 的 micro.sfx**，替换 `build/micro.sfx` 后重新打包。

**一键脚本（推荐，在 Linux x86_64 构建机上）：**

```bash
# 默认 PHP 8.3 + swoole(spc 自动拉取兼容的 Swoole 5.x)，并自动重新打包二进制
bash bin/build-swoole.sh

# 自定义扩展/版本
PHP_VER=8.3 EXTS="$EXTS,swoole" bash bin/build-swoole.sh
# 只生成 micro.sfx、不重打包
SKIP_REBUILD=1 bash bin/build-swoole.sh
```

脚本会自动：下载 spc → 编译含 swoole 的 micro.sfx → 校验 `swoole=1` →（可选）调用 `build.php` 重打包。

**手动等价步骤：**

```bash
spc build "bcmath,ctype,curl,dom,fileinfo,filter,gd,mbstring,mysqlnd,pdo_mysql,pdo_sqlite,redis,session,sockets,sqlite3,tokenizer,xml,zip,swoole" \
    --build-micro --with-libs=libcares
# 产物通常在 buildroot/bin/micro.sfx，复制到 build/micro.sfx 后：
php -d phar.readonly=0 bin/build.php
```

> spc 会按目标 PHP 版本自动拉取兼容的 swoole 源码（8.3 对应 Swoole 5.x）。
> 构建环境如需修复，先运行 `spc doctor`。

## 5. 启用 Swoole 驱动

```bash
# 命令行
./think-webworker start --app-dir=/www/site --count=4 --event-loop=swoole

# 或 webworker.env / 环境变量
WEBWORKER_EVENT_LOOP=swoole
```

启动横幅的 `Event-Loop:` 会显示 `...\Runtime\Events\Swoole` 即表示生效。

若内嵌 PHP 不含 swoole 却指定 `--event-loop=swoole`，启动会**明确报错**并提示如何修复，不会静默退回。

## 6. 关于协程（重要）

Swoole 事件循环里，**请求内的同步阻塞 IO（PDO/curl/文件）默认会阻塞整个 reactor**，除非开启协程 hook。本运行时在选定 `swoole` 驱动时，会在 fork 前**自动执行**：

```php
Swoole\Runtime::enableCoroutine(true, SWOOLE_HOOK_ALL);
```

从而让 PDO、curl、stream、文件等阻塞调用在协程内变成非阻塞，单进程可在等待 IO 时处理其它请求——这是 IO 密集场景的主要收益来源。

> 异步收益的前提：业务代码不要 `exit/die`、不要跨协程共享可变状态；数据库/Redis 连接需注意协程隔离（可在 `db_heart_interval`、连接池层面处理）。

## 7. 选型建议

| 场景 | 建议 |
| --- | --- |
| 普通 Web/API，稳定优先 | 默认 `select` 即可；追求性能可上 `event`/`ev` |
| IO 密集（大量 DB/外部 API，同步写法） | `swoole`（自动开启协程 hook），显著提升单进程并发 |
| 纯 CPU 密集 | `select`/`event` 差别不大，靠增加 `--count`（=CPU 核数）扩容 |
| 不想自行编译扩展 | 保持 `select`（功能完整，仅是 IO 模型不同） |

## 8. 排查清单

- `Event-Loop:` 显示的是什么？不是 `Swoole` 说明没生效。
- 当前内嵌 PHP 是否含 swoole？（第 4 节检测脚本）
- Swoole 大版本是否与 PHP 匹配？（PHP8.3 → Swoole 5.x）
- 用 `swoole` 后吞吐没提升？确认是 **IO 密集**负载（协程才有意义），并确认 `enableCoroutine` 已调用（日志/`Swoole\Runtime::getHookFlags()`）。
- 报错 `需要 PHP 扩展 "swoole"`：内嵌 PHP 没有该扩展，需重编 micro.sfx。
