<?php
// +----------------------------------------------------------------------
// | ThinkPHP Webworker Micro Runtime
// +----------------------------------------------------------------------
// | Standalone single-binary runtime for ThinkPHP 6.1 / 8
// +----------------------------------------------------------------------
declare (strict_types = 1);

namespace ThinkWebworker\Bridge\Server;

use think\exception\Handle;
use ThinkWebworker\Bridge\Support\think\App;
use ThinkWebworker\Bridge\Support\http\Response;
use ThinkWebworker\Bridge\Runtime\Connection\TcpConnection;
use ThinkWebworker\Bridge\Runtime\Protocols\Http\Request;
use ThinkWebworker\Bridge\Runtime\Timer;
use ThinkWebworker\Bridge\Runtime\Worker;
use Throwable;

/**
 * HTTP Worker: 承接 Workerman 请求并交给目标 ThinkPHP 应用处理
 */
class Webworker
{
    /**
     * 单个应用的配置参数(含 dir / think_version / app_entrance_files 等)
     * @var array
     */
    protected $options = [];

    /**
     * 目标应用根目录
     * @var string
     */
    protected $appDir;

    /**
     * Worker 实例
     * @var Worker
     */
    protected $worker;

    /**
     * Web 应用实例
     * @var App
     */
    protected $app;

    /**
     * 是否开启每请求 CPU 剖析
     * @var bool
     */
    protected $profileEnabled = false;

    /**
     * 剖析日志文件
     * @var string
     */
    protected $profileLog = '';

    /**
     * 每多少个请求采样一次
     * @var int
     */
    protected $profileEvery = 1;

    /**
     * 采样计数
     * @var int
     */
    protected $profileCounter = 0;

    /**
     * 本请求 SQL 条数(剖析用)
     * @var int
     */
    protected $profileQueryCount = 0;

    /**
     * 本请求 SQL 总耗时秒数(剖析用)
     * @var float
     */
    protected $profileQueryTime = 0.0;

    /**
     * 本请求请求体/响应体字节数 & 新加载文件数(剖析用)
     * @var int
     */
    protected $profileReqBytes = 0;
    protected $profileRespBytes = 0;
    protected $profileIncBase = 0;

    /**
     * 本 worker 已处理请求数(用于 request_limit 重启)
     * @var int
     */
    protected $requestCount = 0;

    /**
     * 当前 worker 是否正在退役(避免重复触发优雅退出流程)
     * @var bool
     */
    protected $retiring = false;

    /**
     * 架构函数
     * @access public
     * @param array $options 单个应用配置
     */
    public function __construct(array $options)
    {
        $this->options = $options;
        $this->appDir  = $options['dir'];
        $this->init();
    }

    /**
     * 初始化
     * @access protected
     * @return void
     */
    protected function init(): void
    {
        // 实例化 Worker
        $this->worker = new Worker('http://' . $this->options['host'] . ':' . $this->options['port']);
        // 进程名称
        $this->worker->name = $this->options['name'];
        // 进程数量
        $this->worker->count = (int) $this->options['count'];
        // SO_REUSEPORT: 每个进程独立监听，由内核分发连接
        if (!empty($this->options['reuse_port'])) {
            $this->worker->reusePort = true;
        }
        // 启动回调
        $this->worker->onWorkerStart = [$this, 'onWorkerStart'];
        // 接收消息回调
        $this->worker->onMessage = [$this, 'onMessage'];

        // 每请求 CPU 剖析(调试)
        if (!empty($this->options['profile'])) {
            $this->profileEnabled = true;
            $this->profileEvery   = max(1, (int) ($this->options['profile_every'] ?? 1));
            $baseDir = $this->options['runtime_base'] ?? '';
            if ($baseDir === '') {
                $baseDir = $this->appDir . 'runtime' . DIRECTORY_SEPARATOR . 'webworker' . DIRECTORY_SEPARATOR;
            }
            if (!is_dir($baseDir)) {
                @mkdir($baseDir, 0755, true);
            }
            $this->profileLog = $baseDir . $this->options['name'] . '.cpu.log';
        }
    }

    /**
     * 启动回调(每个 worker 进程)
     * @access public
     * @param Worker $worker
     * @return void
     */
    public function onWorkerStart(Worker $worker): void
    {
        // 加载目标项目自身的类加载器
        // 关键: 放在 worker 进程内加载, 保证每个进程只承载一个项目的 think\* 类,
        // 从而支持一个二进制同时托管不同版本(如 TP6 与 TP8)的多个项目。
        $autoloadFile = $this->appDir . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
        if (!is_file($autoloadFile)) {
            throw new \RuntimeException('未在项目中发现 vendor/autoload.php: ' . $autoloadFile);
        }
        require_once $autoloadFile;

        // 目标项目初始化前先应用弃用告警开关(TP 的 Error::init 会重置 error_reporting)
        $this->applyErrorReporting();

        // 实例化 Web 应用容器并初始化
        $this->app = new App($this->appDir);
        $this->app->initialize();

        // 目标项目初始化后再应用一次(覆盖 TP 的 error_reporting(E_ALL))
        $this->applyErrorReporting();

        // 剖析: 注册 SQL 统计回调(仅统计条数与总耗时, 不改变用户已有 listen)
        // 注意: 走的是 think\DbManager 的 listen 机制, 对所有连接(含非默认连接)生效;
        //       若目标项目自身也注册了 listen, 二者会同时被触发, 互不影响。
        if ($this->profileEnabled) {
            $this->registerProfileSqlListener();
        }

        // 数据库连接心跳
        if ((int) $this->options['db_heart_interval'] > 0) {
            Timer::add((int) $this->options['db_heart_interval'], function () {
                try {
                    $connections = $this->app->db->getInstance();
                    foreach ($connections as $connection) {
                        try {
                            $connection->query('select 1');
                        } catch (Throwable $e) {
                        }
                    }
                } catch (Throwable $e) {
                }
            });
        }
    }

    /**
     * 注册 SQL 统计监听(幂等: 每个 worker 进程只注册一次)
     * @access protected
     * @return void
     */
    protected function registerProfileSqlListener(): void
    {
        static $registered = false;
        if ($registered) {
            return;
        }
        try {
            $this->app->db->listen(function ($sql, $runTime, $master = null) {
                if (is_string($sql) && str_starts_with($sql, 'CONNECT:')) {
                    return;
                }
                $this->profileQueryCount++;
                $this->profileQueryTime += (float) $runTime;
            });
            $registered = true;
        } catch (Throwable $e) {
            // 统计失败不影响服务
        }
    }

    /**
     * 应用弃用告警开关
     * @access protected
     * @return void
     */
    protected function applyErrorReporting(): void
    {
        if (empty($this->options['show_deprecations'])) {
            error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
        }
    }

    /**
     * 接收请求回调
     * @access public
     * @param TcpConnection $connection
     * @param Request $request
     * @return void
     */
    public function onMessage(TcpConnection $connection, Request $request): void
    {
        // 记录本次请求起点(CPU 用时 + wall time)
        if ($this->profileEnabled) {
            $this->profileQueryCount = 0;
            $this->profileQueryTime  = 0.0;
            $this->profileReqBytes   = strlen((string) $request->rawBody());
            $this->profileRespBytes  = 0;
            $this->profileIncBase    = count(get_included_files());
            $profileStart = $this->profileStart();
        } else {
            $profileStart = null;
        }

        // 标记 worker 为忙碌(供 status 显示 busy/idle)
        Worker::$busy = true;
        try {
            // 静态文件支持(命中也计入 request_limit); 返回真实状态码, 未命中为 0
            if (!empty($this->options['static_support'])) {
                $staticCode = $this->serveStatic($connection, $request);
                if ($staticCode > 0) {
                    $this->afterRequest($profileStart, $request, $staticCode);
                    return;
                }
            }

            // 重新初始化容器与请求对象
            $this->app->reinitialize($connection, $request);

            try {
                // 清理多余输出缓冲
                while (ob_get_level() > 1) {
                    ob_end_clean();
                }
                ob_start();

                $response = $this->app->http->run($this->app->request);
                $content  = ob_get_clean();

                ob_start();
                $response->send();
                $this->app->http->end($response);
                $content .= ob_get_clean() ?: '';

                // 响应头
                $header = ['Server' => $this->worker->name];
                foreach ($response->getHeader() as $name => $val) {
                    $header[$name] = !is_null($val) ? $val : '';
                }

                // cookie
                $cookies = $this->app->cookie->getCookie();

                // 剖析: 记录响应体大小
                if ($this->profileEnabled) {
                    $this->profileRespBytes = strlen((string) $content);
                }

                // 构造响应
                $workerResponse = (new Response($response->getCode(), $header))
                    ->withBody($content)
                    ->withCookies($cookies);

                // keep-alive 判断
                $keepAlive = $request->header('connection');
                if (($keepAlive === null && $request->protocolVersion() === '1.1') || strtolower((string) $keepAlive) === 'keep-alive') {
                    $connection->send($workerResponse);
                    $this->afterRequest($profileStart, $request, $response->getCode());
                    return;
                }
                // 响应并关闭连接
                $connection->close($workerResponse);
            } catch (\Throwable $e) {
                $this->handleException($connection, $e);
                // 异常已被处理并响应, 记录真实状态码
                $this->afterRequest($profileStart, $request, 500);
                return;
            }

            // 非 keep-alive 的成功响应(状态码取真实值)
            $this->afterRequest($profileStart, $request, $response->getCode());
        } finally {
            // 请求处理完毕, 清除忙碌标记
            Worker::$busy = false;
        }
    }

    /**
     * 请求结束后处理
     * @access protected
     * @return void
     */
    protected function afterRequest($profileStart = null, ?Request $request = null, int $code = 0): void
    {
        // 每请求 CPU 剖析
        if ($profileStart !== null && (++$this->profileCounter % $this->profileEvery === 0)) {
            $this->writeProfile($profileStart, $request, $code);
        }

        // 请求一定数量后退出进程重开, 防止内存溢出
        // 注: 用实例计数(每个应用/worker 独立), 且延迟到当前请求响应完成后再退出。
        // 关键: 这里不能调用 Worker::stopAll() —— 其子进程分支会执行 $worker->stop()
        //       进而 unlisten()/fclose() 关闭监听 socket。Linux 下监听 fd 是 master 创建、
        //       子进程继承共享的, 关闭它会导致其它 worker 也收不到新连接, 高并发下客户端
        //       报 "Couldn't connect to server"。改为延迟 exit(0) 让 master 自动重新 fork。
        $limit = (int) $this->options['request_limit'];
        if (DIRECTORY_SEPARATOR !== '\\' && $limit > 0 && ++$this->requestCount > $limit && !$this->retiring) {
            $this->requestCount = 0;
            $this->retireWorker();
        }
    }

    /**
     * 平滑退役当前 worker(用于 request_limit 防内存增长)
     *
     * 直接 exit 会立刻断开该进程上所有 keep-alive 连接, 高并发下客户端会收到
     * "Couldn't connect to server / Connection reset"。这里分两步优雅退出:
     *   1. 立即停止接受新连接(pauseAccept, 只影响本进程事件循环, 不关闭共享监听 fd)
     *   2. 等待本进程现有连接处理完毕(或超时)后再 exit(0), 由 master 自动 fork 新 worker
     * 各 worker 的退役时机带随机抖动, 避免同一瞬间集体退出。
     *
     * @access protected
     * @return void
     */
    protected function retireWorker(): void
    {
        $this->retiring = true;
        // 停止接受新连接(现有连接仍可继续读写)
        try {
            $this->worker->pauseAccept();
        } catch (Throwable $e) {
            // 忽略
        }

        // 随机抖动, 错开多 worker 的退役
        $grace = 0.05 + (mt_rand(0, 500) / 1000.0); // 50~550ms 的额外缓冲
        $deadline = microtime(true) + $grace + 2.0;  // 最长等待 2.5s

        $tick = function () use (&$tick, $deadline): void {
            $connCount = 0;
            try {
                $connCount = \count($this->worker->connections ?? []);
            } catch (Throwable $e) {
                $connCount = 0;
            }
            // 连接已清空, 或超过总超时 -> 退出
            if ($connCount === 0 || microtime(true) >= $deadline) {
                exit(0);
            }
            // 否则稍后再检查一次
            Timer::add(0.02, $tick, [], false);
        };

        // 先等待抖动缓冲期, 再开始检查连接
        Timer::add($grace, $tick, [], false);
    }

    /**
     * 记录剖析起点(CPU 微秒 + wall 时间)
     * @access protected
     * @return array
     */
    protected function profileStart(): array
    {
        $ru = \getrusage();
        return [
            'u' => $ru['ru_utime.tv_sec'] * 1000000 + $ru['ru_utime.tv_usec'],
            's' => $ru['ru_stime.tv_sec'] * 1000000 + $ru['ru_stime.tv_usec'],
            'w' => \microtime(true),
        ];
    }

    /**
     * 将一次请求的 CPU / wall 用时写入剖析日志
     * @access protected
     * @param array        $start
     * @param Request|null $request
     * @param int          $code
     * @return void
     */
    protected function writeProfile(array $start, ?Request $request, int $code): void
    {
        $ru = \getrusage();
        $u = $ru['ru_utime.tv_sec'] * 1000000 + $ru['ru_utime.tv_usec'];
        $s = $ru['ru_stime.tv_sec'] * 1000000 + $ru['ru_stime.tv_usec'];

        $cpuUser = (int) ($u - $start['u']);
        $cpuSys  = (int) ($s - $start['s']);
        $wall    = (int) round((\microtime(true) - $start['w']) * 1000000);
        $cpu     = $cpuUser + $cpuSys;

        $uri    = $request ? $request->path() : '-';
        $method = $request ? $request->method() : '-';
        $mem    = \memory_get_usage();
        $peak   = \memory_get_peak_usage();

        $dbUs = (int) round($this->profileQueryTime * 1000000);

        $line = \sprintf(
            "%s\tpid=%d\tcode=%d\t%s %s\twall=%s\tcpu=%s\tuser=%s\tsys=%s\tsys_ratio=%.2f\tqueries=%d\tdb=%s\tinc=%d\treq=%s\tresp=%s\twall_us=%d\tcpu_us=%d\tuser_us=%d\tsys_us=%d\tdb_us=%d\tmem=%s\tpeak=%s\n",
            \date('Y-m-d H:i:s'),
            \getmypid(),
            $code,
            $method,
            $uri,
            $this->formatDuration($wall),
            $this->formatDuration($cpu),
            $this->formatDuration($cpuUser),
            $this->formatDuration($cpuSys),
            $cpu > 0 ? $cpuSys / $cpu : 0,
            $this->profileQueryCount,
            $this->formatDuration($dbUs),
            max(0, count(get_included_files()) - $this->profileIncBase),
            $this->formatBytes($this->profileReqBytes),
            $this->formatBytes($this->profileRespBytes),
            $wall,
            $cpu,
            $cpuUser,
            $cpuSys,
            $dbUs,
            $this->formatBytes($mem),
            $this->formatBytes($peak)
        );
        @\file_put_contents($this->profileLog, $line, \FILE_APPEND | \LOCK_EX);
    }

    /**
     * 将微秒格式化为带单位的可读字符串(µs / ms / s)
     * @access protected
     * @param int $us 微秒
     * @return string
     */
    protected function formatDuration(int $us): string
    {
        if ($us < 1000) {
            return $us . 'us';
        }
        $ms = $us / 1000;
        if ($ms < 1000) {
            return \rtrim(\rtrim(\number_format($ms, 3, '.', ''), '0'), '.') . 'ms';
        }
        $s = $ms / 1000;
        return \rtrim(\rtrim(\number_format($s, 3, '.', ''), '0'), '.') . 's';
    }

    /**
     * 将字节数格式化为可读字符串(B / KB / MB)
     * @access protected
     * @param int $bytes
     * @return string
     */
    protected function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . 'B';
        }
        if ($bytes < 1048576) {
            return \rtrim(\rtrim(\number_format($bytes / 1024, 1, '.', ''), '0'), '.') . 'KB';
        }
        return \rtrim(\rtrim(\number_format($bytes / 1048576, 2, '.', ''), '0'), '.') . 'MB';
    }

    /**
     * 异常处理
     * @access protected
     * @param TcpConnection $connection
     * @param Throwable $e
     * @return void
     */
    protected function handleException(TcpConnection $connection, Throwable $e): void
    {
        // 清理输出缓冲
        while (ob_get_level() > 1) {
            ob_end_clean();
        }

        $header = ['Server' => $this->worker->name];
        $code   = 500;
        $body   = $e->getMessage();

        if ($e instanceof \Exception) {
            try {
                $handler = $this->app->make(Handle::class);
                $handler->report($e);
                // 异常可能发生在请求对象初始化之前, 此时用 null 保护
                $requestObj = $this->app->exists('request') ? $this->app->request : null;
                $resp = $handler->render($requestObj, $e);
                $code = $resp->getCode();
                $body = $resp->getContent();
            } catch (Throwable $inner) {
                // 渲染失败则退回原始异常信息
                $code = 500;
                $body = $e->getMessage();
            }
        }

        // cookie
        try {
            $cookies = $this->app->cookie->getCookie();
        } catch (Throwable $inner) {
            $cookies = [];
        }

        $workerResponse = (new Response($code, $header))->withBody((string) $body)->withCookies($cookies);
        $connection->close($workerResponse);
    }

    /**
     * 静态文件处理
     * @access protected
     * @param TcpConnection $connection
     * @param Request $request
     * @return int 命中返回响应状态码(200/304), 未命中返回 0
     */
    protected function serveStatic(TcpConnection $connection, Request $request): int
    {
        // 静态资源根目录
        $publicDir = realpath($this->appDir . DIRECTORY_SEPARATOR . 'public');
        if ($publicDir === false) {
            return 0;
        }

        // 请求路径(解码, 剔除空字节防截断)
        $path = str_replace("\0", '', rawurldecode(parse_url($request->uri(), PHP_URL_PATH) ?: ''));
        // 取真实路径并校验落在 public 目录内(防目录穿越)
        $file = realpath($publicDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, ltrim($path, '/')));
        $inPublic = false !== $file && 0 === strncmp($file, $publicDir . DIRECTORY_SEPARATOR, strlen($publicDir) + 1);

        if (!$inPublic || !is_file($file)) {
            return 0;
        }

        // 排除 PHP 脚本类扩展名, 防止源码泄漏
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $scriptExts = ['php', 'php2', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phar', 'inc'];
        if (in_array($ext, $scriptExts, true)) {
            return 0;
        }

        // if-modified-since(HTTP 日期必须是 GMT, 用 gmdate 生成)
        $ifModifiedSince = $request->header('if-modified-since');
        if (!empty($ifModifiedSince)) {
            $modifiedTime = gmdate('D, d M Y H:i:s', filemtime($file)) . ' GMT';
            if ($modifiedTime === $ifModifiedSince) {
                $connection->send(new Response(304));
                return 304;
            }
        }

        $response = (new Response(200, ['Server' => $this->worker->name]))->withFile($file);
        $connection->send($response);
        return 200;
    }

    /**
     * 停止
     * @access public
     * @return void
     */
    public function stop(): void
    {
        Worker::stopAll();
    }
}
