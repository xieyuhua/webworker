<?php
// +----------------------------------------------------------------------
// | ThinkPHP Webworker Micro Runtime
// +----------------------------------------------------------------------
// | Standalone single-binary runtime for ThinkPHP 6.1 / 8
// +----------------------------------------------------------------------
declare (strict_types = 1);

namespace ThinkWebworker\Bridge\Support\think;

/**
 * 配置管理类(每个请求回滚到初始配置)
 */
class Config extends \think\Config
{
    /**
     * 全局配置参数
     * @var array
     */
    protected $baseConfig;

    /**
     * 初始化默认数据
     * @access public
     * @return $this
     */
    public function initDefaultData()
    {
        // 首次运行: 记录全局配置
        if (is_null($this->baseConfig)) {
            $this->baseConfig = $this->config;
            return $this;
        }
        // 回滚配置
        $this->config = $this->baseConfig;
        return $this;
    }
}
