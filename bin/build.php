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

// micro.sfx 下载地址(Linux x86_64)
//
// 默认使用 Workerman 官方微运行时(GitHub: workerman.net), 自带 event / swoole / redis /
// imagick / mongodb / amqp / sodium 等约 66 个扩展, 无需自行编译即可支持:
//   --event-loop=event / --event-loop=swoole
// 如需更换为其它版本(含更少扩展), 可用环境变量覆盖:
//   SFX_URL=https://dl.static-php.dev/static-php-cli/common/php-8.3.32-micro-linux-x86_64.tar.gz bash bin/build.sh
//
// 支持两种资源格式: 直接的 .sfx 文件, 或包含 micro.sfx 的 .tar.gz 包(自动识别并以文件头 gzip 魔数判断)。
define('SFX_URL', getenv('SFX_URL') ?: 'https://download.workerman.net/php/php8.3.micro.sfx');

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
    $tmpFile = $buildDir . DIRECTORY_SEPARATOR . 'micro.sfx.download';
    if (! download(SFX_URL, $tmpFile)) {
        fail('micro.sfx 下载失败, 请手动下载后放入 ' . $sfxFile . '(或设置 SFX_URL 指向可用地址)');
    }

    // 判断格式: 以 gzip 魔数 0x1f 0x8b 开头则为 tar.gz, 需要解包; 否则视作直接的 .sfx
    $fp    = fopen($tmpFile, 'rb');
    $magic = fread($fp, 2);
    fclose($fp);

    if ($magic === "\x1f\x8b") {
        // tar.gz: 解包提取其中的 micro.sfx
        try {
            $phar      = new PharData($tmpFile);
            $extracted = null;
            if (! isset($phar['micro.sfx'])) {
                $found = null;
                foreach (new RecursiveIteratorIterator($phar) as $f) {
                    if (basename($f->getPathname()) === 'micro.sfx') {
                        $found = $f->getPathname();
                        break;
                    }
                }
                if ($found === null) {
                    fail('压缩包中未找到 micro.sfx');
                }
                $relative = str_replace($phar->getPath() . DIRECTORY_SEPARATOR, '', $found);
                $phar->extractTo($buildDir, $relative, true);
                $extracted = $buildDir . DIRECTORY_SEPARATOR . $relative;
            } else {
                $phar->extractTo($buildDir, 'micro.sfx', true);
                $extracted = $buildDir . DIRECTORY_SEPARATOR . 'micro.sfx';
            }
            @copy($extracted, $sfxFile);
        } catch (Throwable $e) {
            fail('micro.sfx 解压失败: ' . $e->getMessage());
        }
    } else {
        // 直接的 .sfx 可执行文件
        @copy($tmpFile, $sfxFile);
    }
    @unlink($tmpFile);

    if (! is_file($sfxFile) || filesize($sfxFile) < 1000000) {
        fail('micro.sfx 提取失败');
    }
    @chmod($sfxFile, 0755);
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
