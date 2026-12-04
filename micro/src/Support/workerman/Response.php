<?php
// +----------------------------------------------------------------------
// | ThinkPHP Webworker Micro Runtime
// +----------------------------------------------------------------------
// | Standalone single-binary runtime for ThinkPHP 6.1 / 8
// +----------------------------------------------------------------------
declare (strict_types = 1);

namespace ThinkWebworker\Bridge\Support\workerman;

use Workerman\Protocols\Http\Response as Base;

/**
 * Workerman HTTP 响应(支持批量下发动态 cookie)
 */
class Response extends Base
{
    /**
     * 动态设置 cookie
     * @access public
     * @param array $cookies
     * @param bool  $merge
     * @return $this
     */
    public function withCookies(array $cookies, bool $merge = false)
    {
        // 不需要合并时清空已有 Set-Cookie
        if (!empty($this->_header['Set-Cookie']) && false === $merge) {
            $this->_header['Set-Cookie'] = [];
        }

        foreach ($cookies as $key => $value) {
            [$value, $expire, $option] = $value;
            $this->cookie(
                $key,
                $value,
                $expire,
                $option['path'],
                $option['domain'],
                $option['secure'] ? true : false,
                $option['httponly'] ? true : false,
                $option['samesite']
            );
        }
        return $this;
    }
}
