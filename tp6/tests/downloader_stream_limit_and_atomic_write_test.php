<?php

use think\App;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;

use app\common\model\upload\AttachmentModel;
use app\downloader\libs\DownloaderTool;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

error_reporting(E_ALL);

set_error_handler(
    /**
     * 将 PHP 警告与提示转换为异常
     *
     * @param int    $severity 错误级别
     * @param string $message  错误信息
     * @param string $file     错误文件
     * @param int    $line     错误行号
     * @return bool
     */
    function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

/**
 * 断言条件成立
 *
 * @param bool   $condition 条件
 * @param string $message   失败说明
 * @return void
 */
function assertStreamTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

/**
 * 断言两值严格相等
 *
 * @param mixed  $expected 预期值
 * @param mixed  $actual   实际值
 * @param string $message  失败说明
 * @return void
 */
function assertStreamSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            '断言失败: ' . $message . ' | 预期: ' . var_export($expected, true) . ' | 实际: ' . var_export($actual, true)
        );
    }
}

/**
 * 递归删除目录
 *
 * @param string $dir 目录路径
 * @return string|null
 */
function cleanupStreamDir(string $dir): ?string
{
    if (!is_dir($dir)) {
        return null;
    }
    $items = scandir($dir);
    if (!is_array($items)) {
        return '无法读取目录: ' . $dir;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path) && !is_link($path)) {
            $err = cleanupStreamDir($path);
            if ($err !== null) {
                return $err;
            }
        } elseif (!unlink($path)) {
            return '无法删除文件: ' . $path;
        }
    }
    if (!rmdir($dir)) {
        return '无法删除目录: ' . $dir;
    }
    return is_dir($dir) ? ('目录删除后仍存在: ' . $dir) : null;
}

/**
 * 启动本地一次性可控 HTTP 测试服务端
 *
 * @param string $handlerPhp 处理单个连接的 PHP 片段（接收 $conn 与 $req）
 * @return array{proc: resource, pipes: array, port: int}
 */
function startLocalHttpServer(string $handlerPhp): array
{
    $serverScript = <<<'PHP'
$server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$server) { exit(2); }
$name = stream_socket_get_name($server, false);
echo $name . "\n";
fflush(STDOUT);
$conn = @stream_socket_accept($server, 8);
if ($conn) {
    $req = @fread($conn, 4096);
    __HANDLER__
    @fclose($conn);
}
@fclose($server);
PHP;
    $serverScript = str_replace('__HANDLER__', $handlerPhp, $serverScript);

    $proc = proc_open(
        escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($serverScript),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    assertStreamTrue(is_resource($proc), '未能启动本地测试 HTTP 服务');

    $boundAddr = trim((string) fgets($pipes[1]));
    $portPos = strrpos($boundAddr, ':');
    assertStreamTrue($portPos !== false, '未能读取本地测试服务监听端口: ' . $boundAddr);
    $port = (int) substr($boundAddr, $portPos + 1);

    return ['proc' => $proc, 'pipes' => $pipes, 'port' => $port];
}

/**
 * 关闭本地 HTTP 测试服务端
 *
 * @param array $server 服务端句柄数组
 * @return void
 */
function stopLocalHttpServer(array $server): void
{
    foreach ($server['pipes'] as $pipe) {
        if (is_resource($pipe)) {
            @fclose($pipe);
        }
    }
    if (is_resource($server['proc'])) {
        @proc_close($server['proc']);
    }
}

$uniqueId = str_replace('.', '_', uniqid('', true));
$tempDir = sys_get_temp_dir() . '/ztbcms_dl_stream_test_' . getmypid() . '_' . $uniqueId;
$cacheDir = $tempDir . '/cache';
$cacheConfigured = false;
$createdTargets = [];
$createdBucketDirs = [];
$downloaderRootExisted = false;
$app = null;
$exitCode = 0;

try {
    mkdir($cacheDir, 0755, true);

    $app = new App(dirname(__DIR__));
    $app->setRuntimePath($tempDir . '/runtime/');
    $app->initialize();
    $downloaderRootExisted = is_dir($app->getRootPath() . 'public/downloader');

    configureIsolatedTestFileCache($cacheDir);
    $cacheConfigured = true;
    Cache::clear();

    Config::set([
        'default'         => 'dl_stream_limit_test',
        'auto_timestamp'  => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'dl_stream_limit_test' => [
                'type'          => 'sqlite',
                'database'      => ':memory:',
                'prefix'        => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Db::execute('CREATE TABLE config (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        varname VARCHAR(64) NOT NULL UNIQUE,
        value TEXT NOT NULL
    )');
    Db::name('config')->insert([
        'varname' => 'downloader_domain',
        'value'   => 'https://cdn.example.com',
    ]);

    // -------------------------------------------------------------------------
    // 1. 源码静态约束校验（禁用 RETURNTRANSFER=true、0777、直接 w+，强制 WRITEFUNCTION + rename）
    // -------------------------------------------------------------------------
    $toolSource = (string) file_get_contents(dirname(__DIR__) . '/app/downloader/libs/DownloaderTool.php');
    assertStreamTrue(strpos($toolSource, 'CURLOPT_RETURNTRANSFER, true') === false, '不得再使用 CURLOPT_RETURNTRANSFER => true');
    assertStreamTrue(strpos($toolSource, 'CURLOPT_WRITEFUNCTION') !== false, '必须使用 CURLOPT_WRITEFUNCTION 流式写盘');
    assertStreamTrue(strpos($toolSource, 'rename(') !== false, '必须使用 rename() 原子落盘');
    assertStreamTrue(strpos($toolSource, '0777') === false, '目录创建不得使用 0777 过宽权限');
    assertStreamTrue(strpos($toolSource, "fopen(\$file_path, 'w+')") === false, '不得直接 fopen(目标路径, w+) 截断写盘');

    // -------------------------------------------------------------------------
    // 2. getMaxFileSize() 默认值与配置覆盖/非法回退校验
    // -------------------------------------------------------------------------
    assertStreamSame(DownloaderTool::DEFAULT_MAX_FILE_SIZE, DownloaderTool::getMaxFileSize(), '未配置时默认上限应为 100MB');

    Db::name('config')->insert(['varname' => 'downloader_max_file_size', 'value' => '2048']);
    Cache::clear();
    assertStreamSame(2048, DownloaderTool::getMaxFileSize(), '配置合法正整数时应返回配置值');

    foreach (['0', '-100', 'abc', '12.5'] as $badLimit) {
        Db::name('config')->where('varname', 'downloader_max_file_size')->update(['value' => $badLimit]);
        Cache::clear();
        assertStreamSame(
            DownloaderTool::DEFAULT_MAX_FILE_SIZE,
            DownloaderTool::getMaxFileSize(),
            '非法 downloader_max_file_size 应回退默认值: ' . $badLimit
        );
    }
    Db::name('config')->where('varname', 'downloader_max_file_size')->delete();
    Cache::clear();

    $execCurlMethod = new ReflectionMethod(DownloaderTool::class, 'executeCurlRequest');
    $execCurlMethod->setAccessible(true);

    // -------------------------------------------------------------------------
    // 3. 真实 cURL：Content-Length 预检超限立即中止，不产生超限文件
    // -------------------------------------------------------------------------
    $srv1 = startLocalHttpServer(<<<'PHP'
$body = str_repeat('A', 4096);
@fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: 4096\r\nConnection: close\r\n\r\n" . $body);
PHP
    );
    $tmpFile1 = $tempDir . '/cl_exceed.tmp';
    try {
        $res1 = $execCurlMethod->invoke(
            null,
            "http://stream.example.test:{$srv1['port']}/big.bin",
            [
                'url'        => "http://stream.example.test:{$srv1['port']}/big.bin",
                'host'       => 'stream.example.test',
                'port'       => $srv1['port'],
                'primary_ip' => '127.0.0.1',
            ],
            $tmpFile1,
            1024
        );
        assertStreamSame(false, $res1['status'], 'Content-Length 超过上限必须被拒绝');
        assertStreamTrue(strpos((string) $res1['msg'], '超过限制') !== false, '应返回超限提示: ' . ($res1['msg'] ?? ''));
        assertStreamSame(0, is_file($tmpFile1) ? filesize($tmpFile1) : 0, 'Header 预检拦截时不得写入任何响应体字节');
    } finally {
        stopLocalHttpServer($srv1);
        if (is_file($tmpFile1)) {
            unlink($tmpFile1);
        }
    }

    // -------------------------------------------------------------------------
    // 4. 真实 cURL：Transfer-Encoding: chunked（无 Content-Length）流式超限中止
    // -------------------------------------------------------------------------
    $srv2 = startLocalHttpServer(<<<'PHP'
@fwrite($conn, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n");
$chunk = str_repeat('B', 512);
$hex = dechex(strlen($chunk));
for ($i = 0; $i < 5; $i++) {
    if (@fwrite($conn, $hex . "\r\n" . $chunk . "\r\n") === false) {
        break;
    }
    @fflush($conn);
}
@fwrite($conn, "0\r\n\r\n");
PHP
    );
    $tmpFile2 = $tempDir . '/chunked_exceed.tmp';
    try {
        $res2 = $execCurlMethod->invoke(
            null,
            "http://stream.example.test:{$srv2['port']}/chunked.bin",
            [
                'url'        => "http://stream.example.test:{$srv2['port']}/chunked.bin",
                'host'       => 'stream.example.test',
                'port'       => $srv2['port'],
                'primary_ip' => '127.0.0.1',
            ],
            $tmpFile2,
            1024
        );
        assertStreamSame(false, $res2['status'], 'Chunked 流式传输超过上限必须中止并失败');
        assertStreamTrue(strpos((string) $res2['msg'], '超过限制') !== false, 'Chunked 超限应返回超限提示');
        assertStreamTrue((is_file($tmpFile2) ? filesize($tmpFile2) : 0) <= 1024, '写入临时文件字节数绝不得超过上限');
    } finally {
        stopLocalHttpServer($srv2);
        if (is_file($tmpFile2)) {
            unlink($tmpFile2);
        }
    }

    // -------------------------------------------------------------------------
    // 5. 真实 cURL：分片正常流式写盘（恰好等于上限 1024 字节）
    // -------------------------------------------------------------------------
    $expectedPayload = str_repeat('0123456789abcdef', 64); // 1024 bytes
    $srv3 = startLocalHttpServer(<<<'PHP'
@fwrite($conn, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n");
$payload = str_repeat('0123456789abcdef', 64);
foreach (str_split($payload, 256) as $part) {
    @fwrite($conn, dechex(strlen($part)) . "\r\n" . $part . "\r\n");
    @fflush($conn);
}
@fwrite($conn, "0\r\n\r\n");
PHP
    );
    $tmpFile3 = $tempDir . '/chunked_exact.tmp';
    try {
        $res3 = $execCurlMethod->invoke(
            null,
            "http://stream.example.test:{$srv3['port']}/exact.txt",
            [
                'url'        => "http://stream.example.test:{$srv3['port']}/exact.txt",
                'host'       => 'stream.example.test',
                'port'       => $srv3['port'],
                'primary_ip' => '127.0.0.1',
            ],
            $tmpFile3,
            1024
        );
        assertStreamSame(true, $res3['status'], '恰好等于上限的流式下载应成功: ' . ($res3['msg'] ?? ''));
        assertStreamSame(1024, (int) $res3['data']['written_bytes'], 'written_bytes 必须等于 1024');
        assertStreamSame($expectedPayload, file_get_contents($tmpFile3), '临时文件内容必须完整一致');
    } finally {
        stopLocalHttpServer($srv3);
        if (is_file($tmpFile3)) {
            unlink($tmpFile3);
        }
    }

    // -------------------------------------------------------------------------
    // 6. 真实 cURL：302 重定向携带超大 Content-Length 不得误判超限，并中止读取 302 body
    // -------------------------------------------------------------------------
    $srv4 = startLocalHttpServer(<<<'PHP'
@fwrite($conn, "HTTP/1.1 302 Found\r\nLocation: https://cdn.example.test/next.txt\r\nContent-Length: 999999\r\nConnection: close\r\n\r\n" . str_repeat('X', 4096));
PHP
    );
    $tmpFile4 = $tempDir . '/redir.tmp';
    try {
        $res4 = $execCurlMethod->invoke(
            null,
            "http://stream.example.test:{$srv4['port']}/redir",
            [
                'url'        => "http://stream.example.test:{$srv4['port']}/redir",
                'host'       => 'stream.example.test',
                'port'       => $srv4['port'],
                'primary_ip' => '127.0.0.1',
            ],
            $tmpFile4,
            1024
        );
        assertStreamSame(true, $res4['status'], '302 携带大 Content-Length 不应误判超限: ' . ($res4['msg'] ?? ''));
        assertStreamSame(302, (int) $res4['data']['http_code'], '应正确返回 302 状态码');
        assertStreamSame('https://cdn.example.test/next.txt', (string) $res4['data']['location'], '应正确解析 Location');
        assertStreamSame(0, is_file($tmpFile4) ? filesize($tmpFile4) : 0, '302 重定向体不应写入临时文件');
    } finally {
        stopLocalHttpServer($srv4);
        if (is_file($tmpFile4)) {
            unlink($tmpFile4);
        }
    }

    // -------------------------------------------------------------------------
    // 7. 真实 cURL：服务端提前断连（实际字节 < Content-Length）必须拒绝返回不完整文件
    // -------------------------------------------------------------------------
    $srv5 = startLocalHttpServer(<<<'PHP'
@fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: 500\r\nConnection: close\r\n\r\n" . str_repeat('Z', 100));
PHP
    );
    $tmpFile5 = $tempDir . '/truncated.tmp';
    try {
        $res5 = $execCurlMethod->invoke(
            null,
            "http://stream.example.test:{$srv5['port']}/partial.txt",
            [
                'url'        => "http://stream.example.test:{$srv5['port']}/partial.txt",
                'host'       => 'stream.example.test',
                'port'       => $srv5['port'],
                'primary_ip' => '127.0.0.1',
            ],
            $tmpFile5,
            1024
        );
        assertStreamSame(false, $res5['status'], '服务端提前断连导致响应体截断必须判定失败');
    } finally {
        stopLocalHttpServer($srv5);
        if (is_file($tmpFile5)) {
            unlink($tmpFile5);
        }
    }

    // -------------------------------------------------------------------------
    // 8. doDownloadFile 原子写盘、失败不破坏已有文件、0755 目录权限与零临时文件残留
    // -------------------------------------------------------------------------
    $testUrl = 'https://atomic.example.test/report_' . $uniqueId . '.txt';
    $bucket = substr(md5($testUrl), 0, 2);
    $bucketDir = $app->getRootPath() . 'public/downloader/' . $bucket;
    if (!is_dir($bucketDir)) {
        $createdBucketDirs[] = $bucketDir;
    }
    $targetName = 'atomic_' . $uniqueId . '.txt';
    $targetFile = $bucketDir . '/' . $targetName;
    $createdTargets[] = $targetFile;

    $publicDns = function (): array {
        return ['93.184.216.34'];
    };

    // 8.1 首次下载成功，核对目录权限（无 0022 写位）和文件权限/内容
    $v1Content = 'version-1-valid-content-' . $uniqueId;
    $firstRes = DownloaderTool::doDownloadFile(
        $testUrl,
        $targetName,
        'txt',
        AttachmentModel::MODULE_FILE,
        $publicDns,
        function () use ($v1Content): array {
            return createReturn(true, ['http_code' => 200, 'location' => '', 'body' => $v1Content]);
        },
        1024
    );
    assertStreamSame(true, $firstRes['status'], '首次原子下载应成功: ' . ($firstRes['msg'] ?? ''));
    assertStreamSame($v1Content, file_get_contents($targetFile), '首次下载文件内容不匹配');
    assertStreamSame(0, (fileperms($bucketDir) & 0022), '新创建的桶目录不得赋予 group/other 写权限（禁止 0777）');

    // 8.2 再次下载同文件但超过大小上限 -> 必须失败且不得破坏已有 v1 文件，且目录无 .dl_tmp_* 残留
    $exceedRes = DownloaderTool::doDownloadFile(
        $testUrl,
        $targetName,
        'txt',
        AttachmentModel::MODULE_FILE,
        $publicDns,
        function (): array {
            return createReturn(true, ['http_code' => 200, 'location' => '', 'body' => str_repeat('X', 2048)]);
        },
        1024
    );
    assertStreamSame(false, $exceedRes['status'], '超限下载必须失败');
    assertStreamSame($v1Content, file_get_contents($targetFile), '失败下载不得截断或破坏既有目标文件');
    $leftovers = glob($bucketDir . '/.dl_tmp_*');
    assertStreamSame([], is_array($leftovers) ? $leftovers : [], '失败后不得遗留临时文件');

    // 8.3 再次下载合法新版本 -> 原子替换为 v2 内容
    $v2Content = 'version-2-atomic-replaced-' . $uniqueId;
    $secondRes = DownloaderTool::doDownloadFile(
        $testUrl,
        $targetName,
        'txt',
        AttachmentModel::MODULE_FILE,
        $publicDns,
        function () use ($v2Content): array {
            return createReturn(true, ['http_code' => 200, 'location' => '', 'body' => $v2Content]);
        },
        1024
    );
    assertStreamSame(true, $secondRes['status'], '二次原子替换下载应成功');
    assertStreamSame($v2Content, file_get_contents($targetFile), '目标文件应已原子替换为新版本内容');
    assertStreamSame(strlen($v2Content), (int) $secondRes['data']['file_size'], '替换后 file_size 应为新文件大小');
    assertStreamSame(md5($v2Content), (string) $secondRes['data']['file_hash'], '替换后 file_hash 应为新文件哈希');
    $leftovers2 = glob($bucketDir . '/.dl_tmp_*');
    assertStreamSame([], is_array($leftovers2) ? $leftovers2 : [], '成功后不得遗留临时文件');

    // -------------------------------------------------------------------------
    // 9. Content-Length 前导零（0005 / 00）正常放行，超长溢出数字拒绝
    // -------------------------------------------------------------------------
    $srvLeadZero = startLocalHttpServer(<<<'PHP'
@fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: 0005\r\nConnection: close\r\n\r\nhello");
PHP
    );
    $tmpLeadZero = $tempDir . '/lead_zero.tmp';
    try {
        $resLeadZero = $execCurlMethod->invoke(
            null,
            "http://stream.example.test:{$srvLeadZero['port']}/lz.txt",
            [
                'url'        => "http://stream.example.test:{$srvLeadZero['port']}/lz.txt",
                'host'       => 'stream.example.test',
                'port'       => $srvLeadZero['port'],
                'primary_ip' => '127.0.0.1',
            ],
            $tmpLeadZero,
            1024
        );
        assertStreamSame(true, $resLeadZero['status'], 'Content-Length: 0005 必须正常下载成功: ' . ($resLeadZero['msg'] ?? ''));
        assertStreamSame(5, (int) $resLeadZero['data']['written_bytes'], '前导零 Content-Length 写入字节应为 5');
        assertStreamSame('hello', file_get_contents($tmpLeadZero), '前导零 Content-Length 文件内容应为 hello');
    } finally {
        stopLocalHttpServer($srvLeadZero);
        if (is_file($tmpLeadZero)) {
            unlink($tmpLeadZero);
        }
    }

    $srvZeroEmpty = startLocalHttpServer(<<<'PHP'
@fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: 00\r\nConnection: close\r\n\r\n");
PHP
    );
    $tmpZeroEmpty = $tempDir . '/zero_empty.tmp';
    try {
        $resZeroEmpty = $execCurlMethod->invoke(
            null,
            "http://stream.example.test:{$srvZeroEmpty['port']}/empty.txt",
            [
                'url'        => "http://stream.example.test:{$srvZeroEmpty['port']}/empty.txt",
                'host'       => 'stream.example.test',
                'port'       => $srvZeroEmpty['port'],
                'primary_ip' => '127.0.0.1',
            ],
            $tmpZeroEmpty,
            1024
        );
        assertStreamSame(true, $resZeroEmpty['status'], 'Content-Length: 00 空文件必须正常下载成功: ' . ($resZeroEmpty['msg'] ?? ''));
        assertStreamSame(0, (int) $resZeroEmpty['data']['written_bytes'], '空文件写入字节应为 0');
    } finally {
        stopLocalHttpServer($srvZeroEmpty);
        if (is_file($tmpZeroEmpty)) {
            unlink($tmpZeroEmpty);
        }
    }

    $srvOverflow = startLocalHttpServer(<<<'PHP'
@fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: 99999999999999999999999999999\r\nConnection: close\r\n\r\nhello");
PHP
    );
    $tmpOverflow = $tempDir . '/overflow.tmp';
    try {
        $resOverflow = $execCurlMethod->invoke(
            null,
            "http://stream.example.test:{$srvOverflow['port']}/overflow.txt",
            [
                'url'        => "http://stream.example.test:{$srvOverflow['port']}/overflow.txt",
                'host'       => 'stream.example.test',
                'port'       => $srvOverflow['port'],
                'primary_ip' => '127.0.0.1',
            ],
            $tmpOverflow,
            1024
        );
        assertStreamSame(false, $resOverflow['status'], '超长整数溢出 Content-Length 必须被拒绝');
        assertStreamTrue(strpos((string) $resOverflow['msg'], '超过限制') !== false, '溢出 Content-Length 应返回超限提示');
    } finally {
        stopLocalHttpServer($srvOverflow);
        if (is_file($tmpOverflow)) {
            unlink($tmpOverflow);
        }
    }

    // -------------------------------------------------------------------------
    // 10. 配置读取抛出数据库异常时，必须在 rename 前失败，原目标文件不受影响且零临时文件残留
    // -------------------------------------------------------------------------
    Db::execute('DROP TABLE config');
    Cache::clear();
    $configThrown = false;
    try {
        DownloaderTool::doDownloadFile(
            $testUrl,
            $targetName,
            'txt',
            AttachmentModel::MODULE_FILE,
            $publicDns,
            function (): array {
                return createReturn(true, ['http_code' => 200, 'location' => '', 'body' => 'version-3-should-not-overwrite']);
            },
            1024
        );
    } catch (Throwable $cfgEx) {
        $configThrown = true;
    }
    assertStreamTrue($configThrown, '配置表异常时 doDownloadFile 应抛出异常');
    assertStreamSame($v2Content, file_get_contents($targetFile), '配置读取异常时原有目标文件绝对不得被覆盖');
    $leftovers3 = glob($bucketDir . '/.dl_tmp_*');
    assertStreamSame([], is_array($leftovers3) ? $leftovers3 : [], '配置读取异常后不得遗留临时文件');

    echo "ALL TESTS PASSED: downloader_stream_limit_and_atomic_write_test\n";
} catch (Throwable $e) {
    fwrite(STDERR, '测试失败: ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    restore_error_handler();
    if ($cacheConfigured) {
        try {
            Cache::clear();
        } catch (Throwable $ignored) {
        }
    }
    foreach ($createdTargets as $target) {
        if (is_file($target)) {
            @unlink($target);
        }
    }
    foreach ($createdBucketDirs as $bDir) {
        if (is_dir($bDir) && empty(array_diff(scandir($bDir), ['.', '..']))) {
            @rmdir($bDir);
        }
    }
    if ($app !== null && !$downloaderRootExisted && is_dir($app->getRootPath() . 'public/downloader')) {
        $rootRemaining = array_diff(scandir($app->getRootPath() . 'public/downloader'), ['.', '..']);
        if (empty($rootRemaining)) {
            @rmdir($app->getRootPath() . 'public/downloader');
        }
    }
    $cleanupError = cleanupStreamDir($tempDir);
    if ($cleanupError !== null) {
        fwrite(STDERR, '清理临时目录失败: ' . $cleanupError . "\n");
        $exitCode = 1;
    }
}

exit($exitCode);
