<?php
// +----------------------------------------------------------------------
// | ThinkPHP Webworker Micro Runtime
// +----------------------------------------------------------------------
// | Standalone single-binary runtime for ThinkPHP 6.1 / 8
// +----------------------------------------------------------------------
declare (strict_types = 1);

namespace ThinkWebworker\Bridge\Support\think;

/**
 * Cookie 管理类
 *
 * 接管 ThinkPHP 的 cookie 保存动作(原生 setcookie 在常驻进程下无意义),
 * cookie 的最终下发由 Workerman 响应(Support\workerman\Response)完成。
 */
class Cookie extends \think\Cookie
{
    /**
     * 保存 Cookie(空实现)
     * @access public
     * @param string $name cookie 名称
     * @param string $value cookie 值
     * @param int    $expire cookie 过期时间
     * @param string $path 有效的服务器路径
     * @param string $domain 有效域名/子域名
     * @param bool   $secure 是否仅仅通过 HTTPS
     * @param bool   $httponly 仅可通过 HTTP 访问
     * @param string $samesite 防止 CSRF 攻击和用户追踪
     * @return void
     */
    protected function saveCookie(string $name, string $value, int $expire, string $path, string $domain, bool $secure, bool $httponly, string $samesite): void
    {
    }
}
