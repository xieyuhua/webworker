<?php
// +----------------------------------------------------------------------
// | ThinkPHP Webworker Micro Runtime
// +----------------------------------------------------------------------
// | Standalone single-binary runtime for ThinkPHP 6.1 / 8
// +----------------------------------------------------------------------
declare (strict_types = 1);

namespace ThinkWebworker\Bridge\Support\think;

use think\App;
use ThinkWebworker\Bridge\Runtime\Connection\TcpConnection;
use ThinkWebworker\Bridge\Runtime\Protocols\Http\Request as WorkerRequest;

/**
 * 请求管理类(从运行时请求水合 ThinkPHP 请求)
 */
class Request extends \think\Request
{
    /**
     * 当前 worker 请求对象
     * @var WorkerRequest
     */
    protected $workerRequest;

    /**
     * 当前应用实例
     * @var App
     */
    protected $appInstance;

    /**
     * 初始化请求数据
     * @access public
     * @param App $app
     * @param TcpConnection $connection
     * @param WorkerRequest $workerRequest
     * @return void
     */
    public function initData(App $app, TcpConnection $connection, WorkerRequest $workerRequest): void
    {
        global $_GET, $_POST, $_COOKIE, $_REQUEST, $_FILES, $_SERVER;
        // 清除以前的请求数据
        $this->clear();
        // 保存 php://input
        $this->input = $workerRequest->rawBody();
        // 请求头
        $this->header = array_change_key_case($workerRequest->header());
        // SERVER 参数
        // 用干净的基础 SERVER(而非不断叠加历史 $_SERVER)在每请求重建,
        // 避免数组随请求数不断变大、减少合并与内存开销。
        static $serverBase = null;
        if ($serverBase === null) {
            $serverBase = $_SERVER;
            // 去掉上次请求遗留的、由本运行时注入的键, 防止跨请求累积
            foreach ([
                'SERVER_PROTOCOL', 'SERVER_SOFTWARE', 'SERVER_NAME', 'HTTP_HOST', 'HTTP_USER_AGENT',
                'HTTP_ACCEPT', 'HTTP_ACCEPT_LANGUAGE', 'HTTP_ACCEPT_ENCODING', 'HTTP_CONNECTION',
                'HTTP_ORIGIN', 'HTTP_COOKIE', 'HTTP_REFERER', 'CONTENT_TYPE', 'CONTENT_LENGTH',
                'REMOTE_ADDR', 'REMOTE_PORT', 'REQUEST_TIME', 'QUERY_STRING', 'REQUEST_METHOD',
                'REQUEST_URI', 'DOCUMENT_ROOT', 'DOCUMENT_URI', 'PHP_SELF', 'SCRIPT_NAME',
                'SCRIPT_FILENAME', 'PATH_INFO',
            ] as $k) {
                unset($serverBase[$k]);
            }
        }
        $this->server = $_SERVER = $this->parseServer($app, $connection, $workerRequest) + $serverBase;
        // 环境变量
        $this->env = $app->env;
        // GET 参数
        $this->get = $_GET = $workerRequest->get();
        // input 数据
        $inputData = $this->getInputData($this->input);
        // POST 参数
        $_POST = $workerRequest->post();
        $this->post = $_POST ?: $inputData;
        // PUT 参数
        $this->put = $inputData;
        // COOKIE 参数
        $this->cookie = $_COOKIE = $workerRequest->cookie();
        // REQUEST 参数
        $this->request = $_REQUEST = array_merge([], $_GET, $_POST, $_COOKIE);
        // FILE 参数
        $this->file = $_FILES = $workerRequest->file();
        // 当前 worker 请求对象
        $this->workerRequest = $workerRequest;
        // 当前容器中的应用实例(供 sessionId 读取 session 名称)
        $this->appInstance = $app;
    }

    /**
     * 获取 sessionId
     * @access public
     * @return string
     */
    public function sessionId()
    {
        // 直接读取 ThinkPHP 自身的 session cookie。
        // 不使用运行时 Request::sessionId(), 因为它会额外生成并下发一个自带 session cookie,
        // 造成与 ThinkPHP 的 session cookie 重复。
        if (is_null($this->appInstance)) {
            return '';
        }
        try {
            $name = $this->appInstance->session->getName();
        } catch (\Throwable $e) {
            return '';
        }
        return (string) $this->cookie($name, '');
    }

    /**
     * 清除请求数据
     * @access protected
     * @return void
     */
    protected function clear()
    {
        $this->method = null;
        $this->domain = null;
        $this->host = null;
        $this->subDomain = null;
        $this->panDomain = null;
        $this->url = null;
        $this->baseUrl = null;
        $this->baseFile = null;
        $this->root = null;
        $this->pathinfo = null;
        $this->path = null;
        $this->realIP = null;
        $this->controller = null;
        $this->action = null;
        $this->param = [];
        $this->rule = null;
        $this->route = [];
        $this->middleware = [];
        $this->session = null;
        $this->content = null;
        $this->filter = null;
        $this->secureKey = null;
        $this->mergeParam = false;
        $this->appInstance = null;
    }

    /**
     * 解析当前 SERVER 超全局变量
     * @access protected
     * @param App $app
     * @param TcpConnection $connection
     * @param WorkerRequest $workerRequest
     * @return array
     */
    protected function parseServer(App $app, TcpConnection $connection, WorkerRequest $workerRequest)
    {
        // 根目录
        $rootPath = $app->getRootPath();
        // 请求 path
        $requestPath = $workerRequest->path();
        // 脚本文件
        $scriptFile = $this->parseScriptFile($requestPath);
        // DOCUMENT_ROOT
        $documentRoot = $rootPath . 'public';
        // REQUEST_URI
        $requestUri = $workerRequest->uri();
        // SCRIPT_FILENAME
        $scriptFilename = $documentRoot . DIRECTORY_SEPARATOR . $scriptFile;
        // SCRIPT_NAME
        $scriptName = '/' . $scriptFile;
        // DOCUMENT_URI
        $documentUri = $scriptName;
        // PHP_SELF
        $phpSelf = $scriptName;

        // PATH_INFO
        // 注意: micro SAPI 不是 cli, ThinkPHP 的 pathinfo() 不会走 REQUEST_URI 分支,
        // 因此这里必须显式提供 PATH_INFO, 否则路由无法识别请求路径。
        $pathInfo = $requestPath;
        // 如果请求路径以脚本文件开头(如 /test.php/foo), 剥离脚本名
        if ($scriptName !== '/index.php' && strpos($requestPath, $scriptName) === 0) {
            $pathInfo = substr($requestPath, strlen($scriptName)) ?: '/';
            $documentUri = $phpSelf = $requestUri;
        }

        // 应用入口文件配置
        $appEntranceFiles = $app->config->get('webworker.app_entrance_files', []);
        if ($scriptFile != 'index.php' && isset($appEntranceFiles[$scriptFile])) {
            $appEntrance = $appEntranceFiles[$scriptFile];
            if (is_string($appEntrance)) {
                $app->http->name($appEntrance);
            } elseif (is_array($appEntrance)) {
                if (!empty($appEntrance['app_name'])) {
                    $app->http->name($appEntrance['app_name']);
                }
                if (!empty($appEntrance['app_path'])) {
                    $app->http->path($appEntrance['app_path']);
                }
            }
        }

        return [
            'SERVER_PROTOCOL'      => 'HTTP/' . $workerRequest->protocolVersion(),
            'SERVER_SOFTWARE'      => 'think-webworker',
            'SERVER_NAME'          => $workerRequest->host(true),
            'HTTP_HOST'            => $workerRequest->host(),
            'HTTP_USER_AGENT'      => $workerRequest->header('user-agent'),
            'HTTP_ACCEPT'          => $workerRequest->header('accept'),
            'HTTP_ACCEPT_LANGUAGE' => $workerRequest->header('accept-language'),
            'HTTP_ACCEPT_ENCODING' => $workerRequest->header('accept-encoding'),
            'HTTP_COOKIE'          => $workerRequest->header('cookie'),
            'HTTP_CONNECTION'      => $workerRequest->header('connection'),
            'HTTP_ORIGIN'          => $workerRequest->header('origin'),
            'HTTP_REFERER'         => $workerRequest->header('referer'),
            'CONTENT_TYPE'         => $workerRequest->header('content-type'),
            'REMOTE_ADDR'          => $connection->getRemoteIp(),
            'REMOTE_PORT'          => $connection->getRemotePort(),
            'CONTENT_LENGTH'       => $workerRequest->header('content-length'),
            'REQUEST_TIME'         => time(),
            'QUERY_STRING'         => $workerRequest->queryString(),
            'REQUEST_METHOD'       => $workerRequest->method(),
            'REQUEST_URI'          => $requestUri,
            'DOCUMENT_ROOT'        => $documentRoot,
            'DOCUMENT_URI'         => $documentUri,
            'PHP_SELF'             => $phpSelf,
            'SCRIPT_NAME'          => $scriptName,
            'SCRIPT_FILENAME'      => $scriptFilename,
            'PATH_INFO'            => $pathInfo,
        ];
    }

    /**
     * 解析当前脚本文件
     * @access protected
     * @param string $path
     * @return string
     */
    protected function parseScriptFile($path)
    {
        $path = trim($path, '/');
        if (empty($path) || $path == 'index.php') {
            return 'index.php';
        }
        $pathData = explode('/', $path);
        $scriptName = array_shift($pathData);
        if (!preg_match('/^\w+\.php$/i', $scriptName)) {
            return 'index.php';
        }
        return $scriptName;
    }
}
