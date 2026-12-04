<?php
// +----------------------------------------------------------------------
// | ThinkPHP Webworker Micro Runtime
// +----------------------------------------------------------------------
// | Standalone single-binary runtime for ThinkPHP 6.1 / 8
// +----------------------------------------------------------------------
declare (strict_types = 1);

namespace ThinkWebworker\Bridge\Support\think;

/**
 * 事件管理类(每个请求回滚监听者与事件别名)
 */
class Event extends \think\Event
{
    /**
     * 全局监听者
     * @var array
     */
    protected $baseListener;

    /**
     * 全局事件别名
     * @var array
     */
    protected $baseBind;

    /**
     * 初始化默认数据
     * @access public
     * @return $this
     */
    public function initDefaultData()
    {
        return $this->initListener()->initBind();
    }

    /**
     * 初始化全局监听者
     * @access protected
     * @return $this
     */
    protected function initListener()
    {
        if (is_null($this->baseListener)) {
            $this->baseListener = $this->listener;
            return $this;
        }
        $this->listener = $this->baseListener;
        return $this;
    }

    /**
     * 初始化全局事件别名
     * @access protected
     * @return $this
     */
    protected function initBind()
    {
        if (is_null($this->baseBind)) {
            $this->baseBind = $this->bind;
            return $this;
        }
        $this->bind = $this->baseBind;
        return $this;
    }
}
