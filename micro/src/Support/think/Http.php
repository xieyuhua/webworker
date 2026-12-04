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
        return $this;
    }
}
