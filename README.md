# think-webworker

把 **PHP 运行时 + 内置异步引擎（Workerman 5.2.4）+ ThinkPHP 桥接层** 打包成可分发运行时，
按目录加载一个或多个 **外部、未改动** 的 ThinkPHP 6.1 / 8 项目。

- 目标机 **无需安装 PHP**（使用内置 micro.sfx，或任意静态 PHP）
- 目标项目 **无需任何改动**（不改 vendor、不改业务代码、无需装扩展）

提供两种交付形态：

| 形态 | 产物 | PHP 来源 | opcache | event | swoole |
| --- | --- | --- | --- | --- | --- |
| **A. 单文件二进制** | `dist/think-webworker` | 内嵌 micro.sfx（默认用 Workerman 官方包） | 需自编 | ✅ | ✅（实验性） |
| **B. 静态 PHP + phar**（推荐） | `php` + `dist/app.phar` | webman 静态 PHP | ✅ 自带 | ✅ 自带 |

详见 [docs/DEPLOY_PHP.md](docs/DEPLOY_PHP.md)。

---

## 特性

- **一个二进制/进程托管多个项目目录**，各自独立端口与配置，可同时跑 TP6 与 TP8
- 自动识别目标项目框架版本（6.1 / 8.x）
- 支持 ThinkPHP **多应用模式**（think-multi-app，无需额外配置）
- Cookie / Session / 静态文件（PHP 脚本拒绝执行）/ keep-alive
- 配置来源：内置默认 < 环境变量 < 配置文件（`webworker.env` / `webworker.php`）< 命令行
- 首次无配置时自动生成配置模板
- 进程模型：多进程 / 守护进程 / reload / status / stop
- **事件循环可选**：`select`（默认）/ `event` / `ev` / `swoole` / `swow` / `fiber`
  - 默认内嵌的 Workerman 官方 micro.sfx 已自带 `event` 与 `swoole`，可直接使用 `--event-loop=event`
  - `event` 实测稳定（32 并发下约 8,000 RPS）；`swoole` 在当前 phar 组合下存在兼容问题，仅作实验性支持
- 内置 `bench/` 压测与自测脚本，`--profile` 每请求 CPU 剖析

---

## 快速开始

```bash
# 1. 构建（Linux / WSL / macOS，打包只需 php >= 8.0）
bash bin/build.sh

# 2. 启动（自动生成 webworker.env 模板）
./dist/think-webworker start

# 或直接指定项目目录
./dist/think-webworker start -d --app-dir=/www/your-site --port=8989
```

> 使用 **静态 PHP + phar**（自带 opcache / swoole，推荐）：
> ```bash
> curl -L -o php83.tar.gz https://download.workerman.net/php/php-8.3-linux-x86_64.tar.gz
> tar xzf php83.tar.gz && chmod +x php
> ./php -d opcache.enable_cli=1 -d opcache.validate_timestamps=0 \
>      dist/app.phar start -d --app-dir=/www/your-site --count=8
> ```
> ⚠️ `-d opcache.*` 必须写在 `app.phar` **之前**；`start -d` 的 `-d` 是守护进程。

查看帮助 / 版本：

```bash
./dist/think-webworker -h
./dist/think-webworker -v
```

---

## 目录结构

```
├── src/
│   ├── Bootstrap.php              # 启动器：argv / 配置 / 多应用 / Worker 编排 / 事件循环
│   ├── Config.php                 # 配置解析（默认/环境变量/文件/命令行）
│   ├── Server/Webworker.php       # HTTP Worker：请求 → ThinkPHP → 响应
│   ├── Support/think/*            # ThinkPHP 桥接类（App/Request/Cookie/...）
│   ├── Support/http/Response.php  # HTTP 响应（动态 Cookie 下发）
│   └── Runtime/                   # 内置异步引擎（Workerman 5.2.4 + coroutine）
├── bin/
│   ├── build.php                  # 构建：打包 phar + 拼接 micro.sfx
│   ├── build.sh                   # 构建封装（下载 Workerman 官方 micro.sfx，含 event/swoole）
│   ├── build-opcache.sh           # 构建含 opcache 的 micro.sfx（可选）
│   └── build-swoole.sh            # 构建含 swoole 的 micro.sfx（可选）
├── bench/                         # 压测 / 自测脚本
├── docs/                          # 完整文档
├── build/                         # 构建缓存（micro.sfx）
└── dist/                          # 构建产物（app.phar / think-webworker）
```

---

## 使用

### 1. 单项目

```bash
./think-webworker start --app-dir=/www/site --port=8989
```

### 2. 多目录（一个运行时托管多个项目）

```bash
./think-webworker start \
  --app-dir=/www/tp8-site:8001 \
  --app-dir=/www/tp6-site:8002
```

### 3. 配置文件（首次运行自动生成）

`webworker.env` 示例：

```dotenv
WEBWORKER_MASTER_NAME=think-webworker
WEBWORKER_HOST=0.0.0.0
WEBWORKER_COUNT=1
WEBWORKER_STATIC=false
WEBWORKER_REQUEST_LIMIT=10000
WEBWORKER_MAX_PACKAGE_SIZE=10485760

# 应用（DIR 必填；多应用用 APP1_* / APP2_* …）
APP1_DIR=/www/tp8-site
APP1_PORT=8001
APP1_NAME=site8

APP2_DIR=/www/tp6-site
APP2_PORT=8002
APP2_NAME=site6
```

也支持纯环境变量：

```bash
APP1_DIR=/www/a APP1_PORT=8001 APP2_DIR=/www/b APP2_PORT=8002 ./think-webworker start
```

完整配置项见 [docs/CONFIG.md](docs/CONFIG.md)。

### 4. 管理命令

```bash
./think-webworker start [-d]      # 启动（-d 守护进程）
./think-webworker stop            # 停止
./think-webworker restart [-d]    # 重启
./think-webworker reload [-g]     # 平滑重载
./think-webworker status          # 状态（含 current qps）
./think-webworker connections     # 连接明细
./think-webworker -h | -v         # 帮助 / 版本
```

> `stop/status/reload` 必须与 `start` 使用**相同的配置**（同一份 `webworker.env` 或相同的
> `--app-dir`/`--name`），才能定位到同一个 pid/status 文件。

`status` 输出示例：

```
---------------------------------------------------GLOBAL STATUS---------------------------------------------------------
1 workers    8 processes
current qps: 5912
...
pid      memory  listening           name     connections send_fail timers  total_request qps     status
63892    16.83M  http://0.0.0.0:8001  site1    1           0         0       9             1.2     [active]
...
Summary  145.21M -                   -        12          0         0       91            8.0     [Summary]
```

- **`current qps`**：全站实时 QPS（`total_request` 增量 ÷ 时间间隔，保留 1 位小数）
- **PROCESS 每行 `qps`**：该进程在**两次 status 之间**的请求数 ÷ 间隔
- **`status`**：`busy`（处理中）/ `active`（有连接）/ `idle`（空闲）

---

## 命令行参数

| 参数 | 说明 |
| --- | --- |
| `--app-dir=PATH[:PORT]` | 项目目录（可重复，多目录）；`PATH:PORT` 同时指定端口 |
| `--config=FILE` | 指定配置文件（`.env` 或 `.php`） |
| `--host` / `--port` | 监听地址 / 端口 |
| `--name` | 主进程名（决定 pid/log 文件名） |
| `--count` | 每个应用的 worker 进程数 |
| `--static` | 开启静态文件支持 |
| `--request-limit` | 每进程处理 N 个请求后重启（防内存增长，0=不重启） |
| `--max-package-size` | 单请求最大字节 |
| `--db-heart-interval` | 数据库连接心跳（秒，0 关闭） |
| `--daemon`, `-d` | 守护进程模式 |
| `--event-loop=DRIVER` | `auto`(默认) / `select` / `event` / `ev` / `swoole` / `swow` / `fiber` |
| `--reuse-port` | 启用 SO_REUSEPORT（每进程独立监听） |
| `--runtime-base=PATH` | pid/log/status/cpu.log 基准目录 |
| `--profile` | 开启每请求 CPU 剖析（写 `<应用名>.cpu.log`） |
| `--profile-every=N` | 每 N 个请求采样一次 |
| `-h` / `--help` | 帮助 |
| `-v` / `--version` | 版本 |

> 弃用告警默认关闭；排查时用 `WEBWORKER_SHOW_DEPRECATIONS=true` 开启。

---

## 每请求 CPU 剖析

`--profile` 会把每个请求写入 `<应用>/runtime/webworker/<应用名>.cpu.log`，同时提供**可读单位**与**原始微秒**：

| 字段 | 说明 |
| --- | --- |
| `wall` / `wall_us` | 实际耗时（如 `1.86ms` / `1864`） |
| `cpu` / `cpu_us` | CPU 时间（user+sys） |
| `user` / `user_us` | 用户态 CPU |
| `sys` / `sys_us` | 内核态 CPU |
| `sys_ratio` | 系统态占比 |
| `queries` | 本请求 SQL 条数 |
| `db` / `db_us` | 本请求 SQL 总耗时 |
| `inc` | 本请求新加载的 PHP 文件数（大 → include/autoload 重） |
| `req` / `resp` | 请求体 / 响应体大小 |
| `mem` / `peak` | 当前 / 峰值内存 |

示例：

```
GET /slow  wall=1.864ms cpu=1.865ms user=622us sys=1.243ms sys_ratio=0.67 \
  queries=21 db=417us inc=0 req=0B resp=11B mem=6.18MB peak=6.2MB ...
```

**判读方法**

| 现象 | 结论 |
| --- | --- |
| `user_us` 占大头，且远高于零业务基线 | **业务计算**主导 → 优化代码 / 加机器 / 队列 |
| `user_us` 接近零业务基线 | 框架引导开销主导 → 常驻已受益 |
| `queries` 很大 | **N+1** → `whereIn` / `group by` 批量 |
| `db_us` 接近 `wall_us`、`cpu_us` 低 | 数据库/IO 慢 → 加索引 / 异步 |
| `sys_ratio` 高 | 系统调用、网络为主 → `strace -c -p <pid>` |
| `wall_us` ≫ `cpu_us` | 在等待（IO/锁） |
| `inc` 很大 | autoload/include 重 |

按路由聚合：`bash bench/agg_cpu.sh <cpu.log>`。

---

## 多应用模式（think-multi-app）

项目自身安装并启用 `topthink/think-multi-app` 即可，桥接层无需额外配置，
访问方式与原生一致：`/admin/...`、`/api/...`。

如需把某个 URL 入口文件映射到指定应用，可在配置中设置 `app_entrance_files`。

---

## 实现要点

- 桥接类继承目标项目的 `\think\Request` / `\think\App`，并在容器中重映射
  `think\App/Config/Cookie/Event/Http/Middleware/Request`，实现常驻模式下安全的请求/容器重置。
- **每个项目在自己的 worker 进程内加载 `vendor/autoload.php`**，因此可同时承载依赖不同
  `think\*` 版本的项目（互不冲突）。
- micro SAPI 下显式提供 `PATH_INFO`，保证路由识别。
- phar **不做逐文件压缩**：多进程 fork 会触发压缩 phar 的 crc32 校验问题。
- 运行时会在启动时设置时区（配置项 `timezone` > `APP_TIMEZONE`/`TZ` >
  目标项目 `config/app.php` 的 `default_timezone` > `Asia/Shanghai`）。

---

## 文档

| 文档 | 内容 |
| --- | --- |
| [docs/CONFIG.md](docs/CONFIG.md) | 完整配置说明（env / php / 环境变量 / 命令行，全部配置项） |
| [docs/DEPLOY_PHP.md](docs/DEPLOY_PHP.md) | 部署方式：micro 单文件 vs 静态 PHP+phar（opcache / swoole） |
| [docs/EVENT_LOOP.md](docs/EVENT_LOOP.md) | 事件循环驱动与 Swoole 版本选型 |
| [docs/BENCHMARK.md](docs/BENCHMARK.md) | 性能基准（vs PHP-FPM、v4 vs v5、opcache、profiling） |
| [docs/SCENARIOS.md](docs/SCENARIOS.md) | 适用场景与选型指南（CPU 高 / IO 高 / 何时用） |

压测脚本在 [`bench/`](bench/)：`setup_fixture.sh`、`smoke_test.sh`、`loadgen.py`、
`bench_runtime.sh`、`bench_fpm.sh`、`agg_cpu.sh`、`run_all.sh`。

---

## 关于 opcache / JIT（常见疑问）

- **opcache 加速的是"读取+解析+编译 PHP 文件"，不是"执行 PHP 逻辑"。**
  它对本运行时的主要收益来自每请求被 `include` 的**路由/配置文件**，实测 DB 路由约 **+25%**；
  零业务路由无显著差异。
- **JIT 理论上能加速计算**，但 PHP Web 业务的热点在 C 扩展（PDO、json、mbstring、array）与 ORM，
  JIT 触及不到，实测收益常在 ±5%，且每进程多占 64~100MB 内存。
- **想真正降低计算 CPU**：优化业务（去 N+1、批量查询、减少循环/对象创建、把聚合下推 SQL），
  这是 5~10 倍收益的来源。

---

## 已知限制

- 单文件二进制面向 **Linux x86_64**；其它平台需替换对应 `micro.sfx`。
- 内嵌 PHP 版本由 `build/micro.sfx` 决定（当前为 Workerman 官方 PHP 8.3.37 包，自带
  event/swoole/redis/imagick/mongodb 等约 66 个扩展）。可通过 `SFX_URL` 环境变量替换为其它
  micro.sfx（支持直接 `.sfx` 或含 micro.sfx 的 `.tar.gz`）。
- 内嵌 micro SAPI 下 `opcache.enable_cli` 默认关闭，且外部 ini 不生效；如需 opcache 请使用
  静态 PHP + phar 形态（推荐）或用 `bin/build-opcache.sh` 自编并硬编码 ini。
- micro SAPI 进程退出码恒为 0（PHP micro 的已知行为），不影响服务运行。
- 请求处理期间会写入 `$_GET/$_POST/$_SERVER` 等超全局以兼容现有业务代码（进程内顺序执行）。
- 自定义请求类需继承 `ThinkWebworker\Bridge\Support\think\Request`。
- ThinkPHP 容器为进程级静态单例，**当前不支持多协程并发处理同一进程内的请求**（未启用请求级协程）。
