# 事件循环驱动与 Swoole 支持

本文说明运行时底层（基于 Workerman 5.2.4）如何选择网络事件循环驱动、Swoole 协程细节，
以及**必须了解的并发限制**。

## 1. 概念澄清

- 运行时用 **事件循环（event loop）** 处理网络 IO，默认由 `auto` 探测。
- 「支持 Swoole」指**把事件循环换成 `Swoole\Event`**，并可开启协程 hook；
  HTTP 协议解析、路由、ThinkPHP 请求处理仍由本运行时完成。
- `select` / `event` / `ev` 驱动下，**每个请求回调同步执行完才处理下一个**，请求之间天然隔离。
- `swoole` / `swow` / `fiber` 驱动下，**每个回调运行在独立协程/Fiber 中**，可交错执行。

## 2. 支持的驱动

| 驱动(`--event-loop`) | 依赖扩展 | 执行模型 | 请求隔离 | 说明 |
| --- | --- | --- | --- | --- |
| `select` | 无 | 同步 | ✅ | `stream_select`，跨平台，最稳 |
| `event` | `ext-event` | 同步 | ✅ | libevent，性能与 select 基本持平 |
| `ev` | `ext-ev` | 同步 | ✅ | libev |
| `swoole` | `ext-swoole` | 协程 | ❌ | 协程调度有开销，实测更慢 |
| `swow` | `ext-swow` | 协程 | ❌ | 与 swoole 同理 |
| `fiber` | `revolt/event-loop` | Fiber | ❌ | 与 swoole 同理 |
| `auto`（默认） | — | — | — | 依次探测 swoole→event→ev→swow，都没有则 select |

> ⚠️ `auto` 在官方 micro.sfx（自带 swoole）下会选中 **swoole**。
> 由于下文第 6 节的限制，**生产请显式指定 `select` 或 `event`**。

选择逻辑见 `src/Bootstrap.php::configureEventLoop()`。

## 3. 版本要求

适配器 `src/Runtime/Events/Swoole.php` 使用的 API 自 Swoole 4.0 起就存在，但：

- Swoole 4.x 无法在 PHP 8.x 上编译运行；
- 本项目内嵌 PHP 8.3 ⇒ 必须用 **Swoole 5.x / 6.x**（当前官方 micro.sfx 为 **6.2.6**）。

`Bootstrap::configureEventLoop()` 会通过反射兼容两种签名：

```php
// Swoole 4.x / 5.x
Swoole\Runtime::enableCoroutine(true, $flags);
// Swoole 6.x（第一个参数即 flags）
Swoole\Runtime::enableCoroutine($flags);
```

## 4. 内嵌 PHP 是否含扩展

官方 Workerman micro.sfx（默认下载源）**已含** `event`、`swoole` 等 66 个扩展，可直接使用。
若替换为其它 micro.sfx，可用检测脚本确认：

```bash
cat > /tmp/chk.php <<'PHP'
<?php echo "swoole=", extension_loaded('swoole') ? SWOOLE_VERSION : '0',
      " event=", extension_loaded('event') ? '1' : '0', "\n";
PHP
cat build/micro.sfx /tmp/chk.php > /tmp/chk.bin && chmod +x /tmp/chk.bin && /tmp/chk.bin
```

若输出 `swoole=0`，需自行编译（见 `bin/build-swoole.sh`）或换回官方 sfx。

## 5. 协程 hook 的取舍

选定 `swoole` 驱动时，`Bootstrap` 在 fork 前开启协程 hook：

```php
$flags = SWOOLE_HOOK_ALL;
// 排除两个会破坏 phar 自动加载 / 输出语义的 hook
$flags &= ~SWOOLE_HOOK_FILE;   // 否则 phar:// 内 require 失败 → Class not found
$flags &= ~SWOOLE_HOOK_STDIO;  // 避免接管标准输出/错误
Swoole\Runtime::enableCoroutine($flags);  // 或 (true, $flags)
```

**为什么排除 `SWOOLE_HOOK_FILE`**：它接管 `is_file/file_get_contents/include` 等，
在 phar 内会导致桥接类加载失败，表现为启动后首个请求报
`Class "ThinkWebworker\Bridge\Runtime\Protocols\Http\Request" not found`。

`Swoole.php` 驱动构造函数里也做了同样的排除（`Coroutine::set(['hook_flags' => ...])`）。

## 6. 并发限制（重要）

**swoole / swow / fiber 驱动不支持同进程内并发处理多个请求。**

原因：

- 这些驱动的每个连接回调（`onMessage`）在独立协程中执行；
- ThinkPHP 容器、`think\Request`、`Config` 等是**进程级单例**，桥接层的请求重置
  （`App::reinitialize` / `Request::initData`）假设「同一时刻只有一个请求」；
- 请求内一旦发生协程切换（PDO、Redis、curl、`usleep`、stream 等被 hook 的调用），
  另一个请求就会开始执行并覆盖这些单例。

实测（1 worker，8 个并发请求 `GET /race?x=reqN`，处理中 `usleep(200ms)` 后再次读取参数）：

| 驱动 | 结果 |
| --- | --- |
| `select` | 8/8 请求 `x1 === x2`（正确） |
| `event` | 8/8 正确 |
| `swoole` | **7/8 错误**：`x1=reqN` 但 `x2=req7`（被最后到达的请求覆盖） |

> 该测试已从 fixture 中移除，复现方法见本节末尾。

**结论与建议**：

- 生产使用 `select` 或 `event`；
- 不要依赖 `auto`（会选中 swoole）；
- 若确实需要协程并发，需要改造为请求级容器隔离（当前未实现）；
- `swoole` 驱动本身仍可用于验证、单请求场景；其 `exit()` 语义已修复
  （协程内 `exit` 不再产生 `ExitException` 日志或死锁警告）。

### 复现脚本

在测试项目 `app/controller/Race.php`：

```php
<?php
namespace app\controller;
class Race
{
    public function index()
    {
        $x1 = app()->request->param('x');
        usleep(200000);
        $x2 = app()->request->param('x');
        return json_encode(['x1' => $x1, 'x2' => $x2, 'same' => $x1 === $x2]);
    }
}
```

路由 `Route::get('race', 'Race/index');`，然后 1 worker + 8 并发请求对比。

## 7. 选型建议

| 场景 | 建议 |
| --- | --- |
| 普通 Web/API（默认） | `--event-loop=event`（同步、隔离正确，性能与 select 基本持平） |
| 追求零依赖 / 兼容性 | `--event-loop=select` |
| 单请求验证、压测 swoole 驱动 | `--event-loop=swoole`（勿用于并发业务） |
| 纯 CPU 密集 | `select`/`event` 均可，靠 `--count`（≈CPU 核数）扩容 |

## 8. 排查清单

- 启动横幅的 `event-loop` 列显示的是什么？`auto` 下多半是 `swoole`。
- 是否出现请求串数据 / 参数错乱？→ 立即改用 `select`/`event`。
- 日志出现 `Class ... not found` 且使用 swoole → 确认已排除 `SWOOLE_HOOK_FILE`。
- 日志出现 `all coroutines are asleep - deadlock!` → 旧版本 `exit()` 处理问题，
  当前版本在退出前会取消并等待协程退栈。
- 报错 `需要 PHP 扩展 "swoole"`：当前 PHP 不含该扩展，换官方 sfx 或 `--event-loop=select`。
