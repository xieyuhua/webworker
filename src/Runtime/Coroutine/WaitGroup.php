<?php
/**
 * @author workbunny/Chaz6chez
 * @email chaz6chez1993@outlook.com
 */
declare(strict_types=1);

namespace ThinkWebworker\Bridge\Runtime\Coroutine;

use BadMethodCallException;
use ThinkWebworker\Bridge\Runtime\Worker;
use ThinkWebworker\Bridge\Runtime\Coroutine\Coroutine\CoroutineInterface;
use ThinkWebworker\Bridge\Runtime\Coroutine\WaitGroup\Fiber as FiberWaitGroup;
use ThinkWebworker\Bridge\Runtime\Coroutine\WaitGroup\Swoole as SwooleWaitGroup;
use ThinkWebworker\Bridge\Runtime\Coroutine\WaitGroup\Swow as SwowWaitGroup;
use ThinkWebworker\Bridge\Runtime\Coroutine\WaitGroup\WaitGroupInterface;
use ThinkWebworker\Bridge\Runtime\Events\Swoole;
use ThinkWebworker\Bridge\Runtime\Events\Swow;

/**
 * @method bool add(int $delta = 1)
 * @method bool done()
 * @method int count()
 * @method bool wait(int|float $timeout = -1)
 */
class WaitGroup
{
    /**
     * @var class-string<CoroutineInterface>
     */
    protected static string $driverClass;

    /**
     * @var WaitGroupInterface
     */
    protected WaitGroupInterface $driver;

    /**
     * 构造方法
     */
    public function __construct()
    {
        $this->driver = new (self::driverClass());
    }

    /**
     * Get driver class.
     *
     * @return class-string<CoroutineInterface>
     */
    protected static function driverClass(): string
    {
        return static::$driverClass ??= match (Worker::$eventLoopClass ?? null) {
            Swoole::class => SwooleWaitGroup::class,
            Swow::class => SwowWaitGroup::class,
            default => FiberWaitGroup::class,
        };
    }


    /**
     * 代理调用WaitGroupInterface方法
     *
     * @codeCoverageIgnore 系统魔术方法，忽略覆盖
     * @param string $name
     * @param array $arguments
     * @return mixed
     */
    public function __call(string $name, array $arguments): mixed
    {
        if (!method_exists($this->driver, $name)) {
            throw new BadMethodCallException("Method $name not exists. ");
        }

        return $this->driver->$name(...$arguments);
    }
}
