<?php

declare(strict_types=1);

use app\common\libs\upload\LocalDriver;
use app\common\model\upload\AttachmentModel;
use think\App;
use think\facade\Config;

require dirname(__DIR__) . '/vendor/autoload.php';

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
function assertLocalDomain(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

/**
 * 可注入 putFile 结果的本地驱动，用于隔离验证 upload() 的 fileurl 构造
 */
class TestUploadDomainLocalDriver extends LocalDriver
{
    /**
     * @param string $module 上传模块
     * @param mixed  $file   上传文件
     * @return string
     */
    protected function putFile(string $module, $file)
    {
        return 'image/20261222/demo.jpg';
    }
}

$tmpRoot = sys_get_temp_dir() . '/ztbcms_local_domain_test_' . uniqid('', true) . DIRECTORY_SEPARATOR;
@mkdir($tmpRoot, 0777, true);
$tmpUpload = $tmpRoot . 'demo.jpg';
file_put_contents($tmpUpload, 'fake-image');

$app = new App(dirname(__DIR__));
$app->setRuntimePath($tmpRoot);
$app->initialize();

$originalAppHost = Config::get('app.app_host', '');
$originalAppConfig = Config::get('app');
$exitCode = 0;

try {
    // 伪造请求 Host 头与上传文件
    $request = $app->make('request');
    $request->setHost('evil.attacker.example');
    $request->withHeader(['host' => 'evil.attacker.example']);
    $request->withFiles(['file' => [
        'name'     => 'demo.jpg',
        'type'     => 'image/jpeg',
        'tmp_name' => $tmpUpload,
        'error'    => UPLOAD_ERR_OK,
        'size'     => 10,
    ]]);

    // 1. 全部未配置时：严禁使用请求 Host 头，返回 /d/file/ 相对路径
    $appConfig = is_array($originalAppConfig) ? $originalAppConfig : [];
    $appConfig['app_host'] = '';
    Config::set($appConfig, 'app');

    $driverNone = new TestUploadDomainLocalDriver([]);
    assertLocalDomain(
        $driverNone->getPublicUrl('image/a.jpg') === '/d/file/image/a.jpg',
        '全部未配置时 getPublicUrl 应返回相对路径，实际: ' . $driverNone->getPublicUrl('image/a.jpg')
    );
    assertLocalDomain(
        strpos($driverNone->getPublicUrl('image/a.jpg'), 'evil.attacker.example') === false,
        '伪造 Host 不得进入 getPublicUrl'
    );
    $credNone = $driverNone->getUploadCredential('image', 'a.jpg', 'jpg');
    assertLocalDomain(
        ($credNone['domain'] ?? null) === '',
        '全部未配置时直传凭证 domain 应为空串'
    );

    $attachment = new AttachmentModel();
    $attachment->module = AttachmentModel::MODULE_IMAGE;
    assertLocalDomain($driverNone->upload($attachment) === true, 'upload 应成功');
    $fileurl = (string) ($attachment->getData()['fileurl'] ?? '');
    assertLocalDomain(
        $fileurl === '/d/file/image/20261222/demo.jpg',
        '全部未配置时 upload fileurl 应为相对路径，实际: ' . $fileurl
    );
    assertLocalDomain(
        strpos($fileurl, 'evil.attacker.example') === false,
        '伪造 Host 不得写入 upload fileurl'
    );

    // 2. 优先级：attachment_local_domain > siteurl > app.app_host
    $appConfig['app_host'] = 'https://apphost.example.com/';
    Config::set($appConfig, 'app');

    $driverAppHost = new LocalDriver([
        'attachment_local_domain' => '',
        'siteurl'                 => '/',
    ]);
    assertLocalDomain(
        $driverAppHost->getPublicUrl('image/a.jpg') === 'https://apphost.example.com/d/file/image/a.jpg',
        'siteurl 为相对根路径时应回退 app.app_host 且无双斜杠'
    );

    $driverSiteUrl = new LocalDriver([
        'attachment_local_domain' => '',
        'siteurl'                 => 'https://site.example.com:8443/sub/',
    ]);
    assertLocalDomain(
        $driverSiteUrl->getPublicUrl('image/a.jpg') === 'https://site.example.com:8443/sub/d/file/image/a.jpg',
        '未配置 attachment_local_domain 时应优先使用合法 siteurl 且无双斜杠'
    );

    $driverAttachment = new LocalDriver([
        'attachment_local_domain' => 'https://cdn.example.com///',
        'siteurl'                 => 'https://site.example.com/',
    ]);
    assertLocalDomain(
        $driverAttachment->getPublicUrl('image/a.jpg') === 'https://cdn.example.com/d/file/image/a.jpg',
        'attachment_local_domain 应优先于 siteurl 和 app.app_host 且去除尾部斜杠'
    );
    $credAttachment = $driverAttachment->getUploadCredential('image', 'a.jpg', 'jpg');
    assertLocalDomain(
        ($credAttachment['domain'] ?? '') === 'https://cdn.example.com',
        '直传凭证 domain 应与规范化域名一致'
    );

    $driverDupSlash = new LocalDriver([
        'attachment_local_domain' => 'https://cdn.example.com/a//b///',
    ]);
    assertLocalDomain(
        $driverDupSlash->getPublicUrl('image/a.jpg') === 'https://cdn.example.com/a/b/d/file/image/a.jpg',
        '子路径内部连续斜杠应被折叠且无双斜杠'
    );
    $credDupSlash = $driverDupSlash->getUploadCredential('image', 'a.jpg', 'jpg');
    assertLocalDomain(
        ($credDupSlash['domain'] ?? '') === 'https://cdn.example.com/a/b',
        '直传凭证 domain 子路径连续斜杠应被折叠'
    );

    // 3. 非法候选值（javascript:、协议缺失、含查询串/引号/空格、非字符串）一律跳过
    $invalidCandidates = [
        'javascript:alert(1)',
        'ftp://files.example.com',
        '//evil.example.com',
        'cdn.example.com',
        'https://cdn.example.com?x=1',
        'https://cdn.example.com" onclick="x',
        'https://evil.example.com@good.example.com',
        '   ',
        ['https://array.example.com'],
        12345,
        null,
    ];
    foreach ($invalidCandidates as $bad) {
        $d = new LocalDriver([
            'attachment_local_domain' => $bad,
            'siteurl'                 => $bad,
        ]);
        assertLocalDomain(
            $d->getPublicUrl('image/a.jpg') === 'https://apphost.example.com/d/file/image/a.jpg',
            '非法候选值应被跳过并继续回退 app.app_host: ' . var_export($bad, true)
        );
    }

    $appConfig['app_host'] = 'javascript:alert(1)';
    Config::set($appConfig, 'app');
    $driverAllBad = new LocalDriver([
        'attachment_local_domain' => 'data:text/html,hi',
        'siteurl'                 => '/relative',
    ]);
    assertLocalDomain(
        $driverAllBad->getPublicUrl('image/a.jpg') === '/d/file/image/a.jpg',
        '全部候选非法时应返回相对路径，不回退 Host 头'
    );

    echo "local_driver_domain_host_header_test passed\n";
} catch (\Throwable $e) {
    fwrite(STDERR, 'FAILED: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    $exitCode = 1;
} finally {
    $restoreConfig = is_array($originalAppConfig) ? $originalAppConfig : [];
    $restoreConfig['app_host'] = $originalAppHost;
    Config::set($restoreConfig, 'app');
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
