<?php
// +----------------------------------------------------------------------
// | ThinkPHP Webworker Micro Runtime
// +----------------------------------------------------------------------
// | Standalone single-binary runtime for ThinkPHP 6.1 / 8
// +----------------------------------------------------------------------
declare (strict_types = 1);

namespace ThinkWebworker\Bridge\Support\think;

/**
 * Web 应用管理类(每个请求重置应用绑定状态)
 */
class Http extends \think\Http
{
    /**
     * 初始化默认数据
     * @access public
     * @return $this
     */
    public function initDefaultData()
    {
        // 初始化应用名称
        $this->name = null;
        // 初始化应用路径
        $this->path = null;
        // 初始化路由路径
        $this->routePath = $this->app->getRootPath() . 'route' . DIRECTORY_SEPARATOR;
        // 初始化是否绑定应用
        $this->isBind = false;
        // 重置按目录缓存的路由文件列表(应用可能在请求间切换目录时保持正确)
        $this->resolvedRouteFiles = null;
        return $this;
    }

    /**
     * 路由文件列表缓存(按目录)
     * @var array
     */
    protected $routeFileCache = [];

    /**
     * 当前目录已解析的路由文件
     * @var array|null
     */
    protected $resolvedRouteFiles;

    /**
     * 中间件文件是否存在(缓存, 避免每请求 is_file)
     * @var bool|null
     */
    protected $middlewareFileExists;

    /**
     * 加载全局中间件(缓存文件是否存在的判断)
     * @access protected
     * @return void
     */
    protected function loadMiddleware(): void
    {
        $file = $this->app->getBasePath() . 'middleware.php';
        if ($this->middlewareFileExists === null) {
            $this->middlewareFileExists = is_file($file);
        }
        if ($this->middlewareFileExists) {
            $this->app->middleware->import(include $file);
        }
    }

    /**
     * 加载路由定义(缓存 glob 目录遍历结果, 仅 include)
     * @access protected
     * @return void
     */
    protected function loadRoutes(): void
    {
        $routePath = $this->getRoutePath();

        if ($this->resolvedRouteFiles === null) {
            if (isset($this->routeFileCache[$routePath])) {
                $this->resolvedRouteFiles = $this->routeFileCache[$routePath];
            } else {
                $files = [];
                if (is_dir($routePath)) {
                    $files = glob($routePath . '*.php') ?: [];
                }
                $this->routeFileCache[$routePath] = $files;
                $this->resolvedRouteFiles = $files;
            }
        }

        foreach ($this->resolvedRouteFiles as $file) {
            include $file;
        }

        $this->app->event->trigger(\think\event\RouteLoaded::class);
    }
}
