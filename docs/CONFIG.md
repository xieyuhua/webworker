# 配置说明

think-webworker 支持**配置文件**、**环境变量**、**命令行** 三种方式，三者可混用。

- 配置文件放在 **当前工作目录** 或 **二进制所在目录**，启动器自动读取；也可用 `--config=FILE` 指定。
- 支持两种格式：`webworker.env`（推荐）与 `webworker.php`。
- 首次运行若找不到任何应用配置，会自动生成一份 `webworker.env` 模板。

**优先级（由低到高）**：内置默认 < 环境变量 < 配置文件 < 命令行参数。

---

## 1. 配置文件：`webworker.env`（推荐）

```dotenv
# 全局默认(可被各应用的 APPn_* 覆盖)
WEBWORKER_MASTER_NAME=think-webworker
WEBWORKER_HOST=0.0.0.0
WEBWORKER_PORT=8989
WEBWORKER_COUNT=1
WEBWORKER_STATIC=false
WEBWORKER_REQUEST_LIMIT=10000
WEBWORKER_MAX_PACKAGE_SIZE=10485760
WEBWORKER_DB_HEART_INTERVAL=0
WEBWORKER_EVENT_LOOP=event

# 应用(一个二进制可托管多个目录/项目; DIR 必填)
APP1_DIR=/www/site1
APP1_PORT=8001
APP1_NAME=site1
# APP1_COUNT=2
# APP1_STATIC=true

# APP2_DIR=/www/site2
# APP2_PORT=8002
# APP2_NAME=site2
```

- 文件注释：以 `#` 或 `;` 开头的整行、以及**未加引号**值后面的 ` # 注释` 都会被忽略（含空格的值请加引号）。
- 多应用：`APP1_*`、`APP2_*` … 端口省略时自动在基础端口上 `+1` 分配；发生端口冲突会在启动时明确报错。

## 2. 配置文件：`webworker.php`

与 env 等价，适合放数组/布尔更自然：

```php
<?php
return [
    'master_name'  => 'think-webworker',
    'host'         => '0.0.0.0',
    'port'         => 8989,
    'count'        => 4,
    'static_support' => false,
    'request_limit'  => 10000,
    'max_package_size' => 10 * 1024 * 1024,
    'db_heart_interval' => 0,
    'runtime_base' => '',
    'show_deprecations' => false,
    'profile'      => false,
    'profile_every'=> 1,
    'reuse_port'   => false,
    'event_loop'   => 'event',
    'timezone'     => 'Asia/Shanghai',

    'apps' => [
        ['dir' => '/www/site1', 'port' => 8001, 'name' => 'site1'],
        // ['dir' => '/www/site2', 'port' => 8002, 'name' => 'site2', 'count' => 2],
    ],
];
```

## 3. 环境变量

所有 `WEBWORKER_*` 键都可作为环境变量注入：

```bash
WEBWORKER_PROFILE=true WEBWORKER_PROFILE_EVERY=100 \
APP1_DIR=/www/site1 APP1_PORT=8001 \
./think-webworker start -d
```

---

## 配置项一览

### 全局项

| 环境变量 | 说明 | 默认 |
| --- | --- | --- |
| `WEBWORKER_MASTER_NAME` | 主进程名（pid/log/stdout 文件名；`stop/status` 用它定位） | `think-webworker` |
| `WEBWORKER_HOST` | 默认监听地址 | `0.0.0.0` |
| `WEBWORKER_PORT` | 默认端口 | `8989` |
| `WEBWORKER_COUNT` | 每应用 worker 进程数（建议=CPU核数） | `1` |
| `WEBWORKER_STATIC` | 是否支持静态文件（从 `<应用>/public` 直接提供） | `false` |
| `WEBWORKER_REQUEST_LIMIT` | 每进程处理多少请求后重启（0=不重启） | `10000` |
| `WEBWORKER_MAX_PACKAGE_SIZE` | 单请求最大字节 | `10MB` |
| `WEBWORKER_DB_HEART_INTERVAL` | 数据库连接保活间隔（秒，0=关闭） | `0` |
| `WEBWORKER_RUNTIME_BASE` | pid/log/stdout/cpu.log 基准目录 | 第一应用的 `runtime/webworker` |
| `WEBWORKER_SHOW_DEPRECATIONS` | 是否显示 PHP DEPRECATED 告警 | `false` |
| `WEBWORKER_PROFILE` | 每请求 CPU 剖析（写 `<应用名>.cpu.log`） | `false` |
| `WEBWORKER_PROFILE_EVERY` | 每 N 个请求采样一次 | `1` |
| `WEBWORKER_EVENT_LOOP` | 事件循环驱动 `auto/select/event/ev/swoole/swow/fiber` | `auto` |
| `WEBWORKER_REUSE_PORT` | 启用 SO_REUSEPORT（每进程独立监听） | `false` |
| `WEBWORKER_TIMEZONE` | 时区；留空则读目标项目 `default_timezone`，再兜底 `Asia/Shanghai` | `''` |

> ⚠️ `event_loop=auto` 会**优先选 swoole**，而 swoole 驱动不支持同进程并发请求隔离
> （详见 [EVENT_LOOP.md](EVENT_LOOP.md#6-并发限制重要)）。生产请显式配置 `select` 或 `event`。

### 应用项（每个应用一份，`n` 省略时为单应用）

| 环境变量 | 说明 | 必填 |
| --- | --- | --- |
| `APPn_DIR`（或 `APP_DIR`） | 项目根目录（含 `vendor/`） | **是** |
| `APPn_PORT` | 端口（多应用省略则自动 +1） | 否 |
| `APPn_NAME` | 应用名（决定 cpu.log 文件名，默认取目录名） | 否 |
| `APPn_HOST` | 覆盖全局 host | 否 |
| `APPn_COUNT` | 覆盖全局 worker 数 | 否 |
| `APPn_STATIC` | 覆盖全局静态文件开关 | 否 |
| `APPn_REQUEST_LIMIT` | 覆盖全局重启阈值 | 否 |
| `APPn_MAX_PACKAGE_SIZE` | 覆盖全局包大小 | 否 |
| `APPn_DB_HEART_INTERVAL` | 覆盖全局 DB 心跳 | 否 |

> `APPn_*` 的覆盖范围仅限上表字段；`profile` / `event_loop` / `reuse_port` 等
> 只能通过 PHP 配置文件的 `apps[]` 数组按应用指定（`Config::$appKeys`）。

### 目标项目内的配置（不属于运行时配置）

| 位置 | 用途 |
| --- | --- |
| `<项目>/config/webworker.php` | `app_entrance_files`：把入口脚本映射到指定应用，如 `['other.php' => 'api']` |

---

## 命令行参数（优先级最高，可覆盖配置）

| 参数 | 说明 |
| --- | --- |
| `--app-dir=PATH[:PORT]` | 项目目录（可重复，多目录；`PATH:PORT` 同时指定端口） |
| `--config=FILE` | 指定配置文件（.env 或 .php） |
| `--host` / `--port` | 监听地址/端口 |
| `--name` | 主进程名 |
| `--count` | worker 进程数 |
| `--static` | 开启静态文件支持 |
| `--request-limit` | 重启阈值 |
| `--max-package-size` | 单请求最大字节 |
| `--db-heart-interval` | DB 心跳间隔 |
| `--daemon`（`-d`） | 守护进程模式 |
| `--profile` / `--profile-every=N` | 每请求 CPU 剖析 |
| `--event-loop=DRIVER` | 事件循环驱动 |
| `--reuse-port` | SO_REUSEPORT |
| `--runtime-base=PATH` | 运行时文件基准目录 |
| `--pid-file` / `--log-file` / `--stdout-file` | 分别指定文件路径 |

---

## 常见示例

**单应用、4 进程、守护、开启静态文件：**
```dotenv
WEBWORKER_MASTER_NAME=myapp
WEBWORKER_COUNT=4
WEBWORKER_STATIC=true
WEBWORKER_EVENT_LOOP=event
APP1_DIR=/www/myapp
APP1_PORT=8989
```

**一个二进制托管 TP8 + TP6 两个项目：**
```dotenv
WEBWORKER_MASTER_NAME=gateway
WEBWORKER_EVENT_LOOP=event
APP1_DIR=/www/tp8-site
APP1_PORT=8001
APP1_NAME=site8
APP2_DIR=/www/tp6-site
APP2_PORT=8002
APP2_NAME=site6
```

**排查 CPU 问题（临时开剖析）：**
```dotenv
WEBWORKER_PROFILE=true
WEBWORKER_PROFILE_EVERY=100
```
日志：`<应用目录>/runtime/webworker/<应用名>.cpu.log`

---

## 注意

- **`stop` / `status` / `reload` 必须与 `start` 使用同一份配置**（同样的 `master_name` 与 `app-dir`），否则找不到同一个 pid/status 文件。
- 修改配置或更换二进制后，请先 `stop` 旧进程再 `start`，否则旧常驻进程仍跑旧代码。
- 事件循环依赖对应的 PHP 扩展。当前内嵌的 Workerman 官方 micro.sfx 已自带 `event` 与
  `swoole`；其它 `micro.sfx` 未必包含（见 [EVENT_LOOP.md](EVENT_LOOP.md)）。
- 目标项目 `runtime/` 目录需对运行用户可写（日志、session、缓存等）。
- `--profile` 高并发下约损失 10~15% 吞吐（每请求 `LOCK_EX` 写文件），生产建议关闭。
