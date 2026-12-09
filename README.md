# think-webworker-micro

把 **PHP 运行时 + 内置异步引擎 + ThinkPHP 桥接层** 全部内嵌进 **单个 Linux 二进制**，
运行时按目录加载一个或多个 **外部、未改动** 的 ThinkPHP 6.1 / 8 项目。
目标机 **无需安装 PHP**，目标项目 **无需任何改动**（不改 vendor，不改业务代码）。

> 本目录是独立运行时，与仓库原有的 `src/`（ThinkPHP 扩展库）互不影响。

## 特性

- 一个二进制托管 **多个项目目录**（多目录）：如同时跑一个 TP6 项目和一个 TP8 项目
- 每个项目可各自监听独立端口、独立配置
- 自动识别项目框架版本（6.1 / 8.x）
- 支持 ThinkPHP **多应用模式**（think-multi-app，无需额外配置）
- 支持 Cookie / Session / 静态文件 / keep-alive
- 配置来源：环境变量 / 配置文件（webworker.env）/ 命令行，优先级从低到高
- 首次无配置时自动生成 `webworker.env` 模板
- 进程模型：多进程、守护进程、reload / status / stop
- 内置异步引擎已合并进 `src/Runtime`（命名空间 `ThinkWebworker\Bridge\Runtime`），全部源码在框架内，不依赖 vendor

## 目录结构

```

├── src/
│   ├── Bootstrap.php              # 启动器: argv / 配置 / 多应用 / Worker 编排
│   ├── Config.php                 # 配置解析(默认/环境变量/文件/命令行)
│   ├── Server/Webworker.php       # HTTP Worker: 请求->ThinkPHP->响应
│   ├── Support/think/*            # ThinkPHP 桥接类(App/Request/Cookie/...)
│   ├── Support/http/Response.php  # HTTP 响应(动态 cookie 下发)
│   └── Runtime/                   # 内置异步引擎(Workerman 5.2.4 合并而来)
├── bin/
│   ├── build.php                  # 构建: 打包 phar + 拼接 micro.sfx
│   ├── build.sh                   # 构建封装
│   └── build-swoole.sh            # 构建含 swoole 的 micro.sfx
├── bench/                         # 压测 / 自测脚本
├── docs/                          # 文档(基准 / 场景 / 事件循环)
├── build/micro.sfx                # (构建时自动下载) PHP 8.3 micro 运行时
└── dist/                          # 构建产物
    ├── app.phar
    └── think-webworker            # 单文件二进制
```

## 构建

在 Linux / WSL / macOS 中执行（会用到 `php` >= 8.0 仅用于打包，产物为 Linux x86_64 可执行文件）：

```bash
bash bin/build.sh
# 或
php -d phar.readonly=0 bin/build.php
```

构建脚本会自动下载 `php-8.3.32-micro-linux-x86_64`（内置
`pcntl,posix,sockets,openssl,mbstring,fileinfo,PDO,pdo_mysql,mysqlnd,redis,tokenizer,xml,zip` 等扩展），
打包 `src/` 为 phar 并拼接为 `dist/think-webworker`。

产物复制到目标服务器即可运行，无需安装 PHP。

## 使用

### 1. 最简单：直接指定项目目录

```bash
./think-webworker start --app-dir=/www/site --port=8989
```

### 2. 多目录（一个二进制托管多个项目）

```bash
./think-webworker start \
  --app-dir=/www/tp8-site:8001 \
  --app-dir=/www/tp6-site:8002
```

或使用配置文件 `webworker.env`（见下）。

### 3. 配置文件（首次运行自动生成）

```bash
./think-webworker start      # 没有配置时自动生成 ./webworker.env 并提示编辑
```

`webworker.env` 示例：

```dotenv
WEBWORKER_MASTER_NAME=think-webworker
WEBWORKER_HOST=0.0.0.0
WEBWORKER_COUNT=1
WEBWORKER_STATIC=false
WEBWORKER_REQUEST_LIMIT=10000
WEBWORKER_MAX_PACKAGE_SIZE=10485760

# 多应用/多目录
APP1_DIR=/www/tp8-site
APP1_PORT=8001
APP1_NAME=site8
# APP1_COUNT=2
# APP1_STATIC=true

APP2_DIR=/www/tp6-site
APP2_PORT=8002
APP2_NAME=site6
```

也支持纯环境变量：

```bash
APP1_DIR=/www/a APP1_PORT=8001 APP2_DIR=/www/b APP2_PORT=8002 ./think-webworker start
```

### 4. 管理命令

```bash
./think-webworker start    [-d]          # 启动( -d 守护进程, 或 --daemon )
./think-webworker stop                   # 停止
./think-webworker restart  [-d]          # 重启
./think-webworker reload   [-g]          # 平滑重载代码
./think-webworker status                 # 查看状态
./think-webworker connections            # 查看连接
```

> 注意：`stop/status/reload` 需要与 `start` **使用相同的配置**（相同的 `webworker.env`
> 或相同的 `--app-dir`/`--name`），以便定位到同一 pid 文件。

## 命令行参数

| 参数 | 说明 |
| --- | --- |
| `--app-dir=PATH[:PORT]` | 项目目录（可重复，实现多目录）；`PATH:PORT` 可同时指定端口 |
| `--config=FILE` | 指定配置文件（.env 或 .php） |
| `--host` / `--port` | 监听地址/端口（单应用默认值） |
| `--name` | 主进程名（决定 pid/log 文件名） |
| `--count` | 每个应用的 worker 进程数 |
| `--static` | 开启静态文件支持 |
| `--request-limit` | 每个进程处理多少请求后重启（防内存增长） |
| `--max-package-size` | 单请求最大字节 |
| `--db-heart-interval` | 数据库连接心跳（秒，0 关闭） |
| `--daemon` | 守护进程模式 |
| `--profile` | 开启每请求 CPU 剖析（写入 `<name>.cpu.log`） |
| `--profile-every=N` | 每 N 个请求采样一次（默认 1） |
| `--reuse-port` | 使用 SO_REUSEPORT（每进程独立监听、内核分发，部分场景可提升多核吞吐） |
| `--event-loop=DRIVER` | 事件循环驱动：`auto`(默认)`select` `event` `ev` `libevent` `swoole` |

> 弃用告警默认关闭（避免第三方库在新 PHP 上刷屏）。排查时可用环境变量
> `WEBWORKER_SHOW_DEPRECATIONS=true` 或在 `webworker.env` 配置 `WEBWORKER_SHOW_DEPRECATIONS=true` 开启。

### 每请求 CPU 剖析（判定 CPU 是计算还是框架/IO）

用 `--profile` 启动后，每个请求的 CPU 用时写入 `<app>/runtime/webworker/<name>.cpu.log`，每行同时包含**可读单位**与**原始微秒**两种表示：

| 字段 | 说明 |
| --- | --- |
| `wall` / `wall_us` | 实际耗时（可读单位，如 `1.86ms` / 原始微秒 `1864`） |
| `cpu` / `cpu_us` | CPU 时间（user+sys） |
| `user` / `user_us` | 用户态 CPU |
| `sys` / `sys_us` | 内核态 CPU |
| `sys_ratio` | 系统态占比 |
| `queries` | 本请求 SQL 条数 |
| `db` / `db_us` | 本请求 SQL 总耗时 |
| `inc` | 本请求新加载的 PHP 文件数（大 → autoload/include 重） |
| `req` / `resp` | 请求体 / 响应体大小（大 → 序列化/传输开销） |
| `mem` / `peak` | 当前/峰值内存（如 `6.18MB`） |

示例：
```
... GET /slow  wall=1.864ms cpu=1.865ms user=622us sys=1.243ms sys_ratio=0.67 \
    queries=21 db=417us wall_us=1864 cpu_us=1865 user_us=622 sys_us=1243 db_us=417 mem=6.18MB peak=6.2MB
```

判读方法：
- **`user_us` 占绝大头** → 用户态计算。再对比"零业务路由"的基线：真实接口远高于基线，说明是**业务计算**主导（换框架不加速，应优化代码/加机器/队列）；若与基线接近，则是**框架/引导开销**主导（常驻已吃到红利）。
- **`queries` 很大** → N+1 / 循环查库：把结果合并成一次查询（`whereIn`、`group by`），或在 SQL 里聚合。
- **`db_us` 占 `wall_us` 的绝大部分、而 `cpu_us` 不高** → 瓶颈在数据库/IO（加索引、异步化）；`db_us` 小而 `cpu_us` 巨大 → 瓶颈是 PHP 计算。
- **`sys_ratio` 高 / `sys_us` 明显** → 系统调用、网络、IO 等待为主（`strace -c -p <pid>` 可进一步定位）。
- `wall_us` 远大于 `cpu_us` → 进程在等待（IO/锁），CPU 没被真正吃满。

示例（某 TP8 零业务路由，单 worker 顺序请求，仅供参考）：

```
GET /bench  wall_us≈347  cpu_us≈347  user_us≈224  sys_us≈123  queries=0  db_us=0
```

按路由聚合（`bench/agg_cpu.sh`）会输出平均 `cpu/user/sys/wall` 与 `queries/db_us`：

```
GET /one   n=3  cpu_us=5218  user_us=746   sys_us=4472  wall_us=10335  queries=1.3   db_us=69
GET /slow  n=3  cpu_us=1830  user_us=948   sys_us=881   wall_us=1829   queries=21.0  db_us=391
```

即约 2/3 在用户态（主要是 TP 路由/中间件/响应构建），1/3 在网络 syscall —— 桥接层自身占比很小。

## 多应用模式（think-multi-app）

项目自身安装并启用了 `topthink/think-multi-app` 即可，桥接层无需额外配置。
访问方式与原生一致：`/admin/...`、`/api/...` 等。

如需将某个 URL 入口文件映射到指定应用，可在 `webworker.env` 或
`config/webworker.php` 中配置 `app_entrance_files`（详见原扩展文档）。

## 实现要点（与原生 ThinkPHP 的兼容）

- 桥接类继承目标项目的 `\think\Request` / `\think\App` 等，并在容器中重映射
  `think\App/Config/Cookie/Event/Http/Middleware/Request`，从而在常驻进程下安全重置请求/容器状态。
- **每个项目在自己的 worker 进程内加载 `vendor/autoload.php`**，因此一个二进制可同时
  承载依赖不同版本 `think\*` 的多个项目（互不冲突）。
- micro SAPI 下显式提供 `PATH_INFO`，保证路由识别。
- phar **不做逐文件压缩**：多进程 fork 会触发压缩 phar 的 crc32 校验问题。

## 性能与测试

- 实测基准报告见 [`docs/BENCHMARK.md`](docs/BENCHMARK.md)（常驻运行时 vs PHP-FPM）。
- 适用场景与选型指南（CPU 高 / 网络 IO 高 / 何时该用）见 [`docs/SCENARIOS.md`](docs/SCENARIOS.md)。
- 事件循环驱动与 **Swoole 支持/版本选型** 见 [`docs/EVENT_LOOP.md`](docs/EVENT_LOOP.md)。
- **完整配置说明**（`webworker.env` / `webworker.php` / 环境变量 / 命令行、全部配置项）见 [`docs/CONFIG.md`](docs/CONFIG.md)。
- **部署方式**（micro 单文件 / 静态 PHP+phar，含 opcache 与 swoole）见 [`docs/DEPLOY_PHP.md`](docs/DEPLOY_PHP.md)。
- 可复现脚本在 [`bench/`](bench/)：`setup_fixture.sh`（生成零业务 TP8 测试项目）、
  `smoke_test.sh`（功能自测）、`loadgen.py`（压测客户端）、`bench_runtime.sh`、
  `bench_fpm.sh`、`run_all.sh`。

## 已知限制

- 产物面向 **Linux x86_64**；其它平台需替换对应的 `micro.sfx`。
- 内嵌 PHP 版本由 `build/micro.sfx` 决定（当前 PHP 8.3）；如需额外扩展，请用
  [static-php-cli](https://static-php.dev) 自行编译 `micro.sfx` 后放入 `build/micro.sfx`。
- micro SAPI 进程退出码恒为 0（PHP micro 的已知行为），不影响服务运行。
- 请求处理期间会写入 `$_GET/$_POST/$_SERVER` 等超全局以兼容现有业务代码（进程内顺序执行）。
- 自定义请求类需继承 `ThinkWebworker\Bridge\Support\think\Request`。
