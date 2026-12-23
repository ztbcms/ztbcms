<?php

declare(strict_types=1);

use app\api\controller\Upload as UploadApi;
use app\common\libs\upload\AliyunDriver;
use app\common\libs\upload\LocalDriver;
use app\common\libs\upload\QiniuDriver;
use app\common\libs\upload\UploadDriver;
use app\common\model\upload\AttachmentModel;
use app\common\service\upload\UploadService;
use OSS\OssClient;
use Qiniu\Auth;
use think\App;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;
use think\Request;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

error_reporting(E_ALL);

set_error_handler(
    function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

function assertSizeTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

function assertSizeSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            '断言失败: ' . $message . ' | 期望=' . var_export($expected, true) . ' 实际=' . var_export($actual, true)
        );
    }
}

/**
 * 模拟可控制存在性、文件大小与记录删除行为的驱动
 */
class SizeLimitMockDriver extends UploadDriver
{
    /** @var array<string, int|null> */
    public array $sizes = [];

    /** @var array<string, bool> */
    public array $existing = [];

    /** @var array<int, string> */
    public array $deleted = [];

    /** @var int */
    public int $lastMaxFileSize = -1;

    public function upload(AttachmentModel $attachmentModel): bool
    {
        return false;
    }

    public function delete(string $filePath): bool
    {
        $this->deleted[] = $filePath;
        unset($this->existing[$filePath], $this->sizes[$filePath]);
        return true;
    }

    public function getPublicUrl(string $filePath): string
    {
        return 'https://oss.example.test/' . $filePath;
    }

    public function getPrivateUrl(string $filePath, int $expireSeconds = 3600): string
    {
        return 'https://oss.example.test/' . $filePath . '?sig=ok';
    }

    public function exists(string $filePath): bool
    {
        return !empty($this->existing[$filePath]);
    }

    public function getFileSize(string $filePath): ?int
    {
        return array_key_exists($filePath, $this->sizes) ? $this->sizes[$filePath] : null;
    }

    public function supportsDirectUpload(): bool
    {
        return true;
    }

    public function getUploadCredential(string $module = 'file', string $filename = '', string $fileext = '', int $maxFileSize = 0): array
    {
        $this->lastMaxFileSize = $maxFileSize;
        $key = $this->buildObjectKey($module, $filename, $fileext);
        return [
            'driver'     => AttachmentModel::DRIVER_ALIYUN,
            'module'     => $module,
            'fileext'    => UploadService::normalizeFileExt($fileext, $filename),
            'file_dir'   => dirname($key) . '/',
            'object_key' => $key,
            'expireTime' => time() + 1800,
        ];
    }
}

class SizeLimitMockService extends UploadService
{
    public function __construct(string $driverName, UploadDriver $driver)
    {
        $this->driverName = $driverName;
        $this->driver = $driver;
    }
}

class SizeLimitTestableApi extends UploadApi
{
    public UploadDriver $mockDriver;

    protected function createUploadService(string $driver): UploadService
    {
        return new SizeLimitMockService($driver, $this->mockDriver);
    }
}

class FakeMetaOssClient extends OssClient
{
    /** @var array|\Throwable */
    public $metaResult;

    public function __construct()
    {
    }

    public function getObjectMeta($bucket, $object, $options = null)
    {
        if ($this->metaResult instanceof \Throwable) {
            throw $this->metaResult;
        }
        return $this->metaResult;
    }
}

class FakeMetaAliyunDriver extends AliyunDriver
{
    public FakeMetaOssClient $fakeClient;

    public function __construct(array $config, FakeMetaOssClient $fakeClient)
    {
        $this->fakeClient = $fakeClient;
        parent::__construct($config);
    }

    protected function createOssClient(): OssClient
    {
        return $this->fakeClient;
    }
}

/**
 * 构造注入认证身份与参数的请求并调用控制器方法
 *
 * @param App               $app      应用实例
 * @param SizeLimitTestableApi $api   控制器实例
 * @param string            $method   控制器方法名
 * @param string            $httpVerb 请求方法
 * @param array             $params   请求参数
 * @param array             $auth     JWT 载荷
 * @return array
 */
function callSizeLimitApi(App $app, SizeLimitTestableApi $api, string $method, string $httpVerb, array $params, array $auth): array
{
    $request = new Request();
    $request->withServer([
        'REQUEST_METHOD' => strtoupper($httpVerb),
        'REMOTE_ADDR'    => '127.0.0.1',
        'HTTP_HOST'      => 'localhost',
    ]);
    $request->setMethod(strtoupper($httpVerb));
    if (strtoupper($httpVerb) === 'GET') {
        $request->withGet($params);
    } else {
        $request->withPost($params);
    }
    $request->authorization = $auth;
    $app->instance('request', $request);
    $response = $api->$method();
    $decoded = json_decode($response->getContent(), true);
    assertSizeTrue(is_array($decoded), '响应应为 JSON 数组');
    return $decoded;
}

$tmpRoot = sys_get_temp_dir() . '/ztbcms_direct_size_test_' . uniqid('', true) . DIRECTORY_SEPARATOR;
$cacheDir = $tmpRoot . 'cache' . DIRECTORY_SEPARATOR;
@mkdir($cacheDir, 0777, true);
$exitCode = 0;

try {
    $app = new App(dirname(__DIR__));
    $app->setRuntimePath($tmpRoot);
    $app->initialize();
    configureIsolatedTestFileCache($cacheDir);

    Config::set([
        'default'         => 'sqlite',
        'auto_timestamp'  => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'sqlite' => [
                'type'          => 'sqlite',
                'database'      => ':memory:',
                'prefix'        => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Db::execute('CREATE TABLE config (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        varname VARCHAR(128) NOT NULL DEFAULT "",
        info VARCHAR(255) NOT NULL DEFAULT "",
        groupid INTEGER NOT NULL DEFAULT 1,
        value TEXT
    )');
    Db::execute('CREATE TABLE attachment (
        aid INTEGER PRIMARY KEY AUTOINCREMENT,
        module VARCHAR(32) NOT NULL DEFAULT "",
        filename VARCHAR(255) NOT NULL DEFAULT "",
        filepath VARCHAR(512) NOT NULL DEFAULT "",
        fileurl VARCHAR(1024) NOT NULL DEFAULT "",
        filethumb VARCHAR(1024) NOT NULL DEFAULT "",
        filesize INTEGER NOT NULL DEFAULT 0,
        fileext VARCHAR(32) NOT NULL DEFAULT "",
        is_private INTEGER NOT NULL DEFAULT 0,
        user_id INTEGER NOT NULL DEFAULT 0,
        user_type VARCHAR(32) NOT NULL DEFAULT "",
        group_id INTEGER NOT NULL DEFAULT 0,
        upload_ip VARCHAR(64) NOT NULL DEFAULT "",
        hash VARCHAR(64) NOT NULL DEFAULT "",
        driver VARCHAR(32) NOT NULL DEFAULT "Local",
        create_time INTEGER NOT NULL DEFAULT 0,
        update_time INTEGER NOT NULL DEFAULT 0,
        delete_time INTEGER NOT NULL DEFAULT 0
    )');

    Db::name('config')->insertAll([
        ['varname' => 'attachment_driver', 'value' => 'Aliyun'],
        ['varname' => 'uploadmaxsize', 'value' => '2048'],
        ['varname' => 'qtuploadmaxsize', 'value' => '100'],
        ['varname' => 'uploadallowext', 'value' => 'jpg|png|pdf'],
        ['varname' => 'qtuploadallowext', 'value' => 'jpg|png|pdf'],
    ]);
    Cache::clear();

    // 1. 反射验证 UploadDriver::exists() 与 getFileSize() 均为 abstract
    $refDriver = new ReflectionClass(UploadDriver::class);
    assertSizeTrue($refDriver->getMethod('exists')->isAbstract(), 'UploadDriver::exists() 必须为 abstract');
    assertSizeTrue($refDriver->getMethod('getFileSize')->isAbstract(), 'UploadDriver::getFileSize() 必须为 abstract');

    $mockDriver = new SizeLimitMockDriver([]);
    $api = new SizeLimitTestableApi($app);
    $api->mockDriver = $mockDriver;
    $userAuth = ['uid' => 10, 'user_type' => 'user'];
    $adminAuth = ['uid' => 1, 'user_type' => 'admin'];

    // 2. getDirectUploadCredential 将当前用户类型的最大字节数传入驱动
    $credUser = callSizeLimitApi($app, $api, 'getDirectUploadCredential', 'GET', ['filename' => 'a.jpg', 'driver' => 'Aliyun'], $userAuth);
    assertSizeTrue($credUser['status'] === true, 'user 获取凭证应成功');
    assertSizeSame(100 * 1024, $mockDriver->lastMaxFileSize, 'user 凭证应传入 qtuploadmaxsize=100KB');

    $credAdmin = callSizeLimitApi($app, $api, 'getDirectUploadCredential', 'GET', ['filename' => 'a.jpg', 'driver' => 'Aliyun'], $adminAuth);
    assertSizeTrue($credAdmin['status'] === true, 'admin 获取凭证应成功');
    assertSizeSame(2048 * 1024, $mockDriver->lastMaxFileSize, 'admin 凭证应传入 uploadmaxsize=2048KB');

    // 3. 存储端无法获取大小（null）时拒绝入库且不消费票据；恢复后同票据可重试成功，且入库 filesize 取存储端真实大小
    $pathOk = 'image/2026/12/23/real_size.jpg';
    $ticketOk = UploadService::issueDirectUploadTicket(10, 'user', 'Aliyun', $pathOk, 'image');
    $mockDriver->existing[$pathOk] = true;
    $mockDriver->sizes[$pathOk] = null;

    $respNull = callSizeLimitApi($app, $api, 'saveDirectUploadRecord', 'POST', [
        'filepath'      => $pathOk,
        'filename'      => 'real_size.jpg',
        'filesize'      => 1,
        'upload_ticket' => $ticketOk,
        'driver'        => 'Aliyun',
        'module'        => 'image',
    ], $userAuth);
    assertSizeTrue($respNull['status'] === false && strpos((string) $respNull['msg'], '无法获取文件信息') !== false, 'getFileSize=null 应报错: ' . json_encode($respNull, JSON_UNESCAPED_UNICODE));
    assertSizeTrue(UploadService::inspectDirectUploadTicket($ticketOk) !== null, 'getFileSize=null 时不得消费票据');

    $mockDriver->sizes[$pathOk] = 20480;
    $respOk = callSizeLimitApi($app, $api, 'saveDirectUploadRecord', 'POST', [
        'filepath'      => $pathOk,
        'filename'      => 'real_size.jpg',
        'filesize'      => 9,
        'upload_ticket' => $ticketOk,
        'driver'        => 'Aliyun',
        'module'        => 'image',
    ], $userAuth);
    assertSizeTrue($respOk['status'] === true, '恢复后同票据重试应入库成功');
    $savedRow = AttachmentModel::where('filepath', $pathOk)->find();
    assertSizeTrue(!empty($savedRow), '应已写入附件记录');
    assertSizeSame(20480, (int) $savedRow->filesize, '入库 filesize 必须取存储端真实大小，而非客户端上报的 9');
    assertSizeTrue(UploadService::inspectDirectUploadTicket($ticketOk) === null, '成功后票据应已消费');

    // 4. 超限对象：删除物理对象、消费票据、拒绝入库
    $pathBig = 'image/2026/12/23/too_big.jpg';
    $ticketBig = UploadService::issueDirectUploadTicket(10, 'user', 'Aliyun', $pathBig, 'image');
    $mockDriver->existing[$pathBig] = true;
    $mockDriver->sizes[$pathBig] = 100 * 1024 + 1;

    $respBig = callSizeLimitApi($app, $api, 'saveDirectUploadRecord', 'POST', [
        'filepath'      => $pathBig,
        'filename'      => 'too_big.jpg',
        'filesize'      => 100,
        'upload_ticket' => $ticketBig,
        'driver'        => 'Aliyun',
        'module'        => 'image',
    ], $userAuth);
    assertSizeTrue($respBig['status'] === false && strpos((string) $respBig['msg'], '文件大小不能超过') !== false, '超限对象应拒绝入库');
    assertSizeTrue(in_array($pathBig, $mockDriver->deleted, true), '超限未入库对象应被删除');
    assertSizeTrue(UploadService::inspectDirectUploadTicket($ticketBig) === null, '超限处理后票据应已消费');
    assertSizeTrue(empty(AttachmentModel::where('filepath', $pathBig)->find()), '超限对象不得写入数据库');

    // 5. 同用户已有存量记录但存储端超限：消费票据并拒绝，但不得删除存量记录物理文件
    $pathExisting = 'image/2026/12/23/existing_big.jpg';
    $existingModel = new AttachmentModel();
    $existingModel->user_id = 10;
    $existingModel->user_type = 'user';
    $existingModel->driver = 'Aliyun';
    $existingModel->module = 'image';
    $existingModel->filename = 'existing_big.jpg';
    $existingModel->filepath = $pathExisting;
    $existingModel->fileurl = 'https://oss.example.test/' . $pathExisting;
    $existingModel->filesize = 1024;
    $existingModel->fileext = 'jpg';
    $existingModel->save();

    $ticketExisting = UploadService::issueDirectUploadTicket(10, 'user', 'Aliyun', $pathExisting, 'image');
    $mockDriver->existing[$pathExisting] = true;
    $mockDriver->sizes[$pathExisting] = 100 * 1024 + 50;
    $mockDriver->deleted = [];

    $respExisting = callSizeLimitApi($app, $api, 'saveDirectUploadRecord', 'POST', [
        'filepath'      => $pathExisting,
        'filename'      => 'existing_big.jpg',
        'filesize'      => 100,
        'upload_ticket' => $ticketExisting,
        'driver'        => 'Aliyun',
        'module'        => 'image',
    ], $userAuth);
    assertSizeTrue($respExisting['status'] === false, '超限请求应拒绝');
    assertSizeTrue(!in_array($pathExisting, $mockDriver->deleted, true), '已有归属记录的物理文件不得被误删');
    assertSizeTrue(UploadService::inspectDirectUploadTicket($ticketExisting) === null, '超限票据应被消费');

    // 6. QiniuDriver::buildUploadPolicy 与生成上传 Token 中的 fsizeLimit
    $qiniuDriver = new QiniuDriver([
        'attachment_qiniu_access_key'  => 'ak-test',
        'attachment_qiniu_secret_key'  => 'sk-test',
        'attachment_qiniu_bucket'      => 'bucket-test',
        'attachment_qiniu_domain'      => 'https://qiniu.example.test',
        'attachment_qiniu_expire_time' => '1800',
    ]);
    $policyMethod = new ReflectionMethod(QiniuDriver::class, 'buildUploadPolicy');
    $policyMethod->setAccessible(true);
    $policyWithLimit = $policyMethod->invoke($qiniuDriver, 'image/a.jpg', 102400);
    assertSizeSame(102400, $policyWithLimit['fsizeLimit'] ?? null, 'buildUploadPolicy 应写入 fsizeLimit');
    $policyNoLimit = $policyMethod->invoke($qiniuDriver, 'image/a.jpg', 0);
    assertSizeTrue(!array_key_exists('fsizeLimit', $policyNoLimit), 'maxFileSize=0 时不应写入 fsizeLimit');

    $auth = new Auth('ak-test', 'sk-test');
    $token = $auth->uploadToken('bucket-test', 'image/a.jpg', 1800, $policyWithLimit);
    $tokenParts = explode(':', $token);
    assertSizeSame(3, count($tokenParts), '七牛上传 Token 应为 3 段格式');
    $decodedPolicyJson = base64_decode(strtr($tokenParts[2], '-_', '+/'), true);
    $decodedPolicy = json_decode((string) $decodedPolicyJson, true);
    assertSizeSame(102400, $decodedPolicy['fsizeLimit'] ?? null, '七牛 Token policy 段应包含 fsizeLimit');

    // 7. AliyunDriver::getFileSize()（大小写不敏感 Content-Length、缺失、异常）
    $metaClient = new FakeMetaOssClient();
    $aliyunDriver = new FakeMetaAliyunDriver([
        'attachment_aliyun_key_id'     => 'ak',
        'attachment_aliyun_key_secret' => 'sk',
        'attachment_aliyun_endpoint'   => 'oss-cn-hangzhou.aliyuncs.com',
        'attachment_aliyun_bucket'     => 'b',
    ], $metaClient);
    $metaClient->metaResult = ['Content-Length' => '4096'];
    assertSizeSame(4096, $aliyunDriver->getFileSize('image/a.jpg'), 'Aliyun getFileSize 应解析大小写不敏感的 Content-Length');
    $metaClient->metaResult = ['content-length' => '0'];
    assertSizeSame(0, $aliyunDriver->getFileSize('image/empty.jpg'), '0 字节对象应返回 0');
    $metaClient->metaResult = ['content-length' => 'invalid'];
    assertSizeSame(null, $aliyunDriver->getFileSize('image/bad.jpg'), '非法 content-length 应返回 null');
    $metaClient->metaResult = [];
    assertSizeSame(null, $aliyunDriver->getFileSize('image/missing.jpg'), '缺少 content-length 应返回 null');
    $metaClient->metaResult = new RuntimeException('network error');
    assertSizeSame(null, $aliyunDriver->getFileSize('image/err.jpg'), '异常时应返回 null');
    assertSizeSame(null, $aliyunDriver->getFileSize('  '), '空路径应返回 null');

    // 8. LocalDriver::getFileSize() 空路径与异常安全
    $localDriver = new LocalDriver([]);
    assertSizeSame(null, $localDriver->getFileSize(''), 'Local 空路径 getFileSize 应返回 null');
    assertSizeSame(null, $localDriver->getFileSize('../outside.txt'), 'Local 越权路径 getFileSize 应返回 null');

    // 9. UploadDriver::parseNonNegativeFileSize() 边界
    $parseSize = new ReflectionMethod(UploadDriver::class, 'parseNonNegativeFileSize');
    $parseSize->setAccessible(true);
    assertSizeSame(0, $parseSize->invoke(null, '000'), '000 应解析为 0');
    assertSizeSame(512, $parseSize->invoke(null, '0512'), '0512 应解析为 512');
    assertSizeSame(null, $parseSize->invoke(null, -1), '负数应返回 null');
    assertSizeSame(null, $parseSize->invoke(null, '12abc'), '非法后缀字符串应返回 null');
    assertSizeSame(null, $parseSize->invoke(null, '99999999999999999999999'), '溢出数值应返回 null');

    echo "api_upload_direct_size_limit_test passed\n";
} catch (\Throwable $e) {
    fwrite(STDERR, 'FAILED: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    $exitCode = 1;
} finally {
    restore_error_handler();
    if (is_dir($tmpRoot)) {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tmpRoot, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($tmpRoot);
    }
}

exit($exitCode);
