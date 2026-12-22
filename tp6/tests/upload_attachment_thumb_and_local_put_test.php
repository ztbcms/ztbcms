<?php

declare(strict_types=1);

use app\common\libs\upload\LocalDriver;
use app\common\model\upload\AttachmentModel;
use app\common\service\upload\UploadService;
use think\App;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;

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

/**
 * 断言条件成立
 *
 * @param bool   $condition 条件结果
 * @param string $message   失败提示
 * @return void
 */
function assertThumbTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

/**
 * 可注入 putFile 结果的本地驱动
 */
class FakePutFileLocalDriver extends LocalDriver
{
    /** @var mixed */
    public $putResult = false;

    /**
     * @param string $module 上传模块
     * @param mixed  $file   上传文件
     * @return string|false
     */
    protected function putFile(string $module, $file)
    {
        return $this->putResult;
    }
}

$tmpRoot = sys_get_temp_dir() . '/ztbcms_thumb_put_test_' . uniqid('', true) . DIRECTORY_SEPARATOR;
$cacheDir = $tmpRoot . 'cache' . DIRECTORY_SEPARATOR;
@mkdir($cacheDir, 0777, true);
$tmpUpload = $tmpRoot . 'upload.jpg';
file_put_contents($tmpUpload, 'fake-image');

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

    $setConfigs = function (array $pairs): void {
        Db::name('config')->delete(true);
        foreach ($pairs as $key => $value) {
            Db::name('config')->insert(['varname' => $key, 'value' => $value]);
        }
        Cache::clear();
    };

    $aliyunConfig = [
        'attachment_driver'           => 'Aliyun',
        'attachment_aliyun_key_id'    => 'test-key-id',
        'attachment_aliyun_key_secret' => 'test-key-secret',
        'attachment_aliyun_endpoint'  => 'oss-cn-hangzhou.aliyuncs.com',
        'attachment_aliyun_bucket'    => 'test-bucket',
        'attachment_aliyun_privilege' => '2',
        'attachment_aliyun_expire_time' => '3600',
    ];
    $setConfigs($aliyunConfig);

    $model = new AttachmentModel();

    // 1. 私有 PDF / 视频：缩略图保持内置图标，不被签名 URL 覆盖
    $pdfIcon = '/statics/admin/upload/pdf.png';
    $pdfRow = [
        'is_private' => 1, 'module' => AttachmentModel::MODULE_FILE,
        'driver' => 'Aliyun', 'filepath' => 'file/2026/12/22/a.pdf',
    ];
    assertThumbTrue($model->getFilethumbAttr($pdfIcon, $pdfRow) === $pdfIcon, '私有 PDF 缩略图应保持内置图标');
    $videoIcon = '/statics/admin/upload/video.png';
    $videoRow = [
        'is_private' => 1, 'module' => AttachmentModel::MODULE_VIDEO,
        'driver' => 'Aliyun', 'filepath' => 'video/2026/12/22/a.mp4',
    ];
    assertThumbTrue($model->getFilethumbAttr($videoIcon, $videoRow) === $videoIcon, '私有视频缩略图应保持内置图标');

    // 2. 私有图片：缩略图为签名 URL
    $imageRow = [
        'is_private' => 1, 'module' => AttachmentModel::MODULE_IMAGE,
        'driver' => 'Aliyun', 'filepath' => 'image/2026/12/22/a.jpg',
    ];
    $signed = $model->getFilethumbAttr('http://raw/a.jpg', $imageRow);
    assertThumbTrue(
        $signed !== 'http://raw/a.jpg' && strpos($signed, 'image/2026/12/22/a.jpg') !== false && strpos($signed, 'Signature') !== false,
        '私有图片缩略图应为签名 URL: ' . $signed
    );

    // 3. 非私有：原值返回
    $publicRow = $imageRow;
    $publicRow['is_private'] = 0;
    assertThumbTrue($model->getFilethumbAttr('http://raw/a.jpg', $publicRow) === 'http://raw/a.jpg', '非私有图片应原值返回');

    // 4. 字段缺失（部分字段查询）不得触发 TypeError / Warning
    assertThumbTrue($model->getFilethumbAttr('x', ['is_private' => 1]) === 'x', '缺少 module/driver/filepath 时应原值返回');
    assertThumbTrue(
        $model->getFilethumbAttr('x', ['is_private' => 1, 'module' => 'image', 'driver' => null, 'filepath' => null]) === 'x',
        'driver/filepath 为 null 时应原值返回'
    );
    assertThumbTrue($model->getFileurlAttr('u', ['is_private' => 1]) === 'u', 'fileurl 缺少 filepath 时应原值返回');
    assertThumbTrue(
        $model->getFileurlAttr('u', ['is_private' => 1, 'driver' => 'Aliyun', 'filepath' => '']) === 'u',
        'fileurl filepath 为空串时应原值返回'
    );
    assertThumbTrue(
        $model->getFileurlAttr('u', ['is_private' => 1, 'filepath' => 'file/a.pdf']) === 'u',
        'fileurl 缺少 driver 时应原值返回'
    );
    assertThumbTrue(
        $model->getFileurlAttr('u', ['is_private' => 1, 'driver' => '', 'filepath' => 'file/a.pdf']) === 'u',
        'fileurl driver 为空串时应原值返回'
    );
    $privateUrl = $model->getFileurlAttr('u', ['is_private' => 1, 'driver' => 'Aliyun', 'filepath' => 'file/a.pdf']);
    assertThumbTrue(strpos($privateUrl, 'Signature') !== false, '私有文件访问链接应为签名 URL: ' . $privateUrl);

    // 5. LocalDriver::upload() 在 putFile 失败时必须抛出异常，不得误报成功
    $request = $app->make('request');
    $request->withFiles(['file' => [
        'name'     => 'a.jpg',
        'type'     => 'image/jpeg',
        'tmp_name' => $tmpUpload,
        'error'    => UPLOAD_ERR_OK,
        'size'     => 10,
    ]]);

    $driver = new FakePutFileLocalDriver(['attachment_local_domain' => 'http://cdn.example.com/']);
    foreach ([false, '', null] as $badResult) {
        $driver->putResult = $badResult;
        $attachment = new AttachmentModel();
        $attachment->module = AttachmentModel::MODULE_IMAGE;
        $thrown = false;
        try {
            $driver->upload($attachment);
        } catch (\Exception $e) {
            $thrown = true;
        }
        assertThumbTrue($thrown, 'putFile 返回 ' . var_export($badResult, true) . ' 时应抛出异常');
        assertThumbTrue(($attachment->getData()['filepath'] ?? '') === '', '失败时不得写入 filepath');
    }

    $driver->putResult = 'image/20261222/abc.jpg';
    $attachment = new AttachmentModel();
    $attachment->module = AttachmentModel::MODULE_IMAGE;
    assertThumbTrue($driver->upload($attachment) === true, 'putFile 成功时应返回 true');
    assertThumbTrue($attachment->getData('filepath') === 'image/20261222/abc.jpg', 'filepath 应为存储相对路径');
    $fileurl = (string) $attachment->getData('fileurl');
    assertThumbTrue(
        $fileurl === 'http://cdn.example.com/d/file/image/20261222/abc.jpg',
        '域名尾部斜杠应被规范化，不应出现双斜杠: ' . $fileurl
    );
    assertThumbTrue(
        $driver->getPublicUrl('image/a.jpg') === 'http://cdn.example.com/d/file/image/a.jpg',
        'getPublicUrl 不应出现双斜杠'
    );

    // 6. 大小上限配置缺失/非法/溢出时回退默认值（固定验收值 10240KB = 10485760B）
    $expectedDefaultBytes = 10485760;
    $setConfigs([]);
    assertThumbTrue(UploadService::resolveMaxFileSizeBytes('admin') === $expectedDefaultBytes, 'admin 配置缺失应回退 10485760');
    assertThumbTrue(UploadService::resolveMaxFileSizeBytes('user') === $expectedDefaultBytes, 'user 配置缺失应回退 10485760');
    $missingUploadConfig = UploadService::getUploadConfig();
    assertThumbTrue(
        $missingUploadConfig['max_size'] === 10240 && $missingUploadConfig['max_size_bytes'] === $expectedDefaultBytes,
        'getUploadConfig 配置缺失时应回退 10240KB / 10485760B'
    );

    $setConfigs(['uploadmaxsize' => '2048', 'qtuploadmaxsize' => '0']);
    assertThumbTrue(UploadService::resolveMaxFileSizeBytes('admin') === 2048 * 1024, 'admin 应使用 uploadmaxsize');
    assertThumbTrue(UploadService::resolveMaxFileSizeBytes('user') === $expectedDefaultBytes, 'qtuploadmaxsize<=0 应回退默认值');

    $setConfigs(['uploadmaxsize' => '0512', 'qtuploadmaxsize' => '000']);
    assertThumbTrue(UploadService::resolveMaxFileSizeBytes('admin') === 512 * 1024, '前导零合法十进制 0512 应解析为 512KB');
    assertThumbTrue(UploadService::resolveMaxFileSizeBytes('user') === $expectedDefaultBytes, '000 应回退默认值');

    foreach (['abc', '20MB', '20000oops', '1.5', '1e5', '-10', '9007199254740992', '09007199254740992', '99999999999999999999', (string) PHP_INT_MAX] as $badSize) {
        $setConfigs(['uploadmaxsize' => $badSize, 'qtuploadmaxsize' => $badSize]);
        assertThumbTrue(
            UploadService::resolveMaxFileSizeBytes('admin') === $expectedDefaultBytes,
            'admin 非法大小配置应回退默认值: ' . $badSize
        );
        assertThumbTrue(
            UploadService::resolveMaxFileSizeBytes('user') === $expectedDefaultBytes,
            'user 非法大小配置应回退默认值: ' . $badSize
        );
    }

    $setConfigs(['qtuploadmaxsize' => '20MB']);
    $badUploadConfig = UploadService::getUploadConfig();
    assertThumbTrue(
        $badUploadConfig['max_size'] === 10240 && $badUploadConfig['max_size_bytes'] === $expectedDefaultBytes,
        'getUploadConfig 配置非法时应回退 10240KB / 10485760B'
    );

    $setConfigs(['uploadmaxsize' => 'abc', 'qtuploadmaxsize' => '512']);
    assertThumbTrue(UploadService::resolveMaxFileSizeBytes('admin') === $expectedDefaultBytes, '非数字配置应回退默认值');
    assertThumbTrue(UploadService::resolveMaxFileSizeBytes('user') === 512 * 1024, 'user 应使用 qtuploadmaxsize');
    $uploadConfig = UploadService::getUploadConfig();
    assertThumbTrue($uploadConfig['max_size'] === 512 && $uploadConfig['max_size_bytes'] === 512 * 1024, 'getUploadConfig 应复用统一解析');

    echo "upload_attachment_thumb_and_local_put_test passed\n";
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
