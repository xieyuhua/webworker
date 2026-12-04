<?php
// +----------------------------------------------------------------------
// | ThinkPHP Webworker Micro Runtime
// +----------------------------------------------------------------------
// | Standalone single-binary runtime for ThinkPHP 6.1 / 8
// +----------------------------------------------------------------------
declare (strict_types = 1);

namespace ThinkWebworker\Bridge;

use ThinkWebworker\Bridge\Server\Webworker;
use Workerman\Connection\TcpConnection;
use Workerman\Worker;

/**
 * 二进制启动器
 *
 * 职责:
 *  1. 注册内置类加载器(桥接类 + Workerman)
 *  2. 解析命令行, 定位 --app-dir 指定的外部 ThinkPHP 项目
 *  3. 加载目标项目自己的 vendor/autoload.php (不修改目标项目)
 *  4. 识别 ThinkPHP 版本(6.1 / 8)
 *  5. 合并配置并启动 Workerman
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

        // 解析命令行
        $parsed = static::parseArgv($argv);
        $cliOptions = $parsed['options'];
        $passthrough = $parsed['passthrough'];

        // 定位目标应用目录
        $appDir = $cliOptions['app_dir'] ?? (getenv('WEBWORKER_APP_DIR') ?: '');
        unset($cliOptions['app_dir']);
        if ($appDir === '') {
            static::fail('缺少应用目录, 请使用 --app-dir=/path 或环境变量 WEBWORKER_APP_DIR 指定 ThinkPHP 项目根目录。');
        }
        $appDir = realpath($appDir);
        if ($appDir === false || !is_dir($appDir)) {
            static::fail('应用目录不存在: ' . ($parsed['app_dir_raw'] ?? $appDir));
        }
        $appDir = rtrim($appDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        // 加载目标项目自身的类加载器(不修改目标项目任何文件)
        $autoloadFile = $appDir . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
        if (!is_file($autoloadFile)) {
            static::fail('未在项目中发现 vendor/autoload.php, 请先在该项目根目录执行 composer install: ' . $autoloadFile);
        }
        require $autoloadFile;

        // 性能: 目标项目位于 phar 之外, 不会从 phar 读取其文件, 无需额外配置

        if (!class_exists(\think\App::class)) {
            static::fail('目标项目未安装 topthink/framework, 无法作为 ThinkPHP 项目启动。');
        }

        // 识别框架版本
        $version = static::detectThinkVersion($appDir);
        static::checkThinkVersion($version);

        // 解析配置
        $options = Config::resolve($appDir, $cliOptions);

        // 准备运行时目录
        $runtimeDir = $appDir . 'runtime' . DIRECTORY_SEPARATOR . 'webworker' . DIRECTORY_SEPARATOR;
        if (!is_dir($runtimeDir)) {
            @mkdir($runtimeDir, 0755, true);
        }

        // 规范化 argv 交给 Workerman (Workerman 会自行扫描 start/stop/-d 等标记)
        $argv = static::normalizeArgv($argv[0], $passthrough, $options);

        // 设置 Workerman 运行参数
        static::configureWorkerman($options, $runtimeDir);

        // 启动
        $server = new Webworker($options, $appDir, $version);
        $server->start($argv);
    }

    /**
     * 注册内置类加载器
     * @return void
     */
    protected static function registerAutoloader(): void
    {
        // micro 根目录(在 phar 内时同样有效)
        $base = dirname(__DIR__);
        // Workerman 源码直接内置在框架内: src/Workerman
        $workermanDir = $base . '/src/Workerman';

        // Workerman 官方自动加载器
        if (is_file($workermanDir . '/Autoloader.php')) {
            require_once $workermanDir . '/Autoloader.php';
            \Workerman\Autoloader::setRootPath($workermanDir);
        }

        // 桥接类自动加载 (ThinkWebworker\Bridge\*)
        spl_autoload_register(function (string $class) use ($base): void {
            $prefix = 'ThinkWebworker\\Bridge\\';
            if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
                return;
            }
            $relative = substr($class, strlen($prefix));
            // 注意: phar 内需用正斜杠统一路径
            $file = $base . '/src/' . str_replace('\\', '/', $relative) . '.php';
            if (is_file($file)) {
                require $file;
            }
        });
    }

    /**
     * 解析命令行
     * @param array $argv
     * @return array ['options' => array, 'passthrough' => array, 'app_dir_raw' => string]
     */
    protected static function parseArgv(array $argv): array
    {
        $options = [];
        $passthrough = [];
        $appDirRaw = '';

        // 支持 --key=value 与 --key value 两种写法
        $valueKeys = [
            'app-dir' => 'app_dir',
            'host' => 'host',
            'port' => 'port',
            'name' => 'name',
            'count' => 'count',
            'request-limit' => 'request_limit',
            'max-package-size' => 'max_package_size',
            'db-heart-interval' => 'db_heart_interval',
            'stdout-file' => 'stdout_file',
            'pid-file' => 'pid_file',
            'log-file' => 'log_file',
        ];
        $flagKeys = [
            'static' => 'static_support',
            'daemon' => 'daemonize',
        ];

        $count = count($argv);
        for ($i = 1; $i < $count; $i++) {
            $arg = $argv[$i];

            // 命令与 Workerman 原生参数直接透传
            if (in_array($arg, static::$commands, true) || $arg === '-d' || $arg === '-g') {
                $passthrough[] = $arg;
                continue;
            }

            if (strncmp($arg, '--', 2) === 0) {
                $name = substr($arg, 2);
                $value = null;
                $eq = strpos($name, '=');
                if ($eq !== false) {
                    $value = substr($name, $eq + 1);
                    $name = substr($name, 0, $eq);
                }

                if (isset($valueKeys[$name])) {
                    $key = $valueKeys[$name];
                    if ($value === null && $i + 1 < $count && strncmp($argv[$i + 1], '-', 1) !== 0) {
                        $value = $argv[++$i];
                    }
                    if ($key === 'app_dir') {
                        $appDirRaw = (string) $value;
                        $options[$key] = (string) $value;
                    } elseif (in_array($key, ['port', 'count', 'request_limit', 'max_package_size', 'db_heart_interval'], true)) {
                        $options[$key] = (int) $value;
                    } else {
                        $options[$key] = (string) $value;
                    }
                    continue;
                }

                if (isset($flagKeys[$name])) {
                    $options[$flagKeys[$name]] = true;
                    continue;
                }

                // 未知长选项: 忽略但透传, 交给 Workerman / 业务
                $passthrough[] = $arg;
                continue;
            }

            // 其它(位置参数)透传
            $passthrough[] = $arg;
        }

        return [
            'options' => $options,
            'passthrough' => $passthrough,
            'app_dir_raw' => $appDirRaw,
        ];
    }

    /**
     * 识别 ThinkPHP 版本
     * @param string $appDir
     * @return string 形如 8.1.2 / 6.1.3, 识别失败返回空字符串
     */
    protected static function detectThinkVersion(string $appDir): string
    {
        // 优先读取 Composer 运行时信息
        if (class_exists(\Composer\InstalledVersions::class)) {
            try {
                if (\Composer\InstalledVersions::isInstalled('topthink/framework')) {
                    $pretty = \Composer\InstalledVersions::getPrettyVersion('topthink/framework');
                    if ($pretty) {
                        return ltrim($pretty, 'vV');
                    }
                }
            } catch (\Throwable $e) {
                // 忽略, 走兜底
            }
        }

        // 兜底: 解析 composer.lock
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
     * @return void
     */
    protected static function checkThinkVersion(string $version): void
    {
        if ($version === '') {
            static::warn('无法识别 ThinkPHP 版本, 继续尝试启动(假定 6.1+ 或 8.x)。');
            return;
        }
        if (!preg_match('/^(\d+)\.(\d+)/', $version, $m)) {
            return;
        }
        $major = (int) $m[1];
        $minor = (int) $m[2];
        if ($major === 8) {
            return;
        }
        if ($major === 6 && $minor >= 1) {
            return;
        }
        static::warn('当前 ThinkPHP 版本为 ' . $version . ', 桥接层针对 6.1+ 与 8.x 设计, 可能存在兼容性问题。');
    }

    /**
     * 规范化 argv 供 Workerman 使用
     * @param string $bin 二进制路径
     * @param array  $passthrough 透传参数
     * @param array  $options 配置
     * @return array
     */
    protected static function normalizeArgv(string $bin, array $passthrough, array $options): array
    {
        // 确保存在命令, 缺省 start
        $hasCommand = false;
        foreach ($passthrough as $arg) {
            if (in_array($arg, static::$commands, true)) {
                $hasCommand = true;
                break;
            }
        }

        // 配置项 daemonize 或 --daemon 需要 -d
        $daemon = !empty($options['daemonize']);
        if ($daemon && !in_array('-d', $passthrough, true)) {
            $passthrough[] = '-d';
        }

        if (!$hasCommand) {
            array_unshift($passthrough, 'start');
        }

        return array_merge([$bin], $passthrough);
    }

    /**
     * 设置 Workerman 运行参数
     * @param array  $options
     * @param string $runtimeDir
     * @return void
     */
    protected static function configureWorkerman(array $options, string $runtimeDir): void
    {
        // pid 文件
        $pidFile = $options['pid_file'] ?: $runtimeDir . $options['name'] . '.pid';
        $pidDir = dirname($pidFile);
        if (!is_dir($pidDir)) {
            @mkdir($pidDir, 0755, true);
        }
        Worker::$pidFile = $pidFile;

        // 日志文件
        $logFile = $options['log_file'] ?: $runtimeDir . $options['name'] . '.log';
        $logDir = dirname($logFile);
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }
        Worker::$logFile = $logFile;

        // 守护进程内容输出文件
        $stdoutFile = $options['stdout_file'] ?: $runtimeDir . $options['name'] . '.stdout.log';
        $stdoutDir = dirname($stdoutFile);
        if (!is_dir($stdoutDir)) {
            @mkdir($stdoutDir, 0755, true);
        }
        Worker::$stdoutFile = $stdoutFile;

        // 守护进程
        if (!empty($options['daemonize'])) {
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

        // 包大小限制
        TcpConnection::$defaultMaxPackageSize = (int) $options['max_package_size'];
    }

    /**
     * 输出错误并退出
     * @param string $message
     * @return void
     */
    protected static function fail(string $message): void
    {
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, '[think-webworker] ' . $message . PHP_EOL);
        } else {
            echo '[think-webworker] ' . $message . PHP_EOL;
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
