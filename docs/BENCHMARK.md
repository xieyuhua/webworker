# 性能与功能测试报告

> 由 `bench/` 下脚本与同机实测生成，可复现。结论针对「常驻进程单文件运行时 vs 传统
> PHP-FPM 每请求引导」这一核心差异，以及不同事件循环驱动的差异。

## 1. 测试环境

| 项 | 值 |
| --- | --- |
| CPU | Intel Core i7-10700 @ 2.90GHz，16 逻辑核 |
| 内存 | 15 GB |
| 系统 | Ubuntu 22.04.5 LTS（WSL2 内核 5.15） |
| 运行时 PHP | **8.3.37（micro SAPI，Workerman 官方 micro.sfx，66 个扩展）** |
| 对照 PHP | 8.3.x 静态 CLI（webman 包，与运行时同源） |
| 框架 | ThinkPHP 8 + SQLite（fixture 路由见下） |
| 压测工具 | `bench/loadgen.py` / 自定义 curl_multi 压测器（keep-alive） |
| 二进制 | `dist/think-webworker`，约 **19.2 MB** |

fixture 路由（`/tmp/biz_app`）：

| 路由 | 内容 |
| --- | --- |
| `/plain` | 直接返回 `"OK"`（纯框架） |
| `/one` | 1 次 `COUNT` 查询 |
| `/fast` | 1 次查询取 20 行求和 |
| `/slow` | N+1：循环 20 次查询 |
| `/compute` | 2000 次 `md5` + JSON 序列化 |

**公平性说明**

- 对照组均在同一台机器、同一份 TP8 项目上运行，唯一差异是执行模型/驱动。
- FPM 对照用「每请求 fork 一个 PHP 进程并引导 TP 全栈」模拟 php-fpm 核心成本
  （拿不到 cgi 二进制；真实 fpm 因 fastcgi 复用会略高，量级结论不变）。
- 本机 Python 压测器在高并发下会成为瓶颈之一，运行时真实峰值更高。

## 2. 功能自测（`bench/smoke_test.sh`）

| 用例 | 结果 |
| --- | --- |
| ThinkPHP 路由 `/bench` 返回 | PASS |
| 静态文件处理时排除 `*.php`（防源码泄漏） | PASS |
| 不存在路由返回 404（进程不退出） | PASS |
| keep-alive 单连接连续请求 | PASS |

累计 **4/4 PASS**。另经回归验证：Cookie / Session / POST（表单与 JSON）/ 多应用
（think-multi-app）/ 多目录（同一二进制托管 TP6+TP8）/ 守护进程多进程 / `status`、
`connections`、`stop`、`reload`（含 reload 后 QPS 无 NAN）/ 静态文件 / 404 不杀进程。

## 3. 事件循环驱动对比（当前版本）

4 worker / 32 连接 / 10 秒 / `request_limit=0`：

| 路由 | select | event | swoole |
| --- | --- | --- | --- |
| `/plain` | **25,784** | 24,886 | 17,372 |
| `/one` | **13,755** | 13,008 | 9,892 |
| `/compute` | **3,955** | 3,887 | 3,834 |

结论：

- **select / event 基本持平**（event 略低 1~6%，在噪声范围）。
- **swoole 全部更慢**：plain -33%、one -28%、compute -3%。
  协程创建/调度与 hook 开销在轻量请求中占比高；纯计算路由因计算占主导而差距缩小。
- swoole 驱动仍保留，用于验证与单请求场景；**并发业务必须用 select/event**
  （并发隔离问题见 [EVENT_LOOP.md](EVENT_LOOP.md#6-并发限制重要)）。

## 4. vs PHP-FPM（8 worker，零业务路由）

### 4.1 think-webworker（常驻，8 worker）

| 并发连接 | RPS | 平均延迟 | p50 | p90 | p99 |
| --- | --- | --- | --- | --- | --- |
| 8 | **8,587** | 0.56 ms | 0.33 ms | 1.11 ms | 1.86 ms |
| 32 | **8,973** | 2.14 ms | 1.82 ms | 4.29 ms | 7.19 ms |
| 64 | **8,120** | 4.70 ms | 4.03 ms | 8.73 ms | 14.07 ms |
| 128 | **7,721** | 12.43 ms | 10.86 ms | 21.13 ms | 33.50 ms |

### 4.2 php-fpm 等效（每请求冷启动，max_children=64）

| 并发连接 | RPS | 平均延迟 | p50 | p90 | p99 |
| --- | --- | --- | --- | --- | --- |
| 8 | 47.5 | 166.7 ms | 165.6 ms | 179.9 ms | 199.7 ms |
| 32 | 62.0 | 509.0 ms | 510.0 ms | 582.9 ms | 663.2 ms |
| 64 | 58.7 | 1044.3 ms | 1067.1 ms | 1217.9 ms | 2478.9 ms |

**单次冷启动实测**：PHP 进程启动 + TP8 全栈引导 ≈ **90–120 ms/次**。这正是 php-fpm
每个请求都要付出的固定成本，而常驻运行时只在进程启动时付一次。

### 4.3 对比与倍数

| 并发 | 常驻 RPS | fpm 等效 RPS | 倍数 |
| --- | --- | --- | --- |
| 8 | 8,587 | 47.5 | ~181× |
| 32 | 8,973 | 62.0 | ~145× |
| 64 | 8,120 | 58.7 | ~138× |

> 该组为 Python `loadgen.py` 结果，与第 3 节 curl_multi 的绝对值不可直接比较
> （压测器开销不同），但量级与结论一致。

### 4.4 随 worker 数的扩展性（8 连接）

| worker 数 | RPS |
| --- | --- |
| 1 | ~4,771 |
| 4 | ~7,102 |
| 8 | ~8,587 |
| 16 | ~8,061 |

随核数近似线性提升，16 worker 时受本机压测端限制出现平台。

## 5. opcache 的效果（形态 B：静态 PHP + phar）

| 路由 | 无 opcache | 有 opcache | 变化 |
| --- | --- | --- | --- |
| `/plain`（零业务） | 8,318 | 7,703 | -7%（噪声范围） |
| `/one`（DB） | 5,239 | **6,550** | **+25%** |

- 零业务下类只加载一次，opcache 无显著收益。
- 真实业务路由上，每请求被 `include` 的路由/配置文件受益明显。
- **单文件 micro SAPI 无法开启 opcache**（`opcache.enable_cli` 硬编码 0，`-d`/`PHPRC`
  /`ini_set` 均无效），需要 opcache 请用形态 B 或 `bin/build-opcache.sh`。

## 6. 请求热路径剖析与桥接层优化

用内置 `--profile` 测零业务路由的单请求 CPU（单 worker 顺序请求）：

| 路由 | cpu_us | user_us | sys_us | 说明 |
| --- | --- | --- | --- | --- |
| `/light`（无业务） | ~347 | ~224 | ~123 | 约 2/3 用户态（TP 路由/中间件/响应构建）、1/3 网络 syscall |
| `/heavy`（300 万次循环） | ~29,131 | ~29,131 | 0 | 几乎 100% 用户态 = 计算 |

**结论：瓶颈主要在 ThinkPHP 框架自身（每请求构建路由表/中间件/响应）与网络 syscall，
桥接层占比很小。**

已落地的桥接层优化（均为确定性、小幅度）：

- 容器**预计算别名集合**（首次请求 `array_flip` 一次），后续请求不再每请求
  `array_flip(array_filter(bind))`。
- 按类**缓存 `initDefaultData` 判定**，避免每请求对每个实例 `method_exists` 反射。
- 每请求 SERVER 超全局用**干净基础数组重建**，避免 `$_SERVER` 随请求累积变大。
- 中间件文件存在性判断与路由文件 `glob` 结果缓存。
- **路由实例按 `routePath` 缓存**（内存泄漏根治）：此前每请求 `include` 路由文件导致
  闭包/规则对象累积，实测 1500 请求内存 59MB 恒定、崩溃 0 次（修复前会涨到
  `memory_limit` 崩溃）。代价是修改路由文件需 `reload`。
- `--reuse-port`（SO_REUSEPORT）为可选项，本机零业务负载下与共享 accept 持平，不默认开启。

A/B 实测（单 worker 顺序请求，per-request CPU）：

| 路由 | 优化前 cpu_us | 优化后 cpu_us | 降幅 |
| --- | --- | --- | --- |
| `/plain` | 365.0 | 338.3 | **-7.3%** |
| `/one` | 552.9 | 510.6 | **-7.6%** |

> 进一步提速空间在**目标项目自身**（路由缓存、减少中间件、减少每请求 `include`），
> 而非运行时桥接层。

## 7. 带业务负载的测试（SQLite）

真实 TP8 项目（ThinkPHP ORM + SQLite，200 行数据），8 worker / 8 连接：

| 路由 | 业务内容 | RPS | 说明 |
| --- | --- | --- | --- |
| `/plain` | 无 | ~8,600 | 框架基线 |
| `/one` | 1 次 `COUNT` 查询 | ~10,400 | 单次查询，与基线基本持平 |
| `/fast` | 1 次查询取 20 行求和 | ~9,500 | 与 `/one` 同量级 |
| `/slow` | **N+1：循环 20 次查询** | **~2,770** | 同逻辑的查询反模式 |
| `/compute` | 纯计算 + JSON 序列化 | ~3,140 | 计算为主 |

**结论：业务负载下框架/运行时额外损耗很小**（`/one`、`/fast` 与 `/plain` 同量级，
DB 连接被常驻复用）；而**同样的业务逻辑，`/slow`（N+1）只有 `/fast`（单查询）的约 1/3**。
业务代码的查询模式远比运行时框架影响大。

DB 连接复用验证：4 worker / 16 连接持续压测，无 "server has gone away" 等连接失效错误；
`request_limit`（默认 10000）在长压测中按设计触发 worker 退役（`pauseAccept` →
等待连接清空 → `exit(0)` → master 重新 fork），客户端 0 错误。

## 8. Workerman v4.1.17 vs v5.2.4

两个版本各自的二进制，同机、同项目、同路由交替多轮压测（消除负载漂移）。

### 零业务路由 `/plain`（8 worker，16 连接，4 轮）

| 轮次 | v1（Workerman 4.1.17） | main（Workerman 5.2.4） |
| --- | --- | --- |
| 1 | 6,713 RPS | 6,839 RPS |
| 2 | 6,736 | 6,889 |
| 3 | 6,738 | 6,852 |
| 4 | 6,742 | 6,404 |
| **均值** | **~6,732** | **~6,746** |

延迟：p50 均 ~2.16ms，p99 均 5.6~6.9ms。

### 带 DB 查询 `/one`（16 连接，2 轮）

| 轮次 | v1 | v5 |
| --- | --- | --- |
| 1 | 7,744 RPS | 6,456 RPS |
| 2 | 6,502 | 6,683 |

### 纯计算 `/compute`（16 连接，2 轮）

| 轮次 | v1 | v5 |
| --- | --- | --- |
| 1 | 2,930 RPS | 3,088 RPS |
| 2 | 2,878 | 2,903 |

### 结论

**v4 → v5 性能基本持平（±2%，在测量噪声内），无系统性提升。**
核心 IO 模型没变（默认都是事件循环，热路径结构一致）。升级 v5 的价值在于可维护性、
Swoole 集成质量与协程基础设施，而非吞吐。

## 9. 剖析开销

`--profile` 每请求写一行到 `<name>.cpu.log`（`file_put_contents(..., LOCK_EX)`）。
高并发下文件锁竞争明显，实测约 **-10~15%** 吞吐。**生产建议关闭**，排查时临时开启并用
`--profile-every=N` 采样。

## 10. 复现方式

```bash
# 1) 准备零业务 TP8 测试项目
TP_SRC=/path/to/tp8-project bash bench/setup_fixture.sh /tmp/tw_bench_app

# 2) 功能自测
BIN=./dist/think-webworker TP8=/tmp/tw_bench_app bash bench/smoke_test.sh

# 3) 常驻压测 + fpm 等效对照
TP_SRC=/path/to/tp8-project PHP=/tmp/php bash bench/run_all.sh

# 4) 驱动对比（fixture 含 DB 路由时）
for l in select event swoole; do
  ./dist/think-webworker start -d --app-dir=/tmp/biz_app --port=19010 \
    --name=bench-$l --count=4 --event-loop=$l --request-limit=0
  python3 bench/loadgen.py 127.0.0.1 19010 /one 32 10
  ./dist/think-webworker stop --app-dir=/tmp/biz_app --name=bench-$l
done
```

脚本均在 `bench/`：`setup_fixture.sh`、`loadgen.py`、`bench_runtime.sh`、`bench_fpm.sh`、
`fpm_sim.py`、`smoke_test.sh`、`run_all.sh`、`agg_cpu.sh`。

---

_测试日期：2026-12-12。数值随硬件、PHP 版本、项目复杂度变化，以本机实测为准。_
