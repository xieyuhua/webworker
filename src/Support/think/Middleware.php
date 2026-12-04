<?php
// +----------------------------------------------------------------------
// | ThinkPHP Webworker Micro Runtime
// +----------------------------------------------------------------------
// | Standalone single-binary runtime for ThinkPHP 6.1 / 8
// +----------------------------------------------------------------------
declare (strict_types = 1);

namespace ThinkWebworker\Bridge\Support\think;

/**
 * 中间件管理类(每个请求回滚执行队列)
 */
class Middleware extends \think\Middleware
{
    /**
     * 全局执行队列
     * @var array
     */
    protected $baseQueue;

    /**
     * 初始化默认数据
     * @access public
     * @return $this
     */
    public function initDefaultData()
    {
        if (is_null($this->baseQueue)) {
            $this->baseQueue = $this->queue;
            return $this;
        }
        $this->queue = $this->baseQueue;
        return $this;
    }
}
