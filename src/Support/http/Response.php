<?php
// +----------------------------------------------------------------------
// | ThinkPHP Webworker Micro Runtime
// +----------------------------------------------------------------------
// | Standalone single-binary runtime for ThinkPHP 6.1 / 8
// +----------------------------------------------------------------------
declare (strict_types = 1);

namespace ThinkWebworker\Bridge\Support\http;

use ThinkWebworker\Bridge\Runtime\Protocols\Http\Response as Base;

/**
 * HTTP 响应(支持批量下发动态 cookie)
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

            // ThinkPHP 的 expire 为绝对时间戳(秒), 0 表示会话 cookie。
            // 运行时 cookie() 需要的是 Max-Age(相对秒数): 换算为剩余秒; 0/已过期则用 null(会话 cookie)。
            $maxAge = null;
            if (!empty($expire)) {
                $remain = (int) $expire - time();
                $maxAge = $remain > 0 ? $remain : null;
            }

            $this->cookie(
                $key,
                $value,
                $maxAge,
                $option['path'] ?? '',
                $option['domain'] ?? '',
                !empty($option['secure']),
                !empty($option['httponly']),
                $option['samesite'] ?? ''
            );
        }
        return $this;
    }
}
