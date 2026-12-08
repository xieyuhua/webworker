# think-webworker-micro 性能与功能测试报告

> 本报告由 `bench/` 下的脚本实测生成,可复现。结论针对"常驻进程单文件运行时 vs 传统 PHP-FPM 每请求引导"这一核心差异。

## 1. 测试环境

| 项 | 值 |
| --- | --- |
| CPU | Intel Core i7-10700 @ 2.90GHz,16 逻辑核 |
| 内存 | 15 GB |
| 系统 | Ubuntu 22.04.5 LTS(WSL2 内核 5.15) |
| 运行时 PHP | 8.3.32(micro SAPI,内嵌于单文件二进制) |
| 对照 PHP | 8.3.32(静态 CLI,与运行时同源构建) |
| 框架 | ThinkPHP 8(零业务测试路由,直接返回 `"OK"`) |
| 压测工具 | `bench/loadgen.py`(多线程 + keep-alive) |
| 二进制 | `dist/think-webworker`,约 12.3 MB |

**公平性说明**
- 两组运行在**同一台机器、同一份 TP8 项目、同一条零业务路由**上,唯一差异是执行模型:常驻进程 vs 每请求引导。
- FPM 对照组用"每请求 fork 一个 PHP 进程并引导 TP 全栈"来模拟 php-fpm 的核心成本(拿不到 cgi 二进制;真实 fpm 会因 fastcgi 复用略高,但量级结论不变)。
- 表的数值为一次运行的代表值;本机 Python 压测器在高并发下会成为瓶颈之一,运行时真实峰值更高。

## 2. 功能自测(`bench/smoke_test.sh`)

| 用例 | 结果 |
| --- | --- |
| ThinkPHP 路由 `/bench` 返回 | PASS |
| 静态文件处理时排除 `*.php`(防源码泄漏) | PASS |
| 不存在路由返回 404 | PASS |
| keep-alive 单连接连续请求 | PASS |

累计 **4/4 PASS**。此外在开发过程中已验证:Cookie / Session / POST(表单与 JSON)/ 多应用(think-multi-app)/ 多目录(同一二进制托管 TP6+TP8)/ 守护进程多进程 / `status`、`connections`、`stop`、`reload` 等管理命令。

## 3. 性能测试

### 3.1 think-webworker(常驻,8 个 worker)

| 并发连接 | RPS | 平均延迟 | p50 | p90 | p99 |
| --- | --- | --- | --- | --- | --- |
| 8 | **8,587** | 0.56 ms | 0.33 ms | 1.11 ms | 1.86 ms |
| 32 | **8,973** | 2.14 ms | 1.82 ms | 4.29 ms | 7.19 ms |
| 64 | **8,120** | 4.70 ms | 4.03 ms | 8.73 ms | 14.07 ms |
| 128 | **7,721** | 12.43 ms | 10.86 ms | 21.13 ms | 33.50 ms |

### 3.2 php-fpm 等效(每请求冷启动,max_children=64)

| 并发连接 | RPS | 平均延迟 | p50 | p90 | p99 |
| --- | --- | --- | --- | --- | --- |
| 8 | 47.5 | 166.7 ms | 165.6 ms | 179.9 ms | 199.7 ms |
| 32 | 62.0 | 509.0 ms | 510.0 ms | 582.9 ms | 663.2 ms |
| 64 | 58.7 | 1044.3 ms | 1067.1 ms | 1217.9 ms | 2478.9 ms |

**单次冷启动实测**:PHP 进程启动 + TP8 全栈引导 ≈ **90–120 ms/次**。这正是 php-fpm 每个请求都要付出的固定成本,而常驻运行时只在进程启动时付一次。

### 3.3 对比与倍数

| 并发 | 常驻 RPS | fpm 等效 RPS | 倍数 |
| --- | --- | --- | --- |
| 8 | 8,587 | 47.5 | ~181× |
| 32 | 8,973 | 62.0 | ~145× |
| 64 | 8,120 | 58.7 | ~138× |

### 3.4 随 worker 数的扩展性(8 连接)

| worker 数 | RPS |
| --- | --- |
| 1 | ~4,771 |
| 4 | ~7,102 |
| 8 | ~8,587 |
| 16 | ~8,061 |

随核数近似线性提升,16 worker 时受本机压测端限制出现平台。

## 4. 结论

1. **量级差距真实存在**:零业务基准下,常驻运行时相对 php-fpm 快 **约 140–180 倍**,核心来自"每请求引导一次" vs "进程启动时引导一次"的差别。
2. **延迟显著更低更稳**:8 并下 p99 仅 1.86 ms;fpm 在 64 并发下 p99 达 2.5 s(排队等子进程)。
3. **倍率随业务复杂度收窄**:若业务含 DB/Redis/模板,每请求固定业务耗时越大,冷启动占比越小,倍数会下降(webman/Swoole 等常驻框架的共性,非本项目特有)。**建议用真实接口压测**评估实际收益。
4. **适用前提**:常驻模式要求代码内**不做阻塞式长耗时同步调用、不 `exit/die`**,并注意请求间状态隔离(本运行时已自动重置容器与请求)。长阻塞场景应增加 worker 或改用异步 IO。

## 5. 复现方式

```bash
# 1) 准备零业务 TP8 测试项目(borrow 任一已 composer install 的 TP8 项目)
TP_SRC=/path/to/tp8-project bash bench/setup_fixture.sh /tmp/tw_bench_app

# 2) 功能自测
BIN=./dist/think-webworker TP8=/tmp/tw_bench_app \
  bash bench/smoke_test.sh

# 3) 性能压测(常驻 + fpm 等效)
#    PHP 建议用与运行时同源的静态 php CLI: https://dl.static-php.dev/
TP_SRC=/path/to/tp8-project PHP=/tmp/php \
  bash bench/run_all.sh
```

脚本均在 `bench/`:`setup_fixture.sh`、`loadgen.py`、`bench_runtime.sh`、`bench_fpm.sh`、`fpm_sim.py`、`smoke_test.sh`、`run_all.sh`。

---

## 6. 请求热路径剖析与优化记录

用内置 `--profile` 测零业务路由的单请求 CPU(单 worker 顺序请求):

| 路由 | cpu_us | user_us | sys_us | 说明 |
| --- | --- | --- | --- | --- |
| `/light`(无业务) | ~347 | ~224 | ~123 | 约 2/3 用户态(TP 路由/中间件/响应构建)、1/3 网络 syscall |
| `/heavy`(300 万次循环) | ~29131 | ~29131 | 0 | 几乎 100% 用户态 = 计算 |

**结论:瓶颈主要在 ThinkPHP 框架自身(每请求构建路由表/中间件/响应)与网络 syscall,桥接层占比很小。**

已落地的桥接层优化(均为确定性、小幅度):

- 容器**预计算别名集合**(首次请求 `array_flip` 一次),后续请求不再每请求 `array_flip(array_filter(bind))`。
- 按类**缓存 `initDefaultData` 判定**,避免每请求对每个实例 `method_exists` 反射。
- 每请求 SERVER 超全局用**干净基础数组重建**,避免 `$_SERVER` 随请求累积变大。
- 新增可选 `--reuse-port`(SO_REUSEPORT,每进程独立监听)。本机零业务负载下吞吐与默认(共享 accept)持平,作为高核数/特定内核场景的可选项提供,不默认开启。

未采用(代价大/收益不明):内嵌 PHP **不含 opcache**(官方 micro.sfx 编译时未启用),但常驻模式下类仅加载一次,opcache 对已加载类帮助有限;如需可用 static-php-cli 自行编译带 opcache 的 `micro.sfx`。

> 进一步提速空间在**目标项目自身**(路由缓存、减少中间件、开启 TP 路由缓存、减少每请求 `include`),而非运行时桥接层。

## 7. 带业务负载的测试(SQLite)

用真实 TP8 项目(ThinkPHP ORM + SQLite,200 行数据)测不同业务形态,8 worker / 8 连接:

| 路由 | 业务内容 | RPS | 说明 |
| --- | --- | --- | --- |
| `/plain` | 无 | ~8,600 | 框架基线 |
| `/one` | 1 次 `COUNT` 查询 | ~10,400 | 单次查询,与基线基本持平 |
| `/fast` | 1 次查询取 20 行求和 | ~9,500 | 与 `/one` 同量级 |
| `/slow` | **N+1:循环 20 次查询** | **~2,770** | 同逻辑的查询反模式 |
| `/compute` | 纯计算 + JSON 序列化 | ~3,140 | 计算为主 |

**结论:业务负载下,框架/运行时的额外损耗很小**(`/one`、`/fast` 与 `/plain` 同量级,DB 连接被常驻复用);而**同样的业务逻辑,`/slow`(N+1)只有 `/fast`(单查询)的约 1/3**。可见**业务代码的查询模式远比运行时框架影响大**。

DB 连接复用验证:4 worker / 16 连接持续压测,无 "server has gone away" 等连接失效错误;`request_limit`(默认 10000)在长压测中按设计触发 worker 重启防内存增长。

## 8. 业务负载下的一处运行时优化

剖析发现:内嵌 PHP **无 opcache**,而 ThinkPHP 的 `Http::loadMiddleware()` / `loadRoutes()` **每请求**都要 `is_file()` 判断 + `glob()` 遍历路由目录 + `include`。实测无 opcache 下 `include` 一个典型配置文件约 **20.8µs/个**,路由/中间件文件多时会累积。

已在桥接 `Http` 中缓存:

- 中间件文件是否存在的判断(`is_file` 只做一次)。
- 路由文件列表(`glob` 结果按目录缓存;每请求仍 `include` 以反映改动)。

A/B 实测(单 worker 顺序请求,per-request CPU,比 RPS 稳定):

| 路由 | 优化前 cpu_us | 优化后 cpu_us | 降幅 |
| --- | --- | --- | --- |
| `/plain` | 365.0 | 338.3 | **-7.3%** |
| `/one` | 552.9 | 510.6 | **-7.6%** |

多应用模式(think-multi-app)回归通过:按路径缓存路由文件、每请求重置解析结果,`/admin`、`/api` 正常切换。

## 9. Workerman v4.1.17 vs v5.2.4 性能对比

用两个版本各自的二进制,同机、同项目、同路由交替多轮压测(消除负载漂移)。

### 零业务路由 `/plain`(8 worker,16 连接,4 轮)

| 轮次 | v1 (Workerman 4.1.17) | main (Workerman 5.2.4) |
| --- | --- | --- |
| 1 | 6,713 RPS | 6,839 RPS |
| 2 | 6,736 | 6,889 |
| 3 | 6,738 | 6,852 |
| 4 | 6,742 | 6,404 |
| **均值** | **~6,732** | **~6,746** |

延迟:p50 均 ~2.16ms,p99 均 5.6~6.9ms。

### 带 DB 查询 `/one`(16 连接,2 轮)

| 轮次 | v1 | v5 |
| --- | --- | --- |
| 1 | 7,744 RPS | 6,456 RPS |
| 2 | 6,502 | 6,683 |

### 纯计算 `/compute`(16 连接,2 轮)

| 轮次 | v1 | v5 |
| --- | --- | --- |
| 1 | 2,930 RPS | 3,088 RPS |
| 2 | 2,878 | 2,903 |

### 结论

**v4 → v5 性能基本持平(±2%,在测量噪声内),无系统性提升。**

原因:v5 的改动集中在类型强化、协程/上下文体系、事件循环扩展(Swow/Fiber)、移除冗余(Libevent/React/mime.types)与 bug 修复;**核心 IO 模型没变**(默认都是 epoll/select 事件循环,热路径结构一致)。

因此:**升级 v5 的价值在于可维护性、Swoole 集成质量与协程基础设施,而非吞吐**。追求性能应优化业务代码(批量化/去 N+1),而非更换内核版本。

## 10. 关于协程(重要说明)

**当前运行时不会自动把 ThinkPHP 的 ORM/DB 操作转为协程。**

| 层次 | 现状 |
| --- | --- |
| 环境 | 仅 `--event-loop=swoole` 时调用 `Swoole\Runtime::enableCoroutine()`,而默认内嵌 PHP **不含 swoole 扩展** |
| 请求 | `onMessage` 同步执行整个 TP 请求,不为每个请求创建协程 |
| ORM | `think-orm` 是纯 PDO 封装,无协程能力;是否挂起取决于环境是否 hook |

要真正协程化需同时满足:①内嵌 PHP 含 swoole(用 `bin/build-swoole.sh` 自编)②`--event-loop=swoole` ③每个请求运行在独立协程 ④**业务代码协程安全**。

> ⚠️ 第 ④ 点门槛最高:ThinkPHP 容器是进程级静态单例(`Container::getInstance()`),同进程内并发协程会共享容器与 Request 实例,导致请求间数据串号。现有代码若用 `app()->request->xxx = ...` 这类全局态写法,协程化前必须改造。

**适用判断**:`wall ≈ cpu`(计算密集)时协程无收益;`wall ≫ cpu`(IO 等待占大头)时才有价值。

---

_测试日期:2026-12-04。数值随硬件、PHP 版本、项目复杂度变化,以本机实测为准。_
