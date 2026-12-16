<?php

use app\admin\controller\cron\Dashboard as CronDashboard;
use app\admin\controller\email\Email as EmailController;
use app\admin\controller\upload\Upload as UploadController;
use app\admin\middleware\AdminAuth;
use app\admin\model\AdminUserModel;
use app\admin\service\AdminUserService;
use app\common\cronscript\DeleteCronLogScript;
use app\common\model\cron\CronConfigModel;
use app\common\model\upload\AttachmentModel;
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
        role_id INTEGER NOT NULL,
        app VARCHAR(64) NOT NULL DEFAULT "",
        controller VARCHAR(64) NOT NULL DEFAULT "",
        action VARCHAR(64) NOT NULL DEFAULT "",
        status INTEGER NOT NULL DEFAULT 1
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
        subject VARCHAR(100) NOT NULL DEFAULT "",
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

    $batchOk = dispatchMigratedSplitAction($app, UploadController::class, 'upload.upload', 'POST', 'batchDeleteAttachments', [], ['aids' => ['2', '3']], 3);
    assertMigratedSplitSame(true, $batchOk->getData()['status'] ?? false, '授权角色 POST batchDeleteAttachments 应成功');
    assertMigratedSplitSame(0, AttachmentModel::count(), '批量删除后有效附件应为空');

    $saveUploadOk = dispatchMigratedSplitAction($app, UploadController::class, 'upload.upload', 'POST', 'saveSetting', [], [
        'attachment_driver' => 'Qiniu',
        'uploadallowext'    => 'jpg|svg|png',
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

    $okSecret = dispatchMigratedSplitAction($app, CronDashboard::class, 'cron.dashboard', 'POST', 'setCronSecretKey', [], ['secret_key' => 'new_secret_key'], 3);
    assertMigratedSplitSame(true, $okSecret->getData()['status'] ?? false, '授权角色 POST setCronSecretKey 应成功');
    assertMigratedSplitSame('new_secret_key', Db::name('cron_config')->where('key', CronConfigModel::KEY_ENABLE_SECRET_KEY)->value('value'), '调度密钥应更新');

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

    $okMailSave = dispatchMigratedSplitAction($app, EmailController::class, 'email.Email', 'POST', 'saveConfig', [], [
        'mail_server'   => 'smtp.new.local',
        'mail_port'     => '587',
        'mail_from'     => 'new@example.com',
        'mail_fname'    => 'NewSender',
        'mail_auth'     => '1',
        'mail_user'     => 'new_user',
        'mail_password' => 'new_pwd',
        'sitename'      => 'HACKED_BY_MAIL',
    ], 3);
    assertMigratedSplitSame(true, $okMailSave->getData()['status'] ?? false, '授权角色 POST saveConfig 应成功');
    assertMigratedSplitSame('smtp.new.local', Db::name('config')->where('varname', 'mail_server')->value('value'), 'saveConfig 应更新邮件服务器');
    assertMigratedSplitSame('OriginalSite', Db::name('config')->where('varname', 'sitename')->value('value'), 'saveConfig 不得覆盖 sitename');

    $badMailSend = dispatchMigratedSplitAction($app, EmailController::class, 'email.Email', 'POST', 'doSendEmail', [], [
        'to_email' => ['invalid_array'],
        'subject'  => 'hi',
        'content'  => 'body',
    ], 3);
    assertMigratedSplitSame(false, $badMailSend->getData()['status'] ?? true, 'doSendEmail 传入非标量参数必须拒绝');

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

    // 模拟升级前菜单表（含 1 条手工预置的 saveSetting 节点，验证 down() 不误删手工节点）
    Db::name('menu')->insertAll([
        ['id' => 10, 'name' => '计划任务', 'parentid' => 1, 'app' => 'admin', 'controller' => 'cron.dashboard', 'action' => 'index', 'type' => 0, 'status' => 1, 'remark' => ''],
        ['id' => 11, 'name' => '概况', 'parentid' => 10, 'app' => 'admin', 'controller' => 'cron.dashboard', 'action' => 'index', 'type' => 1, 'status' => 1, 'remark' => ''],
        ['id' => 20, 'name' => '上传管理', 'parentid' => 1, 'app' => 'admin', 'controller' => 'upload.upload', 'action' => 'setting', 'type' => 0, 'status' => 1, 'remark' => ''],
        ['id' => 21, 'name' => '附件管理', 'parentid' => 20, 'app' => 'admin', 'controller' => 'upload.upload', 'action' => 'attachments', 'type' => 1, 'status' => 1, 'remark' => ''],
        ['id' => 22, 'name' => '手工上传保存', 'parentid' => 20, 'app' => 'admin', 'controller' => 'upload.upload', 'action' => 'saveSetting', 'type' => 1, 'status' => 0, 'remark' => 'manual'],
        ['id' => 30, 'name' => '邮件服务', 'parentid' => 1, 'app' => 'admin', 'controller' => 'email.Email', 'action' => 'config', 'type' => 0, 'status' => 1, 'remark' => ''],
        ['id' => 31, 'name' => '配置', 'parentid' => 30, 'app' => 'admin', 'controller' => 'email.Email', 'action' => 'config', 'type' => 1, 'status' => 1, 'remark' => ''],
    ]);
    $accessCountBefore = Db::name('access')->count();

    $migration = new TestableSplitMigratedAdminWritePermissions('test', 20261216001000);
    $migration->up();
    $migration->up(); // 幂等重复执行
    assertMigratedSplitSame(7, Db::name('menu')->where('remark', SplitMigratedAdminWritePermissions::MIGRATION_REMARK_TAG)->count(), 'up() 幂等执行应精确插入 7 条缺失节点（保留手工 saveSetting）');
    assertMigratedSplitSame($accessCountBefore, Db::name('access')->count(), 'up() 不得自动授予只读角色任何新写权限');

    $migration->down();
    assertMigratedSplitSame(0, Db::name('menu')->where('remark', SplitMigratedAdminWritePermissions::MIGRATION_REMARK_TAG)->count(), 'down() 应清理所有本次迁移新建菜单');
    assertMigratedSplitSame(1, Db::name('menu')->where('id', 22)->count(), 'down() 不得误删迁移前已存在的手工菜单节点');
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
