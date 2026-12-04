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
 */
class Config
{
    /**
     * 内置默认配置
     * @return array
     */
    public static function defaults(): array
    {
        return [
            // 进程名称, 方便 status 命令查看统计
            'name' => 'think-webworker',
            // 进程数量
            'count' => 1,
            // 是否以守护进程启动
            'daemonize' => false,
            // 监听地址
            'host' => '0.0.0.0',
            // 监听端口
            'port' => 8989,
            // 静态文件支持
            'static_support' => false,
            // 包大小限制
            'max_package_size' => 10 * 1024 * 1024,
            // 请求一定数量后退出进程重开, 防止内存溢出
            'request_limit' => 10000,
            // 应用入口文件配置
            'app_entrance_files' => [],
            // 数据库连接心跳时间间隔, 单位秒, 0 为不开启
            'db_heart_interval' => 0,
            // 内容输出文件路径(守护进程下 stdout/stderr 重定向目标)
            'stdout_file' => '',
            // pid 文件路径
            'pid_file' => '',
            // 日志文件路径
            'log_file' => '',
        ];
    }

    /**
     * 合并配置
     * 优先级: 内置默认 < 环境变量 < 目标项目 config/webworker.php < 命令行
     * @param string $appDir
     * @param array  $cliOptions
     * @return array
     */
    public static function resolve(string $appDir, array $cliOptions): array
    {
        $options = static::defaults();

        // 环境变量覆盖
        $options = array_merge($options, static::fromEnv());

        // 目标项目 config/webworker.php 覆盖
        $configFile = rtrim($appDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'webworker.php';
        if (is_file($configFile)) {
            $appConfig = include $configFile;
            if (is_array($appConfig)) {
                $options = array_merge($options, $appConfig);
            }
        }

        // 命令行覆盖
        $options = array_merge($options, $cliOptions);

        return $options;
    }

    /**
     * 从环境变量读取配置
     * @return array
     */
    protected static function fromEnv(): array
    {
        $map = [
            'WEBWORKER_NAME' => 'name',
            'WEBWORKER_COUNT' => 'count',
            'WEBWORKER_HOST' => 'host',
            'WEBWORKER_PORT' => 'port',
            'WEBWORKER_STATIC' => 'static_support',
            'WEBWORKER_MAX_PACKAGE_SIZE' => 'max_package_size',
            'WEBWORKER_REQUEST_LIMIT' => 'request_limit',
            'WEBWORKER_DB_HEART_INTERVAL' => 'db_heart_interval',
            'WEBWORKER_STDOUT_FILE' => 'stdout_file',
            'WEBWORKER_PID_FILE' => 'pid_file',
            'WEBWORKER_LOG_FILE' => 'log_file',
        ];
        $intKeys = ['count', 'port', 'max_package_size', 'request_limit', 'db_heart_interval'];
        $boolKeys = ['static_support'];
        $result = [];
        foreach ($map as $env => $key) {
            $value = getenv($env);
            if ($value === false || $value === '') {
                continue;
            }
            if (in_array($key, $intKeys, true)) {
                $result[$key] = (int) $value;
            } elseif (in_array($key, $boolKeys, true)) {
                $result[$key] = in_array(strtolower($value), ['1', 'true', 'on', 'yes'], true);
            } else {
                $result[$key] = $value;
            }
        }
        return $result;
    }
}
