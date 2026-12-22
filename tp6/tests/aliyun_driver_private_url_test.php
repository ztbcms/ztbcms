<?php

use app\common\libs\upload\AliyunDriver;
use OSS\OssClient;
use think\App;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Log;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

$app = new App(dirname(__DIR__));
$app->initialize();

error_reporting(E_ALL);

set_error_handler(
    /**
     * 将 PHP 警告与提示转换为异常
     *
     * @param int $severity 错误级别
     * @param string $message 错误信息
     * @param string $file 错误文件
     * @param int $line 错误行号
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
 * @param bool $condition 条件结果
 * @param string $message 失败提示
 * @return void
 */
function assertAliyunPrivateUrl(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * 模拟 OssClient，记录 signUrl 收到的有效期参数
 */
class FakeSignUrlOssClient extends OssClient
{
    /** @var array */
    public $signCalls = [];

    /**
     * 跳过真实 OSS 凭证校验
     */
    public function __construct()
    {
    }

    /**
     * 记录签发参数并返回固定格式签名 URL
     *
     * @param string $bucket
     * @param string $object
     * @param int $timeout
     * @param string $method
     * @param array|null $options
     * @return string
     */
    public function signUrl($bucket, $object, $timeout = 60, $method = self::OSS_HTTP_GET, $options = null)
    {
        $this->signCalls[] = [
            'bucket' => $bucket,
            'object' => $object,
            'timeout' => (int) $timeout,
        ];

        return sprintf('https://%s.example/%s?expires=%d', $bucket, $object, (int) $timeout);
    }
}

/**
 * 覆写 createOssClient 以注入模拟 OSS 客户端
 */
class TestableAliyunDriver extends AliyunDriver
{
    /** @var FakeSignUrlOssClient */
    public $fakeClient;

    /** @var array|null */
    public $fakeStsCredentials = null;

    /** @var \Throwable|null */
    public $fakeStsException = null;

    /** @var string */
    public $capturedRegionId = '';

    public function __construct(array $config, FakeSignUrlOssClient $fakeClient)
    {
        $this->fakeClient = $fakeClient;
        parent::__construct($config);
    }

    /**
     * 返回模拟 OSS 客户端
     *
     * @return OssClient
     */
    protected function createOssClient(): OssClient
    {
        return $this->fakeClient;
    }

    /**
     * 返回模拟 STS 凭证或抛出模拟异常
     *
     * @param string $policy STS 会话策略
     * @return array
     * @throws \Throwable
     */
    protected function requestStsCredentials(string $policy): array
    {
        $this->capturedRegionId = $this->regionId;
        if ($this->fakeStsException !== null) {
            throw $this->fakeStsException;
        }
        return $this->fakeStsCredentials ?? [];
    }
}

/**
 * 从 ThinkPHP File 缓存文件中读取实际写入的过期 TTL（秒）
 *
 * @param string $cacheKey
 * @return int
 */
function readFileCacheTtl(string $cacheKey): int
{
    $store = Cache::store();
    $method = new ReflectionMethod($store, 'getCacheKey');
    $method->setAccessible(true);
    $filename = $method->invoke($store, $cacheKey);
    assertAliyunPrivateUrl(is_string($filename) && is_file($filename), '缓存文件必须存在: ' . (string) $filename);

    $content = file_get_contents($filename);
    assertAliyunPrivateUrl(is_string($content) && strlen($content) >= 20, '缓存文件内容格式异常');

    return (int) substr($content, 8, 12);
}

$originalCacheConfig = Config::get('cache');
$tempCacheDir = sys_get_temp_dir() . '/ztbcms_aliyun_private_url_test_' . uniqid('', true);
if (!is_dir($tempCacheDir)) {
    mkdir($tempCacheDir, 0777, true);
}

try {
    configureIsolatedTestFileCache($tempCacheDir, ['data_compress' => false]);
    Cache::clear();

    $baseConfig = [
        'attachment_aliyun_key_id' => 'test-ak',
        'attachment_aliyun_key_secret' => 'test-sk',
        'attachment_aliyun_endpoint' => 'oss-cn-hangzhou.aliyuncs.com',
        'attachment_aliyun_bucket' => 'test-bucket',
        'attachment_aliyun_privilege' => '2',
        'attachment_aliyun_expire_time' => '1800',
    ];

    // 1. 不传 $expireSeconds 时应使用配置项 attachment_aliyun_expire_time (1800)，缓存 TTL 应为 1200，且命中缓存不再重复签发
    $fakeClient1 = new FakeSignUrlOssClient();
    $driver1 = new TestableAliyunDriver($baseConfig, $fakeClient1);
    $url1 = $driver1->getPrivateUrl('a.jpg');
    $url1Cached = $driver1->getPrivateUrl('a.jpg');

    assertAliyunPrivateUrl(count($fakeClient1->signCalls) === 1, '第二次调用应命中缓存，不应重复调用 signUrl');
    assertAliyunPrivateUrl($fakeClient1->signCalls[0]['timeout'] === 1800, '默认过期时间应取配置 attachment_aliyun_expire_time=1800');
    assertAliyunPrivateUrl($url1 === 'https://test-bucket.example/a.jpg?expires=1800' && $url1Cached === $url1, '返回值应为签发 URL 并与缓存一致');
    assertAliyunPrivateUrl(readFileCacheTtl('aliyun_private_url_' . md5('test-bucket|oss-cn-hangzhou.aliyuncs.com|1800|a.jpg')) === 1200, '1800 秒对应的缓存 TTL 应为 1200');

    // 2. 显式传入不同 expireSeconds（包含小于等于 600 秒与极小值 1 秒），验证签名时长与正整数缓存 TTL
    $cases = [
        'short_300.jpg' => ['expire' => 300, 'expectedTtl' => 150],
        'boundary_600.jpg' => ['expire' => 600, 'expectedTtl' => 300],
        'tiny_1.jpg' => ['expire' => 1, 'expectedTtl' => 1],
        'long_2400.jpg' => ['expire' => 2400, 'expectedTtl' => 1800],
    ];
    foreach ($cases as $path => $case) {
        $fakeClient = new FakeSignUrlOssClient();
        $driver = new TestableAliyunDriver($baseConfig, $fakeClient);
        $signed = $driver->getPrivateUrl($path, $case['expire']);
        $actualTtl = readFileCacheTtl('aliyun_private_url_' . md5('test-bucket|oss-cn-hangzhou.aliyuncs.com|' . $case['expire'] . '|' . $path));

        assertAliyunPrivateUrl(count($fakeClient->signCalls) === 1, "用例 {$path} 应签发一次");
        assertAliyunPrivateUrl($fakeClient->signCalls[0]['timeout'] === $case['expire'], "用例 {$path} signUrl 超时应为 {$case['expire']}");
        assertAliyunPrivateUrl($signed === "https://test-bucket.example/{$path}?expires={$case['expire']}", "用例 {$path} 返回 URL 异常");
        assertAliyunPrivateUrl($actualTtl === $case['expectedTtl'] && $actualTtl > 0, "用例 {$path} 缓存 TTL 应为 {$case['expectedTtl']}，实际为 {$actualTtl}");
    }

    // 3. 配置 attachment_aliyun_expire_time 为 0、负数或未设置时回退 3600 秒
    foreach (['0', '-100', null] as $idx => $invalidExpire) {
        $cfg = $baseConfig;
        if ($invalidExpire === null) {
            unset($cfg['attachment_aliyun_expire_time']);
        } else {
            $cfg['attachment_aliyun_expire_time'] = $invalidExpire;
        }
        $path = "fallback_{$idx}.jpg";
        $fakeClient = new FakeSignUrlOssClient();
        $driver = new TestableAliyunDriver($cfg, $fakeClient);
        $driver->getPrivateUrl($path);

        assertAliyunPrivateUrl($fakeClient->signCalls[0]['timeout'] === 3600, "无效配置 {$path} 应回退到 3600 秒");
        assertAliyunPrivateUrl(readFileCacheTtl('aliyun_private_url_' . md5('test-bucket|oss-cn-hangzhou.aliyuncs.com|3600|' . $path)) === 3000, "回退 3600 秒时缓存 TTL 应为 3000");
    }

    // 4. 真实 OssClient 离线签名校验：非媒体文件（如 PDF）应生成带 response-content-disposition=attachment 的 URL 且独立缓存
    $realDriver = new AliyunDriver($baseConfig);
    $pdfUrl = $realDriver->getPrivateUrl('docs/report.pdf');
    assertAliyunPrivateUrl($pdfUrl !== '', '真实 SDK 签发 PDF 私有链接不应为空');
    assertAliyunPrivateUrl(
        strpos($pdfUrl, 'response-content-disposition=attachment') !== false,
        '非媒体私有文件签名链接必须包含 response-content-disposition=attachment: ' . $pdfUrl
    );
    assertAliyunPrivateUrl(
        readFileCacheTtl('aliyun_private_url_attach_' . md5('test-bucket|oss-cn-hangzhou.aliyuncs.com|1800|docs/report.pdf')) === 1200,
        '非媒体附件应使用包含 bucket/endpoint/expireTime 的独立缓存键'
    );
    $imgRealUrl = $realDriver->getPrivateUrl('images/photo.jpg');
    assertAliyunPrivateUrl(
        $imgRealUrl !== '' && strpos($imgRealUrl, 'response-content-disposition=attachment') === false,
        '普通图片私有链接不应强制附加 attachment 下载头'
    );

    // 5. 缓存键按 bucket / endpoint / expireTime 隔离
    $otherBucketCfg = $baseConfig;
    $otherBucketCfg['attachment_aliyun_bucket'] = 'other-bucket';
    $fakeOtherBucket = new FakeSignUrlOssClient();
    $otherBucketDriver = new TestableAliyunDriver($otherBucketCfg, $fakeOtherBucket);
    $otherBucketUrl = $otherBucketDriver->getPrivateUrl('a.jpg');
    assertAliyunPrivateUrl(count($fakeOtherBucket->signCalls) === 1, '不同 bucket 不得命中旧缓存');
    assertAliyunPrivateUrl(strpos($otherBucketUrl, 'other-bucket') !== false, '应返回新 bucket 的签名 URL');

    $otherEndpointCfg = $baseConfig;
    $otherEndpointCfg['attachment_aliyun_endpoint'] = 'oss-cn-shanghai.aliyuncs.com';
    $fakeOtherEndpoint = new FakeSignUrlOssClient();
    $otherEndpointDriver = new TestableAliyunDriver($otherEndpointCfg, $fakeOtherEndpoint);
    $otherEndpointDriver->getPrivateUrl('a.jpg');
    assertAliyunPrivateUrl(count($fakeOtherEndpoint->signCalls) === 1, '不同 endpoint 不得命中旧缓存');

    $fakeOtherExpire = new FakeSignUrlOssClient();
    $otherExpireDriver = new TestableAliyunDriver($baseConfig, $fakeOtherExpire);
    $otherExpireDriver->getPrivateUrl('a.jpg', 900);
    assertAliyunPrivateUrl(count($fakeOtherExpire->signCalls) === 1 && $fakeOtherExpire->signCalls[0]['timeout'] === 900, '不同 expireTime 不得命中旧缓存');

    // 5b. 同一 bucket/host/对象/有效期仅切换 HTTP 与 HTTPS 协议时不得复用旧协议缓存
    $httpCfg = $baseConfig;
    $httpCfg['attachment_aliyun_endpoint'] = 'http://oss-cn-hangzhou.aliyuncs.com';
    $httpsCfg = $baseConfig;
    $httpsCfg['attachment_aliyun_endpoint'] = 'https://oss-cn-hangzhou.aliyuncs.com';
    $httpDriver = new AliyunDriver($httpCfg);
    $httpsDriver = new AliyunDriver($httpsCfg);
    $httpSigned = $httpDriver->getPrivateUrl('scheme/test.jpg');
    $httpsSigned = $httpsDriver->getPrivateUrl('scheme/test.jpg');
    assertAliyunPrivateUrl(strpos($httpSigned, 'http://') === 0, 'HTTP endpoint 应生成 http:// 签名链接: ' . $httpSigned);
    assertAliyunPrivateUrl(strpos($httpsSigned, 'https://') === 0, '切换 HTTPS endpoint 后不得命中 HTTP 缓存: ' . $httpsSigned);

    // 6. normalizeRegionId 与 resolveOssSdkRegion 规范化校验
    $regionCases = [
        'oss-cn-hangzhou.aliyuncs.com'                  => 'cn-hangzhou',
        'https://oss-cn-hangzhou-internal.aliyuncs.com' => 'cn-hangzhou',
        'http://OSS-CN-SHANGHAI-INTERNAL.ALIYUNCS.COM/' => 'cn-shanghai',
        'https://oss-ap-southeast-1.aliyuncs.com/path'  => 'ap-southeast-1',
        'cn-beijing'                                    => 'cn-beijing',
        ''                                              => '',
    ];
    foreach ($regionCases as $input => $expected) {
        $actual = AliyunDriver::normalizeRegionId($input);
        assertAliyunPrivateUrl(
            $actual === $expected,
            "normalizeRegionId('{$input}') 应返回 '{$expected}'，实际 '{$actual}'"
        );
    }
    assertAliyunPrivateUrl(AliyunDriver::resolveOssSdkRegion('cn-hangzhou') === 'oss-cn-hangzhou', '前端 OSS SDK region 应包含 oss- 前缀');
    assertAliyunPrivateUrl(AliyunDriver::resolveOssSdkRegion('oss-cn-hangzhou') === 'oss-cn-hangzhou', '已有 oss- 前缀时不得重复拼接');
    assertAliyunPrivateUrl(AliyunDriver::resolveOssSdkRegion('') === '', '空 regionId 应返回空串');

    // 6b. STS 请求使用无 oss- 前缀的 regionId，返回给前端的 region 保留 oss- 前缀
    $stsCfg = $baseConfig;
    $stsCfg['attachment_aliyun_endpoint'] = 'https://oss-cn-hangzhou-internal.aliyuncs.com';
    $stsCfg['attachment_aliyun_sts_role_arn'] = 'acs:ram::123456:role/upload';
    $stsDriver = new TestableAliyunDriver($stsCfg, new FakeSignUrlOssClient());
    $stsDriver->fakeStsCredentials = [
        'AccessKeyId'     => 'STS.test',
        'AccessKeySecret' => 'secret-test',
        'SecurityToken'   => 'token-test',
        'Expiration'      => '2030-01-01T00:00:00Z',
    ];
    $cred = $stsDriver->getUploadCredential('image', 'photo.jpg', 'jpg');
    assertAliyunPrivateUrl($stsDriver->capturedRegionId === 'cn-hangzhou', 'STS 请求 regionId 应为 cn-hangzhou');
    assertAliyunPrivateUrl(($cred['region'] ?? '') === 'oss-cn-hangzhou', '直传凭证 region 应为 oss-cn-hangzhou');

    // 6c. STS 异常日志必须保留脱敏上下文，且不得泄露 AK/SK
    $originalLogConfig = Config::get('log');
    try {
        Config::set([
            'default'  => 'test_aliyun_sts_log',
            'channels' => [
                'test_aliyun_sts_log' => [
                    'type' => 'File',
                    'path' => $tempCacheDir . '/logs',
                ],
            ],
        ], 'log');
        $capturedLogs = [];
        Log::listen(function ($event) use (&$capturedLogs): void {
            if (isset($event->log)) {
                $capturedLogs[] = $event->log;
            }
        });
        $stsFailDriver = new TestableAliyunDriver($stsCfg, new FakeSignUrlOssClient());
        $stsFailDriver->fakeStsException = new RuntimeException('boom ak=test-ak sk=test-sk', 403);
        $failCred = $stsFailDriver->getUploadCredential('image', 'photo.jpg', 'jpg');
        assertAliyunPrivateUrl($failCred === [], 'STS 异常时应返回空数组');
        $flatLog = json_encode($capturedLogs, JSON_UNESCAPED_UNICODE);
        assertAliyunPrivateUrl(
            is_string($flatLog)
            && strpos($flatLog, 'RuntimeException') !== false
            && strpos($flatLog, 'code=403') !== false
            && strpos($flatLog, 'region=cn-hangzhou') !== false
            && strpos($flatLog, 'bucket=test-bucket') !== false
            && strpos($flatLog, 'boom ak=*** sk=***') !== false,
            'STS 异常日志应包含完整脱敏上下文: ' . (string) $flatLog
        );
        assertAliyunPrivateUrl(
            strpos($flatLog, 'test-ak') === false && strpos($flatLog, 'test-sk') === false,
            'STS 异常日志不得泄露 AK/SK'
        );
    } finally {
        Log::clear();
        if (is_array($originalLogConfig)) {
            Config::set($originalLogConfig, 'log');
        }
    }

    // 7. buildObjectKey 格式（默认模板 + 16 位 hex 强随机）、空模板回退与唯一性
    $keyMethod = new ReflectionMethod(AliyunDriver::class, 'buildObjectKey');
    $keyMethod->setAccessible(true);
    $key1 = $keyMethod->invoke($realDriver, 'image', 'photo.jpg', 'jpg');
    $key2 = $keyMethod->invoke($realDriver, 'image', 'photo.jpg', 'jpg');
    assertAliyunPrivateUrl(
        preg_match('#^image/\d{4}/\d{2}/\d{2}/\d{6}_[a-f0-9]{16}\.jpg$#', $key1) === 1,
        'Aliyun 对象键格式应符合模板与强随机后缀: ' . $key1
    );
    assertAliyunPrivateUrl($key1 !== $key2, '连续生成的对象键不得重复');

    $emptyTplCfg = $baseConfig;
    $emptyTplCfg['attachment_direct_file_dir_template'] = '   ';
    $emptyTplDriver = new AliyunDriver($emptyTplCfg);
    $emptyTplKey = $keyMethod->invoke($emptyTplDriver, 'image', 'photo.jpg', 'jpg');
    assertAliyunPrivateUrl(
        preg_match('#^image/\d{4}/\d{2}/\d{2}/\d{6}_[a-f0-9]{16}\.jpg$#', $emptyTplKey) === 1,
        '空模板应回退默认目录模板: ' . $emptyTplKey
    );

    $badTplCfg = $baseConfig;
    $badTplCfg['attachment_direct_file_dir_template'] = '{module}/../bad/';
    $badTplDriver = new AliyunDriver($badTplCfg);
    $badTplThrown = false;
    try {
        $keyMethod->invoke($badTplDriver, 'image', 'photo.jpg', 'jpg');
    } catch (\Throwable $e) {
        $badTplThrown = true;
    }
    assertAliyunPrivateUrl($badTplThrown, '非法目录模板仍应抛出异常');

    echo "aliyun_driver_private_url_test passed\n";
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
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($tempCacheDir);
    }
}
