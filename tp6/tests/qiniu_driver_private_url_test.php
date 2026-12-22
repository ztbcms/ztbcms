<?php

declare(strict_types=1);

use app\common\libs\upload\QiniuDriver;
use think\App;
use think\facade\Cache;
use think\facade\Config;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

$app = new App(dirname(__DIR__));
$app->initialize();

error_reporting(E_ALL);

set_error_handler(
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
 * @param bool   $condition 条件结果
 * @param string $message   失败提示
 * @return void
 */
function assertQiniuPrivateUrl(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

/**
 * 从 ThinkPHP File 缓存文件中读取实际写入的过期 TTL（秒）
 *
 * @param string $cacheKey 缓存键
 * @return int
 */
function readQiniuFileCacheTtl(string $cacheKey): int
{
    $store = Cache::store();
    $method = new ReflectionMethod($store, 'getCacheKey');
    $method->setAccessible(true);
    $filename = $method->invoke($store, $cacheKey);
    assertQiniuPrivateUrl(is_string($filename) && is_file($filename), '缓存文件必须存在: ' . (string) $filename);

    $content = file_get_contents($filename);
    assertQiniuPrivateUrl(is_string($content) && strlen($content) >= 20, '缓存文件内容格式异常');

    return (int) substr($content, 8, 12);
}

$originalCacheConfig = Config::get('cache');
$tempCacheDir = sys_get_temp_dir() . '/ztbcms_qiniu_private_url_test_' . uniqid('', true);
mkdir($tempCacheDir, 0777, true);
$exitCode = 0;

try {
    configureIsolatedTestFileCache($tempCacheDir, ['data_compress' => false]);
    Cache::clear();

    $baseConfig = [
        'attachment_qiniu_access_key'  => 'test-qiniu-ak',
        'attachment_qiniu_secret_key'  => 'test-qiniu-sk',
        'attachment_qiniu_bucket'      => 'test-bucket',
        'attachment_qiniu_domain'      => 'https://cdn.qiniu.example/',
        'attachment_qiniu_privilege'   => '2',
        'attachment_qiniu_expire_time' => '1800',
    ];

    // 1. 不传 expireSeconds 时默认回退配置 attachment_qiniu_expire_time (1800)，缓存 TTL 应为 1200
    $driver = new QiniuDriver($baseConfig);
    $url1 = $driver->getPrivateUrl('images/a.jpg');
    $url1Cached = $driver->getPrivateUrl('images/a.jpg');
    assertQiniuPrivateUrl($url1 !== '' && $url1 === $url1Cached, '第二次调用应命中缓存');
    assertQiniuPrivateUrl(strpos($url1, 'https://cdn.qiniu.example/images/a.jpg?e=') === 0, '图片私有链接不应包含 attname: ' . $url1);
    assertQiniuPrivateUrl(strpos($url1, 'attname=') === false, '图片私有链接不应强制下载');
    assertQiniuPrivateUrl(
        readQiniuFileCacheTtl('qiniu_private_url_' . md5('test-bucket|https://cdn.qiniu.example|1800|images/a.jpg')) === 1200,
        '1800 秒对应的缓存 TTL 应为 1200'
    );

    // 2. 显式传入不同 expireSeconds（包含 <=600 秒边界与极小值 1 秒）
    $cases = [
        'short_300.jpg'    => ['expire' => 300, 'expectedTtl' => 150],
        'boundary_600.jpg' => ['expire' => 600, 'expectedTtl' => 300],
        'tiny_1.jpg'       => ['expire' => 1, 'expectedTtl' => 1],
        'long_2400.jpg'    => ['expire' => 2400, 'expectedTtl' => 1800],
    ];
    foreach ($cases as $path => $case) {
        $signed = $driver->getPrivateUrl($path, $case['expire']);
        $actualTtl = readQiniuFileCacheTtl('qiniu_private_url_' . md5('test-bucket|https://cdn.qiniu.example|' . $case['expire'] . '|' . $path));
        assertQiniuPrivateUrl($signed !== '', "用例 {$path} 返回 URL 不应为空");
        assertQiniuPrivateUrl($actualTtl === $case['expectedTtl'] && $actualTtl > 0, "用例 {$path} TTL 应为 {$case['expectedTtl']}，实际 {$actualTtl}");
    }

    // 3. 配置 attachment_qiniu_expire_time <= 0 或缺失时回退 3600（缓存 TTL 3000）
    foreach (['0', '-100', null] as $idx => $badExpire) {
        $cfg = $baseConfig;
        if ($badExpire === null) {
            unset($cfg['attachment_qiniu_expire_time']);
        } else {
            $cfg['attachment_qiniu_expire_time'] = $badExpire;
        }
        $d = new QiniuDriver($cfg);
        $path = "fallback_{$idx}.jpg";
        $signed = $d->getPrivateUrl($path);
        assertQiniuPrivateUrl($signed !== '', '无效过期时间回退后仍应成功签发 URL');
        assertQiniuPrivateUrl(
            readQiniuFileCacheTtl('qiniu_private_url_' . md5('test-bucket|https://cdn.qiniu.example|3600|' . $path)) === 3000,
            "无效过期时间用例 {$idx} 应回退到 3600 秒（TTL=3000）"
        );
    }

    // 4. 非图片/非视频私有文件必须附加 attname 参数并独立缓存
    $pdfUrl = $driver->getPrivateUrl('docs/report file.pdf');
    assertQiniuPrivateUrl(
        strpos($pdfUrl, 'attname=report%20file.pdf') !== false && strpos($pdfUrl, '&e=') !== false && strpos($pdfUrl, '&token=') !== false,
        '非媒体私有文件应附加 attname 并正确拼接签名参数: ' . $pdfUrl
    );
    assertQiniuPrivateUrl(
        readQiniuFileCacheTtl('qiniu_private_url_attach_' . md5('test-bucket|https://cdn.qiniu.example|1800|docs/report file.pdf')) === 1200,
        '非媒体私有文件应使用独立缓存键前缀'
    );

    // 5. 缓存键随 bucket / domain / expireTime 隔离
    $otherBucketCfg = $baseConfig;
    $otherBucketCfg['attachment_qiniu_bucket'] = 'other-bucket';
    $otherBucketDriver = new QiniuDriver($otherBucketCfg);
    $otherBucketDriver->getPrivateUrl('images/a.jpg');
    assertQiniuPrivateUrl(
        readQiniuFileCacheTtl('qiniu_private_url_' . md5('other-bucket|https://cdn.qiniu.example|1800|images/a.jpg')) === 1200,
        '不同 bucket 应写入独立缓存键'
    );

    $otherDomainCfg = $baseConfig;
    $otherDomainCfg['attachment_qiniu_domain'] = 'https://other.qiniu.example/';
    $otherDomainDriver = new QiniuDriver($otherDomainCfg);
    $otherDomainUrl = $otherDomainDriver->getPrivateUrl('images/a.jpg');
    assertQiniuPrivateUrl(strpos($otherDomainUrl, 'https://other.qiniu.example/') === 0, '不同 domain 不得命中旧缓存');

    $driver->getPrivateUrl('images/a.jpg', 900);
    assertQiniuPrivateUrl(
        readQiniuFileCacheTtl('qiniu_private_url_' . md5('test-bucket|https://cdn.qiniu.example|900|images/a.jpg')) === 300,
        '不同 expireTime 应写入独立缓存键且 TTL=300'
    );

    // 6. buildObjectKey 格式与唯一性
    $keyMethod = new ReflectionMethod(QiniuDriver::class, 'buildObjectKey');
    $keyMethod->setAccessible(true);
    $key1 = $keyMethod->invoke($driver, 'file', 'report.pdf', 'pdf');
    $key2 = $keyMethod->invoke($driver, 'file', 'report.pdf', 'pdf');
    assertQiniuPrivateUrl(
        preg_match('#^file/\d{4}/\d{2}/\d{2}/\d{6}_[a-f0-9]{16}\.pdf$#', $key1) === 1,
        'Qiniu 对象键格式应符合模板与强随机后缀: ' . $key1
    );
    assertQiniuPrivateUrl($key1 !== $key2, '连续生成的对象键不得重复');

    $emptyTplCfg = $baseConfig;
    $emptyTplCfg['attachment_direct_file_dir_template'] = '';
    $emptyTplDriver = new QiniuDriver($emptyTplCfg);
    $emptyTplKey = $keyMethod->invoke($emptyTplDriver, 'file', 'report.pdf', 'pdf');
    assertQiniuPrivateUrl(
        preg_match('#^file/\d{4}/\d{2}/\d{2}/\d{6}_[a-f0-9]{16}\.pdf$#', $emptyTplKey) === 1,
        '空模板时 Qiniu buildObjectKey 应回退默认模板: ' . $emptyTplKey
    );

    echo "qiniu_driver_private_url_test passed\n";
} catch (\Throwable $e) {
    fwrite(STDERR, 'FAILED: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    $exitCode = 1;
} finally {
    if (is_array($originalCacheConfig)) {
        Config::set($originalCacheConfig, 'cache');
    }
    restore_error_handler();
    if (is_dir($tempCacheDir)) {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tempCacheDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($tempCacheDir);
    }
}

exit($exitCode);
