<?php
// +----------------------------------------------------------------------
// | ThinkPHP Webworker Micro Runtime — build script
// +----------------------------------------------------------------------
// | 将 src + vendor/workerman 打包为 app.phar,
// | 再与 micro.sfx 拼接为单文件二进制 dist/think-webworker
// |
// | 用法: php bin/build.php
// | 说明: 可在任意平台运行(PHP>=8.0), 产物为 Linux x86_64 可执行文件。
// +----------------------------------------------------------------------
declare (strict_types = 1);

// phar 默认只读, 需要以 -d phar.readonly=0 重新执行
if (ini_get('phar.readonly') && getenv('WW_BUILD_REEXEC') !== '1') {
    $binary = PHP_BINARY;
    if ($binary === '') {
        fwrite(STDERR, "phar.readonly=1 且无法重新执行, 请使用: php -d phar.readonly=0 bin/build.php\n");
        exit(1);
    }
    $cmd                    = escapeshellarg($binary) . ' -d phar.readonly=0 ' . escapeshellarg(__FILE__);
    $env                    = getenv();
    $env['WW_BUILD_REEXEC'] = '1';
    $proc                   = proc_open($cmd, [STDIN, STDOUT, STDERR], $pipes, null, $env);
    exit(is_resource($proc) ? proc_close($proc) : 1);
}

$root     = dirname(__DIR__); // 仓库根目录
$srcDir   = $root . DIRECTORY_SEPARATOR . 'src';
$buildDir = $root . DIRECTORY_SEPARATOR . 'build';
$distDir  = $root . DIRECTORY_SEPARATOR . 'dist';
$sfxFile  = $buildDir . DIRECTORY_SEPARATOR . 'micro.sfx';
$pharFile = $distDir . DIRECTORY_SEPARATOR . 'app.phar';
$binFile  = $distDir . DIRECTORY_SEPARATOR . 'think-webworker';

// micro.sfx 下载地址(PHP 8.3.32, Linux x86_64, 自带 pcntl/posix/sockets/PDO/redis 等)
// 需要 opcache / swoole 等额外扩展时, 用 bin/build-opcache.sh 或 bin/build-swoole.sh 自编
const SFX_URL = 'https://dl.static-php.dev/static-php-cli/common/php-8.3.32-micro-linux-x86_64.tar.gz';

function ensureDir(string $dir): void
{
    if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
        fwrite(STDERR, "无法创建目录: $dir\n");
        exit(1);
    }
}

function info(string $msg): void
{
    fwrite(STDOUT, "[build] $msg\n");
}

function fail(string $msg): void
{
    fwrite(STDERR, "[build] 错误: $msg\n");
    exit(1);
}

ensureDir($buildDir);
ensureDir($distDir);

// 1. 准备 micro.sfx
if (! is_file($sfxFile) || filesize($sfxFile) < 1000000) {
    info('未发现 micro.sfx, 开始下载 ' . SFX_URL);
    $tmpTar = $buildDir . DIRECTORY_SEPARATOR . 'micro.sfx.tar.gz';
    if (! download(SFX_URL, $tmpTar)) {
        fail('micro.sfx 下载失败, 请手动下载后放入 ' . $sfxFile);
    }
    // 从 tar.gz 中提取 micro.sfx
    try {
        $phar = new PharData($tmpTar);
        if (! isset($phar['micro.sfx'])) {
            // 某些包内为嵌套目录, 递归查找
            $found = null;
            $it    = new RecursiveIteratorIterator($phar);
            foreach ($it as $file) {
                if (basename($file->getPathname()) === 'micro.sfx') {
                    $found = $file->getPathname();
                    break;
                }
            }
            if ($found === null) {
                fail('压缩包中未找到 micro.sfx');
            }
            $phar->extractTo($buildDir, str_replace($phar->getPath() . DIRECTORY_SEPARATOR, '', $found), true);
            $extracted = $buildDir . DIRECTORY_SEPARATOR . str_replace($phar->getPath() . DIRECTORY_SEPARATOR, '', $found);
        } else {
            $phar->extractTo($buildDir, 'micro.sfx', true);
            $extracted = $buildDir . DIRECTORY_SEPARATOR . 'micro.sfx';
        }
        @unlink($tmpTar);
    } catch (Throwable $e) {
        fail('micro.sfx 解压失败: ' . $e->getMessage());
    }
    if (! is_file($sfxFile)) {
        // extractTo 可能落在不同位置, 兜底复制
        if (isset($extracted) && is_file($extracted)) {
            @copy($extracted, $sfxFile);
        }
    }
    if (! is_file($sfxFile)) {
        fail('micro.sfx 提取失败');
    }
    info('micro.sfx 就绪: ' . number_format(filesize($sfxFile) / 1048576, 2) . ' MB');
} else {
    info('复用已存在的 micro.sfx');
}

// 2. 构建 phar
if (! is_dir($srcDir)) {
    fail('未找到 src 目录: ' . $srcDir);
}
if (! is_dir($srcDir . DIRECTORY_SEPARATOR . 'Runtime')) {
    fail('未找到内置运行时(src/Runtime)');
}
if (is_file($pharFile)) {
    @unlink($pharFile);
}

$phar = new Phar($pharFile, 0, 'think-webworker.phar');
$phar->startBuffering();

$files = [];
collectFiles($srcDir, 'src', $files);

foreach ($files as $local => $absolute) {
    $phar->addFile($absolute, $local);
}

// phar 引导桩
$stub = <<<'PHP'
<?php
Phar::mapPhar('think-webworker.phar');
require 'phar://think-webworker.phar/src/Bootstrap.php';
ThinkWebworker\Bridge\Bootstrap::run($argv ?? (isset($_SERVER['argv']) ? $_SERVER['argv'] : []));
__HALT_COMPILER();
PHP;
$phar->setStub($stub);
$phar->stopBuffering();

// 注意: 不要对 phar 做逐文件 GZ 压缩。
// 运行时使用多进程 fork, 压缩 phar 的 zlib 解压状态在 fork 后不共享,
// 并发读取会触发 "crc32 mismatch / internal corruption of phar"。
info('app.phar 构建完成: ' . number_format(filesize($pharFile) / 1048576, 2) . ' MB, 文件数 ' . count($files));
unset($phar);

// 3. 拼接 micro.sfx + app.phar
$out = fopen($binFile, 'wb');
if (! $out) {
    fail('无法写入输出文件: ' . $binFile);
}
$in1 = fopen($sfxFile, 'rb');
stream_copy_to_stream($in1, $out);
fclose($in1);
$in2 = fopen($pharFile, 'rb');
stream_copy_to_stream($in2, $out);
fclose($in2);
fclose($out);

@chmod($binFile, 0755);

info('单文件二进制生成完成: ' . $binFile);
info('大小: ' . number_format(filesize($binFile) / 1048576, 2) . ' MB');
info('用法示例: ' . basename($binFile) . ' start --app-dir=/www/your-thinkphp-project --port=8989');

exit(0);

/**
 * 递归收集文件
 * @param string $dir
 * @param string $prefix
 * @param array  $files
 * @return void
 */
function collectFiles(string $dir, string $prefix, array &$files): void
{
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $file) {
        if (! $file->isFile()) {
            continue;
        }
        $absolute = $file->getPathname();
        // 跳过 .git 等
        if (strpos($absolute, DIRECTORY_SEPARATOR . '.git' . DIRECTORY_SEPARATOR) !== false) {
            continue;
        }
        $relative                         = str_replace('\\', '/', substr($absolute, strlen($dir) + 1));
        $files[$prefix . '/' . $relative] = $absolute;
    }
}

/**
 * 下载文件
 * @param string $url
 * @param string $dest
 * @return bool
 */
function download(string $url, string $dest): bool
{
    // 优先 curl 扩展
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $fp = fopen($dest, 'wb');
        curl_setopt_array($ch, [
            CURLOPT_FILE           => $fp,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 300,
            CURLOPT_USERAGENT      => 'think-webworker-build',
        ]);
        $ok   = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        fclose($fp);
        return $ok && $code === 200 && filesize($dest) > 1000000;
    }
    // 兜底 file_get_contents
    $ctx  = stream_context_create(['http' => ['timeout' => 300, 'follow_location' => 1]]);
    $data = @file_get_contents($url, false, $ctx);
    if ($data === false || strlen($data) < 1000000) {
        return false;
    }
    return (bool) file_put_contents($dest, $data);
}
