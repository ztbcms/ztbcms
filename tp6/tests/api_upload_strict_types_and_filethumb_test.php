<?php

declare(strict_types=1);

use app\api\controller\Upload;
use app\common\libs\upload\UploadDriver;
use app\common\model\upload\AttachmentModel;
use app\common\service\upload\UploadService;
use think\App;
use think\facade\Config;
use think\facade\Db;
use think\file\UploadedFile;
use think\Request;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

$app = new App(dirname(__DIR__));
$app->initialize();

error_reporting(E_ALL);

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

/**
 * 断言条件成立
 *
 * @param bool   $condition 条件
 * @param string $message   失败消息
 * @return void
 */
function assertStrictUploadTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * 断言严格相等
 *
 * @param mixed  $expected 期望值
 * @param mixed  $actual   实际值
 * @param string $message  失败消息
 * @return void
 */
function assertStrictUploadSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            $message . ' | expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true)
        );
    }
}

/**
 * 模拟存储驱动
 */
class StrictUploadTestDriver extends UploadDriver
{
    /** @var array<string, bool> */
    public array $existing = [];

    /** @var string */
    private string $driverName;

    public function __construct(string $driverName = 'Local', array $config = [])
    {
        parent::__construct($config);
        $this->driverName = $driverName;
    }

    public function upload(AttachmentModel $attachmentModel): bool
    {
        $path = $attachmentModel->module . '/2026/12/22/' . $attachmentModel->filename;
        $attachmentModel->filepath = $path;
        $attachmentModel->fileurl = $this->getPublicUrl($path);
        $this->existing[$path] = true;
        return true;
    }

    public function delete(string $filePath): bool
    {
        unset($this->existing[$filePath]);
        return true;
    }

    public function getPublicUrl(string $filePath): string
    {
        $host = $this->driverName === 'Aliyun' ? 'https://oss.example.test/' : 'https://local.example.test/upload/';
        return $host . $filePath;
    }

    public function getPrivateUrl(string $filePath, int $expireSeconds = 3600): string
    {
        return 'https://private.example.test/' . $filePath . '?sig=ok';
    }

    public function exists(string $filePath): bool
    {
        return !empty($this->existing[$filePath]);
    }

    public function getFileSize(string $filePath): ?int
    {
        return !empty($this->existing[$filePath]) ? 1024 : null;
    }

    public function supportsDirectUpload(): bool
    {
        return true;
    }

    public function getUploadCredential(string $module = 'file', string $filename = '', string $fileext = '', int $maxFileSize = 0): array
    {
        return ['driver' => $this->driverName, 'module' => $module, 'fileext' => $fileext];
    }
}

/**
 * 可注入模拟驱动的 Upload 控制器子类
 */
class StrictUploadTestableController extends Upload
{
    /** @var array<string, StrictUploadTestDriver> */
    public array $drivers = [];

    protected function createUploadService(string $driver): UploadService
    {
        $service = (new ReflectionClass(UploadService::class))->newInstanceWithoutConstructor();
        $ref = new ReflectionObject($service);
        $driverNameProp = $ref->getProperty('driverName');
        $driverNameProp->setAccessible(true);
        $driverNameProp->setValue($service, $driver);
        $driverProp = $ref->getProperty('driver');
        $driverProp->setAccessible(true);
        $driverProp->setValue($service, $this->drivers[$driver]);
        return $service;
    }
}

/**
 * 绑定测试请求
 *
 * @param App    $app    应用实例
 * @param array  $params 请求参数
 * @param mixed  $auth   authorization 载荷
 * @param string $method HTTP 方法
 * @param array  $files  上传文件
 * @return void
 */
function bindStrictUploadRequest(App $app, array $params, $auth, string $method = 'POST', array $files = []): void
{
    if (!empty($files)) {
        $req = new class($files) extends Request {
            /** @var array<string, UploadedFile> */
            private array $mockFiles;

            public function __construct(array $mockFiles)
            {
                parent::__construct();
                $this->mockFiles = $mockFiles;
            }

            public function file(string $name = '')
            {
                if ($name === '') {
                    return $this->mockFiles;
                }
                return $this->mockFiles[$name] ?? null;
            }
        };
    } else {
        $req = new Request();
    }
    $req->withServer(['REQUEST_METHOD' => $method]);
    if ($method === 'GET') {
        $req->withGet($params);
    } else {
        $req->withPost($params);
    }
    $req->authorization = $auth;
    $app->instance('request', $req);
}

$tmpRoot = sys_get_temp_dir() . '/ztbcms_strict_upload_' . getmypid() . '_' . uniqid('', true) . '/';
$cacheDir = $tmpRoot . 'cache/';
$exitCode = 0;

try {
    mkdir($cacheDir, 0777, true);
    configureIsolatedTestFileCache($cacheDir);

    Config::set([
        'default' => 'api_upload_strict_types_test',
        'auto_timestamp' => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections' => [
            'api_upload_strict_types_test' => [
                'type' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Db::execute('CREATE TABLE config (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        varname VARCHAR(64) NOT NULL DEFAULT "",
        value TEXT NOT NULL DEFAULT ""
    )');
    Db::execute('CREATE TABLE attachment (
        aid INTEGER PRIMARY KEY AUTOINCREMENT,
        module VARCHAR(32) NOT NULL DEFAULT "",
        filename VARCHAR(255) NOT NULL DEFAULT "",
        filepath VARCHAR(512) NOT NULL DEFAULT "",
        fileurl VARCHAR(512) NOT NULL DEFAULT "",
        filethumb VARCHAR(512) NOT NULL DEFAULT "",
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
        ['varname' => 'attachment_driver', 'value' => 'Local'],
        ['varname' => 'qtuploadmaxsize', 'value' => '10240'],
        ['varname' => 'qtuploadallowext', 'value' => 'jpg|jpeg|png|gif|mp4|pdf'],
        ['varname' => 'uploadmaxsize', 'value' => '10240'],
        ['varname' => 'uploadallowext', 'value' => 'jpg|jpeg|png|gif|mp4|pdf'],
    ]);

    $localDriver = new StrictUploadTestDriver('Local');
    $aliyunDriver = new StrictUploadTestDriver('Aliyun');
    $controller = new StrictUploadTestableController($app);
    $controller->drivers = [
        'Local' => $localDriver,
        'Aliyun' => $aliyunDriver,
    ];

    // 1. Reflection 检查控制器方法全部为 public
    foreach (['getUploadConfig', 'upload', 'uploadLocalDirect', 'getDirectUploadCredential', 'saveDirectUploadRecord'] as $action) {
        $refMethod = new ReflectionMethod(Upload::class, $action);
        assertStrictUploadTrue($refMethod->isPublic(), "Upload::{$action} 应为 public 方法");
    }

    // 2. upload() 在 JWT uid 为数字字符串 "1" 时不触发 TypeError 且落库 user_id=1，图片 filethumb === fileurl
    $tmpPng = $tmpRoot . 'test.png';
    file_put_contents(
        $tmpPng,
        base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+X2dIAAAAASUVORK5CYII=')
    );
    $uploadedFile = new UploadedFile($tmpPng, 'test.png', 'image/png', 0, true);
    bindStrictUploadRequest($app, ['driver' => 'Local', 'is_private' => '0'], ['uid' => '1', 'user_type' => 'user'], 'POST', ['file' => $uploadedFile]);
    $uploadRes = $controller->upload()->getData();
    assertStrictUploadSame(true, $uploadRes['status'] ?? false, 'JWT uid="1" 时 upload() 应成功');
    $uploadAid = (int) ($uploadRes['data']['aid'] ?? 0);
    assertStrictUploadTrue($uploadAid > 0, 'upload() 应返回有效 aid');
    $uploadRow = Db::name('attachment')->where('aid', $uploadAid)->find();
    assertStrictUploadSame(1, (int) ($uploadRow['user_id'] ?? 0), '入库 user_id 应归一化为 int(1)');
    assertStrictUploadSame($uploadRow['fileurl'] ?? '', $uploadRow['filethumb'] ?? '', 'uploadAny 图片 filethumb 应等于完整 fileurl');

    // 3. 非标量或非法整数入参必须返回 code=400 错误 JSON，绝不静默回退或抛 TypeError
    $badParamCases = [
        ['upload', ['driver' => ['Local']], 'POST'],
        ['upload', ['is_private' => ['1']], 'POST'],
        ['upload', ['is_private' => 'abc'], 'POST'],
        ['uploadLocalDirect', ['module' => ['image']], 'POST'],
        ['uploadLocalDirect', ['is_private' => ['0']], 'POST'],
        ['getDirectUploadCredential', ['filename' => ['a.jpg']], 'GET'],
        ['getDirectUploadCredential', ['filename' => 'a.jpg', 'driver' => ['Local']], 'GET'],
        ['getDirectUploadCredential', ['filename' => 'a.jpg', 'module' => ['image']], 'GET'],
        ['saveDirectUploadRecord', ['filepath' => ['image/a.jpg'], 'filename' => 'a.jpg'], 'POST'],
        ['saveDirectUploadRecord', ['filepath' => 'image/a.jpg', 'filename' => ['a.jpg']], 'POST'],
        ['saveDirectUploadRecord', ['filepath' => 'image/a.jpg', 'filename' => 'a.jpg', 'driver' => ['Local']], 'POST'],
        ['saveDirectUploadRecord', ['filepath' => 'image/a.jpg', 'filename' => 'a.jpg', 'module' => ['image']], 'POST'],
        ['saveDirectUploadRecord', ['filepath' => 'image/a.jpg', 'filename' => 'a.jpg', 'upload_ticket' => ['abc']], 'POST'],
        ['saveDirectUploadRecord', ['filepath' => 'image/a.jpg', 'filename' => 'a.jpg', 'filesize' => ['100']], 'POST'],
        ['saveDirectUploadRecord', ['filepath' => 'image/a.jpg', 'filename' => 'a.jpg', 'filesize' => 'abc'], 'POST'],
        ['saveDirectUploadRecord', ['filepath' => 'image/a.jpg', 'filename' => 'a.jpg', 'group_id' => ['1']], 'POST'],
        ['saveDirectUploadRecord', ['filepath' => 'image/a.jpg', 'filename' => 'a.jpg', 'group_id' => 'abc'], 'POST'],
        ['saveDirectUploadRecord', ['filepath' => 'image/a.jpg', 'filename' => 'a.jpg', 'is_private' => 'yes'], 'POST'],
        ['saveDirectUploadRecord', ['filepath' => 'image/a.jpg', 'filename' => 'a.jpg', 'driver' => null], 'POST'],
        ['saveDirectUploadRecord', ['filepath' => 'image/a.jpg', 'filename' => 'a.jpg', 'filesize' => null], 'POST'],
        ['saveDirectUploadRecord', ['filepath' => 'image/a.jpg', 'filename' => 'a.jpg', 'group_id' => ''], 'POST'],
        ['saveDirectUploadRecord', ['filepath' => 'image/a.jpg', 'filename' => 'a.jpg', 'is_private' => '   '], 'POST'],
        ['saveDirectUploadRecord', ['filepath' => 'image/a.jpg', 'filename' => 'a.jpg', 'filesize' => 1.000000000000001], 'POST'],
        ['saveDirectUploadRecord', ['filepath' => 'image/a.jpg', 'filename' => 'a.jpg', 'group_id' => '1e3'], 'POST'],
        ['saveDirectUploadRecord', ['filepath' => 'image/a.jpg', 'filename' => 'a.jpg', 'filesize' => '999999999999999999999999'], 'POST'],
        ['upload', ['driver' => null], 'POST'],
        ['upload', ['is_private' => 1.5], 'POST'],
        ['upload', ['is_private' => ''], 'POST'],
    ];
    foreach ($badParamCases as [$action, $params, $method]) {
        bindStrictUploadRequest($app, $params, ['uid' => 1, 'user_type' => 'user'], $method);
        $res = $controller->{$action}()->getData();
        assertStrictUploadSame(false, $res['status'] ?? true, "{$action} 非法参数应返回 false: " . json_encode($params));
        assertStrictUploadSame(400, (int) ($res['code'] ?? 0), "{$action} 非法参数应返回 code=400: " . json_encode($params));
        assertStrictUploadSame('参数格式错误', $res['msg'] ?? '', "{$action} 非法参数应提示参数格式错误: " . json_encode($params));
    }

    // 4. 畸形 JWT payload 必须返回 code=400 错误 JSON 且不写入附件记录
    $attCountBeforeBadAuth = (int) Db::name('attachment')->count();
    $badAuthCases = [
        [],
        ['uid' => ['1'], 'user_type' => 'user'],
        ['uid' => 'abc', 'user_type' => 'user'],
        ['uid' => 1, 'user_type' => ['user']],
        ['uid' => true, 'user_type' => 'user'],
        ['uid' => null, 'user_type' => 'user'],
        ['uid' => '', 'user_type' => 'user'],
        ['uid' => '   ', 'user_type' => 'user'],
        ['uid' => 0, 'user_type' => 'user'],
        ['uid' => -1, 'user_type' => 'user'],
        ['uid' => '-1', 'user_type' => 'user'],
        ['uid' => 1.000000000000001, 'user_type' => 'user'],
        ['uid' => ' 10 ', 'user_type' => 'user'],
        ['uid' => "10\0", 'user_type' => 'user'],
        ['uid' => "10\n", 'user_type' => 'user'],
        ['uid' => '01', 'user_type' => 'user'],
        ['uid' => 1, 'user_type' => '   '],
        ['uid' => 1, 'user_type' => ''],
        ['uid' => 1, 'user_type' => null],
    ];
    foreach ($badAuthCases as $badAuth) {
        bindStrictUploadRequest($app, ['driver' => 'Local'], $badAuth, 'POST');
        $res = $controller->upload()->getData();
        assertStrictUploadSame(false, $res['status'] ?? true, '畸形 JWT 应返回 false: ' . json_encode($badAuth));
        assertStrictUploadSame(400, (int) ($res['code'] ?? 0), '畸形 JWT 应返回 code=400: ' . json_encode($badAuth));
        assertStrictUploadSame('身份凭证格式错误', $res['msg'] ?? '', '畸形 JWT 应提示身份凭证格式错误: ' . json_encode($badAuth));
    }
    assertStrictUploadSame($attCountBeforeBadAuth, (int) Db::name('attachment')->count(), '畸形 JWT 不应写入任何附件记录');

    // 4.1 显式空白 user_type 尝试消费合法票据：必须拒绝且不销毁票据
    $guardPath = 'image/2026/12/22/guard_blank_usertype.png';
    $aliyunDriver->existing[$guardPath] = true;
    $guardTicket = UploadService::issueDirectUploadTicket(10, 'user', 'Aliyun', $guardPath, 'image', 600);
    bindStrictUploadRequest($app, [
        'filepath' => $guardPath,
        'filename' => 'guard_blank_usertype.png',
        'filesize' => 1024,
        'driver' => 'Aliyun',
        'module' => 'image',
        'is_private' => 0,
        'upload_ticket' => $guardTicket,
    ], ['uid' => 10, 'user_type' => '   '], 'POST');
    $blankUserTypeRes = $controller->saveDirectUploadRecord()->getData();
    assertStrictUploadSame(false, $blankUserTypeRes['status'] ?? true, '空白 user_type 必须被拒绝');
    assertStrictUploadSame(400, (int) ($blankUserTypeRes['code'] ?? 0), '空白 user_type 应返回 code=400');
    assertStrictUploadTrue(UploadService::inspectDirectUploadTicket($guardTicket) !== null, '拒绝空白 user_type 后不应销毁合法票据');

    // 5. 直传记录 saveDirectUploadRecord() 图片 filethumb 统一为完整 fileurl；视频/文件仍使用内置图标
    $cases = [
        ['driver' => 'Local', 'module' => 'image', 'path' => 'image/2026/12/22/local.jpg', 'name' => 'local.jpg', 'is_private' => 0, 'expectThumbUrl' => true, 'expectThumb' => 'https://local.example.test/upload/image/2026/12/22/local.jpg'],
        ['driver' => 'Aliyun', 'module' => 'image', 'path' => 'image/2026/12/22/oss_pub.png', 'name' => 'oss_pub.png', 'is_private' => 0, 'expectThumbUrl' => true, 'expectThumb' => 'https://oss.example.test/image/2026/12/22/oss_pub.png'],
        ['driver' => 'Aliyun', 'module' => 'image', 'path' => 'image/2026/12/22/oss_priv.png', 'name' => 'oss_priv.png', 'is_private' => 1, 'expectThumbUrl' => true, 'expectThumb' => 'https://private.example.test/image/2026/12/22/oss_priv.png?sig=ok'],
        ['driver' => 'Local', 'module' => 'video', 'path' => 'video/2026/12/22/clip.mp4', 'name' => 'clip.mp4', 'is_private' => 0, 'expectThumbUrl' => false, 'expectThumb' => UploadService::FILE_THUMB_ARRAY['video']],
        ['driver' => 'Local', 'module' => 'file', 'path' => 'file/2026/12/22/doc.pdf', 'name' => 'doc.pdf', 'is_private' => 0, 'expectThumbUrl' => false, 'expectThumb' => UploadService::FILE_THUMB_ARRAY['pdf']],
    ];
    foreach ($cases as $case) {
        $drv = $controller->drivers[$case['driver']];
        $drv->existing[$case['path']] = true;
        $ticket = UploadService::issueDirectUploadTicket(10, 'user', $case['driver'], $case['path'], $case['module'], 600);
        bindStrictUploadRequest($app, [
            'filepath' => $case['path'],
            'filename' => $case['name'],
            'filesize' => 1024,
            'driver' => $case['driver'],
            'module' => $case['module'],
            'is_private' => $case['is_private'],
            'upload_ticket' => $ticket,
        ], ['uid' => '10', 'user_type' => 'user'], 'POST');
        $saveRes = $controller->saveDirectUploadRecord()->getData();
        assertStrictUploadSame(true, $saveRes['status'] ?? false, "直传保存应成功: {$case['name']}");
        $rawRow = Db::name('attachment')->where('aid', (int) $saveRes['data']['aid'])->find();
        assertStrictUploadSame($case['expectThumb'], $rawRow['filethumb'] ?? '', "数据库 filethumb 不符合预期: {$case['name']}");
        assertStrictUploadSame($case['expectThumb'], $saveRes['data']['filethumb'] ?? '', "响应 filethumb 不符合预期: {$case['name']}");
        if ($case['expectThumbUrl']) {
            assertStrictUploadSame($rawRow['fileurl'] ?? '', $rawRow['filethumb'] ?? '', "直传图片 filethumb 必须等于完整 fileurl: {$case['name']}");
        }
    }
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    $exitCode = 1;
} finally {
    restore_error_handler();
    if (is_dir($tmpRoot)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tmpRoot, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($tmpRoot);
    }
}

if ($exitCode === 0) {
    echo "api_upload_strict_types_and_filethumb_test passed\n";
}
exit($exitCode);
