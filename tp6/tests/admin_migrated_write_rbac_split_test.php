<?php

use app\admin\controller\cron\Dashboard as CronDashboard;
use app\admin\controller\email\Email as EmailController;
use app\admin\controller\upload\Upload as UploadController;
use app\admin\libs\migration\CommonMenuMigrator;
use app\admin\middleware\AdminAuth;
use app\admin\model\AdminUserModel;
use app\admin\service\AdminUserService;
use app\common\cronscript\DeleteCronLogScript;
use app\common\model\cron\CronConfigModel;
use app\common\model\upload\AttachmentModel;
use app\common\service\email\EmailService;
use think\App;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;
use think\facade\Session;
use think\Request;
use think\Response;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';
require_once dirname(__DIR__) . '/database/migrations/20261216001000_split_migrated_admin_write_permissions.php';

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
function assertMigratedSplitTrue(bool $condition, string $message): void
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
function assertMigratedSplitSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            '断言失败: ' . $message . ' | 预期: ' . var_export($expected, true) . ' | 实际: ' . var_export($actual, true)
        );
    }
}

/**
 * 递归删除测试临时目录
 *
 * @param string $dir 目录路径
 * @return string|null 清理失败信息，成功返回 null
 */
function cleanupMigratedSplitDir(string $dir): ?string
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
            $err = cleanupMigratedSplitDir($path);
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
 * 适配 SQLite 内存库的迁移子类
 */
class TestableSplitMigratedAdminWritePermissions extends SplitMigratedAdminWritePermissions
{
    /**
     * 检查 SQLite 表是否存在
     *
     * @param string $tableName 表名
     * @return bool
     */
    public function hasTable(string $tableName): bool
    {
        $rows = Db::query("SELECT name FROM sqlite_master WHERE type='table' AND name = ?", [$tableName]);
        return !empty($rows);
    }
}

/**
 * 重置登录态缓存
 *
 * @return void
 */
function resetMigratedSplitAuth(): void
{
    $ref = new ReflectionClass(AdminUserService::class);
    $prop = $ref->getProperty('userInfo');
    $prop->setAccessible(true);
    $prop->setValue(null, []);
    Session::clear();
}

/**
 * 经过 AdminAuth 调度目标控制器动作
 *
 * @param App    $app             应用实例
 * @param string $controllerClass 控制器类名
 * @param string $controllerName  路由控制器名（如 upload.upload）
 * @param string $method          HTTP 方法
 * @param string $action          方法名
 * @param array  $get             GET 参数
 * @param array  $post            POST 参数
 * @param int    $loginUserId     登录管理员 ID
 * @return Response
 */
function dispatchMigratedSplitAction(
    App $app,
    string $controllerClass,
    string $controllerName,
    string $method,
    string $action,
    array $get,
    array $post,
    int $loginUserId
): Response {
    resetMigratedSplitAuth();
    Session::set(AdminUserService::KEY_USER_ID, $loginUserId);

    $baseUrl = '/admin/' . $controllerName . '/' . $action;
    $request = new Request();
    $request->withServer([
        'REQUEST_METHOD'        => strtoupper($method),
        'REMOTE_ADDR'           => '127.0.0.1',
        'HTTP_HOST'             => 'localhost',
        'REQUEST_URI'           => $baseUrl,
        'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
    ])->withGet($get)->withPost($post);
    $request->setMethod(strtoupper($method));
    $request->setController($controllerName);
    $request->setAction($action);
    $request->setBaseUrl($baseUrl);
    $request->noNeedLogin = [];
    $request->noNeedPermission = [];
    $app->instance('request', $request);

    $ref = new ReflectionClass($controllerClass);
    $controller = $ref->newInstanceWithoutConstructor();

    return (new AdminAuth())->handle($request, function () use ($controller, $action, $request): Response {
        $result = $controller->{$action}($request);
        if ($result instanceof Response) {
            return $result;
        }
        if (is_array($result)) {
            return json($result);
        }
        return Response::create((string) $result, 'html');
    });
}

$tempDir = sys_get_temp_dir() . '/ztbcms_migrated_write_rbac_' . getmypid() . '_' . uniqid('', true);
$cacheDir = $tempDir . '/cache';
$cacheConfigured = false;
$exitCode = 0;

try {
    mkdir($cacheDir, 0755, true);

    $app = new App(dirname(__DIR__));
    $app->setRuntimePath($tempDir . '/runtime/');
    $app->initialize();
    $app->http->name('admin');
    $app->setAppPath($app->getBasePath() . 'admin' . DIRECTORY_SEPARATOR);
    configureIsolatedTestFileCache($cacheDir);
    $cacheConfigured = true;

    Config::set([
        'default'         => 'migrated_write_rbac_test',
        'auto_timestamp'  => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'migrated_write_rbac_test' => [
                'type'          => 'sqlite',
                'database'      => ':memory:',
                'prefix'        => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    // 初始化表结构
    Db::execute('CREATE TABLE role (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name VARCHAR(64) NOT NULL DEFAULT "",
        parentid INTEGER NOT NULL DEFAULT 0,
        status INTEGER NOT NULL DEFAULT 1,
        remark VARCHAR(255) NOT NULL DEFAULT "",
        listorder INTEGER NOT NULL DEFAULT 0,
        create_time INTEGER NOT NULL DEFAULT 0,
        update_time INTEGER NOT NULL DEFAULT 0
    )');
    Db::execute('CREATE TABLE user (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username VARCHAR(64) NOT NULL DEFAULT "",
        nickname VARCHAR(64) NOT NULL DEFAULT "",
        password VARCHAR(64) NOT NULL DEFAULT "",
        verify VARCHAR(32) NOT NULL DEFAULT "",
        email VARCHAR(128) NOT NULL DEFAULT "",
        info VARCHAR(255) NOT NULL DEFAULT "",
        avatar VARCHAR(255) NOT NULL DEFAULT "",
        phone VARCHAR(32) NOT NULL DEFAULT "",
        role_id INTEGER NOT NULL DEFAULT 1,
        status INTEGER NOT NULL DEFAULT 1,
        remark VARCHAR(255) NOT NULL DEFAULT "",
        last_login_ip VARCHAR(64) NOT NULL DEFAULT "",
        last_login_time INTEGER NOT NULL DEFAULT 0,
        create_time INTEGER NOT NULL DEFAULT 0,
        update_time INTEGER NOT NULL DEFAULT 0
    )');
    Db::execute('CREATE TABLE access (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        role_id INTEGER NOT NULL,
        app VARCHAR(64) NOT NULL DEFAULT "",
        controller VARCHAR(64) NOT NULL DEFAULT "",
        action VARCHAR(64) NOT NULL DEFAULT "",
        status INTEGER NOT NULL DEFAULT 1
    )');
    Db::execute('CREATE TABLE user_operate_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL DEFAULT 0,
        user_name VARCHAR(64) NOT NULL DEFAULT "",
        create_time INTEGER NOT NULL DEFAULT 0,
        ip VARCHAR(45) NOT NULL DEFAULT "",
        source_type VARCHAR(64) NOT NULL DEFAULT "",
        source VARCHAR(64) NOT NULL DEFAULT "",
        content TEXT
    )');
    Db::execute('CREATE TABLE menu (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name VARCHAR(50) NOT NULL DEFAULT "",
        parentid INTEGER NOT NULL DEFAULT 0,
        app VARCHAR(255) NOT NULL DEFAULT "",
        controller VARCHAR(255) NOT NULL DEFAULT "",
        action VARCHAR(255) NOT NULL DEFAULT "",
        parameter VARCHAR(255) NOT NULL DEFAULT "",
        type INTEGER NOT NULL DEFAULT 1,
        status INTEGER NOT NULL DEFAULT 0,
        remark VARCHAR(255) NOT NULL DEFAULT "",
        listorder INTEGER NOT NULL DEFAULT 0,
        icon VARCHAR(255) NOT NULL DEFAULT ""
    )');
    Db::execute('CREATE TABLE config (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        varname VARCHAR(128) NOT NULL UNIQUE DEFAULT "",
        info VARCHAR(255) NOT NULL DEFAULT "",
        groupid INTEGER NOT NULL DEFAULT 1,
        value TEXT
    )');
    Db::execute('CREATE TABLE attachment (
        aid INTEGER PRIMARY KEY AUTOINCREMENT,
        module VARCHAR(32) NOT NULL DEFAULT "image",
        filename VARCHAR(255) NOT NULL DEFAULT "",
        filepath VARCHAR(255) NOT NULL DEFAULT "",
        fileurl VARCHAR(255) NOT NULL DEFAULT "",
        filesize INTEGER NOT NULL DEFAULT 1000,
        driver VARCHAR(32) NOT NULL DEFAULT "Local",
        user_type VARCHAR(32) NOT NULL DEFAULT "admin",
        user_id INTEGER NOT NULL DEFAULT 1,
        create_time INTEGER NOT NULL DEFAULT 0,
        update_time INTEGER NOT NULL DEFAULT 0,
        delete_time INTEGER NOT NULL DEFAULT 0
    )');
    Db::execute('CREATE TABLE cron_config (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        key VARCHAR(64) NOT NULL UNIQUE,
        value VARCHAR(255) NOT NULL DEFAULT "",
        title VARCHAR(64) NOT NULL DEFAULT "",
        descrption VARCHAR(255) NOT NULL DEFAULT ""
    )');
    Db::execute('CREATE TABLE cron (
        cron_id INTEGER PRIMARY KEY AUTOINCREMENT,
        type INTEGER NOT NULL DEFAULT 0,
        subject VARCHAR(50) NOT NULL DEFAULT "",
        loop_type VARCHAR(20) NOT NULL DEFAULT "",
        loop_daytime VARCHAR(50) NOT NULL DEFAULT "",
        cron_file VARCHAR(255) NOT NULL DEFAULT "",
        isopen INTEGER NOT NULL DEFAULT 1,
        created_time INTEGER NOT NULL DEFAULT 0,
        modified_time INTEGER NOT NULL DEFAULT 0,
        next_time INTEGER NOT NULL DEFAULT 0,
        data TEXT
    )');
    Db::execute('CREATE TABLE cron_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        cron_id INTEGER NOT NULL DEFAULT 0,
        start_time INTEGER NOT NULL DEFAULT 0,
        end_time INTEGER NOT NULL DEFAULT 0,
        use_time REAL NOT NULL DEFAULT 0,
        result INTEGER NOT NULL DEFAULT 0
    )');
    Db::execute('CREATE TABLE module (
        module VARCHAR(32) PRIMARY KEY,
        modulename VARCHAR(64) NOT NULL DEFAULT "",
        disabled INTEGER NOT NULL DEFAULT 0
    )');
    Db::execute('CREATE TABLE email_send_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        to_email VARCHAR(255) NOT NULL DEFAULT "",
        from_email VARCHAR(255) NOT NULL DEFAULT "",
        subject VARCHAR(255) NOT NULL DEFAULT "",
        content TEXT,
        status INTEGER NOT NULL DEFAULT 0,
        error_msg TEXT,
        send_time INTEGER NOT NULL DEFAULT 0
    )');

    Db::name('role')->insertAll([
        ['id' => 1, 'name' => '超级管理员', 'parentid' => 0, 'status' => 1],
        ['id' => 2, 'name' => '只读观察员', 'parentid' => 1, 'status' => 1],
        ['id' => 3, 'name' => '写权限操作员', 'parentid' => 1, 'status' => 1],
    ]);
    Db::name('user')->insertAll([
        ['id' => 1, 'username' => 'root', 'role_id' => 1, 'status' => AdminUserModel::STATUS_ENABLE],
        ['id' => 2, 'username' => 'readonly', 'role_id' => 2, 'status' => AdminUserModel::STATUS_ENABLE],
        ['id' => 3, 'username' => 'writer', 'role_id' => 3, 'status' => AdminUserModel::STATUS_ENABLE],
    ]);

    // 角色 2：仅有只读页面权限
    // 角色 3：同时拥有独立写操作权限
    Db::name('access')->insertAll([
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'upload.upload', 'action' => 'attachments', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'upload.upload', 'action' => 'setting', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'cron.dashboard', 'action' => 'index', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'cron.dashboard', 'action' => 'addOrEditCron', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'email.Email', 'action' => 'config', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'email.Email', 'action' => 'sendEmail', 'status' => 1],

        ['role_id' => 3, 'app' => 'admin', 'controller' => 'upload.upload', 'action' => 'attachments', 'status' => 1],
        ['role_id' => 3, 'app' => 'admin', 'controller' => 'upload.upload', 'action' => 'deleteAttachment', 'status' => 1],
        ['role_id' => 3, 'app' => 'admin', 'controller' => 'upload.upload', 'action' => 'batchDeleteAttachments', 'status' => 1],
        ['role_id' => 3, 'app' => 'admin', 'controller' => 'upload.upload', 'action' => 'setting', 'status' => 1],
        ['role_id' => 3, 'app' => 'admin', 'controller' => 'upload.upload', 'action' => 'saveSetting', 'status' => 1],
        ['role_id' => 3, 'app' => 'admin', 'controller' => 'cron.dashboard', 'action' => 'index', 'status' => 1],
        ['role_id' => 3, 'app' => 'admin', 'controller' => 'cron.dashboard', 'action' => 'setCronEnable', 'status' => 1],
        ['role_id' => 3, 'app' => 'admin', 'controller' => 'cron.dashboard', 'action' => 'setCronSecretKey', 'status' => 1],
        ['role_id' => 3, 'app' => 'admin', 'controller' => 'cron.dashboard', 'action' => 'addOrEditCron', 'status' => 1],
        ['role_id' => 3, 'app' => 'admin', 'controller' => 'cron.dashboard', 'action' => 'submitCron', 'status' => 1],
        ['role_id' => 3, 'app' => 'admin', 'controller' => 'email.Email', 'action' => 'config', 'status' => 1],
        ['role_id' => 3, 'app' => 'admin', 'controller' => 'email.Email', 'action' => 'saveConfig', 'status' => 1],
        ['role_id' => 3, 'app' => 'admin', 'controller' => 'email.Email', 'action' => 'sendEmail', 'status' => 1],
        ['role_id' => 3, 'app' => 'admin', 'controller' => 'email.Email', 'action' => 'doSendEmail', 'status' => 1],
    ]);

    Db::name('config')->insertAll([
        ['varname' => 'sitename', 'value' => 'OriginalSite'],
        ['varname' => 'attachment_driver', 'value' => 'Local'],
        ['varname' => 'uploadmaxsize', 'value' => '2048'],
        ['varname' => 'qtuploadmaxsize', 'value' => '1024'],
        ['varname' => 'uploadallowext', 'value' => 'jpg|png'],
        ['varname' => 'mail_server', 'value' => 'smtp.old.local'],
        ['varname' => 'mail_port', 'value' => '465'],
        ['varname' => 'mail_from', 'value' => 'old@example.com'],
        ['varname' => 'mail_fname', 'value' => 'OldSender'],
        ['varname' => 'mail_auth', 'value' => '1'],
        ['varname' => 'mail_user', 'value' => 'old_user'],
        ['varname' => 'mail_password', 'value' => 'old_pwd'],
    ]);
    Db::name('attachment')->insertAll([
        ['aid' => 1, 'module' => 'image', 'filename' => 'a.png', 'filepath' => '', 'filesize' => 2000, 'driver' => 'Local'],
        ['aid' => 2, 'module' => 'image', 'filename' => 'b.png', 'filepath' => '', 'filesize' => 3000, 'driver' => 'Local'],
        ['aid' => 3, 'module' => 'image', 'filename' => 'c.png', 'filepath' => '', 'filesize' => 4000, 'driver' => 'Local'],
    ]);
    Db::name('cron_config')->insertAll([
        ['key' => CronConfigModel::KEY_ENABLE_CRON, 'value' => '1', 'title' => '开关'],
        ['key' => CronConfigModel::KEY_ENABLE_SECRET_KEY, 'value' => 'init_secret', 'title' => '密钥'],
    ]);
    Db::name('cron')->insert([
        'cron_id'      => 1,
        'type'         => 0,
        'subject'      => '已有任务',
        'loop_type'    => 'hour',
        'loop_daytime' => '0-0-10',
        'cron_file'    => DeleteCronLogScript::class,
        'isopen'       => 1,
        'created_time' => time(),
        'next_time'    => time() + 3600,
    ]);

    // ==================== 1. Upload 模块 RBAC 拆分验证 ====================
    // 1.1 只读角色可查看列表与设置，但旧 _action POST 绕过与独立写接口均被拒且数据不变
    $roList = dispatchMigratedSplitAction($app, UploadController::class, 'upload.upload', 'GET', 'attachments', ['_action' => 'getList'], [], 2);
    assertMigratedSplitSame(true, $roList->getData()['status'] ?? false, '只读角色应可查询附件列表');

    $roSetting = dispatchMigratedSplitAction($app, UploadController::class, 'upload.upload', 'GET', 'setting', [], [], 2);
    assertMigratedSplitSame(true, $roSetting->getData()['status'] ?? false, '只读角色应可查询上传设置');

    $roBypassDel = dispatchMigratedSplitAction($app, UploadController::class, 'upload.upload', 'POST', 'attachments', [], ['_action' => 'doDelete', 'aid' => 1], 2);
    assertMigratedSplitSame(405, $roBypassDel->getCode(), '只读角色向 attachments 发送 POST _action=doDelete 必须返回 405');

    $roBypassBatch = dispatchMigratedSplitAction($app, UploadController::class, 'upload.upload', 'POST', 'attachments', [], ['_action' => 'doBatchDelete', 'aids' => [1, 2]], 2);
    assertMigratedSplitSame(405, $roBypassBatch->getCode(), '只读角色向 attachments 发送 POST _action=doBatchDelete 必须返回 405');

    $roBypassSet = dispatchMigratedSplitAction($app, UploadController::class, 'upload.upload', 'POST', 'setting', [], ['attachment_driver' => 'Aliyun'], 2);
    assertMigratedSplitSame(405, $roBypassSet->getCode(), '只读角色向 setting 发送 POST 必须返回 405');

    foreach (['deleteAttachment' => ['aid' => 1], 'batchDeleteAttachments' => ['aids' => [1, 2]], 'saveSetting' => ['attachment_driver' => 'Aliyun']] as $act => $payload) {
        $roDeny = dispatchMigratedSplitAction($app, UploadController::class, 'upload.upload', 'POST', $act, [], $payload, 2);
        assertMigratedSplitSame(403, (int) ($roDeny->getData()['code'] ?? 0), "只读角色调用 {$act} 必须被 AdminAuth 拒绝 403");
    }
    assertMigratedSplitSame(3, AttachmentModel::count(), '只读角色越权尝试不得删除任何附件');
    assertMigratedSplitSame('Local', Db::name('config')->where('varname', 'attachment_driver')->value('value'), '只读角色越权尝试不得修改上传配置');

    // 1.2 授权角色写操作验证：拒绝 GET、拒绝仅 Query 传参、白名单过滤、正常删除与保存
    foreach (['deleteAttachment', 'batchDeleteAttachments', 'saveSetting'] as $act) {
        $getDeny = dispatchMigratedSplitAction($app, UploadController::class, 'upload.upload', 'GET', $act, ['aid' => 1], [], 3);
        assertMigratedSplitSame(405, $getDeny->getCode(), "授权角色 GET 访问 {$act} 必须返回 405");
    }
    $queryOnlyDel = dispatchMigratedSplitAction($app, UploadController::class, 'upload.upload', 'POST', 'deleteAttachment', ['aid' => 1], [], 3);
    assertMigratedSplitSame(false, $queryOnlyDel->getData()['status'] ?? true, 'deleteAttachment 仅 Query 传 aid 必须拒绝');
    assertMigratedSplitSame(3, AttachmentModel::count(), '仅 Query 传 aid 不得删除附件');

    $delOk = dispatchMigratedSplitAction($app, UploadController::class, 'upload.upload', 'POST', 'deleteAttachment', [], ['aid' => 1], 3);
    assertMigratedSplitSame(true, $delOk->getData()['status'] ?? false, '授权角色 POST deleteAttachment 应成功');
    assertMigratedSplitSame(2, AttachmentModel::count(), '删除后应剩余 2 条有效附件');

    // 标量 aids 与混合非法元素应整体拒绝，不得部分删除
    $scalarBatch = dispatchMigratedSplitAction($app, UploadController::class, 'upload.upload', 'POST', 'batchDeleteAttachments', [], ['aids' => '2'], 3);
    assertMigratedSplitSame(false, $scalarBatch->getData()['status'] ?? true, 'batchDeleteAttachments 传入标量 aids 应拒绝');
    $mixedBatch = dispatchMigratedSplitAction($app, UploadController::class, 'upload.upload', 'POST', 'batchDeleteAttachments', [], ['aids' => ['2', 'invalid']], 3);
    assertMigratedSplitSame(false, $mixedBatch->getData()['status'] ?? true, 'batchDeleteAttachments 含非法元素时应整体拒绝');
    assertMigratedSplitSame(2, AttachmentModel::count(), '非法批量删除请求不得删除任何附件');

    $batchOk = dispatchMigratedSplitAction($app, UploadController::class, 'upload.upload', 'POST', 'batchDeleteAttachments', [], ['aids' => ['2', '3']], 3);
    assertMigratedSplitSame(true, $batchOk->getData()['status'] ?? false, '授权角色 POST batchDeleteAttachments 应成功');
    assertMigratedSplitSame(0, AttachmentModel::count(), '批量删除后有效附件应为空');

    // saveSetting 参数合法性校验（空体、非法驱动、数组类型、超范围数值均拒绝且不改库）
    assertMigratedSplitSame(false, dispatchMigratedSplitAction($app, UploadController::class, 'upload.upload', 'POST', 'saveSetting', [], [], 3)->getData()['status'] ?? true, 'saveSetting 空 Body 应拒绝');
    assertMigratedSplitSame(false, dispatchMigratedSplitAction($app, UploadController::class, 'upload.upload', 'POST', 'saveSetting', [], ['sitename' => 'X'], 3)->getData()['status'] ?? true, 'saveSetting 仅含非白名单字段应拒绝');
    assertMigratedSplitSame(false, dispatchMigratedSplitAction($app, UploadController::class, 'upload.upload', 'POST', 'saveSetting', [], ['attachment_driver' => 'UnknownCloud'], 3)->getData()['status'] ?? true, 'saveSetting 不支持的驱动应拒绝');
    assertMigratedSplitSame(false, dispatchMigratedSplitAction($app, UploadController::class, 'upload.upload', 'POST', 'saveSetting', [], ['uploadallowext' => ['jpg']], 3)->getData()['status'] ?? true, 'saveSetting 传入数组值应拒绝');
    assertMigratedSplitSame(false, dispatchMigratedSplitAction($app, UploadController::class, 'upload.upload', 'POST', 'saveSetting', [], ['watermarkpct' => '150'], 3)->getData()['status'] ?? true, 'saveSetting 水印透明度超范围应拒绝');
    assertMigratedSplitSame(false, dispatchMigratedSplitAction($app, UploadController::class, 'upload.upload', 'POST', 'saveSetting', [], ['uploadmaxsize' => ''], 3)->getData()['status'] ?? true, 'saveSetting 空字符串 uploadmaxsize 应拒绝（防止 PHP 8.3 乘法 TypeError）');
    assertMigratedSplitSame(false, dispatchMigratedSplitAction($app, UploadController::class, 'upload.upload', 'POST', 'saveSetting', [], ['qtuploadmaxsize' => '   '], 3)->getData()['status'] ?? true, 'saveSetting 纯空白 qtuploadmaxsize 应拒绝');
    assertMigratedSplitSame('Local', Db::name('config')->where('varname', 'attachment_driver')->value('value'), 'saveSetting 校验失败不得修改配置');
    assertMigratedSplitSame('2048', Db::name('config')->where('varname', 'uploadmaxsize')->value('value'), 'uploadmaxsize 校验失败不得覆盖原配置');
    assertMigratedSplitSame('1024', Db::name('config')->where('varname', 'qtuploadmaxsize')->value('value'), 'qtuploadmaxsize 校验失败不得覆盖原配置');

    $saveUploadOk = dispatchMigratedSplitAction($app, UploadController::class, 'upload.upload', 'POST', 'saveSetting', [], [
        'attachment_driver' => 'Qiniu',
        'uploadallowext'    => 'jpg|svg|png',
        'watermarkenable'   => '1',
        'watermarkpct'      => '80',
        'sitename'          => 'HACKED_SITE',
    ], 3);
    assertMigratedSplitSame(true, $saveUploadOk->getData()['status'] ?? false, '授权角色 POST saveSetting 应成功');
    assertMigratedSplitSame('Qiniu', Db::name('config')->where('varname', 'attachment_driver')->value('value'), 'saveSetting 应更新白名单上传配置');
    assertMigratedSplitSame('jpg|png', Db::name('config')->where('varname', 'uploadallowext')->value('value'), 'saveSetting 应继续过滤高危 svg 后缀');
    assertMigratedSplitSame('OriginalSite', Db::name('config')->where('varname', 'sitename')->value('value'), 'saveSetting 不得覆盖非白名单站点配置 sitename');

    // ==================== 2. Cron 模块 RBAC 拆分验证 ====================
    $roCronStatus = dispatchMigratedSplitAction($app, CronDashboard::class, 'cron.dashboard', 'GET', 'index', ['_action' => 'getCronStatus'], [], 2);
    assertMigratedSplitSame(true, $roCronStatus->getData()['status'] ?? false, '只读角色应可获取计划任务状态');

    $roCronDetail = dispatchMigratedSplitAction($app, CronDashboard::class, 'cron.dashboard', 'GET', 'addOrEditCron', ['_action' => 'getCronDetail', 'cron_id' => 1], [], 2);
    assertMigratedSplitSame(true, $roCronDetail->getData()['status'] ?? false, '只读角色应可查询计划任务详情');

    assertMigratedSplitSame(405, dispatchMigratedSplitAction($app, CronDashboard::class, 'cron.dashboard', 'POST', 'index', [], ['_action' => 'setCronEnable', 'enable' => 0], 2)->getCode(), 'index POST _action=setCronEnable 必须返回 405');
    assertMigratedSplitSame(405, dispatchMigratedSplitAction($app, CronDashboard::class, 'cron.dashboard', 'POST', 'index', [], ['_action' => 'setCronSecretKey', 'secret_key' => 'evil'], 2)->getCode(), 'index POST _action=setCronSecretKey 必须返回 405');
    assertMigratedSplitSame(405, dispatchMigratedSplitAction($app, CronDashboard::class, 'cron.dashboard', 'POST', 'addOrEditCron', [], ['_action' => 'submitCron'], 2)->getCode(), 'addOrEditCron POST _action=submitCron 必须返回 405');

    foreach (['setCronEnable' => ['enable' => 0], 'setCronSecretKey' => ['secret_key' => 'evil'], 'submitCron' => []] as $act => $payload) {
        $roCronDeny = dispatchMigratedSplitAction($app, CronDashboard::class, 'cron.dashboard', 'POST', $act, [], $payload, 2);
        assertMigratedSplitSame(403, (int) ($roCronDeny->getData()['code'] ?? 0), "只读角色调用 cron.dashboard/{$act} 必须返回 403");
    }
    assertMigratedSplitSame('1', Db::name('cron_config')->where('key', CronConfigModel::KEY_ENABLE_CRON)->value('value'), '只读角色越权尝试不得修改计划任务开关');
    assertMigratedSplitSame('init_secret', Db::name('cron_config')->where('key', CronConfigModel::KEY_ENABLE_SECRET_KEY)->value('value'), '只读角色越权尝试不得修改调度密钥');

    // 授权角色写操作验证
    $badEnable = dispatchMigratedSplitAction($app, CronDashboard::class, 'cron.dashboard', 'POST', 'setCronEnable', ['enable' => 0], ['enable' => '2'], 3);
    assertMigratedSplitSame(false, $badEnable->getData()['status'] ?? true, 'setCronEnable 应拒绝非法开关值');
    $okEnable = dispatchMigratedSplitAction($app, CronDashboard::class, 'cron.dashboard', 'POST', 'setCronEnable', [], ['enable' => '0'], 3);
    assertMigratedSplitSame(true, $okEnable->getData()['status'] ?? false, '授权角色 POST setCronEnable 应成功');
    assertMigratedSplitSame('0', Db::name('cron_config')->where('key', CronConfigModel::KEY_ENABLE_CRON)->value('value'), '开关值应更新为 0');

    // setCronSecretKey：缺字段/仅 Query 不得清空原密钥，显式空字符串才禁用，合法字符串正常更新
    $missingSecret = dispatchMigratedSplitAction($app, CronDashboard::class, 'cron.dashboard', 'POST', 'setCronSecretKey', ['secret_key' => 'from_query'], [], 3);
    assertMigratedSplitSame(false, $missingSecret->getData()['status'] ?? true, 'setCronSecretKey POST 缺失 secret_key（仅 Query）应拒绝');
    assertMigratedSplitSame('init_secret', Db::name('cron_config')->where('key', CronConfigModel::KEY_ENABLE_SECRET_KEY)->value('value'), '缺失 secret_key 不得清空原调度密钥');

    $clearSecret = dispatchMigratedSplitAction($app, CronDashboard::class, 'cron.dashboard', 'POST', 'setCronSecretKey', [], ['secret_key' => ''], 3);
    assertMigratedSplitSame(true, $clearSecret->getData()['status'] ?? false, 'setCronSecretKey 显式传空字符串应允许禁用 Web 调度');
    assertMigratedSplitSame('', Db::name('cron_config')->where('key', CronConfigModel::KEY_ENABLE_SECRET_KEY)->value('value'), '显式空字符串应清空调度密钥');

    $okSecret = dispatchMigratedSplitAction($app, CronDashboard::class, 'cron.dashboard', 'POST', 'setCronSecretKey', [], ['secret_key' => 'new_secret_key'], 3);
    assertMigratedSplitSame(true, $okSecret->getData()['status'] ?? false, '授权角色 POST setCronSecretKey 应成功');
    assertMigratedSplitSame('new_secret_key', Db::name('cron_config')->where('key', CronConfigModel::KEY_ENABLE_SECRET_KEY)->value('value'), '调度密钥应更新');

    // submitCron：不存在的 cron_id 拒绝转为新增；非法字段拒绝；新增与编辑已有任务均正常
    $missingCronEdit = dispatchMigratedSplitAction($app, CronDashboard::class, 'cron.dashboard', 'POST', 'submitCron', [], [
        'cron_id'   => '999',
        'form'      => [
            'type'      => 0,
            'subject'   => '编辑不存在任务',
            'loop_type' => 'hour',
            'cron_file' => DeleteCronLogScript::class,
            'isopen'    => 1,
        ],
        'loop_data' => ['hour_minute' => 15],
    ], 3);
    assertMigratedSplitSame(false, $missingCronEdit->getData()['status'] ?? true, 'submitCron 编辑不存在的 cron_id 必须拒绝而非转为新增');
    assertMigratedSplitSame(1, Db::name('cron')->count(), '编辑不存在任务不得新增记录');

    $badCronSubject = dispatchMigratedSplitAction($app, CronDashboard::class, 'cron.dashboard', 'POST', 'submitCron', [], [
        'cron_id'   => '',
        'form'      => [
            'type'      => 0,
            'subject'   => '   ',
            'loop_type' => 'hour',
            'cron_file' => DeleteCronLogScript::class,
            'isopen'    => 1,
        ],
        'loop_data' => ['hour_minute' => 15],
    ], 3);
    assertMigratedSplitSame(false, $badCronSubject->getData()['status'] ?? true, 'submitCron 空标题应拒绝');

    $overlenCronSubject = dispatchMigratedSplitAction($app, CronDashboard::class, 'cron.dashboard', 'POST', 'submitCron', [], [
        'cron_id'   => '',
        'form'      => [
            'type'      => 0,
            'subject'   => str_repeat('a', 51),
            'loop_type' => 'hour',
            'cron_file' => DeleteCronLogScript::class,
            'isopen'    => 1,
        ],
        'loop_data' => ['hour_minute' => 15],
    ], 3);
    assertMigratedSplitSame(false, $overlenCronSubject->getData()['status'] ?? true, 'submitCron 51 字符超长标题应拒绝（表定义 varchar(50)）');

    $overflowCronType = dispatchMigratedSplitAction($app, CronDashboard::class, 'cron.dashboard', 'POST', 'submitCron', [], [
        'cron_id'   => '',
        'form'      => [
            'type'      => 128,
            'subject'   => str_repeat('b', 50),
            'loop_type' => 'hour',
            'cron_file' => DeleteCronLogScript::class,
            'isopen'    => 1,
        ],
        'loop_data' => ['hour_minute' => 15],
    ], 3);
    assertMigratedSplitSame(false, $overflowCronType->getData()['status'] ?? true, 'submitCron type 超出 TINYINT 范围应拒绝');

    $editCronOk = dispatchMigratedSplitAction($app, CronDashboard::class, 'cron.dashboard', 'POST', 'submitCron', [], [
        'cron_id'   => '1',
        'form'      => [
            'type'      => 0,
            'subject'   => str_repeat('题', 50),
            'loop_type' => 'hour',
            'cron_file' => DeleteCronLogScript::class,
            'isopen'    => 0,
        ],
        'loop_data' => ['hour_minute' => 30],
    ], 3);
    assertMigratedSplitSame(true, $editCronOk->getData()['status'] ?? false, 'submitCron 编辑已有任务（恰好 50 字符）应成功');
    assertMigratedSplitSame(1, Db::name('cron')->count(), '编辑已有任务不应改变记录总数');
    assertMigratedSplitSame(str_repeat('题', 50), Db::name('cron')->where('cron_id', 1)->value('subject'), '编辑后 50 字符任务标题应完整更新');

    $okCronSubmit = dispatchMigratedSplitAction($app, CronDashboard::class, 'cron.dashboard', 'POST', 'submitCron', [], [
        'cron_id'   => '',
        'form'      => [
            'type'      => 0,
            'subject'   => '新拆分任务',
            'loop_type' => 'hour',
            'cron_file' => DeleteCronLogScript::class,
            'isopen'    => 1,
        ],
        'loop_data' => ['hour_minute' => 20],
    ], 3);
    assertMigratedSplitSame(true, $okCronSubmit->getData()['status'] ?? false, '授权角色 POST submitCron 应成功');
    assertMigratedSplitSame(2, Db::name('cron')->count(), '任务表应新增一条记录');

    // ==================== 3. Email 模块 RBAC 拆分验证 ====================
    $roMailDetail = dispatchMigratedSplitAction($app, EmailController::class, 'email.Email', 'GET', 'config', ['_action' => 'getDetail'], [], 2);
    assertMigratedSplitSame(true, $roMailDetail->getData()['status'] ?? false, '只读角色应可查询邮件配置');

    assertMigratedSplitSame(405, dispatchMigratedSplitAction($app, EmailController::class, 'email.Email', 'POST', 'config', [], ['mail_server' => 'evil'], 2)->getCode(), 'email.Email/config POST 必须返回 405');
    assertMigratedSplitSame(405, dispatchMigratedSplitAction($app, EmailController::class, 'email.Email', 'POST', 'sendEmail', [], ['_action' => 'doSendEmail'], 2)->getCode(), 'email.Email/sendEmail POST _action=doSendEmail 必须返回 405');

    assertMigratedSplitSame(403, (int) (dispatchMigratedSplitAction($app, EmailController::class, 'email.Email', 'POST', 'saveConfig', [], ['mail_server' => 'evil'], 2)->getData()['code'] ?? 0), '只读角色调用 saveConfig 必须返回 403');
    assertMigratedSplitSame(403, (int) (dispatchMigratedSplitAction($app, EmailController::class, 'email.Email', 'POST', 'doSendEmail', [], ['to_email' => 'a@b.com'], 2)->getData()['code'] ?? 0), '只读角色调用 doSendEmail 必须返回 403');
    assertMigratedSplitSame('smtp.old.local', Db::name('config')->where('varname', 'mail_server')->value('value'), '只读角色越权尝试不得修改邮件配置');

    // saveConfig：空体/非法端口/非法邮箱/部分更新不得清空其他字段为 NULL
    assertMigratedSplitSame(false, dispatchMigratedSplitAction($app, EmailController::class, 'email.Email', 'POST', 'saveConfig', [], [], 3)->getData()['status'] ?? true, 'saveConfig 空 Body 应拒绝');
    assertMigratedSplitSame(false, dispatchMigratedSplitAction($app, EmailController::class, 'email.Email', 'POST', 'saveConfig', [], ['mail_port' => '99999'], 3)->getData()['status'] ?? true, 'saveConfig 非法端口应拒绝');
    assertMigratedSplitSame(false, dispatchMigratedSplitAction($app, EmailController::class, 'email.Email', 'POST', 'saveConfig', [], ['mail_from' => 'not-an-email'], 3)->getData()['status'] ?? true, 'saveConfig 非法发件人邮箱应拒绝');

    $partialMailSave = dispatchMigratedSplitAction($app, EmailController::class, 'email.Email', 'POST', 'saveConfig', [], [
        'mail_port' => '587',
    ], 3);
    assertMigratedSplitSame(true, $partialMailSave->getData()['status'] ?? false, 'saveConfig 部分字段提交应成功');
    assertMigratedSplitSame('587', Db::name('config')->where('varname', 'mail_port')->value('value'), '部分提交应更新 mail_port');
    assertMigratedSplitSame('old_pwd', Db::name('config')->where('varname', 'mail_password')->value('value'), '部分提交绝不得将未提交的 mail_password 清空为 NULL');

    $okMailSave = dispatchMigratedSplitAction($app, EmailController::class, 'email.Email', 'POST', 'saveConfig', [], [
        'mail_server'   => 'smtp.new.local',
        'mail_port'     => '587',
        'mail_from'     => 'new@example.com',
        'mail_fname'    => 'NewSender',
        'mail_auth'     => '1',
        'mail_user'     => 'new_user',
        'mail_password' => '  new_pwd_with_spaces  ',
        'sitename'      => 'HACKED_BY_MAIL',
    ], 3);
    assertMigratedSplitSame(true, $okMailSave->getData()['status'] ?? false, '授权角色 POST saveConfig 应成功');
    assertMigratedSplitSame('smtp.new.local', Db::name('config')->where('varname', 'mail_server')->value('value'), 'saveConfig 应更新邮件服务器');
    assertMigratedSplitSame('  new_pwd_with_spaces  ', Db::name('config')->where('varname', 'mail_password')->value('value'), 'saveConfig 应原样保留包含首尾空格的 SMTP 密码');
    assertMigratedSplitSame('OriginalSite', Db::name('config')->where('varname', 'sitename')->value('value'), 'saveConfig 不得覆盖 sitename');

    // doSendEmail 参数校验与 EmailService 异常/日志故障兜底
    $badMailSend = dispatchMigratedSplitAction($app, EmailController::class, 'email.Email', 'POST', 'doSendEmail', [], [
        'to_email' => ['invalid_array'],
        'subject'  => 'hi',
        'content'  => 'body',
    ], 3);
    assertMigratedSplitSame(false, $badMailSend->getData()['status'] ?? true, 'doSendEmail 传入非标量参数必须拒绝');

    $badEmailFormat = dispatchMigratedSplitAction($app, EmailController::class, 'email.Email', 'POST', 'doSendEmail', [], [
        'to_email' => 'invalid-email',
        'subject'  => 'hi',
        'content'  => 'body',
    ], 3);
    assertMigratedSplitSame(false, $badEmailFormat->getData()['status'] ?? true, 'doSendEmail 非法邮箱格式必须返回业务错误而非抛异常');

    $longEmail = str_repeat('a', 55) . '@example.com';
    assertMigratedSplitSame(false, dispatchMigratedSplitAction($app, EmailController::class, 'email.Email', 'POST', 'doSendEmail', [], [
        'to_email' => $longEmail,
        'subject'  => 'hi',
        'content'  => 'body',
    ], 3)->getData()['status'] ?? true, 'doSendEmail 超过 64 字符的邮箱必须拒绝');

    $overlenSubject = dispatchMigratedSplitAction($app, EmailController::class, 'email.Email', 'POST', 'doSendEmail', [], [
        'to_email' => 'valid@example.com',
        'subject'  => str_repeat('s', 257),
        'content'  => 'body',
    ], 3);
    assertMigratedSplitSame(false, $overlenSubject->getData()['status'] ?? true, 'doSendEmail 超过 256 字符的标题必须拒绝');

    $emptySubject = dispatchMigratedSplitAction($app, EmailController::class, 'email.Email', 'POST', 'doSendEmail', [], [
        'to_email' => 'valid@example.com',
        'subject'  => '   ',
        'content'  => 'body',
    ], 3);
    assertMigratedSplitSame(false, $emptySubject->getData()['status'] ?? true, 'doSendEmail 空标题必须拒绝');

    // 验证 EmailService 在配置发件地址非法时不抛未捕获异常而是返回结构化失败并记日志，且即使日志表写入失败也不向外抛异常
    Db::name('config')->where('varname', 'mail_from')->update(['value' => 'bad-from-address']);
    \app\common\service\ConfigService::getInstance()->clearConfigCache();
    $svcErrRes = EmailService::send('valid@example.com', str_repeat('长', 300), 'test body');
    assertMigratedSplitSame(false, $svcErrRes['status'] ?? true, 'EmailService 遇到非法 mail_from 应捕获 PHPMailer 异常并返回失败数组');
    assertMigratedSplitSame(1, Db::name('email_send_log')->where('status', 0)->count(), 'EmailService 异常失败应记录发送失败日志');
    assertMigratedSplitSame(256, mb_strlen((string) Db::name('email_send_log')->order('id', 'desc')->value('subject'), 'UTF-8'), 'EmailService 落库日志标题应安全截断至 256 字符');

    Db::execute('DROP TABLE email_send_log');
    $svcLogFailRes = EmailService::send('valid@example.com', 'test subject', 'test body');
    assertMigratedSplitSame(false, $svcLogFailRes['status'] ?? true, '日志表异常时 EmailService 仍应返回结构化结果而非向外抛数据库异常');

    // ==================== 4. 视图按钮权限守卫与请求地址验证 ====================
    $tp6Root = dirname(__DIR__);
    $viewChecks = [
        $tp6Root . '/app/admin/view/upload/upload/attachments.php' => [
            "hasPermission('admin', 'upload.upload', 'deleteAttachment')",
            "hasPermission('admin', 'upload.upload', 'batchDeleteAttachments')",
            '/admin/upload.upload/deleteAttachment',
            '/admin/upload.upload/batchDeleteAttachments',
        ],
        $tp6Root . '/app/admin/view/upload/upload/setting.php' => [
            "hasPermission('admin', 'upload.upload', 'saveSetting')",
            'admin/upload.upload/saveSetting',
        ],
        $tp6Root . '/app/admin/view/cron/dashboard/index.php' => [
            "hasPermission('admin', 'cron.dashboard', 'setCronEnable')",
            "hasPermission('admin', 'cron.dashboard', 'setCronSecretKey')",
            '/admin/cron.dashboard/setCronEnable',
            '/admin/cron.dashboard/setCronSecretKey',
        ],
        $tp6Root . '/app/admin/view/cron/dashboard/addOrEditCron.php' => [
            "hasPermission('admin', 'cron.dashboard', 'submitCron')",
            '/admin/cron.dashboard/submitCron',
        ],
        $tp6Root . '/app/admin/view/email/email/config.php' => [
            "hasPermission('admin', 'email.Email', 'saveConfig')",
            '/admin/email.Email/saveConfig',
        ],
        $tp6Root . '/app/admin/view/email/email/sendEmail.php' => [
            "hasPermission('admin', 'email.Email', 'doSendEmail')",
            '/admin/email.Email/doSendEmail',
        ],
    ];
    foreach ($viewChecks as $file => $needles) {
        $content = (string) file_get_contents($file);
        foreach ($needles as $needle) {
            assertMigratedSplitTrue(strpos($content, $needle) !== false, "{$file} 应包含 {$needle}");
        }
    }

    // ==================== 5. 菜单注册与迁移脚本 up()/down() 幂等验证 ====================
    $installMenu = require $tp6Root . '/app/admin/install/Menu.php';
    $collectRoutes = static function (array $nodes) use (&$collectRoutes): array {
        $routes = [];
        foreach ($nodes as $node) {
            if (!empty($node['route'])) {
                $routes[] = strtolower((string) $node['route']);
            }
            if (!empty($node['child']) && is_array($node['child'])) {
                $routes = array_merge($routes, $collectRoutes($node['child']));
            }
        }
        return $routes;
    };
    $registeredRoutes = $collectRoutes($installMenu);
    $expectedNewRoutes = [
        'admin/cron.dashboard/setcronenable',
        'admin/cron.dashboard/setcronsecretkey',
        'admin/cron.dashboard/submitcron',
        'admin/upload.upload/savesetting',
        'admin/upload.upload/deleteattachment',
        'admin/upload.upload/batchdeleteattachments',
        'admin/email.email/saveconfig',
        'admin/email.email/dosendemail',
    ];
    foreach ($expectedNewRoutes as $r) {
        assertMigratedSplitTrue(in_array($r, $registeredRoutes, true), "admin/install/Menu.php 应包含新权限节点 {$r}");
    }

    // 5.1 模拟已迁入 admin 的菜单表（含 1 条手工预置 saveSetting、1 条同路由 type=0 目录、1 条无关节点复用 remark 标记）
    Db::name('menu')->insertAll([
        ['id' => 10, 'name' => '计划任务', 'parentid' => 1, 'app' => 'admin', 'controller' => 'cron.dashboard', 'action' => 'index', 'type' => 0, 'status' => 1, 'remark' => ''],
        ['id' => 11, 'name' => '概况', 'parentid' => 10, 'app' => 'admin', 'controller' => 'cron.dashboard', 'action' => 'index', 'type' => 1, 'status' => 1, 'remark' => ''],
        ['id' => 12, 'name' => '同路由目录', 'parentid' => 10, 'app' => 'admin', 'controller' => 'cron.dashboard', 'action' => 'submitCron', 'type' => 0, 'status' => 0, 'remark' => ''],
        ['id' => 20, 'name' => '上传管理', 'parentid' => 1, 'app' => 'admin', 'controller' => 'upload.upload', 'action' => 'setting', 'type' => 0, 'status' => 1, 'remark' => ''],
        ['id' => 21, 'name' => '附件管理', 'parentid' => 20, 'app' => 'admin', 'controller' => 'upload.upload', 'action' => 'attachments', 'type' => 1, 'status' => 1, 'remark' => ''],
        ['id' => 22, 'name' => '手工上传保存', 'parentid' => 20, 'app' => 'admin', 'controller' => 'upload.upload', 'action' => 'saveSetting', 'type' => 1, 'status' => 0, 'remark' => 'manual'],
        ['id' => 30, 'name' => '邮件服务', 'parentid' => 1, 'app' => 'admin', 'controller' => 'email.Email', 'action' => 'config', 'type' => 0, 'status' => 1, 'remark' => ''],
        ['id' => 31, 'name' => '配置', 'parentid' => 30, 'app' => 'admin', 'controller' => 'email.Email', 'action' => 'config', 'type' => 1, 'status' => 1, 'remark' => ''],
        ['id' => 99, 'name' => '无关标记节点', 'parentid' => 1, 'app' => 'admin', 'controller' => 'Custom', 'action' => 'other', 'type' => 1, 'status' => 0, 'remark' => SplitMigratedAdminWritePermissions::MIGRATION_REMARK_TAG],
    ]);
    $accessCountBefore = Db::name('access')->count();

    $migration = new TestableSplitMigratedAdminWritePermissions('test', 20261216001000);
    $migration->up();
    $migration->up(); // 幂等重复执行
    assertMigratedSplitSame(
        7,
        Db::name('menu')->where('remark', SplitMigratedAdminWritePermissions::MIGRATION_REMARK_TAG)->where('id', '<>', 99)->count(),
        'up() 幂等执行应精确插入 7 条缺失 type=1 节点（同路由 type=0 目录不得阻塞，保留手工 saveSetting）'
    );
    assertMigratedSplitSame($accessCountBefore, Db::name('access')->count(), 'up() 不得自动授予只读角色任何新写权限');

    $migration->down();
    assertMigratedSplitSame(
        0,
        Db::name('menu')->where('remark', SplitMigratedAdminWritePermissions::MIGRATION_REMARK_TAG)->where('id', '<>', 99)->count(),
        'down() 应清理所有本次迁移新建的 7 条节点'
    );
    assertMigratedSplitSame(1, Db::name('menu')->where('id', 22)->count(), 'down() 不得误删迁移前已存在的手工菜单节点');
    assertMigratedSplitSame(1, Db::name('menu')->where('id', 99)->count(), 'down() 按路由与类型精准匹配，不得误删无关节点');

    // 5.2 模拟旧站升级顺序：先运行数据库迁移（菜单仍为 common），再运行 CommonMenuMigrator 迁入 admin
    Db::execute('DELETE FROM menu');
    Db::name('menu')->insertAll([
        ['id' => 100, 'name' => '计划任务', 'parentid' => 1, 'app' => 'common', 'controller' => 'cron.dashboard', 'action' => 'index', 'type' => 0, 'status' => 1, 'remark' => ''],
        ['id' => 101, 'name' => '概况', 'parentid' => 100, 'app' => 'common', 'controller' => 'cron.dashboard', 'action' => 'index', 'type' => 1, 'status' => 1, 'remark' => ''],
        ['id' => 200, 'name' => '上传管理', 'parentid' => 1, 'app' => 'common', 'controller' => 'upload.upload', 'action' => 'setting', 'type' => 0, 'status' => 1, 'remark' => ''],
        ['id' => 201, 'name' => '附件管理', 'parentid' => 200, 'app' => 'common', 'controller' => 'upload.upload', 'action' => 'attachments', 'type' => 1, 'status' => 1, 'remark' => ''],
        ['id' => 300, 'name' => '邮件服务', 'parentid' => 1, 'app' => 'common', 'controller' => 'email.Email', 'action' => 'config', 'type' => 0, 'status' => 1, 'remark' => ''],
        ['id' => 301, 'name' => '配置', 'parentid' => 300, 'app' => 'common', 'controller' => 'email.Email', 'action' => 'config', 'type' => 1, 'status' => 1, 'remark' => ''],
    ]);
    $migration->up();
    assertMigratedSplitSame(
        8,
        Db::name('menu')->where('remark', SplitMigratedAdminWritePermissions::MIGRATION_REMARK_TAG)->count(),
        '旧站先跑数据库迁移时应兼容 common 锚点，完整补建全部 8 个 admin 写权限节点'
    );
    // 随后执行历史 common->admin 菜单迁移，验证 8 个节点完好保留且无重复
    $migrator = new CommonMenuMigrator();
    $migExec = $migrator->execute(false);
    assertMigratedSplitSame(true, $migExec['status'] ?? false, 'CommonMenuMigrator::execute(false) 应执行成功: ' . ($migExec['msg'] ?? ''));
    assertMigratedSplitSame(
        8,
        Db::name('menu')->where('remark', SplitMigratedAdminWritePermissions::MIGRATION_REMARK_TAG)->count(),
        '后续运行 CommonMenuMigrator 后，8 个独立写权限节点应保持完整且无重复'
    );
    assertMigratedSplitSame(
        0,
        Db::name('menu')->whereRaw("LOWER(app) = 'common'")->count(),
        'CommonMenuMigrator 完成后历史 common 菜单应全部迁入 admin'
    );
    assertMigratedSplitSame($accessCountBefore, Db::name('access')->count(), '两种升级顺序均不得自动授权只读角色');
} catch (\Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    restore_error_handler();
    if ($cacheConfigured) {
        try {
            Cache::store()->clear();
        } catch (\Throwable $cleanupEx) {
            fwrite(STDERR, 'CLEANUP FAIL (cache): ' . $cleanupEx->getMessage() . "\n");
            $exitCode = 1;
        }
    }
    try {
        $cleanupErr = cleanupMigratedSplitDir($tempDir);
        if ($cleanupErr !== null) {
            fwrite(STDERR, 'CLEANUP FAIL (dir): ' . $cleanupErr . "\n");
            $exitCode = 1;
        }
    } catch (\Throwable $cleanupEx) {
        fwrite(STDERR, 'CLEANUP FAIL (dir): ' . $cleanupEx->getMessage() . "\n");
        $exitCode = 1;
    }
}

if ($exitCode === 0) {
    echo "admin_migrated_write_rbac_split_test passed\n";
}

exit($exitCode);
