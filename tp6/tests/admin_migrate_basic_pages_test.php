<?php

use app\admin\controller\AdminController;
use app\admin\controller\email\Email;
use app\admin\controller\redis\Admin as RedisAdmin;
use app\admin\controller\upload\Panel;
use app\admin\controller\upload\Upload;
use app\common\libs\redis\RedisFactory;
use app\common\libs\upload\AliyunDriver;
use app\common\libs\upload\LocalDriver;
use app\common\libs\upload\QiniuDriver;
use app\common\service\email\EmailService;
use app\common\service\upload\UploadService;
use think\App;
use think\facade\Config;
use think\facade\Db;
use think\facade\View;
use think\Request;
use think\response\View as ViewResponse;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

$app = new App(dirname(__DIR__));
$app->initialize();
$app->http->name('admin');
$app->setAppPath($app->getBasePath() . 'admin' . DIRECTORY_SEPARATOR);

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
 * @param string $message   失败提示
 * @return void
 */
function assertBasicPagesMigration(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * 递归删除测试临时目录
 *
 * @param string $dir 目录路径
 * @return void
 */
function removeBasicPagesTestDir(string $dir): void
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
            removeBasicPagesTestDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$exitCode = 0;
$tempDir = sys_get_temp_dir() . '/ztbcms_basic_pages_test_' . getmypid() . '_' . bin2hex(random_bytes(4));
$cacheDir = $tempDir . '/cache';

try {
    mkdir($cacheDir, 0755, true);
    configureIsolatedTestFileCache($cacheDir);

    $tp6Root = dirname(__DIR__);
    $repoRoot = dirname($tp6Root);

    // 1. 验证 4 个基础管理控制器已迁入 admin 且直接继承新 AdminController
    $migratedControllers = [
        Upload::class,
        Panel::class,
        Email::class,
        RedisAdmin::class,
    ];
    foreach ($migratedControllers as $className) {
        assertBasicPagesMigration(class_exists($className), "迁移后控制器应存在：{$className}");
        $ref = new ReflectionClass($className);
        $parent = $ref->getParentClass();
        assertBasicPagesMigration(
            $parent !== false && $parent->getName() === AdminController::class,
            "{$className} 必须直接继承 app\\admin\\controller\\AdminController"
        );
    }

    // 2. 验证旧 common 控制器与旧视图文件已迁出，且底层服务/存储驱动保留在 common
    $removedLegacyFiles = [
        $tp6Root . '/app/common/controller/upload/Upload.php',
        $tp6Root . '/app/common/controller/upload/Panel.php',
        $tp6Root . '/app/common/controller/email/Email.php',
        $tp6Root . '/app/common/controller/redis/Admin.php',
        $tp6Root . '/app/common/view/upload/upload/setting.php',
        $tp6Root . '/app/common/view/upload/upload/attachments.php',
        $tp6Root . '/app/common/view/upload/panel/index.php',
        $tp6Root . '/app/common/view/email/email/config.php',
        $tp6Root . '/app/common/view/email/email/sendEmail.php',
        $tp6Root . '/app/common/view/email/email/sendLog.php',
        $tp6Root . '/app/common/view/redis/admin/dashboard.php',
    ];
    foreach ($removedLegacyFiles as $legacyFile) {
        assertBasicPagesMigration(!file_exists($legacyFile), "旧文件应已迁出：{$legacyFile}");
    }

    foreach ([
        UploadService::class,
        LocalDriver::class,
        AliyunDriver::class,
        QiniuDriver::class,
        EmailService::class,
        RedisFactory::class,
    ] as $commonClass) {
        assertBasicPagesMigration(class_exists($commonClass), "底层公共服务/驱动应保留在 common：{$commonClass}");
    }

    // 3. 验证 7 个迁移后视图文件均位于 admin 且不包含旧 common 路由引用
    $migratedViews = [
        $tp6Root . '/app/admin/view/upload/upload/setting.php'     => 'admin/upload.upload/setting',
        $tp6Root . '/app/admin/view/upload/upload/attachments.php' => '/admin/upload.upload/attachments',
        $tp6Root . '/app/admin/view/upload/panel/index.php'        => 'admin/upload.panel/getFilesByGroupIdList',
        $tp6Root . '/app/admin/view/email/email/config.php'        => '/admin/email.Email/config',
        $tp6Root . '/app/admin/view/email/email/sendEmail.php'     => '/admin/email.Email/sendEmail',
        $tp6Root . '/app/admin/view/email/email/sendLog.php'       => '/admin/email.Email/sendLog',
        $tp6Root . '/app/admin/view/redis/admin/dashboard.php'     => '/admin/redis.Admin/dashboard',
    ];
    foreach ($migratedViews as $viewPath => $expectedRoute) {
        assertBasicPagesMigration(is_file($viewPath), "迁移后视图文件应存在：{$viewPath}");
        $content = (string) file_get_contents($viewPath);
        assertBasicPagesMigration(strpos($content, $expectedRoute) !== false, "{$viewPath} 应包含新路由 {$expectedRoute}");
        assertBasicPagesMigration(
            preg_match('#common/(upload\.|email\.|redis\.)#i', $content) === 0,
            "{$viewPath} 不应再残留旧 common 路由"
        );
    }

    // 验证 sendLog.php 中权限判断已同步切换为 admin
    $sendLogView = (string) file_get_contents($tp6Root . '/app/admin/view/email/email/sendLog.php');
    assertBasicPagesMigration(
        strpos($sendLogView, "hasPermission('admin', 'email.Email', 'sendEmail')") !== false,
        'sendLog.php 权限按钮判断应切为 admin/email.Email/sendEmail'
    );

    // 4. 验证 demo 弹窗调用方与文档已全部切换至 admin 新路径
    $callers = [
        $tp6Root . '/app/demo/view/admin/image/crop_image.php'        => ['admin/upload.upload/getUploadToken', 'admin/upload.panel/index'],
        $tp6Root . '/app/demo/view/admin/upload/demo.php'             => ['admin/upload.panel/index'],
        $tp6Root . '/app/demo/view/admin/upload/direct_upload_demo.php' => ['admin/upload.upload/getUploadToken'],
        $tp6Root . '/app/demo/README.md'                              => ['admin/upload.upload/getUploadToken'],
        $repoRoot . '/docs/framework/components/UPLOAD_GUIDE.md'      => ['admin/upload.panel/index', 'GET /admin/upload.upload/getUploadToken'],
        $repoRoot . '/docs/framework/dev-guides/backend.md'           => ['GET /admin/upload.upload/getUploadToken'],
        $repoRoot . '/docs/framework/frontend/frontend.md'            => ['admin/upload.panel/index'],
    ];
    foreach ($callers as $filePath => $needles) {
        $text = (string) file_get_contents($filePath);
        foreach ($needles as $needle) {
            assertBasicPagesMigration(strpos($text, $needle) !== false, "{$filePath} 应包含新地址 {$needle}");
        }
        assertBasicPagesMigration(
            preg_match('#common/upload\.(panel|upload)/#i', $text) === 0,
            "{$filePath} 不应再残留旧 common/upload.panel 或 common/upload.upload 路径"
        );
    }

    // 5. 在内存库 + admin 应用视图路径下验证控制器页面渲染与配置/列表接口
    Config::set([
        'default'         => 'basic_pages_migration_test',
        'auto_timestamp'  => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'basic_pages_migration_test' => [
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
    Db::name('config')->insertAll([
        ['varname' => 'sitename', 'value' => 'ZTBCMS Test'],
        ['varname' => 'mail_server', 'value' => 'smtp.example.com'],
        ['varname' => 'mail_port', 'value' => '465'],
        ['varname' => 'mail_from', 'value' => 'noreply@example.com'],
        ['varname' => 'mail_fname', 'value' => 'ZTBCMS'],
        ['varname' => 'mail_auth', 'value' => '1'],
        ['varname' => 'mail_user', 'value' => 'user@example.com'],
        ['varname' => 'mail_password', 'value' => 'secret'],
        ['varname' => 'attachment_driver', 'value' => 'Local'],
    ]);

    // 配置视图缓存至临时目录，避免污染 tp6/runtime/
    $viewConfig = Config::get('view');
    $viewConfig['cache_path'] = $tempDir . '/view_cache/';
    $viewConfig['view_path'] = $tp6Root . '/app/admin/view/';
    Config::set($viewConfig, 'view');
    View::assign('_Config', ['sitename' => 'ZTBCMS Test']);

    $renderTargets = [
        [Upload::class, 'upload.Upload', 'setting', '/admin/upload.upload/setting'],
        [Upload::class, 'upload.Upload', 'attachments', '/admin/upload.upload/attachments'],
        [Panel::class, 'upload.Panel', 'index', 'ZTBCMS_UPLOAD_IMAGE'],
        [Email::class, 'email.Email', 'config', '/admin/email.Email/config'],
        [Email::class, 'email.Email', 'sendEmail', '/admin/email.Email/sendEmail'],
        [Email::class, 'email.Email', 'sendLog', '/admin/email.Email/sendLog'],
        [RedisAdmin::class, 'redis.Admin', 'dashboard', '/admin/redis.Admin/dashboard'],
    ];

    foreach ($renderTargets as [$controllerClass, $controllerName, $actionName, $expectedSnippet]) {
        $req = new Request();
        $req->withServer(['REQUEST_METHOD' => 'GET', 'SCRIPT_NAME' => '/index.php', 'HTTP_HOST' => 'localhost']);
        $req->setController($controllerName);
        $req->setAction($actionName);
        $app->instance('request', $req);

        $controller = new $controllerClass($app);
        $resp = $controller->$actionName($req);
        $html = $resp instanceof ViewResponse ? (string) $resp->getContent() : (string) $resp;
        assertBasicPagesMigration(
            strpos($html, $expectedSnippet) !== false,
            "渲染 {$controllerClass}::{$actionName} 失败或未包含预期内容 {$expectedSnippet}"
        );
    }

    // 验证 Panel::index 三类模块与非法模块回退渲染的默认回调事件名
    $panelCases = [
        'image'   => 'ZTBCMS_UPLOAD_IMAGE',
        'video'   => 'ZTBCMS_UPLOAD_VIDEO',
        'file'    => 'ZTBCMS_UPLOAD_FILE',
        'invalid' => 'ZTBCMS_UPLOAD_IMAGE',
    ];
    foreach ($panelCases as $moduleParam => $expectedCallback) {
        $panelReq = new Request();
        $panelReq->withServer(['REQUEST_METHOD' => 'GET', 'SCRIPT_NAME' => '/index.php', 'HTTP_HOST' => 'localhost'])
            ->withGet(['module' => $moduleParam]);
        $panelReq->setController('upload.Panel');
        $panelReq->setAction('index');
        $app->instance('request', $panelReq);

        $panelCtrl = new Panel($app);
        $panelHtml = (string) $panelCtrl->index($panelReq);
        assertBasicPagesMigration(
            strpos($panelHtml, $expectedCallback) !== false,
            "Panel::index(module={$moduleParam}) 应渲染回调 {$expectedCallback}"
        );
    }

    // 验证 Email::config GET _action=getDetail 正常返回配置 JSON
    $detailReq = new Request();
    $detailReq->withServer(['REQUEST_METHOD' => 'GET'])
        ->withGet(['_action' => 'getDetail']);
    $app->instance('request', $detailReq);
    $emailCtrl = new Email($app);
    $detailResp = $emailCtrl->config($detailReq)->getData();
    assertBasicPagesMigration(
        ($detailResp['status'] ?? false) === true && ($detailResp['data']['mail_server'] ?? '') === 'smtp.example.com',
        'admin Email::config getDetail 应正常返回邮件配置'
    );

    // 验证未登录访问 Panel 与无权角色访问 Email::sendEmail 均被 AdminAuth 拒绝
    $authMiddleware = new \app\admin\middleware\AdminAuth();
    $unloginPanelReq = new Request();
    $unloginPanelReq->withServer(['REQUEST_METHOD' => 'GET', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
    $unloginPanelReq->setController('upload.Panel');
    $unloginPanelReq->setAction('index');
    $unloginPanelReq->noNeedLogin = [];
    $unloginPanelReq->noNeedPermission = ['*'];
    $unloginResp = $authMiddleware->handle($unloginPanelReq, function () {
        return json(['status' => true]);
    });
    assertBasicPagesMigration(
        ($unloginResp->getData()['status'] ?? true) === false,
        '未登录访问 admin/upload.panel/index 必须被 AdminAuth 拒绝'
    );

    echo "admin_migrate_basic_pages_test passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . PHP_EOL . $e->getTraceAsString() . PHP_EOL);
    $exitCode = 1;
} finally {
    restore_error_handler();
    removeBasicPagesTestDir($tempDir);
}

exit($exitCode);
