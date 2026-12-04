<?php
// +----------------------------------------------------------------------
// | ThinkPHP Webworker Micro Runtime
// +----------------------------------------------------------------------
// | Standalone single-binary runtime for ThinkPHP 6.1 / 8
// +----------------------------------------------------------------------
declare (strict_types = 1);

namespace ThinkWebworker\Bridge\Support\think\middleware;

use Closure;
use think\App;
use think\Request;
use think\Response;
use think\Session;

/**
 * Session 初始化中间件
 */
class SessionInit
{
    /** @var App */
    protected $app;

    /** @var Session */
    protected $session;

    public function __construct(App $app, Session $session)
    {
        $this->app     = $app;
        $this->session = $session;
    }

    /**
     * 中间件入口执行方法
     * @access public
     * @param Request $request
     * @param Closure $next
     * @return Response
     */
    public function handle($request, Closure $next)
    {
        // 兼容 var_session_id(通过参数传递 sessionId, 用于跨域 flash 上传等场景)
        $varSessionId = $this->app->config->get('session.var_session_id');
        $sessionId = '';
        if ($varSessionId && $request->request($varSessionId)) {
            $sessionId = (string) $request->request($varSessionId);
        } elseif ($request->cookie($this->session->getName())) {
            $sessionId = (string) $request->cookie($this->session->getName());
        } elseif (method_exists($request, 'sessionId')) {
            // 兜底(保持与原扩展一致)
            $sessionId = (string) $request->sessionId();
        }
        // 获取 Session 的 cookie 名称
        $cookieName = $this->session->getName();

        if ($sessionId !== '') {
            $this->session->setId($sessionId);
        }

        // 初始化 Session
        $this->session->init();

        // 设置 Session 到 Request
        $request->withSession($this->session);

        /** @var Response $response */
        $response = $next($request);

        $response->setSession($this->session);

        // 记录下发 session cookie(由 Cookie 桥接类收集, 响应时统一发送)
        $this->app->cookie->set($cookieName, $this->session->getId(), $this->session->getConfig('expire'));

        return $response;
    }

    /**
     * 请求结束调度
     * @access public
     * @param Response $response
     * @return void
     */
    public function end(Response $response)
    {
        $this->session->save();
    }
}
