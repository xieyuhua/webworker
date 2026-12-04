<?php
namespace app\controller;

class Test
{
    public function post()
    {
        return json_encode([
            'method' => request()->method(),
            'post'   => request()->post(),
            'query'  => request()->get(),
            'ct'     => request()->contentType(),
        ]);
    }

    public function setcookie()
    {
        cookie('mycookie', 'hello_cookie', 3600);
        return 'cookie_set';
    }

    public function getcookie()
    {
        return 'cookie=' . cookie('mycookie');
    }

    public function setsession()
    {
        session('user', 'tom_' . time());
        return 'session_set=' . session('user') . '; id=' . session_id();
    }

    public function getsession()
    {
        return 'session_user=' . (session('user') ?: 'EMPTY') . '; id=' . session_id();
    }
}
