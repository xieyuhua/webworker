# 部署方式：micro 单文件 vs 静态 PHP + phar

本运行时提供**两种**交付形态，构建一次可同时得到两种产物。

| 方式 | 产物 | 内嵌 PHP | opcache | event | swoole |
| --- | --- | --- | --- | --- | --- |
| **A. micro 单文件**（开箱即用） | `dist/think-webworker` | Workerman 官方 micro.sfx（PHP 8.3.37，66 个扩展） | 扩展在，但 CLI 下禁用 | ✅ | ✅ |
| **B. 静态 PHP + phar**（推荐生产） | `php` + `dist/app.phar` | webman 静态 PHP | ✅ 可用 | ✅ | ✅ |

> 两者配置、命令行参数、多应用/多目录、status 等用法**完全一致**。

---

## 方式 A：micro 单文件

```bash
bash bin/build.sh     # 下载官方 micro.sfx → 打包 phar → 拼接
./dist/think-webworker start -d --app-dir=/www/site --event-loop=event
```

- 默认从 `https://download.workerman.net/php/php8.3.micro.sfx` 下载（19.5MB）。
- 可用 `SFX_URL` 环境变量替换为其它 `micro.sfx`（直接 `.sfx`，或含 `micro.sfx` 的 `.tar.gz`）。
- **micro.sfx 是纯解释器，必须与 phar 拼接**：`cat micro.sfx app.phar > think-webworker`，
  不能 `./micro.sfx app.phar`。

### micro SAPI 的 ini 限制（重要）

官方 micro.sfx **不读取**命令行 `-d ini=value`、外部 `php.ini` / `PHPRC`，也无法通过
`ini_set()` 修改 `opcache.enable_cli`。实测：

```bash
./think-webworker -d opcache.enable_cli=1 ...   # 无效，仍是 0
PHPRC=/tmp/php.ini ./think-webworker ...        # 无效
```

因此：

- **需要 opcache → 用方式 B**，或自行用 `bin/build-opcache.sh` 把 ini 硬编码进 micro.sfx。
- 需要其它 ini（如 `memory_limit`）→ 方式 B，或在业务代码中 `ini_set()`（可改的项有限）。

> `bin/build-opcache.sh` 通过 spc 的 `--with-hardcoded-ini` 把
> `opcache.enable_cli=1`、`opcache.validate_timestamps=0` 等写死进二进制。

---

## 方式 B：静态 PHP + phar（推荐生产）

Workerman 官方提供预编译的静态 PHP，已内置 **opcache、swoole、event、redis、imagick、
mongodb、sodium** 等扩展，无需自行编译：

```bash
curl -L -o php-8.3.tar.gz https://download.workerman.net/php/php-8.3-linux-x86_64.tar.gz
tar xzf php-8.3.tar.gz
chmod +x php
./php -v
```

`app.phar` 由 `bash bin/build.sh`（或 `php -d phar.readonly=0 bin/build.php`）生成，
可被任意 PHP CLI 执行（stub 会调用 `Bootstrap::run()`）：

```bash
# opcache 必须显式开启；-d 要写在 app.phar 之前
./php -d opcache.enable_cli=1 -d opcache.validate_timestamps=0 \
      dist/app.phar start -d --app-dir=/www/your-site --count=8 --event-loop=event

./php dist/app.phar status --app-dir=/www/your-site --name=think-webworker
./php dist/app.phar stop   --app-dir=/www/your-site --name=think-webworker
```

> `-d opcache.*` 必须写在 `app.phar` **之前**，否则会被当成传给应用的参数。
> `start -d` 里的 `-d` 是守护进程。

### 事件循环

此 PHP 自带 swoole/event。**生产建议显式指定 `--event-loop=event`**：

- `auto` 会优先选 `swoole`，但 swoole 驱动不支持同进程并发请求隔离（见
  [EVENT_LOOP.md](EVENT_LOOP.md#6-并发限制重要)）。
- `select` 与 `event` 在实测中基本持平，且都是同步处理，请求隔离正确。

---

## 性能实测

环境：i7-10700（16 逻辑核）/ 15GB / WSL2 Ubuntu 22.04 / TP8 + SQLite / 4 worker / 32 连接 /
10 秒 / 自定义 curl_multi 压测器。

| 路由 | select | event | swoole |
| --- | --- | --- | --- |
| `/plain`（零业务） | **25,784** | 24,886 | 17,372 |
| `/one`（1 次 COUNT） | **13,755** | 13,008 | 9,892 |
| `/compute`（纯计算） | **3,955** | 3,887 | 3,834 |

结论：

- **swoole 在所有路由上都更慢**（协程创建/调度开销），纯计算下差距缩小到 ~3%。
- 内嵌 micro.sfx **无 opcache**；方式 B 开启 opcache 后，DB 路由实测约 **+25%**
  （每请求被 `include` 的路由/配置文件受益），零业务路由无显著差异。
- 计算密集接口 opcache / 驱动差异都很小，优先优化业务逻辑。

> 完整基准（含 vs PHP-FPM、v4 vs v5、延迟分位）见 [BENCHMARK.md](BENCHMARK.md)。

---

## 选型建议

| 需求 | 建议 |
| --- | --- |
| 开箱即用、单文件、免环境 | 方式 A（micro），`--event-loop=event` |
| 生产、需要 opcache | 方式 B（静态 PHP + phar） |
| 想要 opcache 又必须单文件 | `bash bin/build-opcache.sh` 自编硬编码 ini 的 micro.sfx |
| IO 密集、想靠协程提并发 | **当前不支持**（并发请求会串数据），需增加 worker 或等待请求级隔离实现 |

## 注意

- `opcache.validate_timestamps=0` 时，**修改 PHP 代码后必须 `reload` 或重启**才会生效。
  需要热更新可设为 `1`（默认检查间隔 `opcache.revalidate_freq`）。
- 方式 B 需要分发 **php 可执行文件 + app.phar** 两个文件。
- micro SAPI 进程退出码正常透传（实测 `exit(3)` 返回 3），不再是旧文档所说的恒为 0。
