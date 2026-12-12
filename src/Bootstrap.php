<?php
// +----------------------------------------------------------------------
// | ThinkPHP Webworker Micro Runtime
// +----------------------------------------------------------------------
// | Standalone single-binary runtime for ThinkPHP 6.1 / 8
// +----------------------------------------------------------------------
declare (strict_types = 1);

namespace ThinkWebworker\Bridge;

use ThinkWebworker\Bridge\Server\Webworker;
use ThinkWebworker\Bridge\Runtime\Connection\TcpConnection;
use ThinkWebworker\Bridge\Runtime\Worker;

/**
 * 二进制启动器
 *
 * 能力:
 *  - 内置运行时(Runtime) 与 ThinkPHP 桥接层, 无需目标机 PHP 环境
 *  - 按目录加载外部、未改动的 ThinkPHP 6.1 / 8 项目
 *  - 支持多目录 / 多应用: 一个二进制托管多个项目, 各自监听独立端口
 *  - 配置来源: 内置默认 < 环境变量 < 配置文件(webworker.env) < 命令行
 *  - 首次无配置时自动生成 webworker.env 模板
 */
class Bootstrap
{
    /**
     * Runner 支持的命令
     * @var array
     */
    protected static $commands = ['start', 'stop', 'restart', 'reload', 'status', 'connections'];

    /**
     * 入口
     * @param array $argv
     * @return void
     */
    public static function run(array $argv): void
    {
        // 注册内置类加载器
        static::registerAutoloader();

        // 帮助 / 版本
        foreach (array_slice($argv, 1) as $arg) {
            if (in_array($arg, ['-h', '--help', 'help'], true)) {
                static::printUsage();
                exit(0);
            }
            if (in_array($arg, ['-v', '--version', 'version'], true)) {
                echo 'think-webworker (Workerman ' . \ThinkWebworker\Bridge\Runtime\Worker::VERSION . ')' . PHP_EOL;
                exit(0);
            }
        }

        // 解析命令行
        $parsed = static::parseArgv($argv);
        $cliOptions = $parsed['options'];

        // 当前命令(缺省 start)
        $command = 'start';
        foreach ($parsed['passthrough'] as $arg) {
            if (in_array($arg, static::$commands, true)) {
                $command = $arg;
                break;
            }
        }

        // 解析配置(多应用)
        try {
            $config = Config::load($cliOptions, $parsed['app_dirs']);
        } catch (\Throwable $e) {
            static::fail($e->getMessage());
        }
        $globals = $config['globals'];
        $apps = $config['apps'];

        // 弃用告警开关: 默认关闭, 屏蔽第三方库在新 PHP 上的 DEPRECATED 刷屏
        if (empty($globals['show_deprecations'])) {
            error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
        }

        // 无任何应用目录: 仅在 start 时自动生成模板; 其它命令提示缺少配置
        if (empty($apps)) {
            if ($command === 'start') {
                static::writeTemplate();
            }
            static::fail('未配置任何应用目录。请在 webworker.env 中设置 APP1_DIR, 或使用 --app-dir=/path 指定 ThinkPHP 项目根目录。');
        }

        // 校验每个目标项目目录并识别框架版本(不在此处加载目标的 vendor/autoload.php)
        // 注: 不同项目可能依赖不同版本的 think\* 类, 若在主进程统一加载会发生类冲突。
        //     因此各项目的 autoload 延迟到各自 fork 出的 worker 进程(onWorkerStart)中加载,
        //     每个 worker 进程只承载一个项目, 互不影响。
        foreach ($apps as &$app) {
            $app['dir'] = static::resolveAppDir($app['dir']);
            $app['think_version'] = static::detectThinkVersion($app['dir']);
            static::checkThinkVersion($app['think_version'], $app['dir']);
        }
        unset($app);

        // 规范化 argv 交给运行时 (命令 / -d / -g)
        $workermanArgv = static::normalizeArgv($argv[0], $parsed['passthrough'], !empty($globals['daemonize']));

        // 设置运行时全局参数
        static::configureRuntime($globals, $apps);

        // 为每个应用创建一个 Worker
        $servers = [];
        foreach ($apps as $app) {
            $servers[] = new Webworker($app);
        }

        // 启动(所有 Worker 共享同一 master 进程)
        $GLOBALS['argv'] = $workermanArgv;
        $GLOBALS['argc'] = count($workermanArgv);
        Worker::runAll();
    }

    /**
     * 打印用法
     * @return void
     */
    protected static function printUsage(): void
    {
        $version = \ThinkWebworker\Bridge\Runtime\Worker::VERSION;
        echo <<<USAGE
think-webworker (Workerman {$version})

用法:
  think-webworker <command> [options]

命令:
  start         启动服务(默认命令)
  stop          停止服务
  restart       重启服务
  reload        平滑重载代码
  status        查看运行状态(含 current qps)
  connections   查看连接

常用选项:
  --app-dir=PATH[:PORT]   项目目录(可重复, 支持多目录)
  --config=FILE           指定配置文件(webworker.env / webworker.php)
  --host/--port           监听地址/端口
  --name                  主进程名(决定 pid/log 文件名)
  --count                 每个应用的 worker 进程数
  --static                开启静态文件支持
  --daemon, -d            守护进程模式
  --event-loop=DRIVER     auto|select|event|ev|swoole|swow|fiber
  --profile               开启每请求 CPU 剖析
  --profile-every=N       每 N 个请求采样一次
  --reuse-port            启用 SO_REUSEPORT
  --request-limit=N       每进程处理 N 请求后重启
  --db-heart-interval=N   数据库连接心跳(秒)
  --runtime-base=PATH     pid/log/status 文件基准目录
  -h, --help              显示本帮助
  -v, --version           显示版本

示例:
  think-webworker start -d --app-dir=/www/site --count=8
  think-webworker stop --app-dir=/www/site --name=site1
  think-webworker status --app-dir=/www/site

USAGE;
    }

    /**
     * 生成默认配置模板并退出
     * @return void
     */
    protected static function writeTemplate(): void
    {
        $cwd = getcwd() ?: '.';
        $file = $cwd . DIRECTORY_SEPARATOR . 'webworker.env';
        if (!is_file($file)) {
            @file_put_contents($file, Config::template());
        }
        $msg = "未检测到配置, 已生成配置模板: $file\n请编辑其中的 APP1_DIR 等项目路径后重新启动。\n";
        if (PHP_SAPI === 'cli' && defined('STDERR')) {
            fwrite(STDOUT, $msg);
        } else {
            echo $msg;
        }
        exit(0);
    }

    /**
     * 校验应用目录
     * @param string $dir
     * @return string
     */
    protected static function resolveAppDir(string $dir): string
    {
        $real = realpath($dir);
        if ($real === false || !is_dir($real)) {
            static::fail('应用目录不存在: ' . $dir);
        }
        return rtrim($real, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    }

    /**
     * 注册内置类加载器
     * @return void
     */
    protected static function registerAutoloader(): void
    {
        $base = dirname(__DIR__);

        // 框架内置运行时与桥接类统一自动加载 (ThinkWebworker\Bridge\*)
        // 内置运行时命名空间: ThinkWebworker\Bridge\Runtime\*  (原 Workerman 已合并进来)
        spl_autoload_register(function (string $class) use ($base): void {
            $prefix = 'ThinkWebworker\\Bridge\\';
            if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
                return;
            }
            $relative = substr($class, strlen($prefix));
            $file = $base . '/src/' . str_replace('\\', '/', $relative) . '.php';
            if (is_file($file)) {
                require $file;
            }
        });
    }

    /**
     * 解析命令行
     * @param array $argv
     * @return array
     */
    protected static function parseArgv(array $argv): array
    {
        $options = [];
        $passthrough = [];
        $appDirs = [];

        $valueKeys = [
            'config' => 'config',
            'host' => 'host',
            'port' => 'port',
            'count' => 'count',
            'name' => 'master_name',
            'request-limit' => 'request_limit',
            'max-package-size' => 'max_package_size',
            'db-heart-interval' => 'db_heart_interval',
            'stdout-file' => 'stdout_file',
            'pid-file' => 'pid_file',
            'log-file' => 'log_file',
            'runtime-base' => 'runtime_base',
            'profile-every' => 'profile_every',
            'event-loop' => 'event_loop',
        ];
        $flagKeys = [
            'static' => 'static_support',
            'daemon' => 'daemonize',
            'profile' => 'profile',
            'reuse-port' => 'reuse_port',
        ];
        $intKeys = ['port', 'count', 'request_limit', 'max_package_size', 'db_heart_interval', 'profile_every'];

        $count = count($argv);
        for ($i = 1; $i < $count; $i++) {
            $arg = $argv[$i];

            if (in_array($arg, static::$commands, true) || $arg === '-d' || $arg === '-g') {
                $passthrough[] = $arg;
                continue;
            }

            if (strncmp($arg, '--', 2) !== 0) {
                $passthrough[] = $arg;
                continue;
            }

            $name = substr($arg, 2);
            $value = null;
            $eq = strpos($name, '=');
            if ($eq !== false) {
                $value = substr($name, $eq + 1);
                $name = substr($name, 0, $eq);
            }

            // 多应用: --app-dir 可重复, 支持 --app-dir=/path 或 --app-dir=/path:port
            if ($name === 'app-dir') {
                if ($value === null && $i + 1 < $count && strncmp($argv[$i + 1], '-', 1) !== 0) {
                    $value = $argv[++$i];
                }
                $value = (string) $value;
                // 支持 dir:port 形式
                $port = null;
                if (preg_match('#^(.+):(\d+)$#', $value, $m) && strpos($m[1], '/') !== false) {
                    $value = $m[1];
                    $port = (int) $m[2];
                }
                $appDirs[] = $port === null ? ['dir' => $value] : ['dir' => $value, 'port' => $port];
                continue;
            }

            if (isset($valueKeys[$name])) {
                $key = $valueKeys[$name];
                if ($value === null && $i + 1 < $count && strncmp($argv[$i + 1], '-', 1) !== 0) {
                    $value = $argv[++$i];
                }
                $options[$key] = in_array($key, $intKeys, true) ? (int) $value : (string) $value;
                continue;
            }

            if (isset($flagKeys[$name])) {
                $options[$flagKeys[$name]] = true;
                continue;
            }

            $passthrough[] = $arg;
        }

        return [
            'options' => $options,
            'passthrough' => $passthrough,
            'app_dirs' => $appDirs,
        ];
    }

    /**
     * 识别 ThinkPHP 版本
     * @param string $appDir
     * @return string
     */
    protected static function detectThinkVersion(string $appDir): string
    {
        if (class_exists(\Composer\InstalledVersions::class)) {
            try {
                if (\Composer\InstalledVersions::isInstalled('topthink/framework')) {
                    $pretty = \Composer\InstalledVersions::getPrettyVersion('topthink/framework');
                    if ($pretty) {
                        return ltrim($pretty, 'vV');
                    }
                }
            } catch (\Throwable $e) {
            }
        }
        // 兜底 1: vendor/composer/installed.json
        $installedJson = $appDir . 'vendor' . DIRECTORY_SEPARATOR . 'composer' . DIRECTORY_SEPARATOR . 'installed.json';
        if (is_file($installedJson)) {
            $data = json_decode((string) file_get_contents($installedJson), true);
            $packages = $data['packages'] ?? $data;
            foreach ((array) $packages as $package) {
                if (($package['name'] ?? '') === 'topthink/framework') {
                    return ltrim((string) ($package['version'] ?? ''), 'vV');
                }
            }
        }

        // 兜底 2: composer.lock
        $lockFile = $appDir . 'composer.lock';
        if (is_file($lockFile)) {
            $data = json_decode((string) file_get_contents($lockFile), true);
            $packages = array_merge($data['packages'] ?? [], $data['packages-dev'] ?? []);
            foreach ($packages as $package) {
                if (($package['name'] ?? '') === 'topthink/framework') {
                    return ltrim((string) ($package['version'] ?? ''), 'vV');
                }
            }
        }
        return '';
    }

    /**
     * 校验框架版本
     * @param string $version
     * @param string $appDir
     * @return void
     */
    protected static function checkThinkVersion(string $version, string $appDir): void
    {
        if ($version === '' || !preg_match('/^(\d+)\.(\d+)/', $version, $m)) {
            static::warn('无法识别 ThinkPHP 版本(' . $appDir . '), 继续尝试启动(假定 6.1+ 或 8.x)。');
            return;
        }
        $major = (int) $m[1];
        $minor = (int) $m[2];
        if ($major === 8 || ($major === 6 && $minor >= 1)) {
            return;
        }
        static::warn('ThinkPHP 版本 ' . $version . '(' . $appDir . ') 非 6.1+/8.x, 可能存在兼容性问题。');
    }

    /**
     * 规范化 argv 供运行时使用
     * @param string $bin
     * @param array  $passthrough
     * @param bool   $daemon
     * @return array
     */
    protected static function normalizeArgv(string $bin, array $passthrough, bool $daemon): array
    {
        $hasCommand = false;
        foreach ($passthrough as $arg) {
            if (in_array($arg, static::$commands, true)) {
                $hasCommand = true;
                break;
            }
        }
        if ($daemon && !in_array('-d', $passthrough, true)) {
            $passthrough[] = '-d';
        }
        if (!$hasCommand) {
            array_unshift($passthrough, 'start');
        }
        return array_merge([$bin], $passthrough);
    }

    /**
     * 设置运行时参数
     * @param array $globals
     * @param array $apps
     * @return void
     */
    protected static function configureRuntime(array $globals, array $apps): void
    {
        // 时区: start time / 日志时间需要与业务一致。
        // 优先级: 配置项 timezone > 环境变量 TZ/APP_TIMEZONE > 目标项目 config/app.php 的 default_timezone > Asia/Shanghai
        static::configureTimezone($globals, $apps);

        // 运行时基准目录: 默认在第一个应用的 runtime/webworker
        $baseDir = $globals['runtime_base'] ?? '';
        if ($baseDir === '') {
            $baseDir = $apps[0]['dir'] . 'runtime' . DIRECTORY_SEPARATOR . 'webworker' . DIRECTORY_SEPARATOR;
        }
        if (!is_dir($baseDir)) {
            @mkdir($baseDir, 0755, true);
        }

        // pid / log / stdout
        $pidFile = $globals['pid_file'] ?: $baseDir . $globals['master_name'] . '.pid';
        $logFile = $globals['log_file'] ?: $baseDir . $globals['master_name'] . '.log';
        $stdoutFile = $globals['stdout_file'] ?: $baseDir . $globals['master_name'] . '.stdout.log';
        foreach ([$pidFile, $logFile, $stdoutFile] as $f) {
            $d = dirname($f);
            if (!is_dir($d)) {
                @mkdir($d, 0755, true);
            }
        }
        Worker::$pidFile = $pidFile;
        Worker::$logFile = $logFile;
        Worker::$stdoutFile = $stdoutFile;

        // status/connections 统计数据文件: 必须落在可写目录。
        // 默认值在 __DIR__ 内, 打包成 phar 后为只读, 会导致 status/connections 无输出。
        // 这里统一放到可写的 runtime 目录(与 master pid 文件名一致, 保证 start/status 指向同一文件)。
        Worker::$statusFile = $baseDir . $globals['master_name'] . '.status';

        if (!empty($globals['daemonize'])) {
            Worker::$daemonize = true;
        }

        // 主进程 reload 时清理 opcache
        Worker::$onMasterReload = function () {
            if (function_exists('opcache_get_status')) {
                $status = opcache_get_status();
                if (!empty($status['scripts'])) {
                    foreach (array_keys($status['scripts']) as $file) {
                        @opcache_invalidate($file, true);
                    }
                }
            }
        };

        TcpConnection::$defaultMaxPackageSize = (int) $globals['max_package_size'];

        // 事件循环驱动选择
        static::configureEventLoop((string) ($globals['event_loop'] ?? 'auto'));
    }

    /**
     * 设置运行时默认时区(master 进程写 start time / 日志时使用)
     * @access protected
     * @param array $globals
     * @param array $apps
     * @return void
     */
    protected static function configureTimezone(array $globals, array $apps): void
    {
        $tz = (string) ($globals['timezone'] ?? '');
        if ($tz === '') {
            $tz = (string) (getenv('APP_TIMEZONE') ?: getenv('TZ') ?: '');
        }
        if ($tz === '') {
            // 读取目标项目 config/app.php 的 default_timezone
            $firstApp = $apps[0]['dir'] ?? '';
            if ($firstApp !== '') {
                $appConfig = $firstApp . 'config' . DIRECTORY_SEPARATOR . 'app.php';
                if (is_file($appConfig)) {
                    try {
                        $cfg = include $appConfig;
                        if (is_array($cfg) && !empty($cfg['default_timezone'])) {
                            $tz = (string) $cfg['default_timezone'];
                        }
                    } catch (\Throwable $e) {
                        // 忽略, 用兜底
                    }
                }
            }
        }
        if ($tz === '') {
            $tz = 'Asia/Shanghai';
        }
        if (in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
            @date_default_timezone_set($tz);
        }
    }

    /**
     * 选择并校验事件循环驱动
     * @access protected
     * @param string $driver auto|select|event|ev|swoole|swow|fiber
     * @return void
     */
    protected static function configureEventLoop(string $driver): void
    {
        $ns = '\\ThinkWebworker\\Bridge\\Runtime\\Events\\';
        // Workerman 5.x 提供的驱动: select / event / ev / swoole / swow / fiber
        // 注: v5 已移除旧版 Libevent 驱动
        $map = [
            'select' => $ns . 'Select',
            'event'  => $ns . 'Event',    // 需 ext-event
            'ev'     => $ns . 'Ev',       // 需 ext-ev
            'swoole' => $ns . 'Swoole',   // 需 ext-swoole
            'swow'   => $ns . 'Swow',     // 需 ext-swow
            'fiber'  => $ns . 'Fiber',    // 需 revolt/event-loop
        ];

        $driver = strtolower(trim($driver));
        if ($driver === 'libevent') {
            static::fail('Workerman 5 已移除 libevent 驱动, 请改用 --event-loop=select 或 event。');
        }
        if ($driver === '' || $driver === 'auto') {
            // auto: 依次探测高性能扩展, 都没有则 Select
            foreach (['swoole' => 'swoole', 'event' => 'event', 'ev' => 'ev', 'swow' => 'swow'] as $name => $ext) {
                if (extension_loaded($ext) && class_exists($map[$name])) {
                    $driver = $name;
                    break;
                }
            }
            if ($driver === 'auto' || $driver === '') {
                $driver = 'select';
            }
        }

        if (!isset($map[$driver])) {
            static::fail('未知的事件循环驱动: ' . $driver . ' (可选: auto|select|event|ev|swoole|swow|fiber)');
        }

        // 校验扩展
        $needExt = ['event' => 'event', 'ev' => 'ev', 'swoole' => 'swoole', 'swow' => 'swow'];
        if (isset($needExt[$driver]) && !extension_loaded($needExt[$driver])) {
            static::fail('事件循环驱动 "' . $driver . '" 需要 PHP 扩展 "' . $needExt[$driver] . '", 但当前内嵌 PHP 未包含。'
                . ($driver === 'swoole'
                    ? '请使用含 swoole 扩展的 micro.sfx(PHP8.3 需 Swoole 5.x), 并保持 swoole 版本与 PHP 匹配; 或改用 --event-loop=select。'
                    : '请改用 --event-loop=select 或编译含该扩展的 micro.sfx。'));
        }
        if (!class_exists($map[$driver])) {
            static::fail('事件循环类不存在: ' . $map[$driver]);
        }

        // 指定后才覆盖 Worker 的自动探测
        Worker::$eventLoopClass = $map[$driver];

        // Swoole: 需在主进程 fork 前开启协程调度, 否则阻塞式 IO 会卡住 reactor
        // 版本差异:
        //   Swoole 4.x/5.x: enableCoroutine(bool $enable = true, int $flags = SWOOLE_HOOK_ALL)
        //   Swoole 6.x:    enableCoroutine(int $flags = SWOOLE_HOOK_ALL)   <- 第一个参数是 flags
        if ($driver === 'swoole' && class_exists('\\Swoole\\Runtime') && method_exists('\\Swoole\\Runtime', 'enableCoroutine')) {
            try {
                $flags = \defined('SWOOLE_HOOK_ALL') ? SWOOLE_HOOK_ALL : 0;
                // 排除文件相关 hook: SWOOLE_HOOK_FILE 会接管文件 IO, 导致 phar:// 内的 require
                // 失败(表现为 Class not found)。网络/PDO/curl/sleep 的协程化仍然保留。
                foreach (['SWOOLE_HOOK_FILE', 'SWOOLE_HOOK_STDIO'] as $exclude) {
                    if (\defined($exclude)) {
                        $flags &= ~\constant($exclude);
                    }
                }
                $m = new \ReflectionMethod('\\Swoole\\Runtime', 'enableCoroutine');
                $params = $m->getParameters();
                $firstType = null;
                if (isset($params[0]) && $params[0]->hasType()) {
                    $t = $params[0]->getType();
                    $firstType = $t instanceof \ReflectionNamedType ? $t->getName() : null;
                }
                if ($firstType === 'int') {
                    // Swoole 6.x: 第一个参数即 flags
                    \Swoole\Runtime::enableCoroutine($flags);
                } elseif (count($params) >= 2) {
                    // Swoole 4.x/5.x: (bool, int)
                    \Swoole\Runtime::enableCoroutine(true, $flags);
                } else {
                    \Swoole\Runtime::enableCoroutine();
                }
            } catch (\Throwable $e) {
                static::warn('Swoole 协程开启失败: ' . $e->getMessage());
            }
        }
    }

    /**
     * 输出错误并退出
     * @param string $message
     * @return void
     */
    protected static function fail(string $message): void
    {
        $line = '[think-webworker] ' . $message . PHP_EOL;
        if (PHP_SAPI === 'cli' && defined('STDERR')) {
            fwrite(STDERR, $line);
        } else {
            echo $line;
        }
        exit(1);
    }

    /**
     * 输出警告
     * @param string $message
     * @return void
     */
    protected static function warn(string $message): void
    {
        $line = '[think-webworker] 警告: ' . $message . PHP_EOL;
        if (PHP_SAPI === 'cli' && defined('STDERR')) {
            fwrite(STDERR, $line);
        } else {
            echo $line;
        }
    }
}
