<?php

use think\App;
use think\facade\Cache;
use think\facade\Config as ThinkConfig;
use think\facade\Db;
use think\facade\Session;
use think\Request;
use think\Response;

use app\admin\controller\Config as ConfigController;
use app\admin\controller\Logs as LogsController;
use app\admin\middleware\AdminAuth;
use app\admin\middleware\OperationLog;
use app\admin\model\AdminUserModel;
use app\admin\service\AdminConfigService;
use app\admin\service\AdminUserService;
use app\admin\service\RbacService;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';
require_once dirname(__DIR__) . '/database/migrations/20261213001000_split_admin_config_and_logs_permissions.php';

$tempRuntimeDir = sys_get_temp_dir() . '/ztbcms_cfg_logs_rt_' . uniqid('', true) . DIRECTORY_SEPARATOR;
@mkdir($tempRuntimeDir . 'cache', 0777, true);
@mkdir($tempRuntimeDir . 'temp', 0777, true);

$app = new App(dirname(__DIR__));
$app->setRuntimePath($tempRuntimeDir);
$app->initialize();
$app->http->name('admin');
$app->setAppPath(dirname(__DIR__) . '/app/admin/');

error_reporting(E_ALL);

set_error_handler(
    function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

function assertCfgLogsTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

function assertCfgLogsSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            '断言失败: ' . $message . ' | 预期: ' . var_export($expected, true) . ' | 实际: ' . var_export($actual, true)
        );
    }
}

function cleanupCfgLogsDir(string $dir): void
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
            cleanupCfgLogsDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

function resetCfgLogsAuth(): void
{
    $ref = new ReflectionClass(AdminUserService::class);
    $prop = $ref->getProperty('userInfo');
    $prop->setAccessible(true);
    $prop->setValue(null, []);
    Session::clear();
}

function dispatchCfgLogsAction(
    App $app,
    string $controllerClass,
    string $controllerName,
    string $method,
    string $action,
    array $get = [],
    array $post = [],
    ?int $loginUserId = null,
    array $extraServer = []
): Response {
    resetCfgLogsAuth();
    if ($loginUserId !== null) {
        Session::set(AdminUserService::KEY_USER_ID, $loginUserId);
    }

    $baseUrl = '/admin/' . $controllerName . '/' . $action;
    $server = array_merge([
        'REQUEST_METHOD' => strtoupper($method),
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_HOST' => 'localhost',
        'REQUEST_URI' => $baseUrl,
        'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
    ], $extraServer);

    $request = new Request();
    $request->withServer($server)
        ->withGet($get)
        ->withPost($post);
    $request->setController($controllerName);
    $request->setAction($action);
    $request->setBaseUrl($baseUrl);
    $request->noNeedLogin = [];
    $request->noNeedPermission = [];
    $app->instance('request', $request);

    $ref = new ReflectionClass($controllerClass);
    $controller = $ref->newInstanceWithoutConstructor();

    return (new AdminAuth())->handle($request, function () use ($controller, $action, $request) {
        return $controller->{$action}($request);
    });
}

class TestableSplitAdminConfigAndLogsPermissions extends SplitAdminConfigAndLogsPermissions
{
    public function hasTable(string $tableName): bool
    {
        $rows = Db::query("SELECT name FROM sqlite_master WHERE type='table' AND name = ?", [$tableName]);
        return !empty($rows);
    }
}

$exitCode = 0;

try {
    configureIsolatedTestFileCache($tempRuntimeDir . 'cache');
    ThinkConfig::set([
        'default' => 'sqlite',
        'auto_timestamp' => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections' => [
            'sqlite' => [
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
        info VARCHAR(128) NOT NULL DEFAULT "",
        groupid INTEGER NOT NULL DEFAULT 1,
        value TEXT NULL
    )');
    Db::execute('CREATE TABLE config_field (
        fid INTEGER PRIMARY KEY AUTOINCREMENT,
        fieldname VARCHAR(64) NOT NULL DEFAULT "",
        type VARCHAR(32) NOT NULL DEFAULT "input",
        setting TEXT,
        createtime INTEGER NOT NULL DEFAULT 0
    )');
    Db::execute('CREATE TABLE role (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name VARCHAR(64) NOT NULL DEFAULT "",
        parentid INTEGER NOT NULL DEFAULT 0,
        status INTEGER NOT NULL DEFAULT 1,
        remark VARCHAR(255) NOT NULL DEFAULT "",
        listorder INTEGER NOT NULL DEFAULT 0
    )');
    Db::execute('CREATE TABLE menu (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name VARCHAR(64) NOT NULL DEFAULT "",
        parentid INTEGER NOT NULL DEFAULT 0,
        app VARCHAR(64) NOT NULL DEFAULT "",
        controller VARCHAR(64) NOT NULL DEFAULT "",
        action VARCHAR(64) NOT NULL DEFAULT "",
        parameter VARCHAR(255) NOT NULL DEFAULT "",
        type INTEGER NOT NULL DEFAULT 1,
        status INTEGER NOT NULL DEFAULT 1,
        remark VARCHAR(255) NOT NULL DEFAULT "",
        listorder INTEGER NOT NULL DEFAULT 0,
        icon VARCHAR(64) NOT NULL DEFAULT ""
    )');
    Db::execute('CREATE TABLE access (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        role_id INTEGER NOT NULL DEFAULT 0,
        app VARCHAR(64) NOT NULL DEFAULT "",
        controller VARCHAR(128) NOT NULL DEFAULT "",
        action VARCHAR(64) NOT NULL DEFAULT "",
        status INTEGER NOT NULL DEFAULT 1
    )');
    Db::execute('CREATE TABLE user (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username VARCHAR(64) NOT NULL DEFAULT "",
        nickname VARCHAR(64) NOT NULL DEFAULT "",
        password VARCHAR(255) NOT NULL DEFAULT "",
        verify VARCHAR(32) NOT NULL DEFAULT "",
        role_id INTEGER NOT NULL DEFAULT 2,
        status INTEGER NOT NULL DEFAULT 1
    )');
    Db::execute('CREATE TABLE operation_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        uid INTEGER NOT NULL DEFAULT 0,
        status INTEGER NOT NULL DEFAULT 1,
        method VARCHAR(16) NOT NULL DEFAULT "",
        url TEXT,
        params TEXT,
        response TEXT,
        time INTEGER NOT NULL DEFAULT 0,
        ip VARCHAR(64) NOT NULL DEFAULT ""
    )');

    Db::name('config')->insertAll([
        ['varname' => 'sitename', 'info' => '站点名称', 'groupid' => 1, 'value' => 'OLD_SITE'],
        ['varname' => 'siteurl', 'info' => '站点地址', 'groupid' => 1, 'value' => 'http://old.example/'],
        ['varname' => 'siteemail', 'info' => '邮箱', 'groupid' => 1, 'value' => 'old@example.com'],
        ['varname' => 'sitekeywords', 'info' => '关键字', 'groupid' => 1, 'value' => 'old'],
        ['varname' => 'siteinfo', 'info' => '简介', 'groupid' => 1, 'value' => 'old info'],
        ['varname' => 'checkcode_type', 'info' => '验证码', 'groupid' => 1, 'value' => '1'],
        ['varname' => 'ext_custom_flag', 'info' => '扩展开关', 'groupid' => 2, 'value' => 'old_ext'],
        ['varname' => 'admin_operation_switch', 'info' => '操作日志开关', 'groupid' => 1, 'value' => '1'],
        ['varname' => 'protected_secret', 'info' => '受保护项', 'groupid' => 1, 'value' => 'keep_me'],
    ]);
    Db::name('config_field')->insert([
        'fid' => 1,
        'fieldname' => 'ext_custom_flag',
        'type' => 'input',
        'setting' => serialize(['title' => '扩展开关', 'tips' => '', 'style' => '', 'option' => []]),
        'createtime' => time(),
    ]);
    AdminConfigService::getInstance()->clearConfigCache();

    Db::name('role')->insertAll([
        ['id' => 1, 'name' => '超级管理员', 'parentid' => 0, 'status' => 1],
        ['id' => 2, 'name' => '配置与日志只读角色', 'parentid' => 1, 'status' => 1],
        ['id' => 3, 'name' => '配置与日志写权限角色', 'parentid' => 1, 'status' => 1],
        ['id' => 4, 'name' => '配置日志通配角色', 'parentid' => 1, 'status' => 1],
    ]);
    Db::name('user')->insertAll([
        ['id' => 1, 'username' => 'super', 'nickname' => '超管', 'role_id' => 1, 'status' => AdminUserModel::STATUS_ENABLE],
        ['id' => 2, 'username' => 'readonly', 'nickname' => '只读', 'role_id' => 2, 'status' => AdminUserModel::STATUS_ENABLE],
        ['id' => 3, 'username' => 'writer', 'nickname' => '写权限', 'role_id' => 3, 'status' => AdminUserModel::STATUS_ENABLE],
        ['id' => 4, 'username' => 'wildcard', 'nickname' => '通配', 'role_id' => 4, 'status' => AdminUserModel::STATUS_ENABLE],
        ['id' => 5, 'username' => 'disabled', 'nickname' => '禁用', 'role_id' => 3, 'status' => AdminUserModel::STATUS_DISABLE],
    ]);
    Db::name('menu')->insertAll([
        ['id' => 20, 'name' => '设置', 'parentid' => 0, 'app' => 'admin', 'controller' => 'Config', 'action' => 'index', 'type' => 0, 'status' => 1, 'remark' => ''],
        ['id' => 21, 'name' => '站点设置', 'parentid' => 20, 'app' => 'admin', 'controller' => 'Config', 'action' => 'index', 'type' => 1, 'status' => 1, 'remark' => ''],
        ['id' => 22, 'name' => '拓展配置', 'parentid' => 20, 'app' => 'admin', 'controller' => 'Config', 'action' => 'extend', 'type' => 1, 'status' => 1, 'remark' => ''],
        ['id' => 30, 'name' => '日志管理', 'parentid' => 0, 'app' => 'admin', 'controller' => 'Logs', 'action' => 'loginLogList', 'type' => 0, 'status' => 1, 'remark' => ''],
        ['id' => 31, 'name' => '后台操作日志', 'parentid' => 30, 'app' => 'admin', 'controller' => 'Logs', 'action' => 'adminOperationLogList', 'type' => 1, 'status' => 1, 'remark' => ''],
        // 模拟存量站点升级前已手工注册过的 setOperationLog 菜单节点
        ['id' => 32, 'name' => '自定义操作日志设置页', 'parentid' => 30, 'app' => 'admin', 'controller' => 'Logs', 'action' => 'setOperationLog', 'type' => 1, 'status' => 0, 'remark' => 'legacy_custom'],
    ]);
    Db::name('access')->insertAll([
        // 角色 2：只读
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'Config', 'action' => 'index', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'Config', 'action' => 'extend', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'Logs', 'action' => 'adminOperationLogList', 'status' => 1],
        // 角色 3：显式授予只读 + 独立写权限
        ['role_id' => 3, 'app' => 'admin', 'controller' => 'Config', 'action' => 'index', 'status' => 1],
        ['role_id' => 3, 'app' => 'admin', 'controller' => 'Config', 'action' => 'save', 'status' => 1],
        ['role_id' => 3, 'app' => 'admin', 'controller' => 'Config', 'action' => 'extend', 'status' => 1],
        ['role_id' => 3, 'app' => 'admin', 'controller' => 'Config', 'action' => 'saveExtend', 'status' => 1],
        ['role_id' => 3, 'app' => 'admin', 'controller' => 'Logs', 'action' => 'adminOperationLogList', 'status' => 1],
        ['role_id' => 3, 'app' => 'admin', 'controller' => 'Logs', 'action' => 'setOperationLog', 'status' => 1],
        ['role_id' => 3, 'app' => 'admin', 'controller' => 'Logs', 'action' => 'updateOperationConfig', 'status' => 1],
        // 角色 4：通配
        ['role_id' => 4, 'app' => 'admin', 'controller' => 'Config', 'action' => '%', 'status' => 1],
        ['role_id' => 4, 'app' => 'admin', 'controller' => 'Logs', 'action' => '%', 'status' => 1],
    ]);

    // ==================== 1. 新装菜单与迁移幂等/回滚核查 ====================
    $installMenus = require dirname(__DIR__) . '/app/admin/install/Menu.php';
    $foundRoutes = [];
    $walkMenus = function (array $items) use (&$walkMenus, &$foundRoutes): void {
        foreach ($items as $item) {
            if (!empty($item['route'])) {
                $foundRoutes[$item['route']] = $item;
            }
            if (!empty($item['child']) && is_array($item['child'])) {
                $walkMenus($item['child']);
            }
        }
    };
    $walkMenus($installMenus);
    foreach (['admin/Config/save', 'admin/Config/saveExtend', 'admin/Logs/setOperationLog', 'admin/Logs/updateOperationConfig'] as $route) {
        assertCfgLogsTrue(isset($foundRoutes[$route]), "install/Menu.php 应注册 {$route}");
        assertCfgLogsSame(1, $foundRoutes[$route]['type'] ?? null, "{$route} 应为 type=1");
        assertCfgLogsSame(0, $foundRoutes[$route]['status'] ?? null, "{$route} 应为 status=0");
    }

    $migration = new TestableSplitAdminConfigAndLogsPermissions('test', 20261213001000);
    $migration->up();
    $migration->up(); // 幂等

    assertCfgLogsSame(1, Db::name('menu')->where(['controller' => 'Config', 'action' => 'save'])->count(), '迁移后 Config/save 节点应唯一');
    assertCfgLogsSame(1, Db::name('menu')->where(['controller' => 'Config', 'action' => 'saveExtend'])->count(), '迁移后 Config/saveExtend 节点应唯一');
    assertCfgLogsSame(1, Db::name('menu')->where(['controller' => 'Logs', 'action' => 'setOperationLog'])->count(), '迁移后 Logs/setOperationLog 节点应唯一');
    assertCfgLogsSame(1, Db::name('menu')->where(['controller' => 'Logs', 'action' => 'updateOperationConfig'])->count(), '迁移后 Logs/updateOperationConfig 节点应唯一');
    // 绝不自动给只读角色 2 授予写权限
    assertCfgLogsSame(0, Db::name('access')->where(['role_id' => 2, 'action' => 'save'])->count(), '迁移绝不能给只读角色自动授 Config/save');
    assertCfgLogsSame(0, Db::name('access')->where(['role_id' => 2, 'action' => 'saveExtend'])->count(), '迁移绝不能给只读角色自动授 Config/saveExtend');
    assertCfgLogsSame(0, Db::name('access')->where(['role_id' => 2, 'action' => 'updateOperationConfig'])->count(), '迁移绝不能给只读角色自动授 Logs/updateOperationConfig');

    // ==================== 2. 只读角色（用户 2）：可查详情/列表，所有新旧写入口全拒 ====================
    $resBaseDetail = dispatchCfgLogsAction($app, ConfigController::class, 'Config', 'GET', 'index', ['_action' => 'getDetail'], [], 2);
    assertCfgLogsSame(true, $resBaseDetail->getData()['status'] ?? null, '只读角色应可读基础配置详情');
    assertCfgLogsSame('OLD_SITE', $resBaseDetail->getData()['data']['sitename'] ?? null, '基础配置详情应返回原值');

    $resExtDetail = dispatchCfgLogsAction($app, ConfigController::class, 'Config', 'GET', 'extend', ['_action' => 'getDetail'], [], 2);
    assertCfgLogsSame(true, $resExtDetail->getData()['status'] ?? null, '只读角色应可读拓展配置详情');
    assertCfgLogsSame('old_ext', $resExtDetail->getData()['data']['configMap']['ext_custom_flag'] ?? null, '拓展配置详情应返回原值');

    $resLogList = dispatchCfgLogsAction($app, LogsController::class, 'Logs', 'GET', 'adminOperationLogList', ['_action' => 'getList'], [], 2);
    assertCfgLogsSame(true, $resLogList->getData()['status'] ?? null, '只读角色应可读操作日志列表');

    // 新写入口被 AdminAuth 403 拒绝
    assertCfgLogsSame(403, dispatchCfgLogsAction($app, ConfigController::class, 'Config', 'POST', 'save', [], ['sitename' => 'HACK'], 2)->getData()['code'] ?? null, '只读角色调 Config/save 应返回 403');
    assertCfgLogsSame(403, dispatchCfgLogsAction($app, ConfigController::class, 'Config', 'POST', 'saveExtend', [], ['ext_custom_flag' => 'HACK'], 2)->getData()['code'] ?? null, '只读角色调 Config/saveExtend 应返回 403');
    assertCfgLogsSame(403, dispatchCfgLogsAction($app, LogsController::class, 'Logs', 'POST', 'updateOperationConfig', [], ['admin_operation_switch' => '0'], 2)->getData()['code'] ?? null, '只读角色调 Logs/updateOperationConfig 应返回 403');

    // 旧写入口均被 405 拒绝且数据不变
    assertCfgLogsSame(405, dispatchCfgLogsAction($app, ConfigController::class, 'Config', 'POST', 'index', [], ['sitename' => 'HACK'], 2)->getCode(), '旧写入口 POST Config/index 应返回 405');
    assertCfgLogsSame(405, dispatchCfgLogsAction($app, ConfigController::class, 'Config', 'POST', 'extend', [], ['ext_custom_flag' => 'HACK'], 2)->getCode(), '旧写入口 POST Config/extend 应返回 405');
    assertCfgLogsSame(405, dispatchCfgLogsAction($app, LogsController::class, 'Logs', 'POST', 'adminOperationLogList', [], ['_action' => 'updateAdminOperationConfig', 'admin_operation_switch' => '0'], 2)->getCode(), '旧写入口 POST Logs/adminOperationLogList 应返回 405');

    assertCfgLogsSame('OLD_SITE', Db::name('config')->where('varname', 'sitename')->value('value'), '只读拒绝后 sitename 应保持原值');
    assertCfgLogsSame('old_ext', Db::name('config')->where('varname', 'ext_custom_flag')->value('value'), '只读拒绝后 ext_custom_flag 应保持原值');
    assertCfgLogsSame('1', Db::name('config')->where('varname', 'admin_operation_switch')->value('value'), '只读拒绝后 admin_operation_switch 应保持原值');

    // ==================== 3. 写权限角色（用户 3）：严格 POST 成功、非 POST/覆盖方法 405、白名单保护 ====================
    // 错误 HTTP 方法与双向方法覆盖均被 405 拦截
    assertCfgLogsSame(405, dispatchCfgLogsAction($app, ConfigController::class, 'Config', 'GET', 'save', ['sitename' => 'BAD'], [], 3)->getCode(), 'GET Config/save 应返回 405');
    assertCfgLogsSame(405, dispatchCfgLogsAction($app, ConfigController::class, 'Config', 'GET', 'save', [], ['sitename' => 'BAD'], 3, ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'POST'])->getCode(), 'GET+Override Config/save 应返回 405');
    assertCfgLogsSame(405, dispatchCfgLogsAction($app, ConfigController::class, 'Config', 'POST', 'save', [], ['_method' => 'PUT', 'sitename' => 'BAD'], 3)->getCode(), 'POST+_method=PUT Config/save 应返回 405');
    assertCfgLogsSame(405, dispatchCfgLogsAction($app, ConfigController::class, 'Config', 'POST', 'save', [], ['sitename' => 'BAD'], 3, ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'DELETE'])->getCode(), 'POST+Override=DELETE Config/save 应返回 405');
    assertCfgLogsSame(405, dispatchCfgLogsAction($app, ConfigController::class, 'Config', 'PUT', 'saveExtend', [], ['_method' => 'POST', 'ext_custom_flag' => 'BAD'], 3)->getCode(), 'PUT+_method=POST Config/saveExtend 应返回 405');
    assertCfgLogsSame(405, dispatchCfgLogsAction($app, ConfigController::class, 'Config', 'POST', 'saveExtend', [], ['_method' => 'GET', 'ext_custom_flag' => 'BAD'], 3)->getCode(), 'POST+_method=GET Config/saveExtend 应返回 405');
    assertCfgLogsSame(405, dispatchCfgLogsAction($app, LogsController::class, 'Logs', 'GET', 'updateOperationConfig', ['admin_operation_switch' => '0'], [], 3)->getCode(), 'GET Logs/updateOperationConfig 应返回 405');
    assertCfgLogsSame(405, dispatchCfgLogsAction($app, LogsController::class, 'Logs', 'POST', 'updateOperationConfig', [], ['_method' => 'PUT', 'admin_operation_switch' => '0'], 3)->getCode(), 'POST+_method=PUT Logs/updateOperationConfig 应返回 405');

    // 正常 POST Config/save（并验证非白名单字段 protected_secret 不被篡改）
    $resSaveBase = dispatchCfgLogsAction($app, ConfigController::class, 'Config', 'POST', 'save', [], [
        'sitename' => 'NEW_SITE',
        'siteurl' => 'http://new.example/',
        'siteemail' => 'new@example.com',
        'sitekeywords' => 'new',
        'siteinfo' => 'new info',
        'checkcode_type' => '2',
        'protected_secret' => 'TAMPERED',
    ], 3);
    assertCfgLogsSame(true, $resSaveBase->getData()['status'] ?? null, 'POST Config/save 应成功');
    assertCfgLogsSame('NEW_SITE', Db::name('config')->where('varname', 'sitename')->value('value'), 'sitename 应更新为 NEW_SITE');
    assertCfgLogsSame('NEW_SITE', AdminConfigService::getInstance()->getConfig('sitename')['data'] ?? null, 'Config/save 后配置缓存应刷新');
    assertCfgLogsSame('keep_me', Db::name('config')->where('varname', 'protected_secret')->value('value'), 'Config/save 字段白名单应阻止修改未列出的配置');

    // 操作审计日志记录验证
    (new OperationLog())->end($resSaveBase);
    $lastLog = Db::name('operation_log')->order('id', 'DESC')->find();
    assertCfgLogsSame(3, (int) ($lastLog['uid'] ?? 0), '操作日志应记录操作人 3');
    assertCfgLogsTrue(strpos((string) ($lastLog['url'] ?? ''), '/admin/Config/save') !== false, '操作日志 url 应包含 /admin/Config/save');

    // 正常 POST Config/saveExtend（仅允许已注册的扩展字段，且显式 null 保持旧 isset 语义不清空）
    $resSaveExt = dispatchCfgLogsAction($app, ConfigController::class, 'Config', 'POST', 'saveExtend', [], [
        'ext_custom_flag' => 'new_ext_val',
        'protected_secret' => 'TAMPERED',
    ], 3);
    assertCfgLogsSame(true, $resSaveExt->getData()['status'] ?? null, 'POST Config/saveExtend 应成功');
    assertCfgLogsSame('new_ext_val', Db::name('config')->where('varname', 'ext_custom_flag')->value('value'), 'ext_custom_flag 应更新');
    assertCfgLogsSame('keep_me', Db::name('config')->where('varname', 'protected_secret')->value('value'), 'Config/saveExtend 白名单应阻止篡改未注册配置');

    (new OperationLog())->end($resSaveExt);
    $extLog = Db::name('operation_log')->order('id', 'DESC')->find();
    assertCfgLogsTrue(strpos((string) ($extLog['url'] ?? ''), '/admin/Config/saveExtend') !== false, '操作日志应记录 /admin/Config/saveExtend');

    // 验证 saveExtend 显式 null 跳过不清空、空字符串与 '0' 正常更新
    $resSaveExtNull = dispatchCfgLogsAction($app, ConfigController::class, 'Config', 'POST', 'saveExtend', [], [
        'ext_custom_flag' => null,
    ], 3);
    assertCfgLogsSame('new_ext_val', Db::name('config')->where('varname', 'ext_custom_flag')->value('value'), '显式提交 null 不得清空已有扩展配置值');

    $resSaveExtZero = dispatchCfgLogsAction($app, ConfigController::class, 'Config', 'POST', 'saveExtend', [], [
        'ext_custom_flag' => '0',
    ], 3);
    assertCfgLogsSame(true, $resSaveExtZero->getData()['status'] ?? null, '提交字符串 0 应成功');
    assertCfgLogsSame('0', Db::name('config')->where('varname', 'ext_custom_flag')->value('value'), '提交字符串 0 应正常写入 0');

    $resSaveExtEmpty = dispatchCfgLogsAction($app, ConfigController::class, 'Config', 'POST', 'saveExtend', [], [
        'ext_custom_flag' => '',
    ], 3);
    assertCfgLogsSame(true, $resSaveExtEmpty->getData()['status'] ?? null, '提交空字符串应成功');
    assertCfgLogsSame('', Db::name('config')->where('varname', 'ext_custom_flag')->value('value'), '提交空字符串应正常写入空串');

    // Logs/updateOperationConfig 参数校验与正常更新
    assertCfgLogsSame(false, dispatchCfgLogsAction($app, LogsController::class, 'Logs', 'POST', 'updateOperationConfig', [], ['admin_operation_switch' => 'invalid'], 3)->getData()['status'] ?? null, '非法 switch 值应被拒绝');
    assertCfgLogsSame('1', Db::name('config')->where('varname', 'admin_operation_switch')->value('value'), '非法值不得修改 switch');

    $resUpdateSwitch = dispatchCfgLogsAction($app, LogsController::class, 'Logs', 'POST', 'updateOperationConfig', [], ['admin_operation_switch' => '0'], 3);
    assertCfgLogsSame(true, $resUpdateSwitch->getData()['status'] ?? null, 'POST Logs/updateOperationConfig 应成功');
    assertCfgLogsSame('0', Db::name('config')->where('varname', 'admin_operation_switch')->value('value'), 'switch 应更新为 0');
    assertCfgLogsSame('0', AdminConfigService::getInstance()->getConfig('admin_operation_switch')['data'] ?? null, '更新开关后缓存应同步失效并读到 0');

    // ==================== 4. 通配角色（用户 4）、超管（用户 1）、匿名、禁用账号 ====================
    $resSwitchOn = dispatchCfgLogsAction($app, LogsController::class, 'Logs', 'POST', 'updateOperationConfig', [], ['admin_operation_switch' => '1'], 4);
    assertCfgLogsSame(true, $resSwitchOn->getData()['status'] ?? null, '通配角色应允许 updateOperationConfig');
    assertCfgLogsSame('1', Db::name('config')->where('varname', 'admin_operation_switch')->value('value'), '通配角色应成功将 switch 改回 1');
    (new OperationLog())->end($resSwitchOn);
    $switchLog = Db::name('operation_log')->order('id', 'DESC')->find();
    assertCfgLogsTrue(strpos((string) ($switchLog['url'] ?? ''), '/admin/Logs/updateOperationConfig') !== false, '开启操作日志开关后应记录 /admin/Logs/updateOperationConfig 审计日志');

    assertCfgLogsSame(true, dispatchCfgLogsAction($app, ConfigController::class, 'Config', 'POST', 'saveExtend', [], ['ext_custom_flag' => 'super_val'], 1)->getData()['status'] ?? null, '超管应允许 saveExtend');
    assertCfgLogsSame(401, dispatchCfgLogsAction($app, ConfigController::class, 'Config', 'POST', 'save', [], ['sitename' => 'GUEST'], null)->getData()['code'] ?? null, '匿名应返回 401');
    assertCfgLogsSame(403, dispatchCfgLogsAction($app, ConfigController::class, 'Config', 'POST', 'save', [], ['sitename' => 'DISABLED'], 5)->getData()['code'] ?? null, '禁用账号应返回 403');

    // ==================== 5. 迁移回滚安全（仅清理本次新建节点，保留既有手工节点、既有精确授权与通配授权） ====================
    $migration->down();
    assertCfgLogsSame(0, Db::name('menu')->whereIn('action', ['save', 'saveExtend', 'updateOperationConfig'])->count(), '回滚应精准清理本次新建的 3 个菜单节点');
    assertCfgLogsSame(1, Db::name('menu')->where(['id' => 32, 'action' => 'setOperationLog', 'remark' => 'legacy_custom'])->count(), '回滚绝不能误删迁移前已有的手工 setOperationLog 菜单节点');
    assertCfgLogsSame(4, Db::name('access')->where('role_id', 3)->whereIn('action', ['save', 'saveExtend', 'setOperationLog', 'updateOperationConfig'])->count(), '回滚绝不能误删迁移前已有的精确授权记录');
    assertCfgLogsSame(2, Db::name('access')->where(['role_id' => 4, 'action' => '%'])->count(), '回滚不得误删原有通配授权');

    // ==================== 6. 前端模板切流与权限按钮校验 ====================
    $cfgIndexTpl = file_get_contents(dirname(__DIR__) . '/app/admin/view/config/index.php');
    $cfgExtendTpl = file_get_contents(dirname(__DIR__) . '/app/admin/view/config/extend.php');
    $logsListTpl = file_get_contents(dirname(__DIR__) . '/app/admin/view/logs/adminOperationLogList.php');
    $logsSetTpl = file_get_contents(dirname(__DIR__) . '/app/admin/view/logs/setOperationRecord.php');

    assertCfgLogsTrue(strpos($cfgIndexTpl, '/admin/Config/save') !== false, 'config/index.php 应提交到 /admin/Config/save');
    assertCfgLogsTrue(strpos($cfgIndexTpl, "hasPermission('admin', 'Config', 'save')") !== false, 'config/index.php 保存按钮应校验 save 权限');
    assertCfgLogsTrue(strpos($cfgExtendTpl, '/admin/Config/saveExtend') !== false, 'config/extend.php 应提交到 /admin/Config/saveExtend');
    assertCfgLogsTrue(strpos($cfgExtendTpl, "hasPermission('admin', 'Config', 'saveExtend')") !== false, 'config/extend.php 保存按钮应校验 saveExtend 权限');
    assertCfgLogsTrue(strpos($logsListTpl, "hasPermission('admin', 'logs', 'updateOperationConfig')") !== false, 'adminOperationLogList.php 设置开关按钮应校验权限');
    assertCfgLogsTrue(strpos($logsSetTpl, '/admin/Logs/updateOperationConfig') !== false, 'setOperationRecord.php 应提交到 /admin/Logs/updateOperationConfig');
    assertCfgLogsTrue(strpos($logsSetTpl, 'updateAdminOperationConfig') === false, 'setOperationRecord.php 不应残留旧 _action=updateAdminOperationConfig');

    echo "ALL TESTS PASSED: admin_config_logs_rbac_split_test\n";
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    resetCfgLogsAuth();
    restore_error_handler();
    cleanupCfgLogsDir($tempRuntimeDir);
}

if ($exitCode !== 0) {
    exit($exitCode);
}
