<?php

declare(strict_types=1);

use app\api\controller\Upload as UploadApi;
use app\common\libs\upload\UploadDriver;
use app\common\model\upload\AttachmentModel;
use app\common\service\upload\UploadService;
use think\App;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;
use think\file\UploadedFile;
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

function assertIdorTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

function assertIdorSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            sprintf(
                '断言失败: %s | 预期: %s | 实际: %s',
                $message,
                var_export($expected, true),
                var_export($actual, true)
            )
        );
    }
}

function cleanupIdorTempDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir);
    if ($items === false) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            cleanupIdorTempDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

/**
 * 内存模拟云存储驱动：精准追踪对象存在性检查与私有 URL 签发次数
 */
class MockCloudUploadDriver extends UploadDriver
{
    /** @var string */
    public string $driverLabel;

    /** @var array<string, bool> */
    public array $existingObjects = [];

    /** @var int */
    public int $privateUrlSignCount = 0;

    /** @var int */
    public int $publicUrlCount = 0;

    public function __construct(string $driverLabel, array $config = [])
    {
        parent::__construct($config);
        $this->driverLabel = $driverLabel;
    }

    public function upload(AttachmentModel $attachmentModel): bool
    {
        return false;
    }

    public function delete(string $filePath): bool
    {
        unset($this->existingObjects[$filePath]);
        return true;
    }

    public function getPublicUrl(string $filePath): string
    {
        $this->publicUrlCount++;
        return 'https://cdn.example.test/' . $filePath;
    }

    public function getPrivateUrl(string $filePath, int $expireSeconds = 3600): string
    {
        $this->privateUrlSignCount++;
        return 'https://private.example.test/' . $filePath . '?sig=secret-' . $this->privateUrlSignCount;
    }

    public function exists(string $filePath): bool
    {
        return !empty($this->existingObjects[$filePath]);
    }

    public function getFileSize(string $filePath): ?int
    {
        return !empty($this->existingObjects[$filePath]) ? 1024 : null;
    }

    public function supportsDirectUpload(): bool
    {
        return true;
    }

    public function getUploadCredential(string $module = 'file', string $filename = '', string $fileext = '', int $maxFileSize = 0): array
    {
        $objectKey = $this->buildObjectKey($module, $filename, $fileext);
        return [
            'driver'     => $this->driverLabel,
            'module'     => $module,
            'fileext'    => UploadService::normalizeFileExt($fileext, $filename),
            'file_dir'   => dirname($objectKey) . '/',
            'object_key' => $objectKey,
            'expireTime' => time() + 1800,
        ];
    }
}

/**
 * 不依赖 finfo 扩展的隔离本地测试驱动，真实落盘并检查物理文件存在性
 */
class IsolatedLocalUploadDriver extends UploadDriver
{
    private string $storageRoot;

    public function __construct(string $storageRoot, array $config = [])
    {
        parent::__construct($config);
        $this->storageRoot = rtrim($storageRoot, '/\\') . DIRECTORY_SEPARATOR;
    }

    public function upload(AttachmentModel $attachmentModel): bool
    {
        $file = request()->file('file');
        if (!$file) {
            return false;
        }
        $relPath = $attachmentModel->module . '/' . date('Ymd') . '/' . bin2hex(random_bytes(8)) . '.' . $attachmentModel->fileext;
        $target = $this->storageRoot . $relPath;
        @mkdir(dirname($target), 0777, true);
        if (!@copy($file->getPathname(), $target)) {
            return false;
        }
        $attachmentModel->filepath = $relPath;
        $attachmentModel->fileurl = 'http://localhost/d/file/' . $relPath;
        return true;
    }

    public function delete(string $filePath): bool
    {
        $target = $this->storageRoot . $filePath;
        return !is_file($target) || @unlink($target);
    }

    public function getPublicUrl(string $filePath): string
    {
        return 'http://localhost/d/file/' . $filePath;
    }

    public function getPrivateUrl(string $filePath, int $expireSeconds = 3600): string
    {
        return $this->getPublicUrl($filePath);
    }

    public function exists(string $filePath): bool
    {
        return $filePath !== '' && is_file($this->storageRoot . $filePath);
    }

    public function getFileSize(string $filePath): ?int
    {
        if ($filePath === '') {
            return null;
        }
        $target = $this->storageRoot . $filePath;
        if (!is_file($target)) {
            return null;
        }
        $size = filesize($target);
        return $size === false ? null : $size;
    }

    public function supportsDirectUpload(): bool
    {
        return true;
    }

    public function getUploadCredential(string $module = 'file', string $filename = '', string $fileext = '', int $maxFileSize = 0): array
    {
        return [
            'driver'     => AttachmentModel::DRIVER_LOCAL,
            'module'     => $module,
            'fileext'    => UploadService::normalizeFileExt($fileext, $filename),
            'file_dir'   => $this->renderFileDir($module),
            'upload_url' => '/api/upload/local-direct',
            'domain'     => 'http://localhost',
        ];
    }
}

/**
 * 可注入自定义驱动实例的测试 UploadService
 */
class InjectableUploadService extends UploadService
{
    public function __construct(string $driverName, UploadDriver $driver)
    {
        $this->driverName = $driverName;
        $this->driver = $driver;
    }
}

/**
 * 覆写 createUploadService 以隔离云存储网络请求、同时保留完整控制器校验逻辑的测试子类
 */
class TestableUploadApi extends UploadApi
{
    /** @var array<string, UploadDriver> */
    public array $mockDrivers = [];

    protected function createUploadService(string $driver): UploadService
    {
        if (isset($this->mockDrivers[$driver])) {
            return new InjectableUploadService($driver, $this->mockDrivers[$driver]);
        }
        return parent::createUploadService($driver);
    }
}

function bindApiRequest(
    App $app,
    array $params,
    array $auth = [],
    string $method = 'POST',
    array $files = []
): Request {
    if (!empty($files)) {
        $request = new class($files) extends Request {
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
        $request = new Request();
    }
    $request->withServer([
        'REQUEST_METHOD' => strtoupper($method),
        'REMOTE_ADDR'    => '127.0.0.1',
        'HTTP_HOST'      => 'localhost',
    ]);
    $request->setMethod(strtoupper($method));
    if (strtoupper($method) === 'GET') {
        $request->withGet($params);
    } else {
        $request->withPost($params);
    }
    $request->authorization = $auth;
    $app->instance('request', $request);
    return $request;
}

$tmpRoot = sys_get_temp_dir() . '/ztbcms_upload_idor_test_' . uniqid('', true) . DIRECTORY_SEPARATOR;
$cacheDir = $tmpRoot . 'cache' . DIRECTORY_SEPARATOR;
$storageDir = $tmpRoot . 'storage' . DIRECTORY_SEPARATOR;
@mkdir($cacheDir, 0777, true);
@mkdir($storageDir, 0777, true);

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

    Config::set([
        'default' => 'ztbcms',
        'disks'   => [
            'ztbcms' => [
                'type'       => 'local',
                'root'       => $storageDir,
                'url'        => '/d/file/',
                'visibility' => 'public',
            ],
        ],
    ], 'filesystem');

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
        ['varname' => 'attachment_driver', 'value' => 'Local'],
        ['varname' => 'attachment_local_domain', 'value' => 'http://localhost'],
        ['varname' => 'uploadmaxsize', 'value' => '10240'],
        ['varname' => 'qtuploadmaxsize', 'value' => '10240'],
        ['varname' => 'uploadallowext', 'value' => 'jpg|png|gif|pdf'],
        ['varname' => 'qtuploadallowext', 'value' => 'jpg|png|gif|pdf'],
    ]);
    Cache::clear();

    $aliyunMock = new MockCloudUploadDriver(AttachmentModel::DRIVER_ALIYUN);
    $qiniuMock = new MockCloudUploadDriver(AttachmentModel::DRIVER_QINIU);
    $localMock = new IsolatedLocalUploadDriver($storageDir);

    $api = new TestableUploadApi($app);
    $api->mockDrivers = [
        AttachmentModel::DRIVER_LOCAL  => $localMock,
        AttachmentModel::DRIVER_ALIYUN => $aliyunMock,
        AttachmentModel::DRIVER_QINIU  => $qiniuMock,
    ];

    $victimAuth = ['uid' => 100, 'user_type' => 'user'];
    $attackerAuth = ['uid' => 200, 'user_type' => 'user'];
    $sameUidAdminAuth = ['uid' => 100, 'user_type' => 'admin'];

    // 预置一个他人已存在在 OSS 私有桶中的敏感文件
    $victimExistingSecretPath = 'file/2026/12/20/victim_secret_contract.pdf';
    $aliyunMock->existingObjects[$victimExistingSecretPath] = true;

    // ==================== 1. 攻击者直接提交他人私有对象路径（无票据/伪造票据） ====================
    bindApiRequest($app, [
        'filepath'   => $victimExistingSecretPath,
        'filename'   => 'contract.pdf',
        'filesize'   => 1024,
        'module'     => 'file',
        'is_private' => 1,
        'driver'     => 'Aliyun',
    ], $attackerAuth);
    $noTicketRes = $api->saveDirectUploadRecord()->getData();
    assertIdorSame(false, $noTicketRes['status'] ?? true, '缺少 upload_ticket 必须拒绝');
    assertIdorSame(0, $aliyunMock->privateUrlSignCount, '无票据时绝不允许签发私有下载链接');

    bindApiRequest($app, [
        'filepath'      => $victimExistingSecretPath,
        'filename'      => 'contract.pdf',
        'filesize'      => 1024,
        'module'        => 'file',
        'is_private'    => 1,
        'driver'        => 'Aliyun',
        'upload_ticket' => str_repeat('a', 64),
    ], $attackerAuth);
    $fakeTicketRes = $api->saveDirectUploadRecord()->getData();
    assertIdorSame(false, $fakeTicketRes['status'] ?? true, '伪造 upload_ticket 必须拒绝');
    assertIdorSame(0, $aliyunMock->privateUrlSignCount, '伪造票据时绝不允许签发私有下载链接');

    // ==================== 2. 受害者申请 Aliyun 直传凭证，验证跨用户/跨字段篡改与存在性校验 ====================
    bindApiRequest($app, [
        'filename' => 'my_private.pdf',
        'driver'   => 'Aliyun',
        'module'   => 'file',
    ], $victimAuth, 'GET');
    $credRes = $api->getDirectUploadCredential()->getData();
    assertIdorSame(true, $credRes['status'] ?? false, '受害者获取 Aliyun 直传凭证应成功');
    $victimObjectKey = (string) ($credRes['data']['object_key'] ?? '');
    $victimTicket = (string) ($credRes['data']['upload_ticket'] ?? '');
    assertIdorTrue($victimObjectKey !== '', '凭证应返回 object_key');
    assertIdorTrue(UploadService::isValidDirectUploadTicketFormat($victimTicket), '云直传凭证应返回 64 位 hex upload_ticket');

    // 2.1 攻击者即便窃取了受害者的真实 upload_ticket 也无法越权消费（且不得破坏受害者票据）
    $aliyunMock->existingObjects[$victimObjectKey] = true;
    bindApiRequest($app, [
        'filepath'      => $victimObjectKey,
        'filename'      => 'my_private.pdf',
        'filesize'      => 2048,
        'module'        => 'file',
        'is_private'    => 1,
        'driver'        => 'Aliyun',
        'upload_ticket' => $victimTicket,
    ], $attackerAuth);
    $stolenTicketRes = $api->saveDirectUploadRecord()->getData();
    assertIdorSame(false, $stolenTicketRes['status'] ?? true, '跨用户提交他人 upload_ticket 必须拒绝');
    assertIdorSame(0, $aliyunMock->privateUrlSignCount, '跨用户提交他人票据时绝不允许签发私有 URL');
    assertIdorTrue(UploadService::inspectDirectUploadTicket($victimTicket) !== null, '他人试探失败不得销毁合法用户的票据');

    // 2.2 同 uid 不同 user_type 同样必须拒绝
    bindApiRequest($app, [
        'filepath'      => $victimObjectKey,
        'filename'      => 'my_private.pdf',
        'filesize'      => 2048,
        'module'        => 'file',
        'is_private'    => 1,
        'driver'        => 'Aliyun',
        'upload_ticket' => $victimTicket,
    ], $sameUidAdminAuth);
    $crossTypeRes = $api->saveDirectUploadRecord()->getData();
    assertIdorSame(false, $crossTypeRes['status'] ?? true, '同 uid 不同 user_type 提交票据必须拒绝');

    // 2.3 攻击者用自己合法申请的票据篡改 filepath 指向他人私有对象 -> 必须拒绝
    bindApiRequest($app, [
        'filename' => 'attacker.pdf',
        'driver'   => 'Aliyun',
        'module'   => 'file',
    ], $attackerAuth, 'GET');
    $attackerCred = $api->getDirectUploadCredential()->getData();
    $attackerTicket = (string) ($attackerCred['data']['upload_ticket'] ?? '');
    $attackerKey = (string) ($attackerCred['data']['object_key'] ?? '');

    bindApiRequest($app, [
        'filepath'      => $victimExistingSecretPath,
        'filename'      => 'attacker.pdf',
        'filesize'      => 512,
        'module'        => 'file',
        'is_private'    => 1,
        'driver'        => 'Aliyun',
        'upload_ticket' => $attackerTicket,
    ], $attackerAuth);
    $tamperPathRes = $api->saveDirectUploadRecord()->getData();
    assertIdorSame(false, $tamperPathRes['status'] ?? true, '用自身票据篡改 filepath 指向他人对象必须拒绝');
    assertIdorSame(0, $aliyunMock->privateUrlSignCount, '篡改 filepath 时绝不允许签发私有 URL');

    // 2.4 篡改 driver 或 module -> 必须拒绝
    bindApiRequest($app, [
        'filepath'      => $attackerKey,
        'filename'      => 'attacker.pdf',
        'filesize'      => 512,
        'module'        => 'file',
        'is_private'    => 1,
        'driver'        => 'Qiniu',
        'upload_ticket' => $attackerTicket,
    ], $attackerAuth);
    assertIdorSame(false, $api->saveDirectUploadRecord()->getData()['status'] ?? true, '篡改 driver 必须拒绝');

    bindApiRequest($app, [
        'filepath'      => $attackerKey,
        'filename'      => 'attacker.pdf',
        'filesize'      => 512,
        'module'        => 'image',
        'is_private'    => 1,
        'driver'        => 'Aliyun',
        'upload_ticket' => $attackerTicket,
    ], $attackerAuth);
    assertIdorSame(false, $api->saveDirectUploadRecord()->getData()['status'] ?? true, '篡改 module 必须拒绝');

    // 2.5 文件尚未上传至存储时，fileExists=false 应拒绝且不消费票据
    unset($aliyunMock->existingObjects[$victimObjectKey]);
    bindApiRequest($app, [
        'filepath'      => $victimObjectKey,
        'filename'      => 'my_private.pdf',
        'filesize'      => 2048,
        'module'        => 'file',
        'is_private'    => 1,
        'driver'        => 'Aliyun',
        'upload_ticket' => $victimTicket,
    ], $victimAuth);
    $notUploadedRes = $api->saveDirectUploadRecord()->getData();
    assertIdorSame(false, $notUploadedRes['status'] ?? true, '云存储对象尚不存在时必须拒绝入库');
    assertIdorSame(0, $aliyunMock->privateUrlSignCount, '对象不存在时绝不签发私有 URL');
    assertIdorTrue(UploadService::inspectDirectUploadTicket($victimTicket) !== null, '对象尚未上传完成时不应提前销毁票据');

    // 2.6 受害者上传完成后，正常提交合法票据成功签发私有链接并入库；重放同一票据被拒绝
    $aliyunMock->existingObjects[$victimObjectKey] = true;
    bindApiRequest($app, [
        'filepath'      => $victimObjectKey,
        'filename'      => 'my_private.pdf',
        'filesize'      => 2048,
        'module'        => 'file',
        'is_private'    => 1,
        'driver'        => 'Aliyun',
        'upload_ticket' => $victimTicket,
    ], $victimAuth);
    $okRes = $api->saveDirectUploadRecord()->getData();
    assertIdorSame(true, $okRes['status'] ?? false, '合法票据且对象存在时应保存成功');
    assertIdorTrue((int) ($okRes['data']['aid'] ?? 0) > 0, '应返回新保存附件 aid');
    assertIdorTrue(strpos((string) ($okRes['data']['fileurl'] ?? ''), 'sig=secret-') !== false, '应返回私有签名 URL');
    $savedRow = Db::name('attachment')->where('aid', (int) $okRes['data']['aid'])->find();
    assertIdorSame('Aliyun', $savedRow['driver'] ?? '', '入库驱动字段应为 Aliyun');
    assertIdorSame(100, (int) ($savedRow['user_id'] ?? 0), '入库 user_id 应为 100');

    // 同一票据重放 -> 必须拒绝
    bindApiRequest($app, [
        'filepath'      => $victimObjectKey,
        'filename'      => 'my_private.pdf',
        'filesize'      => 2048,
        'module'        => 'file',
        'is_private'    => 1,
        'driver'        => 'Aliyun',
        'upload_ticket' => $victimTicket,
    ], $victimAuth);
    $replayRes = $api->saveDirectUploadRecord()->getData();
    assertIdorSame(false, $replayRes['status'] ?? true, '同一 upload_ticket 不允许重放');

    // ==================== 3. 本地直传（Local）端到端闭环 ====================
    // 3.1 GET /api/upload/credential (Local) 不提前签发 upload_ticket
    bindApiRequest($app, [
        'filename' => 'local_pic.png',
        'driver'   => 'Local',
        'module'   => 'image',
    ], $victimAuth, 'GET');
    $localCredRes = $api->getDirectUploadCredential()->getData();
    assertIdorSame(true, $localCredRes['status'] ?? false, 'Local 获取直传凭证应成功');
    assertIdorSame('Local', $localCredRes['data']['driver'] ?? '', 'Local 凭证驱动应为 Local');
    assertIdorTrue(empty($localCredRes['data']['upload_ticket']), 'Local 凭证阶段尚未落地文件，不应提前签发 upload_ticket');

    // 3.2 POST /api/upload/local-direct 真实落地后返回 upload_ticket
    $tmpPng = $tmpRoot . 'sample.png';
    file_put_contents(
        $tmpPng,
        base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+X2dIAAAAASUVORK5CYII=')
    );
    $uploadedFile = new UploadedFile($tmpPng, 'local_pic.png', 'image/png', 0, true);
    bindApiRequest($app, ['module' => 'image', 'is_private' => 0], $victimAuth, 'POST', ['file' => $uploadedFile]);
    $localDirectRes = $api->uploadLocalDirect()->getData();
    assertIdorSame(true, $localDirectRes['status'] ?? false, 'uploadLocalDirect 应成功上传文件');
    $localPath = (string) ($localDirectRes['data']['filepath'] ?? '');
    $localTicket = (string) ($localDirectRes['data']['upload_ticket'] ?? '');
    assertIdorTrue($localPath !== '', 'uploadLocalDirect 应返回 filepath');
    assertIdorTrue(UploadService::isValidDirectUploadTicketFormat($localTicket), 'uploadLocalDirect 应签发 64 位 hex upload_ticket');

    // 3.3 使用本地票据保存附件记录并拒绝重放
    bindApiRequest($app, [
        'filepath'      => $localPath,
        'filename'      => 'local_pic.png',
        'filesize'      => filesize($tmpPng),
        'module'        => 'image',
        'is_private'    => 0,
        'driver'        => 'Local',
        'upload_ticket' => $localTicket,
    ], $victimAuth);
    $localSaveRes = $api->saveDirectUploadRecord()->getData();
    assertIdorSame(true, $localSaveRes['status'] ?? false, '使用本地直传票据保存记录应成功');

    bindApiRequest($app, [
        'filepath'      => $localPath,
        'filename'      => 'local_pic.png',
        'filesize'      => filesize($tmpPng),
        'module'        => 'image',
        'is_private'    => 0,
        'driver'        => 'Local',
        'upload_ticket' => $localTicket,
    ], $victimAuth);
    assertIdorSame(false, $api->saveDirectUploadRecord()->getData()['status'] ?? true, '本地直传票据消费后不允许重放');

    // ==================== 4. 非法驱动名、非法 filepath 与非标量入参拦截 ====================
    foreach (['FakeDriver', 'aliyun', 'LOCAL', '../Aliyun', 'Local;drop'] as $badDriver) {
        bindApiRequest($app, ['filename' => 'ok.jpg', 'driver' => $badDriver], $victimAuth, 'GET');
        $badCred = $api->getDirectUploadCredential()->getData();
        assertIdorSame(false, $badCred['status'] ?? true, "getDirectUploadCredential 必须拒绝非法 driver: {$badDriver}");

        bindApiRequest($app, [
            'filepath'      => 'image/2026/a.jpg',
            'filename'      => 'a.jpg',
            'driver'        => $badDriver,
            'upload_ticket' => str_repeat('b', 64),
        ], $victimAuth);
        $badSave = $api->saveDirectUploadRecord()->getData();
        assertIdorSame(false, $badSave['status'] ?? true, "saveDirectUploadRecord 必须拒绝非法 driver: {$badDriver}");
    }

    $badPaths = [
        '../secret.jpg',
        'image/../secret.jpg',
        '/image/2026/a.jpg',
        'image/2026/a.jpg/',
        'image\\2026\\a.jpg',
        'image//2026/a.jpg',
        "image/2026/a.jpg\0.png",
        "image/2026/a.jpg\n",
        'image/2026/a.jpg?x=1',
        'image/2026/a.jpg*',
        'image/./a.jpg',
        '   ',
    ];
    foreach ($badPaths as $badPath) {
        assertIdorSame(false, UploadService::isValidObjectPath($badPath), 'isValidObjectPath 必须拒绝非法路径: ' . var_export($badPath, true));

        bindApiRequest($app, [
            'filepath'      => $badPath,
            'filename'      => 'a.jpg',
            'driver'        => 'Local',
            'upload_ticket' => str_repeat('c', 64),
        ], $victimAuth);
        $badPathRes = $api->saveDirectUploadRecord()->getData();
        assertIdorSame(false, $badPathRes['status'] ?? true, 'saveDirectUploadRecord 必须拒绝非法路径: ' . var_export($badPath, true));
    }

    // 非标量入参不触发 strict_types TypeError
    bindApiRequest($app, [
        'filepath'      => ['image/a.jpg'],
        'filename'      => ['a.jpg'],
        'driver'        => ['Local'],
        'upload_ticket' => ['abc'],
    ], $victimAuth);
    $nonScalarRes = $api->saveDirectUploadRecord()->getData();
    assertIdorSame(false, $nonScalarRes['status'] ?? true, '非标量入参应返回失败 JSON 而非抛 TypeError');

    // 数据库中绝不能出现任何非法 driver 记录
    $invalidDriverCount = Db::name('attachment')
        ->whereNotIn('driver', UploadService::ALLOWED_DRIVERS)
        ->count();
    assertIdorSame(0, (int) $invalidDriverCount, 'attachment 表中不应写入任何非法 driver');

    // ==================== 5. Qiniu 合法直传闭环、票据过期、跨用户附件冲突与多进程并发原子消费 ====================
    // 5.1 Qiniu 合法直传完整闭环（签发 -> 存在性核验 -> 消费入库 -> 重放拒绝）
    bindApiRequest($app, [
        'filename' => 'qiniu_doc.pdf',
        'driver'   => 'Qiniu',
        'module'   => 'file',
    ], $victimAuth, 'GET');
    $qiniuCred = $api->getDirectUploadCredential()->getData();
    assertIdorSame(true, $qiniuCred['status'] ?? false, 'Qiniu 获取直传凭证应成功');
    $qiniuKey = (string) ($qiniuCred['data']['object_key'] ?? '');
    $qiniuTicket = (string) ($qiniuCred['data']['upload_ticket'] ?? '');
    assertIdorTrue($qiniuKey !== '' && UploadService::isValidDirectUploadTicketFormat($qiniuTicket), 'Qiniu 凭证应包含 object_key 与 upload_ticket');
    $qiniuMock->existingObjects[$qiniuKey] = true;

    bindApiRequest($app, [
        'filepath'      => $qiniuKey,
        'filename'      => 'qiniu_doc.pdf',
        'filesize'      => 4096,
        'module'        => 'file',
        'is_private'    => 1,
        'driver'        => 'Qiniu',
        'upload_ticket' => $qiniuTicket,
    ], $victimAuth);
    $qiniuSaveRes = $api->saveDirectUploadRecord()->getData();
    assertIdorSame(true, $qiniuSaveRes['status'] ?? false, 'Qiniu 合法直传记录保存应成功');
    assertIdorSame(1, $qiniuMock->privateUrlSignCount, 'Qiniu 应签发 1 次私有下载链接');

    // Qiniu 重放拒绝
    bindApiRequest($app, [
        'filepath'      => $qiniuKey,
        'filename'      => 'qiniu_doc.pdf',
        'filesize'      => 4096,
        'module'        => 'file',
        'is_private'    => 1,
        'driver'        => 'Qiniu',
        'upload_ticket' => $qiniuTicket,
    ], $victimAuth);
    assertIdorSame(false, $api->saveDirectUploadRecord()->getData()['status'] ?? true, 'Qiniu 票据消费后应拒绝重放');
    assertIdorSame(1, $qiniuMock->privateUrlSignCount, 'Qiniu 重放被拒时不得再次签发私有链接');

    // 5.2 票据过期应被拒绝，且不签发 URL、不入库
    $expiredTicket = UploadService::issueDirectUploadTicket(100, 'user', 'Aliyun', 'file/2026/12/20/expired_case.pdf', 'file', 1);
    $aliyunMock->existingObjects['file/2026/12/20/expired_case.pdf'] = true;
    $signCountBeforeExpired = $aliyunMock->privateUrlSignCount;
    $attCountBeforeExpired = (int) Db::name('attachment')->count();
    sleep(2);
    bindApiRequest($app, [
        'filepath'      => 'file/2026/12/20/expired_case.pdf',
        'filename'      => 'expired_case.pdf',
        'filesize'      => 256,
        'module'        => 'file',
        'is_private'    => 1,
        'driver'        => 'Aliyun',
        'upload_ticket' => $expiredTicket,
    ], $victimAuth);
    assertIdorSame(false, $api->saveDirectUploadRecord()->getData()['status'] ?? true, '过期票据必须被拒绝');
    assertIdorSame($signCountBeforeExpired, $aliyunMock->privateUrlSignCount, '过期票据不得触发私有 URL 签发');
    assertIdorSame($attCountBeforeExpired, (int) Db::name('attachment')->count(), '过期票据不得写入附件表');

    // 5.3 数据库已存在其他用户的同 driver/filepath 附件时拒绝领取，且不销毁合法票据
    $collisionPath = 'file/2026/12/20/owned_by_victim.pdf';
    $aliyunMock->existingObjects[$collisionPath] = true;
    Db::name('attachment')->insert([
        'module'      => 'file',
        'filename'    => 'owned_by_victim.pdf',
        'filepath'    => $collisionPath,
        'fileurl'     => 'https://private.example.test/' . $collisionPath,
        'filethumb'   => UploadService::FILE_THUMB_ARRAY['pdf'],
        'filesize'    => 100,
        'fileext'     => 'pdf',
        'is_private'  => 1,
        'user_id'     => 100,
        'user_type'   => 'user',
        'group_id'    => 0,
        'upload_ip'   => '127.0.0.1',
        'hash'        => md5($collisionPath),
        'driver'      => 'Aliyun',
        'create_time' => time(),
        'update_time' => time(),
        'delete_time' => 0,
    ]);
    $collisionTicket = UploadService::issueDirectUploadTicket(200, 'user', 'Aliyun', $collisionPath, 'file', 600);
    bindApiRequest($app, [
        'filepath'      => $collisionPath,
        'filename'      => 'owned_by_victim.pdf',
        'filesize'      => 100,
        'module'        => 'file',
        'is_private'    => 1,
        'driver'        => 'Aliyun',
        'upload_ticket' => $collisionTicket,
    ], $attackerAuth);
    assertIdorSame(false, $api->saveDirectUploadRecord()->getData()['status'] ?? true, '已归属他人的附件记录必须拒绝跨用户领取');
    assertIdorSame($signCountBeforeExpired, $aliyunMock->privateUrlSignCount, '归属冲突时不得签发私有 URL');
    assertIdorTrue(UploadService::inspectDirectUploadTicket($collisionTicket) !== null, '归属冲突拦截后不应销毁票据');

    // 5.4 多进程真实并发消费同一文件缓存票据：严格仅 1 个进程成功取得消费权
    $concurrentTicket = UploadService::issueDirectUploadTicket(100, 'user', 'Aliyun', 'file/2026/12/20/race.pdf', 'file', 600);
    $workerScript = $tmpRoot . 'consume_worker.php';
    $autoloadPath = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
    $helperPath = var_export(__DIR__ . '/helpers/TestCacheHelper.php', true);
    $tp6RootPath = var_export(dirname(__DIR__), true);
    $cacheDirExport = var_export($cacheDir, true);
    $workerCode = <<<PHP
<?php
require {$autoloadPath};
require_once {$helperPath};
\$app = new think\\App({$tp6RootPath});
\$app->initialize();
configureIsolatedTestFileCache({$cacheDirExport});
\$ticket = \$argv[1];
\$startAt = (float) \$argv[2];
while (microtime(true) < \$startAt) {
    usleep(1000);
}
\$res = app\\common\\service\\upload\\UploadService::consumeDirectUploadTicket(\$ticket);
echo is_array(\$res) ? "CONSUMED" : "REJECTED";
PHP;
    file_put_contents($workerScript, $workerCode);

    $startAt = sprintf('%.6f', microtime(true) + 0.35);
    $procs = [];
    $pipesList = [];
    for ($i = 0; $i < 4; $i++) {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($workerScript) . ' ' . escapeshellarg($concurrentTicket) . ' ' . escapeshellarg($startAt);
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        assertIdorTrue(is_resource($proc), '并发消费测试子进程启动失败');
        $procs[$i] = $proc;
        $pipesList[$i] = $pipes;
    }

    $consumedCount = 0;
    $rejectedCount = 0;
    foreach ($procs as $i => $proc) {
        $stdout = trim((string) stream_get_contents($pipesList[$i][1]));
        fclose($pipesList[$i][1]);
        fclose($pipesList[$i][2]);
        $code = proc_close($proc);
        assertIdorSame(0, $code, "并发消费子进程 #{$i} 应正常退出");
        if ($stdout === 'CONSUMED') {
            $consumedCount++;
        } elseif ($stdout === 'REJECTED') {
            $rejectedCount++;
        } else {
            throw new RuntimeException("并发消费子进程 #{$i} 输出异常: " . $stdout);
        }
    }
    assertIdorSame(1, $consumedCount, '4 个并发进程同时消费同一票据，严格仅允许 1 个成功');
    assertIdorSame(3, $rejectedCount, '其余 3 个并发进程必须被拒绝');

    // ==================== 6. 前端直传视图已传递 upload_ticket 且无并发凭证竞态 ====================
    $panelView = (string) file_get_contents(dirname(__DIR__) . '/app/admin/view/upload/panel/index.php');
    $demoView = (string) file_get_contents(dirname(__DIR__) . '/app/demo/view/admin/upload/direct_upload_demo.php');
    assertIdorTrue(strpos($panelView, 'upload_ticket:') !== false, '后台上传面板视图必须向 /api/upload/record 传递 upload_ticket');
    assertIdorTrue(strpos($demoView, 'upload_ticket:') !== false, '直传示例视图必须向 /api/upload/record 传递 upload_ticket');
    assertIdorTrue(strpos($demoView, ':disabled="!selectedFile || !flowReady"') !== false, '直传示例清除已消费 credential 后开始上传按钮仍可触发重新申请凭证');
    assertIdorTrue(strpos($demoView, 'resolve(res.data || {});') !== false, '直传示例文档 Local 分支应透传 res.data');

    // 限定检查 startDirectUpload 方法体内的执行顺序（避免被 onDriverChange 中同名语句误判）
    $startPos = strpos($demoView, 'startDirectUpload: async function()');
    $endPos = strpos($demoView, 'uploadByDriver: async function');
    assertIdorTrue($startPos !== false && $endPos !== false && $endPos > $startPos, '应定位到 startDirectUpload 方法体');
    $startMethodBody = substr($demoView, $startPos, $endPos - $startPos);
    $uploadingPos = strpos($startMethodBody, 'this.uploading = true;');
    $tryPos = strpos($startMethodBody, 'try {');
    $fetchPos = strpos($startMethodBody, 'await this.fetchCredential(false)');
    $savePos = strpos($startMethodBody, 'await this.saveUploadRecord(result, activeFile, activeCredential)');
    $clearPos = strpos($startMethodBody, 'this.credential = null;');
    assertIdorTrue(
        $uploadingPos !== false && $tryPos !== false && $fetchPos !== false && $savePos !== false && $clearPos !== false
        && $uploadingPos < $tryPos && $tryPos < $fetchPos && $fetchPos < $savePos && $savePos < $clearPos,
        'startDirectUpload 必须在首个 await 前置 uploading=true，在 try 内使用快照凭证上传/保存，并在保存成功后清理已消费凭证'
    );
    assertIdorTrue(
        strpos($demoView, 'this.credentialPromise && this.credentialPromiseKey === reqKey') !== false
        && strpos($demoView, 'var seq = ++this.credentialReqSeq;') !== false,
        'fetchCredential 必须合并同一文件并发请求并具备序号防乱序覆盖保护'
    );

    echo "ALL TESTS PASSED: api_upload_direct_record_idor_test\n";
} catch (\Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    restore_error_handler();
    cleanupIdorTempDir($tmpRoot);
}

exit($exitCode);
