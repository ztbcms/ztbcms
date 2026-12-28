<?php

use think\App;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;

use app\common\model\upload\AttachmentModel;
use app\downloader\libs\DownloaderTool;
use app\downloader\libs\SsrfGuard;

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
function assertSecTrue(bool $condition, string $message): void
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
function assertSecSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            '断言失败: ' . $message . ' | 预期: ' . var_export($expected, true) . ' | 实际: ' . var_export($actual, true)
        );
    }
}

/**
 * 递归删除临时目录
 *
 * @param string $dir 目录路径
 * @return string|null
 */
function cleanupSecDir(string $dir): ?string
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
            $err = cleanupSecDir($path);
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
 * 生成一个最小 ZIP 文件内容（可选带 OOXML 结构）
 *
 * @param array $entries 键值对 [文件名 => 内容]
 * @return string
 */
function buildZipBytes(string $tempDir, array $entries): string
{
    $zipPath = $tempDir . '/sample_' . uniqid('', true) . '.zip';
    $zip = new ZipArchive();
    assertSecTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, '创建测试 ZIP 失败');
    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
    }
    $zip->close();
    $bytes = (string) file_get_contents($zipPath);
    unlink($zipPath);
    return $bytes;
}

$uniqueId = str_replace('.', '_', uniqid('', true));
$tempDir = sys_get_temp_dir() . '/ztbcms_dl_sec_test_' . getmypid() . '_' . $uniqueId;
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
        'default'         => 'dl_tls_mime_ssrf_test',
        'auto_timestamp'  => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'dl_tls_mime_ssrf_test' => [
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
    // 1. TLS 证书校验开启（静态检查 + 真实自签名 HTTPS 服务拒绝验证）
    // -------------------------------------------------------------------------
    $toolSource = (string) file_get_contents(dirname(__DIR__) . '/app/downloader/libs/DownloaderTool.php');
    assertSecTrue(strpos($toolSource, 'CURLOPT_SSL_VERIFYPEER, true') !== false, '必须开启 CURLOPT_SSL_VERIFYPEER => true');
    assertSecTrue(strpos($toolSource, 'CURLOPT_SSL_VERIFYHOST, 2') !== false, '必须开启 CURLOPT_SSL_VERIFYHOST => 2');
    assertSecTrue(strpos($toolSource, 'CURLOPT_SSL_VERIFYPEER, false') === false, '禁止禁用 CURLOPT_SSL_VERIFYPEER');
    assertSecTrue(strpos($toolSource, 'CURLOPT_SSL_VERIFYHOST, false') === false, '禁止禁用 CURLOPT_SSL_VERIFYHOST');

    // 若环境支持 OpenSSL，启动自签名 HTTPS 本地服务验证 cURL 真实拒绝不受信任证书
    if (function_exists('openssl_pkey_new') && function_exists('openssl_csr_new') && function_exists('openssl_csr_sign')) {
        $privKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = $privKey ? openssl_csr_new(['commonName' => 'selfsigned.example.test'], $privKey) : false;
        $cert = $csr ? openssl_csr_sign($csr, null, $privKey, 1) : false;
        if ($privKey && $cert) {
            $pemOut = '';
            $keyOut = '';
            openssl_x509_export($cert, $pemOut);
            openssl_pkey_export($privKey, $keyOut);
            $pemFile = $tempDir . '/selfsigned.pem';
            file_put_contents($pemFile, $pemOut . "\n" . $keyOut);

            $tlsServerCode = <<<'PHP'
$pem = $argv[1];
$ctx = stream_context_create([
    'ssl' => [
        'local_cert' => $pem,
        'verify_peer' => false,
        'allow_self_signed' => true,
    ],
]);
$server = @stream_socket_server('tls://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
if (!$server) { exit(2); }
echo stream_socket_get_name($server, false) . "\n";
fflush(STDOUT);
$conn = @stream_socket_accept($server, 5);
if ($conn) {
    @fread($conn, 1024);
    @fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
    @fclose($conn);
}
@fclose($server);
PHP;
            $tlsProc = proc_open(
                escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($tlsServerCode) . ' ' . escapeshellarg($pemFile),
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $tlsPipes
            );
            assertSecTrue(is_resource($tlsProc), '启动本地自签名 TLS 测试服务失败');
            try {
                $bound = trim((string) fgets($tlsPipes[1]));
                $pos = strrpos($bound, ':');
                assertSecTrue($pos !== false, '未能读取本地 TLS 服务端口: ' . $bound);
                $tlsPort = (int) substr($bound, $pos + 1);

                $execCurlMethod = new ReflectionMethod(DownloaderTool::class, 'executeCurlRequest');
                $execCurlMethod->setAccessible(true);
                $tlsRes = $execCurlMethod->invoke(
                    null,
                    "https://selfsigned.example.test:{$tlsPort}/test.txt",
                    [
                        'url'        => "https://selfsigned.example.test:{$tlsPort}/test.txt",
                        'host'       => 'selfsigned.example.test',
                        'port'       => $tlsPort,
                        'primary_ip' => '127.0.0.1',
                    ],
                    $tempDir . '/tls_fail.tmp',
                    1024
                );
                assertSecSame(false, $tlsRes['status'], '自签名 HTTPS 证书必须被 TLS 校验拒绝');
                $tlsMsg = (string) ($tlsRes['msg'] ?? '');
                assertSecTrue(strpos($tlsMsg, 'CURL Error:') === 0, 'TLS 校验失败应返回 CURL Error: ' . $tlsMsg);
                assertSecTrue(
                    stripos($tlsMsg, 'cert') !== false || stripos($tlsMsg, 'ssl') !== false || stripos($tlsMsg, 'self') !== false,
                    'TLS 校验失败原因必须指向证书/SSL 校验而非无关网络错误: ' . $tlsMsg
                );
            } finally {
                foreach ($tlsPipes as $p) {
                    if (is_resource($p)) {
                        @fclose($p);
                    }
                }
                @proc_close($tlsProc);
                if (is_file($tempDir . '/tls_fail.tmp')) {
                    @unlink($tempDir . '/tls_fail.tmp');
                }
            }
        }
    }

    // -------------------------------------------------------------------------
    // 2. finfo MIME / 魔数校验（拦截伪装内容、放行合法内容、失败不覆盖原文件）
    // -------------------------------------------------------------------------
    $publicDns = function (): array {
        return ['93.184.216.34'];
    };

    $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
    $gifBytes = "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff!\xf9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;";
    $pdfBytes = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n";
    $mp4Bytes = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom";
    $htmlErrorPage = '<!DOCTYPE html><html><head><title>502</title></head><body><h1>Error</h1></body></html>';
    $phpPayload = '<?php system($_GET["c"]);';

    $urlPng = 'https://mime.example.test/img_' . $uniqueId . '.png';
    $pngBucket = substr(md5($urlPng), 0, 2);
    $pngBucketDir = $app->getRootPath() . 'public/downloader/' . $pngBucket;
    if (!is_dir($pngBucketDir)) {
        $createdBucketDirs[] = $pngBucketDir;
    }
    $pngFilename = 'valid_' . $uniqueId . '.png';
    $pngTarget = $pngBucketDir . '/' . $pngFilename;
    $createdTargets[] = $pngTarget;

    // 2.1 合法 PNG 通过校验并成功落盘
    $okPng = DownloaderTool::doDownloadFile(
        $urlPng,
        $pngFilename,
        'png',
        AttachmentModel::MODULE_IMAGE,
        $publicDns,
        function () use ($pngBytes): array {
            return createReturn(true, ['http_code' => 200, 'location' => '', 'body' => $pngBytes]);
        }
    );
    assertSecSame(true, $okPng['status'], '合法 PNG 应通过 MIME 校验并落盘: ' . ($okPng['msg'] ?? ''));
    assertSecSame($pngBytes, file_get_contents($pngTarget), '合法 PNG 文件内容应一致');

    // 2.2 HTML 200 错误页伪装为 .png 必须拦截，不得覆盖已有合法 PNG，且无临时文件残留
    $badHtmlAsPng = DownloaderTool::doDownloadFile(
        $urlPng,
        $pngFilename,
        'png',
        AttachmentModel::MODULE_IMAGE,
        $publicDns,
        function () use ($htmlErrorPage): array {
            return createReturn(true, ['http_code' => 200, 'location' => '', 'body' => $htmlErrorPage]);
        }
    );
    assertSecSame(false, $badHtmlAsPng['status'], 'HTML 错误页伪装 .png 必须被 MIME 校验拦截');
    assertSecSame($pngBytes, file_get_contents($pngTarget), 'MIME 校验拦截后不得覆盖既有合法文件');
    $leftovers = glob($pngBucketDir . '/.dl_tmp_*');
    assertSecSame([], is_array($leftovers) ? $leftovers : [], 'MIME 校验拦截后不得遗留临时文件');

    // 2.3 各类伪装与合法样本覆盖
    $directSamples = [
        ['ext' => 'gif', 'bytes' => $gifBytes, 'expect' => true, 'label' => '合法 GIF'],
        ['ext' => 'pdf', 'bytes' => $pdfBytes, 'expect' => true, 'label' => '合法 PDF'],
        ['ext' => 'mp4', 'bytes' => $mp4Bytes, 'expect' => true, 'label' => '合法 MP4'],
        ['ext' => 'txt', 'bytes' => "plain text line\n", 'expect' => true, 'label' => '合法 TXT'],
        ['ext' => 'txt', 'bytes' => '', 'expect' => true, 'label' => '合法空 TXT'],
        ['ext' => 'txt', 'bytes' => $htmlErrorPage, 'expect' => false, 'label' => 'HTML 伪装 TXT'],
        ['ext' => 'txt', 'bytes' => $phpPayload, 'expect' => false, 'label' => 'PHP 脚本伪装 TXT'],
        ['ext' => 'jpg', 'bytes' => $pngBytes, 'expect' => false, 'label' => 'PNG 伪装 JPG'],
        ['ext' => 'pdf', 'bytes' => $htmlErrorPage, 'expect' => false, 'label' => 'HTML 伪装 PDF'],
        ['ext' => 'mp4', 'bytes' => $htmlErrorPage, 'expect' => false, 'label' => 'HTML 伪装 MP4'],
        ['ext' => 'php', 'bytes' => $phpPayload, 'expect' => false, 'label' => '非白名单 PHP 后缀'],
    ];
    if (class_exists(ZipArchive::class)) {
        $validDocxBytes = buildZipBytes($tempDir, [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>',
            'word/document.xml'   => '<w:document/>',
        ]);
        $validXlsxBytes = buildZipBytes($tempDir, [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/></Types>',
            'xl/workbook.xml'     => '<workbook/>',
        ]);
        $validPptxBytes = buildZipBytes($tempDir, [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/ppt/presentation.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml"/></Types>',
            'ppt/presentation.xml' => '<p:presentation/>',
        ]);
        $plainZipBytes = buildZipBytes($tempDir, [
            'evil.txt' => 'not an ooxml document',
        ]);
        $missingMainPartZip = buildZipBytes($tempDir, [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>',
            'word/fake.txt'       => 'missing document.xml',
        ]);
        $invalidContentTypeZip = buildZipBytes($tempDir, [
            '[Content_Types].xml' => '<Types></Types>',
            'word/document.xml'   => '<w:document/>',
        ]);
        $xxeContentTypeZip = buildZipBytes($tempDir, [
            '[Content_Types].xml' => '<!DOCTYPE Types [<!ENTITY xxe "boom">]><Types><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>',
            'word/document.xml'   => '<w:document/>',
        ]);
        $directSamples[] = ['ext' => 'docx', 'bytes' => $validDocxBytes, 'expect' => true, 'label' => '合法 OOXML DOCX'];
        $directSamples[] = ['ext' => 'xlsx', 'bytes' => $validXlsxBytes, 'expect' => true, 'label' => '合法 OOXML XLSX'];
        $directSamples[] = ['ext' => 'pptx', 'bytes' => $validPptxBytes, 'expect' => true, 'label' => '合法 OOXML PPTX'];
        $directSamples[] = ['ext' => 'docx', 'bytes' => $plainZipBytes, 'expect' => false, 'label' => '普通 ZIP 伪装 DOCX'];
        $directSamples[] = ['ext' => 'docx', 'bytes' => $missingMainPartZip, 'expect' => false, 'label' => '缺少主文档部件的 ZIP 伪装 DOCX'];
        $directSamples[] = ['ext' => 'docx', 'bytes' => $invalidContentTypeZip, 'expect' => false, 'label' => '无效 Content_Types 声明伪装 DOCX'];
        $directSamples[] = ['ext' => 'docx', 'bytes' => $xxeContentTypeZip, 'expect' => false, 'label' => '含 DOCTYPE 声明的恶意 Content_Types'];
        $directSamples[] = ['ext' => 'xlsx', 'bytes' => $validDocxBytes, 'expect' => false, 'label' => 'DOCX 伪装 XLSX'];
        $directSamples[] = ['ext' => 'pptx', 'bytes' => $validXlsxBytes, 'expect' => false, 'label' => 'XLSX 伪装 PPTX'];
    }

    foreach ($directSamples as $idx => $sample) {
        $sampleFile = $tempDir . '/mime_sample_' . $idx . '.' . $sample['ext'];
        file_put_contents($sampleFile, $sample['bytes']);
        $mimeRes = DownloaderTool::validateFileMime($sampleFile, $sample['ext']);
        assertSecSame(
            $sample['expect'],
            (bool) ($mimeRes['status'] ?? false),
            'MIME 校验结果不符: ' . $sample['label'] . ' (' . ($mimeRes['msg'] ?? '') . ')'
        );
        unlink($sampleFile);
    }

    // 2.4 文件名后缀与 $file_extension 不一致必须拒绝（防止直接调 doDownloadFile 写 .php）
    $mismatchRes = DownloaderTool::doDownloadFile(
        'https://mime.example.test/shell.txt',
        'shell.php',
        'txt',
        AttachmentModel::MODULE_FILE,
        $publicDns,
        function (): array {
            return createReturn(true, ['http_code' => 200, 'location' => '', 'body' => 'plain text']);
        }
    );
    assertSecSame(false, $mismatchRes['status'], '文件名后缀与允许类型不一致必须拒绝');

    // 2.5 downloaderFile 兼容性：自定义无后缀文件名自动补齐、大写扩展名、空文件名自动生成及 .. 拒绝
    $urlPdf = 'https://mime.example.test/doc_' . $uniqueId . '.pdf';
    $pdfBucket = substr(md5($urlPdf), 0, 2);
    $pdfBucketDir = $app->getRootPath() . 'public/downloader/' . $pdfBucket;
    if (!is_dir($pdfBucketDir)) {
        $createdBucketDirs[] = $pdfBucketDir;
    }

    // 无后缀自定义文件名 -> 自动补齐 .pdf 并成功下载
    $noExtBase = 'report_' . $uniqueId;
    $noExtTarget = $pdfBucketDir . '/' . $noExtBase . '.pdf';
    $createdTargets[] = $noExtTarget;
    $noExtRes = DownloaderTool::downloaderFile(
        $urlPdf,
        $noExtBase,
        $publicDns,
        function () use ($pdfBytes): array {
            return createReturn(true, ['http_code' => 200, 'location' => '', 'body' => $pdfBytes]);
        }
    );
    assertSecSame(true, $noExtRes['status'], '自定义无后缀文件名应从 URL 补齐扩展名并成功下载: ' . ($noExtRes['msg'] ?? ''));
    assertSecSame($noExtBase . '.pdf', (string) ($noExtRes['data']['file_name'] ?? ''), '无后缀自定义文件名应补齐为 .pdf');
    assertSecSame($pdfBytes, file_get_contents($noExtTarget), '补齐后缀后的 PDF 内容应一致');

    // 大写扩展名自定义文件名 -> 正常通过
    $upperName = 'REPORT_' . $uniqueId . '.PDF';
    $upperTarget = $pdfBucketDir . '/' . $upperName;
    $createdTargets[] = $upperTarget;
    $upperRes = DownloaderTool::downloaderFile(
        $urlPdf,
        $upperName,
        $publicDns,
        function () use ($pdfBytes): array {
            return createReturn(true, ['http_code' => 200, 'location' => '', 'body' => $pdfBytes]);
        }
    );
    assertSecSame(true, $upperRes['status'], '大写扩展名自定义文件名应正常通过: ' . ($upperRes['msg'] ?? ''));

    // 空文件名 -> 自动生成 md5(url).pdf
    $autoName = md5($urlPdf) . '.pdf';
    $autoTarget = $pdfBucketDir . '/' . $autoName;
    $createdTargets[] = $autoTarget;
    $autoRes = DownloaderTool::downloaderFile(
        $urlPdf,
        '',
        $publicDns,
        function () use ($pdfBytes): array {
            return createReturn(true, ['http_code' => 200, 'location' => '', 'body' => $pdfBytes]);
        }
    );
    assertSecSame(true, $autoRes['status'], '空文件名应自动生成并成功下载: ' . ($autoRes['msg'] ?? ''));
    assertSecSame($autoName, (string) ($autoRes['data']['file_name'] ?? ''), '空文件名生成结果不符');

    // 路径穿越文件名 ".." 不得被自动补齐绕过
    $dotDotRes = DownloaderTool::downloaderFile(
        $urlPdf,
        '..',
        $publicDns,
        function () use ($pdfBytes): array {
            return createReturn(true, ['http_code' => 200, 'location' => '', 'body' => $pdfBytes]);
        }
    );
    assertSecSame(false, $dotDotRes['status'], '路径穿越文件名 .. 必须被拒绝');

    // -------------------------------------------------------------------------
    // 3. SsrfGuard IPv6 过渡/保留前缀拦截与公网 IPv6 放行
    // -------------------------------------------------------------------------
    $blockedIpv6s = [
        '2002:7f00:0001::1',                      // 6to4 -> 127.0.0.1 (2002::/16)
        '2002:a9fe:a9fe::1',                      // 6to4 -> 169.254.169.254 (2002::/16)
        '2001::1',                                // Teredo (2001::/32)
        '2001:0000:4136:e378:8000:63bf:3fff:fdd2', // Teredo (2001::/32)
        'fec0::1',                                // Deprecated Site-Local (fec0::/10)
        'feff::1',                                // Deprecated Site-Local 上边界 (fec0::/10)
        '64:ff9b:1::127.0.0.1',                   // NAT64 Local-Use (64:ff9b:1::/48)
        '64:ff9b:1:ffff::1',                      // NAT64 Local-Use (64:ff9b:1::/48)
        '2001:2::1',                              // Benchmarking (2001:2::/48)
        '2001:10::1',                             // ORCHID (2001:10::/28)
        '2001:1f:ffff::1',                        // ORCHID 上边界 (2001:10::/28)
        '2001:20::1',                             // ORCHIDv2 (2001:20::/28)
        '2001:2f:ffff::1',                        // ORCHIDv2 上边界 (2001:20::/28)
        '::ffff:0:127.0.0.1',                     // IPv4-translated (::ffff:0:0:0/96)
    ];

    foreach ($blockedIpv6s as $badV6) {
        assertSecSame(false, SsrfGuard::isPublicIp($badV6), 'isPublicIp 必须拦截特殊/过渡 IPv6: ' . $badV6);

        $literalRes = SsrfGuard::validateUrl("https://[{$badV6}]/file.png");
        assertSecSame(false, (bool) ($literalRes['status'] ?? true), 'validateUrl 必须拦截 IPv6 字面量: ' . $badV6);

        $dnsRes = SsrfGuard::validateUrl('https://ipv6-evil.example.test/file.png', function () use ($badV6): array {
            return [$badV6];
        });
        assertSecSame(false, (bool) ($dnsRes['status'] ?? true), 'validateUrl 必须拦截 DNS 解析出的特殊 IPv6: ' . $badV6);
    }

    $allowedPublicIpv6s = [
        '2606:2800:220:1:248:1893:25c8:1946',
        '2001:4860:4860::8888',
        '2400:3200::1',
        '2001:30::1',
        '2001:1::1',
    ];
    foreach ($allowedPublicIpv6s as $goodV6) {
        assertSecSame(true, SsrfGuard::isPublicIp($goodV6), 'isPublicIp 应放行公网 IPv6: ' . $goodV6);
        $validRes = SsrfGuard::validateUrl("https://[{$goodV6}]/file.png");
        assertSecSame(true, (bool) ($validRes['status'] ?? false), 'validateUrl 应放行公网 IPv6: ' . $goodV6);
    }

    echo "ALL TESTS PASSED: downloader_tls_mime_and_ssrf_ipv6_test\n";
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
    $cleanupError = cleanupSecDir($tempDir);
    if ($cleanupError !== null) {
        fwrite(STDERR, '清理临时目录失败: ' . $cleanupError . "\n");
        $exitCode = 1;
    }
}

exit($exitCode);
