<?php
/**
 * This file is part of workerman.
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the MIT-LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @author    walkor<walkor@workerman.net>
 * @link      http://www.workerman.net/
 * @license   http://www.opensource.org/licenses/mit-license.php MIT License
 */

declare(strict_types=1);

namespace ThinkWebworker\Bridge\Runtime\Events;

use Swoole\Coroutine;
use Swoole\Event;
use Swoole\ExitException;
use Swoole\Process;
use Swoole\Timer;
use Throwable;

final class Swoole implements EventInterface
{
    /**
     * All listeners for read timer
     *
     * @var array<int, int>
     */
    private array $eventTimer = [];

    /**
     * All listeners for read event.
     *
     * @var array<int, array>
     */
    private array $readEvents = [];

    /**
     * All listeners for write event.
     *
     * @var array<int, array>
     */
    private array $writeEvents = [];

    /**
     * @var ?callable
     */
    private $errorHandler = null;

    private bool $stopping = false;

    /**
     * 协程内 exit() 被 Swoole 转成 ExitException, 状态码暂存于此, 在 run() 顶层真正退出
     *
     * @var ?int
     */
    private ?int $exitStatus = null;

    /**
     * Constructor.
     */
    public function __construct()
    {
        // 注意: 不要使用 SWOOLE_HOOK_ALL。它包含 SWOOLE_HOOK_FILE, 会接管文件相关函数
        // (is_file/file_get_contents/include 等), 导致 phar:// 内的类自动加载失败,
        // 表现为 "Class ... not found"。
        // 这里只保留网络/PDO/curl/sleep 等真正需要协程化的 hook。
        $flags = SWOOLE_HOOK_ALL;
        foreach (['SWOOLE_HOOK_FILE', 'SWOOLE_HOOK_STDIO'] as $exclude) {
            if (\defined($exclude)) {
                $flags &= ~\constant($exclude);
            }
        }
        Coroutine::set(['hook_flags' => $flags]);
    }

    /**
     * {@inheritdoc}
     */
    public function delay(float $delay, callable $func, array $args = []): int
    {
        $t = (int)($delay * 1000);
        $t = max($t, 1);
        $timerId = Timer::after($t, function () use ($func, $args, &$timerId) {
            unset($this->eventTimer[$timerId]);
            $this->safeCall($func, $args);
        });
        $this->eventTimer[$timerId] = $timerId;
        return $timerId;
    }

    /**
     * {@inheritdoc}
     */
    public function offDelay(int $timerId): bool
    {
        if (isset($this->eventTimer[$timerId])) {
            Timer::clear($timerId);
            unset($this->eventTimer[$timerId]);
            return true;
        }
        return false;
    }

    /**
     * {@inheritdoc}
     */
    public function offRepeat(int $timerId): bool
    {
        return $this->offDelay($timerId);
    }

    /**
     * {@inheritdoc}
     */
    public function repeat(float $interval, callable $func, array $args = []): int
    {
        $t = (int)($interval * 1000);
        $t = max($t, 1);
        $timerId = Timer::tick($t, function () use ($func, $args) {
            $this->safeCall($func, $args);
        });
        $this->eventTimer[$timerId] = $timerId;
        return $timerId;
    }

    /**
     * {@inheritdoc}
     */
    public function onReadable($stream, callable $func): void
    {
        $fd = (int)$stream;
        if (!isset($this->readEvents[$fd]) && !isset($this->writeEvents[$fd])) {
            Event::add($stream, fn () => $this->callRead($fd), null, SWOOLE_EVENT_READ);
        } elseif (isset($this->writeEvents[$fd])) {
            Event::set($stream, fn () => $this->callRead($fd), null, SWOOLE_EVENT_READ | SWOOLE_EVENT_WRITE);
        } else {
            Event::set($stream, fn () => $this->callRead($fd), null, SWOOLE_EVENT_READ);
        }

        $this->readEvents[$fd] = [$func, [$stream]];
    }

    /**
     * {@inheritdoc}
     */
    public function offReadable($stream): bool
    {
        $fd = (int)$stream;
        if (!isset($this->readEvents[$fd])) {
            return false;
        }
        unset($this->readEvents[$fd]);
        if (!isset($this->writeEvents[$fd])) {
            Event::del($stream);
            return true;
        }
        Event::set($stream, null, null, SWOOLE_EVENT_WRITE);
        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function onWritable($stream, callable $func): void
    {
        $fd = (int)$stream;
        if (!isset($this->readEvents[$fd]) && !isset($this->writeEvents[$fd])) {
            Event::add($stream, null, fn () => $this->callWrite($fd), SWOOLE_EVENT_WRITE);
        } elseif (isset($this->readEvents[$fd])) {
            Event::set($stream, null, fn () => $this->callWrite($fd), SWOOLE_EVENT_WRITE | SWOOLE_EVENT_READ);
        } else {
            Event::set($stream, null, fn () =>$this->callWrite($fd), SWOOLE_EVENT_WRITE);
        }

        $this->writeEvents[$fd] = [$func, [$stream]];
    }

    /**
     * {@inheritdoc}
     */
    public function offWritable($stream): bool
    {
        $fd = (int)$stream;
        if (!isset($this->writeEvents[$fd])) {
            return false;
        }
        unset($this->writeEvents[$fd]);
        if (!isset($this->readEvents[$fd])) {
            Event::del($stream);
            return true;
        }
        Event::set($stream, null, null, SWOOLE_EVENT_READ);
        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function onSignal(int $signal, callable $func): void
    {
        Process::signal($signal, fn () => $this->safeCall($func, [$signal]));
    }

    /**
     * Please see https://wiki.swoole.com/#/process/process?id=signal
     * {@inheritdoc}
     */
    public function offSignal(int $signal): bool
    {
        return Process::signal($signal, null);
    }

    /**
     * {@inheritdoc}
     */
    public function deleteAllTimer(): void
    {
        foreach ($this->eventTimer as $timerId) {
            Timer::clear($timerId);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function run(): void
    {
        // Avoid process exit due to no listening
        Timer::tick(100000000, static fn() => null);
        try {
            Event::wait();
        } catch (ExitException $e) {
            $this->exitStatus = $e->getStatus();
        }
        // 协程内调用 exit() 时, Swoole 会抛出 ExitException 而不是结束进程。
        // 这里在事件循环退出后于顶层真正执行 exit, 保留原始状态码
        // (如 request_limit 退役用的 exit(0), 语义与其它驱动一致)。
        if ($this->exitStatus !== null) {
            exit($this->exitStatus);
        }
    }

    /**
     * Destroy loop.
     *
     * @return void
     */
    public function stop(): void
    {
        if ($this->stopping) {
            return;
        }
        $this->stopping = true;
        // Cancel all coroutines before Event::exit
        foreach (Coroutine::listCoroutines() as $coroutine) {
            Coroutine::cancel($coroutine);
        }
        // Wait for coroutines to exit
        usleep(200000);
        Event::exit();
    }

    /**
     * Get timer count.
     *
     * @return integer
     */
    public function getTimerCount(): int
    {
        return count($this->eventTimer);
    }

    /**
     * {@inheritdoc}
     */
    public function setErrorHandler(callable $errorHandler): void
    {
        $this->errorHandler = $errorHandler;
    }

    /**
     * @param $fd
     * @return void
     */
    private function callRead($fd)
    {
        if (isset($this->readEvents[$fd])) {
            $this->safeCall($this->readEvents[$fd][0], $this->readEvents[$fd][1]);
        }
    }

    /**
     * @param $fd
     * @return void
     */
    private function callWrite($fd)
    {
        if (isset($this->writeEvents[$fd])) {
            $this->safeCall($this->writeEvents[$fd][0], $this->writeEvents[$fd][1]);
        }
    }

    /**
     * 取消除当前协程外的所有协程
     *
     * 用于 exit 前的清理: 若直接 Event::exit(), Swoole 会对仍处于 sleep 的协程
     * 打印 "[FATAL ERROR] all coroutines are asleep - deadlock!" 并丢弃事件循环。
     * 先取消它们并等待退栈即可安静退出。
     *
     * 注意: 正在执行不可 hook 的原生调用(如 pdo_sqlite)的协程无法立即取消,
     * 因此循环等待直到它们返回, 最多等待 timeoutMs 毫秒后仍然退出。
     *
     * @param int $timeoutMs
     * @return void
     */
    private function cancelOtherCoroutines(int $timeoutMs = 1000): void
    {
        $currentCid = Coroutine::getCid();
        foreach (Coroutine::listCoroutines() as $cid) {
            if ($cid === $currentCid) {
                continue;
            }
            try {
                Coroutine::cancel($cid);
            } catch (Throwable $e) {
                // 忽略: 已结束的协程取消会抛错
            }
        }

        $deadline = microtime(true) + $timeoutMs / 1000;
        while (microtime(true) < $deadline) {
            $others = 0;
            foreach (Coroutine::listCoroutines() as $cid) {
                if ($cid !== $currentCid) {
                    $others++;
                }
            }
            if ($others === 0) {
                break;
            }
            usleep(10000);
        }
    }

    private function safeCall(callable $func, array $args = []): void
    {
        // 已决定退出: 不再派发新回调(如 keep-alive 连接上的新请求), 只等现有协程退栈
        if ($this->exitStatus !== null) {
            return;
        }
        Coroutine::create(function() use ($func, $args) {
            try {
                $func(...$args);
            } catch (ExitException $e) {
                // 协程内 exit() → 记录状态码并退出事件循环, 由 run() 在顶层退出进程。
                // 注意: 这里不能交给 errorHandler (会走 stopAll 并把 exit 当成错误记录);
                //       也不能直接 rethrow (Swoole 在协程边界将其转为未捕获致命错误)。
                $this->exitStatus = $e->getStatus();
                $this->cancelOtherCoroutines();
                Event::exit();
            } catch (Throwable $e) {
                if ($this->errorHandler === null) {
                    echo $e;
                } else {
                    ($this->errorHandler)($e);
                }
            }
        });
    }
}
