<?php
// +----------------------------------------------------------------------
// | ThinkPHP Webworker Micro Runtime
// +----------------------------------------------------------------------
// | Standalone single-binary runtime for ThinkPHP 6.1 / 8
// +----------------------------------------------------------------------
declare (strict_types = 1);

namespace ThinkWebworker\Bridge\Support\think;

use ThinkWebworker\Bridge\Runtime\Connection\TcpConnection;
use ThinkWebworker\Bridge\Runtime\Protocols\Http\Request as WorkerRequest;

/**
 * 应用容器(继承目标项目 \think\App, 将核心组件重映射到桥接实现)
 */
class App extends \think\App
{
    /**
     * 默认容器绑定标识
     * @var array
     */
    protected $defaultBind;

    /**
     * 默认绑定标识的最终类名集合(预计算, 避免每请求 array_flip)
     * @var array|null
     */
    protected $defaultAliases;

    /**
     * 架构方法
     * @access public
     * @param string $rootPath 应用根目录
     */
    public function __construct(string $rootPath = '')
    {
        // 将核心组件重映射到桥接实现
        $this->bind = array_merge($this->bind, [
            'think\App'         => App::class,
            'think\Config'      => Config::class,
            'think\Cookie'      => Cookie::class,
            'think\Event'       => Event::class,
            'think\Http'        => Http::class,
            'think\Middleware'  => Middleware::class,
            // 覆盖 session 初始化中间件
            'think\middleware\SessionInit' => middleware\SessionInit::class,
        ]);

        // 执行父类架构方法
        parent::__construct($rootPath);

        // 重置请求类绑定
        $this->bind['think\Request'] = Request::class;
    }

    /**
     * 重新初始化(每个请求开始时调用)
     * @access public
     * @param TcpConnection $connection
     * @param WorkerRequest $workerRequest
     * @return $this
     */
    public function reinitialize(TcpConnection $connection, WorkerRequest $workerRequest)
    {
        // 初始化开始时间和内存占用
        $this->beginTime = microtime(true);
        $this->beginMem  = memory_get_usage();

        // 设置应用命名空间
        $this->namespace = 'app';
        // 初始化应用目录
        $this->appPath = $this->rootPath . 'app' . DIRECTORY_SEPARATOR;
        // 初始化应用运行时目录
        $this->runtimePath = $this->rootPath . 'runtime' . DIRECTORY_SEPARATOR;

        // 初始化容器
        $this->initContainer();
        // 初始化请求对象
        return $this->initRequest($connection, $workerRequest);
    }

    /**
     * 初始化容器
     * @access protected
     * @return $this
     */
    protected function initContainer()
    {
        // 首次运行(初始化后第一个请求): 记录默认绑定并预计算别名集合,
        // 不能直接 return, 否则第一个请求不会触发各实例的 initDefaultData, 导致基线被污染。
        if (is_null($this->defaultBind)) {
            $this->defaultBind = $this->bind;
            // 预计算最终类名集合(仅字符串映射, bind 中可能存在闭包值)
            $this->defaultAliases = array_flip(array_filter($this->bind, 'is_string'));
        } else {
            // 后续请求: 恢复默认绑定
            $this->bind = $this->defaultBind;
            // 移除不在默认绑定中的实例(复用预计算集合)
            foreach ($this->instances as $name => $instance) {
                if (!isset($this->defaultAliases[$name])) {
                    $this->delete($name);
                }
            }
            // 重置 route 与 cookie 实例。
            // route: Http::dispatchToRoute 会按 routePath 重新绑定缓存的路由实例,
            //        这里删除旧的引用, 避免残留上一个应用的路由对象。
            $this->delete('route');
            $this->delete('cookie');
        }
        // 初始化/重置实例(首次用于建立基线, 之后用于回滚)
        return $this->initInstances();
    }

    /**
     * 初始化容器中的对象实例
     * @access protected
     * @return $this
     */
    protected function initInstances()
    {
        // 按类缓存"是否实现 initDefaultData", 避免每请求对每个实例重复反射
        static $hasInitDefaultData = [];
        foreach ($this->instances as $name => $instance) {
            $class = get_class($instance);
            if (!isset($hasInitDefaultData[$class])) {
                $hasInitDefaultData[$class] = method_exists($instance, 'initDefaultData');
            }
            if ($hasInitDefaultData[$class]) {
                $instance->initDefaultData();
            }
        }
        // 清空 session 数据
        if ($this->exists('session')) {
            $this->session->clear();
        }
        // 重置数据库查询次数
        if ($this->exists('db')) {
            $this->db->clearQueryTimes();
        }
        return $this;
    }

    /**
     * 重置请求对象
     * @access protected
     * @param TcpConnection $connection
     * @param WorkerRequest $workerRequest
     * @return $this
     */
    protected function initRequest(TcpConnection $connection, WorkerRequest $workerRequest)
    {
        if (!$this->exists('request')) {
            $this->instance('request', $this->make('request', [], true));
        }
        $this->request->initData($this, $connection, $workerRequest);
        return $this;
    }

    /**
     * 是否运行在命令行下
     * @return bool
     */
    public function runningInConsole(): bool
    {
        return false;
    }
}
