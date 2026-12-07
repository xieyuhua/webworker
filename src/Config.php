<?php
// +----------------------------------------------------------------------
// | ThinkPHP Webworker Micro Runtime
// +----------------------------------------------------------------------
// | Standalone single-binary runtime for ThinkPHP 6.1 / 8
// +----------------------------------------------------------------------
declare (strict_types = 1);

namespace ThinkWebworker\Bridge;

/**
 * 运行时配置
 *
 * 支持三种来源(优先级由低到高):
 *   1. 内置默认
 *   2. 环境变量 WEBWORKER_* / APP*_*
 *   3. 配置文件(webworker.env 或 --config 指定的 php/env 文件)
 *   4. 命令行 --app-dir / --port / ...
 *
 * 支持多目录(多项目): 通过 APP1_*, APP2_* ... 或重复 --app-dir 定义多个应用,
 * 每个应用各自监听自己的 host:port。
 */
class Config
{
    /**
     * 应用可继承/可覆盖的字段
     * @var array
     */
    protected static $appKeys = [
        'dir', 'host', 'port', 'name', 'count', 'static_support',
        'max_package_size', 'request_limit', 'db_heart_interval',
        'app_entrance_files', 'runtime_dir',
        // 调试/剖析项(各应用可单独开启)
        'show_deprecations', 'profile', 'profile_every',
        // 网络层选项
        'reuse_port',
        // 事件循环驱动
        'event_loop',
    ];

    /**
     * 内置默认全局配置
     * @return array
     */
    public static function defaults(): array
    {
        return [
            'master_name' => 'think-webworker',
            'host' => '0.0.0.0',
            'port' => 8989,
            'count' => 1,
            'daemonize' => false,
            'static_support' => false,
            'max_package_size' => 10 * 1024 * 1024,
            'request_limit' => 10000,
            'db_heart_interval' => 0,
            'stdout_file' => '',
            'pid_file' => '',
            'log_file' => '',
            // pid/log/stdout 基准目录, 默认落在第一个应用的 runtime/webworker
            'runtime_base' => '',
            // 是否显示弃用(DEPRECATED)告警。默认关闭, 避免第三方库在新 PHP 上的弃用提示刷屏
            'show_deprecations' => false,
            // 是否记录每请求 CPU 剖析(写入 <name>.cpu.log, 用于判定 CPU 是计算还是框架/IO)
            'profile' => false,
            // 每多少个请求采样一次(默认 1)
            'profile_every' => 1,
            // 是否使用 SO_REUSEPORT(每个 worker 进程独立监听, 由内核分发连接, 一般可提升多核吞吐)
            'reuse_port' => false,
            // 事件循环驱动: auto | select | event | ev | libevent | swoole
            //   auto = 按可用扩展自动选择(优先高性能扩展, 无则 select)
            //   swoole = 使用 Swoole 事件循环(需内嵌 PHP 含 swoole 扩展, 且版本与 PHP 匹配, 如 PHP8.3 用 Swoole 5.x)
            'event_loop' => 'auto',
        ];
    }

    /**
     * 生成默认配置文件模板(webworker.env)
     * @return string
     */
    public static function template(): string
    {
        return <<<'ENV'
# ============================================================
# think-webworker 启动配置(环境变量 / 配置文件二选一均可)
# 直接编辑本文件后启动:  ./think-webworker start
# 也可以用环境变量或命令行覆盖其中任意项
# ============================================================

# ---- 全局默认(可被每个应用单独覆盖) ----
WEBWORKER_MASTER_NAME=think-webworker
WEBWORKER_HOST=0.0.0.0
WEBWORKER_COUNT=1
WEBWORKER_STATIC=false
WEBWORKER_REQUEST_LIMIT=10000
# 单条请求最大字节
WEBWORKER_MAX_PACKAGE_SIZE=10485760

# ---- 应用(一个二进制可托管多个目录/项目) ----
# 只写一个应用时可用 APP_DIR / APP_PORT
# 多个应用使用 APP1_*、APP2_* ... 依次递增

APP1_DIR=/www/site1
APP1_PORT=8001
APP1_NAME=site1
# APP1_COUNT=2
# APP1_STATIC=true

# APP2_DIR=/www/site2
# APP2_PORT=8002
# APP2_NAME=site2

# ---- 多应用(ThinkPHP think-multi-app)无需额外配置, 项目自身支持即可 ----
ENV;
    }

    /**
     * 解析配置
     * @param array  $cliOptions 命令行参数(--app-dir 等)
     * @param array  $cliAppDirs 命令行指定的应用目录列表(重复 --app-dir)
     * @return array ['globals'=>array,'apps'=>array]
     */
    public static function load(array $cliOptions, array $cliAppDirs = []): array
    {
        // 1. 默认
        $globals = static::defaults();
        // 应用来源(优先级: 命令行 > 配置文件 > 环境变量)
        $apps = [];

        // 2. 环境变量
        [$envGlobals, $envApps] = static::fromMap(getenv(), 'env');
        $globals = array_merge($globals, $envGlobals);
        if (!empty($envApps)) {
            $apps = $envApps;
        }

        // 3. 配置文件
        $configData = static::loadConfigFile($cliOptions['config'] ?? '', getenv());
        if ($configData !== null) {
            [$fileGlobals, $fileApps] = $configData;
            $globals = array_merge($globals, $fileGlobals);
            if (!empty($fileApps)) {
                $apps = $fileApps;
            }
        }

        // 4. 命令行全局参数
        $globals = array_merge($globals, array_intersect_key($cliOptions, $globals));

        // 5. 命令行应用目录(最高优先级)
        if (!empty($cliAppDirs)) {
            $apps = [];
            foreach ($cliAppDirs as $item) {
                // $item 为字符串(dir) 或 ['dir'=>..., 'port'=>...]
                $apps[] = is_array($item) ? $item : ['dir' => $item];
            }
        }

        // 6. 规整应用: 合并全局默认, 校验, 分配默认端口/名称
        $apps = static::normalizeApps($apps, $globals);

        return ['globals' => $globals, 'apps' => $apps];
    }

    /**
     * 从键值映射中解析全局配置与应用列表
     * @param array  $map
     * @param string $kind env|file
     * @return array [globals, apps]
     */
    protected static function fromMap(array $map, string $kind): array
    {
        $globals = [];
        // 全局键映射
        $globalMap = [
            'WEBWORKER_MASTER_NAME' => ['master_name', 'string'],
            'WEBWORKER_HOST' => ['host', 'string'],
            'WEBWORKER_PORT' => ['port', 'int'],
            'WEBWORKER_COUNT' => ['count', 'int'],
            'WEBWORKER_STATIC' => ['static_support', 'bool'],
            'WEBWORKER_MAX_PACKAGE_SIZE' => ['max_package_size', 'int'],
            'WEBWORKER_REQUEST_LIMIT' => ['request_limit', 'int'],
            'WEBWORKER_DB_HEART_INTERVAL' => ['db_heart_interval', 'int'],
            'WEBWORKER_STDOUT_FILE' => ['stdout_file', 'string'],
            'WEBWORKER_PID_FILE' => ['pid_file', 'string'],
            'WEBWORKER_LOG_FILE' => ['log_file', 'string'],
            'WEBWORKER_RUNTIME_BASE' => ['runtime_base', 'string'],
            'WEBWORKER_SHOW_DEPRECATIONS' => ['show_deprecations', 'bool'],
            'WEBWORKER_PROFILE' => ['profile', 'bool'],
            'WEBWORKER_PROFILE_EVERY' => ['profile_every', 'int'],
            'WEBWORKER_REUSE_PORT' => ['reuse_port', 'bool'],
            'WEBWORKER_EVENT_LOOP' => ['event_loop', 'string'],
        ];
        foreach ($globalMap as $envKey => [$key, $type]) {
            if (isset($map[$envKey]) && $map[$envKey] !== '') {
                $globals[$key] = static::cast($map[$envKey], $type);
            }
        }

        // 应用键: APP_DIR/APP_PORT... 或 APP1_DIR/APP1_PORT...
        $appFieldMap = [
            'DIR' => ['dir', 'string'],
            'HOST' => ['host', 'string'],
            'PORT' => ['port', 'int'],
            'NAME' => ['name', 'string'],
            'COUNT' => ['count', 'int'],
            'STATIC' => ['static_support', 'bool'],
            'MAX_PACKAGE_SIZE' => ['max_package_size', 'int'],
            'REQUEST_LIMIT' => ['request_limit', 'int'],
            'DB_HEART_INTERVAL' => ['db_heart_interval', 'int'],
        ];

        // 收集所有出现的应用序号(APP, APP1, APP2 ...)
        $indexes = [];
        foreach (array_keys($map) as $k) {
            if (preg_match('/^APP(\d*)_(DIR|HOST|PORT|NAME|COUNT|STATIC|MAX_PACKAGE_SIZE|REQUEST_LIMIT|DB_HEART_INTERVAL)$/', $k, $m)) {
                $idx = $m[1] === '' ? '0' : $m[1];
                $indexes[$idx] = true;
            }
        }
        ksort($indexes);
        $apps = [];
        foreach (array_keys($indexes) as $idx) {
            $prefix = $idx === '0' ? 'APP_' : ('APP' . $idx . '_');
            $app = [];
            foreach ($appFieldMap as $suffix => [$field, $type]) {
                $key = $prefix . $suffix;
                if (isset($map[$key]) && $map[$key] !== '') {
                    $app[$field] = static::cast($map[$key], $type);
                }
            }
            if (!empty($app['dir'])) {
                $apps[] = $app;
            }
        }

        return [$globals, $apps];
    }

    /**
     * 加载配置文件
     * @param string $explicit 显式 --config 路径
     * @param array  $env     环境变量
     * @return array|null [globals, apps]
     */
    protected static function loadConfigFile(string $explicit, array $env): ?array
    {
        $candidates = [];
        if ($explicit !== '') {
            $candidates[] = $explicit;
        } else {
            // 默认查找: 当前工作目录 / 二进制所在目录 下的 webworker.env 或 webworker.php
            $cwd = getcwd() ?: '.';
            $binDir = $env['WW_BIN_DIR'] ?? '';
            if ($binDir === '' && isset($_SERVER['argv'][0])) {
                $realBin = realpath($_SERVER['argv'][0]);
                if ($realBin !== false) {
                    $binDir = dirname($realBin);
                }
            }
            foreach ([$cwd, $binDir] as $base) {
                if ($base === '') {
                    continue;
                }
                $candidates[] = rtrim($base, '/\\') . DIRECTORY_SEPARATOR . 'webworker.env';
                $candidates[] = rtrim($base, '/\\') . DIRECTORY_SEPARATOR . 'webworker.php';
            }
        }

        foreach ($candidates as $file) {
            if (!is_file($file)) {
                continue;
            }
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            if ($ext === 'php') {
                $data = include $file;
                if (!is_array($data)) {
                    continue;
                }
                return static::fromPhpConfig($data);
            }
            // env 文件解析为 map 后复用 fromMap
            $map = static::parseEnvFile($file);
            return static::fromMap($map, 'file');
        }
        return null;
    }

    /**
     * 解析 PHP 配置数组
     * @param array $data
     * @return array [globals, apps]
     */
    protected static function fromPhpConfig(array $data): array
    {
        $globals = [];
        $globalFields = ['master_name', 'host', 'port', 'count', 'static_support', 'max_package_size', 'request_limit', 'db_heart_interval', 'stdout_file', 'pid_file', 'log_file', 'runtime_base', 'show_deprecations', 'profile', 'profile_every', 'reuse_port', 'event_loop'];
        foreach ($globalFields as $f) {
            if (array_key_exists($f, $data)) {
                $globals[$f] = $data[$f];
            }
        }
        $apps = [];
        if (isset($data['apps']) && is_array($data['apps'])) {
            $apps = $data['apps'];
        }
        return [$globals, $apps];
    }

    /**
     * 解析 .env 风格文件
     * @param string $file
     * @return array
     */
    protected static function parseEnvFile(string $file): array
    {
        $map = [];
        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || $line[0] === ';') {
                continue;
            }
            // 去掉行内注释(简单处理)
            $pos = strpos($line, '=');
            if ($pos === false) {
                continue;
            }
            $key = trim(substr($line, 0, $pos));
            $value = trim(substr($line, $pos + 1));
            // 去除引号
            if (strlen($value) >= 2 && (($value[0] === '"' && substr($value, -1) === '"') || ($value[0] === "'" && substr($value, -1) === "'"))) {
                $value = substr($value, 1, -1);
            } else {
                // 未加引号时, 去掉行内注释(空格后的 # 或 ;)
                $value = preg_replace('/\s+[#;].*$/', '', $value);
                $value = trim($value);
            }
            $map[$key] = $value;
        }
        return $map;
    }

    /**
     * 规整应用列表
     * @param array $apps
     * @param array $globals
     * @return array
     */
    protected static function normalizeApps(array $apps, array $globals): array
    {
        $result = [];
        $basePort = (int) ($globals['port'] ?? 8989);
        $i = 0;
        foreach ($apps as $app) {
            if (!is_array($app)) {
                $app = ['dir' => $app];
            }
            if (empty($app['dir'])) {
                continue;
            }
            $norm = [];
            // 应用继承全局
            foreach (static::$appKeys as $k) {
                if ($k === 'runtime_dir' || $k === 'app_entrance_files') {
                    $norm[$k] = $app[$k] ?? ($k === 'app_entrance_files' ? [] : '');
                    continue;
                }
                // 第一个应用继承全局端口; 其余应用若未显式指定端口, 则自增分配以避免冲突
                if ($k === 'port' && !array_key_exists('port', $app) && $i > 0) {
                    $norm[$k] = null;
                    continue;
                }
                $norm[$k] = $app[$k] ?? ($globals[$k] ?? null);
            }
            // 端口缺省则自增分配
            if (empty($norm['port'])) {
                $norm['port'] = $basePort + $i;
            }
            // 名称缺省用目录名
            if (empty($norm['name'])) {
                $norm['name'] = basename(rtrim((string) $norm['dir'], '/\\')) ?: ('app' . ($i + 1));
            }
            $norm['port'] = (int) $norm['port'];
            $norm['count'] = max(1, (int) $norm['count']);
            $norm['request_limit'] = (int) $norm['request_limit'];
            $norm['max_package_size'] = (int) $norm['max_package_size'];
            $norm['db_heart_interval'] = (int) $norm['db_heart_interval'];
            $norm['static_support'] = (bool) $norm['static_support'];
            $norm['show_deprecations'] = (bool) ($norm['show_deprecations'] ?? false);
            $norm['profile'] = (bool) ($norm['profile'] ?? false);
            $norm['profile_every'] = max(1, (int) ($norm['profile_every'] ?? 1));
            $norm['reuse_port'] = (bool) ($norm['reuse_port'] ?? false);
            $norm['event_loop'] = (string) ($norm['event_loop'] ?? 'auto');
            // 运行时基准目录(用于剖析/status 日志落盘)
            $norm['runtime_base'] = $globals['runtime_base'] ?? '';
            if (!is_array($norm['app_entrance_files'])) {
                $norm['app_entrance_files'] = [];
            }
            $result[] = $norm;
            $i++;
        }

        // 检测端口冲突(多个应用监听同一 host:port 会启动失败)
        $seen = [];
        foreach ($result as $app) {
            $key = $app['host'] . ':' . $app['port'];
            if (isset($seen[$key])) {
                throw new \RuntimeException(
                    '应用端口冲突: ' . $key . ' 被 [' . $seen[$key] . '] 与 [' . $app['name'] . '] 同时占用, 请为每个应用分配不同端口。'
                );
            }
            $seen[$key] = $app['name'];
        }

        return $result;
    }

    /**
     * 类型转换
     * @param mixed  $value
     * @param string $type
     * @return mixed
     */
    protected static function cast($value, string $type)
    {
        switch ($type) {
            case 'int':
                return (int) $value;
            case 'bool':
                return is_bool($value) ? $value : in_array(strtolower((string) $value), ['1', 'true', 'on', 'yes'], true);
            default:
                return (string) $value;
        }
    }
}
