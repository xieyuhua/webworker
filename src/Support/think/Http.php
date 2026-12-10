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
 *
 * 路由优化(根治内存增长与每请求 CPU 开销):
 *   原生行为: 每个请求都 include 全部 route/*.php 并重新注册上百条规则/闭包。
 *            常驻模式下这会持续累积内存(实测涨到 memory_limit 崩溃), 且浪费 CPU。
 *   本实现:  按路由目录(routePath)缓存 Route 实例。同一目录第一次请求时 include 并注册规则,
 *            后续请求直接复用该实例, 不再 include、不再累积。
 *            多应用(think-multi-app)每个应用目录有独立的 routePath, 各自缓存, 互不串号。
 *   代价:    修改 route/*.php 后需 reload 或重启才生效(与 opcache.validate_timestamps=0 一致)。
 */
class Http extends \think\Http
{
    /**
     * 已缓存的路由实例: routePath => \think\Route
     * @var array
     */
    protected static $routeInstances = [];

    /**
     * 中间件文件是否存在(缓存, 避免每请求 is_file)
     * @var bool|null
     */
    protected $middlewareFileExists;

    /**
     * 初始化默认数据
     * @access public
     * @return $this
     */
    public function initDefaultData()
    {
        $this->name = null;
        $this->path = null;
        $this->routePath = $this->app->getRootPath() . 'route' . DIRECTORY_SEPARATOR;
        $this->isBind = false;
        return $this;
    }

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
     * 执行路由调度
     * 在获取 route 实例之前, 按当前 routePath 准备(或复用)对应的 Route 实例,
     * 避免每请求重复 include 路由文件。
     * @access protected
     * @param \think\Request $request
     * @return mixed
     */
    protected function dispatchToRoute($request)
    {
        $routePath = $this->getRoutePath();

        // 是否启用路由(app.with_route, 默认 true); 关闭时退回原生默认 URL 调度
        $withRoute = (bool) $this->app->config->get('app.with_route', true);

        if (!$withRoute) {
            return $this->app->route->dispatch($request, false);
        }

        // 首次访问该路由目录: 创建新 Route 并 include 路由文件; 之后复用缓存实例
        if (!isset(static::$routeInstances[$routePath])) {
            $route = $this->app->make(\think\Route::class, [], true);
            $this->app->instance('route', $route);
            $this->loadRoutes();
            static::$routeInstances[$routePath] = $route;
        } else {
            // 复用已注册规则的路由实例(其 dispatch() 会按请求更新 request/host)
            $this->app->instance('route', static::$routeInstances[$routePath]);
        }

        return $this->app->route->dispatch($request);
    }

    /**
     * 加载路由定义(仅在首次创建该目录的 Route 实例时被调用)
     * @access protected
     * @return void
     */
    protected function loadRoutes(): void
    {
        $routePath = $this->getRoutePath();
        if (is_dir($routePath)) {
            $files = glob($routePath . '*.php') ?: [];
            foreach ($files as $file) {
                include $file;
            }
        }
        $this->app->event->trigger(\think\event\RouteLoaded::class);
    }
}
