# 部署方式:自带 opcache / swoole 的 PHP + phar

本运行时提供**两种**交付形态:

| 方式 | 产物 | 内嵌 PHP | opcache | swoole |
| --- | --- | --- | --- | --- |
| **A. micro 单文件**(默认) | `dist/think-webworker` | micro.sfx(需拼接) | ❌ 需自编 | ❌ 需自编 |
| **B. 静态 PHP + phar**(推荐) | `php` + `dist/app.phar` | webman 静态 PHP | ✅ 自带 | ✅ 自带 |

## 方式 B:使用 webman 的静态 PHP(推荐)

Workerman 官方提供了预编译的静态 PHP,已内置 **opcache、swoole、redis、event、imagick、mongodb、sodium** 等扩展,
**无需自行编译**:

```bash
# 下载(约 19MB, 解压出单个 php 可执行文件, 静态链接)
curl -L -o php-8.3.tar.gz https://download.workerman.net/php/php-8.3-linux-x86_64.tar.gz
tar xzf php-8.3.tar.gz
chmod +x php
./php -v
# PHP 8.3.37 (cli) ...  * 静态链接, 无需安装系统依赖
```

### 运行

`app.phar` 是本项目构建产物(`php -d phar.readonly=0 bin/build.php` 生成),
可直接被任意 PHP CLI 执行(phar 的 stub 会调用 `Bootstrap::run()`):

```bash
# 重要: micro/cli 下 opcache 默认关闭, 需显式开启
./php -d opcache.enable_cli=1 -d opcache.validate_timestamps=0 \
      dist/app.phar start -d --app-dir=/www/your-site --count=8

./php dist/app.phar status --app-dir=/www/your-site --name=think-webworker
./php dist/app.phar stop   --app-dir=/www/your-site --name=think-webworker
```

> `opcache.enable_cli=1` 必须加:PHP CLI/Micro SAPI 下 opcache 默认是关闭的(`opcache.enable_cli=0`)。

### 事件循环

此 PHP 自带 **swoole**,`--event-loop=auto` 会自动选 `swoole`。也可显式指定:

```bash
--event-loop=swoole   # 自动开启协程 hook(参见 docs/EVENT_LOOP.md)
--event-loop=select   # 同步模型, 最稳
```

## 性能实测(8 worker / 16 连接 / 同机同项目)

### 零业务路由 `/plain`

| 配置 | RPS |
| --- | --- |
| 无 opcache + select | **8,318** |
| opcache + select | 7,703 |
| 无 opcache + swoole | 7,358 |
| opcache + swoole | 7,556 |

> 零业务下 opcache 无显著差异(类只加载一次),swoole 因协程开销略慢。

### 带 DB 查询 `/one`

| 配置 | RPS |
| --- | --- |
| 无 opcache | 5,239 |
| **opcache** | **6,550(+25%)** |

> **opcache 在真实业务路由上有 +25% 收益**(每请求的 config/路由 `include` 被加速);
> 计算密集或路由/配置文件多的项目收益更明显。

## 建议

- **追求开箱即用 + opcache + swoole**:用方式 B(webman 静态 PHP + phar),无需编译。
- **追求单文件、极致简洁**:用方式 A(micro.sfx),但默认无 opcache/swoole;需要时用
  `bin/build-opcache.sh` / `bin/build-swoole.sh` 自编(需构建机具备 gcc/make/autoconf/pkg-config)。
- **纯计算密集接口**:opcache 与 swoole 帮助都有限,优先优化业务逻辑(见 BENCHMARK 第 9/10 节)。

## 注意

- `opcache.validate_timestamps=0` 时,**修改 PHP 代码后必须 `reload` 或重启**才会生效(性能最优的取舍)。
  需要热更新可设为 `1`(默认检查间隔 `opcache.revalidate_freq`)。
- 方式 B 需要分发 **php 可执行文件 + app.phar** 两个文件(也可用 `cat` 简易拼接,但不推荐)。
- 两种方式的配置、命令行参数、多应用/多目录、status 等用法**完全一致**。
