<?php
// +----------------------------------------------------------------------
// | ThinkPHP Webworker Micro Runtime
// +----------------------------------------------------------------------
// | Standalone single-binary runtime for ThinkPHP 6.1 / 8
// +----------------------------------------------------------------------
declare (strict_types = 1);

namespace ThinkWebworker\Bridge\Server;

use think\exception\Handle;
use think\exception\HttpException;
use ThinkWebworker\Bridge\Support\think\App;
use ThinkWebworker\Bridge\Support\workerman\Response;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request;
use Workerman\Timer;
use Workerman\Worker;
use Throwable;

/**
 * HTTP Worker: 承接 Workerman 请求并交给目标 ThinkPHP 应用处理
 */
class Webworker
{
    /**
     * 配置参数
     * @var array
     */
    protected $options = [];

    /**
     * 目标应用根目录
     * @var string
     */
    protected $appDir;

    /**
     * 目标框架版本
     * @var string
     */
    protected $thinkVersion;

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
     * 架构函数
     * @access public
     * @param array  $options
     * @param string $appDir
     * @param string $thinkVersion
     */
    public function __construct(array $options, string $appDir, string $thinkVersion = '')
    {
        $this->options      = $options;
        $this->appDir       = $appDir;
        $this->thinkVersion = $thinkVersion;
        $this->init();
    }

    /**
     * 初始化
     * @access protected
     * @return void
     */
    protected function init(): void
    {
        // 进程名称
        if (empty($this->options['name'])) {
            $this->options['name'] = 'think-webworker';
        }

        // 实例化 Worker
        $this->worker = new Worker('http://' . $this->options['host'] . ':' . $this->options['port']);
        // 进程名称
        $this->worker->name = $this->options['name'];
        // 进程数量
        $this->worker->count = (int) $this->options['count'];
        // 启动回调
        $this->worker->onWorkerStart = [$this, 'onWorkerStart'];
        // 接收消息回调
        $this->worker->onMessage = [$this, 'onMessage'];
    }

    /**
     * 启动回调(每个 worker 进程)
     * @access public
     * @param Worker $worker
     * @return void
     */
    public function onWorkerStart(Worker $worker): void
    {
        // 实例化 Web 应用容器并初始化
        $this->app = new App($this->appDir);
        $this->app->initialize();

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
     * 接收请求回调
     * @access public
     * @param TcpConnection $connection
     * @param Request $request
     * @return void
     */
    public function onMessage(TcpConnection $connection, Request $request): void
    {
        // 静态文件支持
        if (!empty($this->options['static_support']) && $this->serveStatic($connection, $request)) {
            return;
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

            // 构造响应
            $workerResponse = (new Response($response->getCode(), $header))
                ->withBody($content)
                ->withCookies($cookies);

            // keep-alive 判断
            $keepAlive = $request->header('connection');
            if (($keepAlive === null && $request->protocolVersion() === '1.1') || strtolower((string) $keepAlive) === 'keep-alive') {
                $connection->send($workerResponse);
                $this->afterRequest();
                return;
            }
            // 响应并关闭连接
            $connection->close($workerResponse);
        } catch (HttpException | \Exception | \Throwable $e) {
            $this->handleException($connection, $e);
        }

        $this->afterRequest();
    }

    /**
     * 请求结束后处理
     * @access protected
     * @return void
     */
    protected function afterRequest(): void
    {
        // 请求一定数量后退出进程重开, 防止内存溢出
        static $requestCount = 0;
        $limit = (int) $this->options['request_limit'];
        if (DIRECTORY_SEPARATOR !== '\\' && $limit > 0 && ++$requestCount > $limit) {
            Worker::stopAll();
        }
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
                $resp = $handler->render($this->app->request, $e);
                $code = $resp->getCode();
                $body = $resp->getContent();
            } catch (Throwable $inner) {
                // 渲染失败则退回原始异常信息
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
     * @return bool 命中静态文件返回 true
     */
    protected function serveStatic(TcpConnection $connection, Request $request): bool
    {
        // 静态资源根目录
        $publicDir = realpath($this->appDir . DIRECTORY_SEPARATOR . 'public');
        if ($publicDir === false) {
            return false;
        }

        // 请求路径(解码, 剔除空字节防截断)
        $path = str_replace("\0", '', rawurldecode(parse_url($request->uri(), PHP_URL_PATH) ?: ''));
        // 取真实路径并校验落在 public 目录内(防目录穿越)
        $file = realpath($publicDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, ltrim($path, '/')));
        $inPublic = false !== $file && 0 === strncmp($file, $publicDir . DIRECTORY_SEPARATOR, strlen($publicDir) + 1);

        if (!$inPublic || !is_file($file)) {
            return false;
        }

        // 排除 PHP 脚本类扩展名, 防止源码泄漏
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $scriptExts = ['php', 'php2', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phar', 'inc'];
        if (in_array($ext, $scriptExts, true)) {
            return false;
        }

        // if-modified-since
        $ifModifiedSince = $request->header('if-modified-since');
        if (!empty($ifModifiedSince)) {
            $modifiedTime = date('D, d M Y H:i:s', filemtime($file)) . ' ' . date_default_timezone_get();
            if ($modifiedTime === $ifModifiedSince) {
                $connection->send(new Response(304));
                return true;
            }
        }

        $response = (new Response(200, ['Server' => $this->worker->name]))->withFile($file);
        $connection->send($response);
        return true;
    }

    /**
     * 启动
     * @access public
     * @param array $argv
     * @return void
     */
    public function start(array $argv): void
    {
        $GLOBALS['argv'] = $argv;
        $GLOBALS['argc'] = count($argv);
        Worker::runAll();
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
