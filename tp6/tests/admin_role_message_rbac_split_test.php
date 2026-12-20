<?php

use think\App;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;
use think\facade\Session;
use think\Request;
use think\response\Json;

use app\admin\controller\AdminMessage;
use app\admin\controller\Role;
use app\admin\middleware\AdminAuth;
use app\admin\middleware\OperationLog;
use app\admin\service\AdminUserService;
use app\admin\service\RbacService;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';
require_once dirname(__DIR__) . '/database/migrations/20261213002000_split_admin_role_and_message_permissions.php';

$tempRuntimeDir = sys_get_temp_dir() . '/ztbcms_role_msg_rbac_split_' . getmypid() . '_' . uniqid('', true) . '/';
if (!is_dir($tempRuntimeDir)) {
    mkdir($tempRuntimeDir, 0777, true);
}

$app = new App(dirname(__DIR__));
$app->setRuntimePath($tempRuntimeDir);
$app->initialize();
$app->http->name('admin');
$app->setAppPath(dirname(__DIR__) . '/app/admin/');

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
 * 断言条件为真
 *
 * @param bool   $condition 条件
 * @param string $message   说明
 * @return void
 */
function assertRoleMsgSplitTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

/**
 * 断言两个值严格相等
 *
 * @param mixed  $expected 期望值
 * @param mixed  $actual   实际值
 * @param string $message  说明
 * @return void
 */
function assertRoleMsgSplitSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            '断言失败: ' . $message . ' | 期望: ' . var_export($expected, true) . ' | 实际: ' . var_export($actual, true)
        );
    }
}

/**
 * 递归清理目录
 *
 * @param string $dir 目录路径
 * @return void
 */
function removeRoleMsgSplitDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($dir);
}

/**
 * 切换登录管理员会话
 *
 * @param array|null $userInfo 管理员信息（null 表示退出登录）
 * @return void
 */
function setRoleMsgSplitUser(?array $userInfo): void
{
    $ref = new ReflectionClass(AdminUserService::class);
    $prop = $ref->getProperty('userInfo');
    $prop->setAccessible(true);
    $prop->setValue(null, []);

    if ($userInfo === null) {
        Session::delete(AdminUserService::KEY_USER_ID);
        Session::delete(AdminUserService::KEY_USER_INFO);
        return;
    }
    Session::set(AdminUserService::KEY_USER_ID, (int) $userInfo['id']);
    Session::set(AdminUserService::KEY_USER_INFO, $userInfo);
}

/**
 * 构造并分发经过 AdminAuth 与 OperationLog 中间件的请求
 *
 * @param App    $app        应用实例
 * @param string $controller 控制器名（Role 或 AdminMessage）
 * @param string $action     动作名
 * @param string $method     HTTP 方法
 * @param array  $get        GET 参数
 * @param array  $post       POST 参数
 * @param bool   $isAjax     是否模拟 AJAX 请求
 * @param array  $extraServer 额外 SERVER 头
 * @return mixed
 */
function dispatchRoleMsgRequest(
    App $app,
    string $controller,
    string $action,
    string $method = 'GET',
    array $get = [],
    array $post = [],
    bool $isAjax = true,
    array $extraServer = []
) {
    $upper = strtoupper($method);
    $server = array_merge([
        'REQUEST_METHOD' => $upper,
        'REMOTE_ADDR'    => '127.0.0.1',
        'HTTP_HOST'      => 'localhost',
        'REQUEST_URI'    => '/admin/' . $controller . '/' . $action,
    ], $extraServer);
    if ($isAjax) {
        $server['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    }

    $request = new Request();
    $request->withServer($server);
    $request->setController($controller);
    $request->setAction($action);
    $request->setBaseUrl('/admin/' . $controller . '/' . $action);
    $request->withGet($get);
    $request->withPost($post);
    $app->instance('request', $request);

    $ctrlInstance = $controller === 'Role' ? new Role($app) : new AdminMessage($app);

    $adminAuth = new AdminAuth();
    $opLog = new OperationLog();
    $response = $adminAuth->handle($request, function ($req) use ($opLog, $ctrlInstance, $action) {
        return $opLog->handle($req, function () use ($ctrlInstance, $action) {
            return $ctrlInstance->{$action}();
        });
    });
    if ($response instanceof \think\Response) {
        $opLog->end($response);
    }
    return $response;
}

$exitCode = 0;

try {
    configureIsolatedTestFileCache($tempRuntimeDir . 'cache');

    Config::set([
        'default'         => 'admin_role_message_rbac_split_test',
        'auto_timestamp'  => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'admin_role_message_rbac_split_test' => [
                'type'          => 'sqlite',
                'database'      => ':memory:',
                'prefix'        => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Config::set(array_merge(Config::get('view'), [
        'view_path'  => dirname(__DIR__) . '/app/admin/view/',
        'layout_on'  => false,
        'cache_path' => $tempRuntimeDir . 'view/',
    ]), 'view');

    // 创建内存 SQLite 表结构
    Db::execute('CREATE TABLE config (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        varname VARCHAR(64) NOT NULL,
        info VARCHAR(128) NOT NULL DEFAULT "",
        groupid INTEGER NOT NULL DEFAULT 1,
        value TEXT NULL
    )');
    Db::name('config')->insertAll([
        ['varname' => 'sitename', 'info' => '站点名称', 'groupid' => 1, 'value' => 'ZTBCMS'],
        ['varname' => 'admin_operation_switch', 'info' => '操作日志开关', 'groupid' => 1, 'value' => '1'],
    ]);

    Db::execute('CREATE TABLE operation_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        uid INTEGER NOT NULL DEFAULT 0,
        status INTEGER NOT NULL DEFAULT 1,
        method VARCHAR(16) NOT NULL DEFAULT "",
        url VARCHAR(255) NOT NULL DEFAULT "",
        params TEXT NOT NULL DEFAULT "",
        response TEXT NOT NULL DEFAULT "",
        time INTEGER NOT NULL DEFAULT 0,
        ip VARCHAR(64) NOT NULL DEFAULT ""
    )');

    Db::execute('CREATE TABLE role (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name VARCHAR(64) NOT NULL,
        parentid INTEGER NOT NULL DEFAULT 0,
        status INTEGER NOT NULL DEFAULT 1,
        remark VARCHAR(255) NOT NULL DEFAULT "",
        listorder INTEGER NOT NULL DEFAULT 0,
        create_time INTEGER NOT NULL DEFAULT 0,
        update_time INTEGER NOT NULL DEFAULT 0
    )');
    Db::name('role')->insertAll([
        ['id' => 1, 'name' => '超级管理员', 'parentid' => 0, 'status' => 1, 'remark' => '超管'],
        ['id' => 2, 'name' => '只读观察员', 'parentid' => 1, 'status' => 1, 'remark' => '仅查看'],
        ['id' => 3, 'name' => '子角色A', 'parentid' => 2, 'status' => 1, 'remark' => '子角色'],
        ['id' => 4, 'name' => '单项写角色', 'parentid' => 1, 'status' => 1, 'remark' => '可编辑与发消息'],
        ['id' => 5, 'name' => '子角色B', 'parentid' => 4, 'status' => 1, 'remark' => '角色4下级'],
        ['id' => 6, 'name' => '通配授权角色', 'parentid' => 1, 'status' => 1, 'remark' => '通配'],
        ['id' => 7, 'name' => '子角色C', 'parentid' => 6, 'status' => 1, 'remark' => '角色6下级'],
    ]);

    Db::execute('CREATE TABLE user (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username VARCHAR(64) NOT NULL,
        nickname VARCHAR(64) NOT NULL DEFAULT "",
        password VARCHAR(64) NOT NULL DEFAULT "",
        verify VARCHAR(32) NOT NULL DEFAULT "",
        email VARCHAR(128) NOT NULL DEFAULT "",
        role_id INTEGER NOT NULL,
        status INTEGER NOT NULL DEFAULT 1
    )');
    Db::name('user')->insertAll([
        ['id' => 1, 'username' => 'admin', 'nickname' => '超管', 'role_id' => 1, 'status' => 1],
        ['id' => 2, 'username' => 'readonly_u', 'nickname' => '只读', 'role_id' => 2, 'status' => 1],
        ['id' => 4, 'username' => 'writer_u', 'nickname' => '单项写', 'role_id' => 4, 'status' => 1],
        ['id' => 6, 'username' => 'wildcard_u', 'nickname' => '通配', 'role_id' => 6, 'status' => 1],
        ['id' => 8, 'username' => 'disabled_u', 'nickname' => '禁用', 'role_id' => 6, 'status' => 0],
    ]);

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
    Db::name('menu')->insertAll([
        ['id' => 1, 'name' => '角色管理', 'parentid' => 0, 'app' => 'admin', 'controller' => 'Role', 'action' => 'index', 'parameter' => '', 'type' => 0, 'status' => 1, 'remark' => '', 'listorder' => 0, 'icon' => ''],
        ['id' => 2, 'name' => '角色列表', 'parentid' => 1, 'app' => 'admin', 'controller' => 'Role', 'action' => 'index', 'parameter' => '', 'type' => 1, 'status' => 1, 'remark' => '', 'listorder' => 0, 'icon' => ''],
        ['id' => 3, 'name' => '添加角色', 'parentid' => 1, 'app' => 'admin', 'controller' => 'Role', 'action' => 'roleAdd', 'parameter' => '', 'type' => 1, 'status' => 1, 'remark' => '', 'listorder' => 0, 'icon' => ''],
        ['id' => 4, 'name' => '编辑角色', 'parentid' => 1, 'app' => 'admin', 'controller' => 'Role', 'action' => 'roleEdit', 'parameter' => '', 'type' => 1, 'status' => 0, 'remark' => '', 'listorder' => 0, 'icon' => ''],
        ['id' => 5, 'name' => '权限设置', 'parentid' => 1, 'app' => 'admin', 'controller' => 'Role', 'action' => 'authorize', 'parameter' => '', 'type' => 1, 'status' => 0, 'remark' => '', 'listorder' => 0, 'icon' => ''],
        ['id' => 6, 'name' => '消息中心', 'parentid' => 0, 'app' => 'admin', 'controller' => 'AdminMessage', 'action' => 'index', 'parameter' => '', 'type' => 0, 'status' => 1, 'remark' => '', 'listorder' => 0, 'icon' => ''],
        ['id' => 7, 'name' => '所有消息', 'parentid' => 6, 'app' => 'admin', 'controller' => 'AdminMessage', 'action' => 'index', 'parameter' => '', 'type' => 1, 'status' => 1, 'remark' => '', 'listorder' => 0, 'icon' => ''],
        ['id' => 8, 'name' => '发送后台消息', 'parentid' => 6, 'app' => 'admin', 'controller' => 'AdminMessage', 'action' => 'sendMessage', 'parameter' => '', 'type' => 1, 'status' => 1, 'remark' => '', 'listorder' => 0, 'icon' => ''],
        // 模拟迁移前已手工存在的自定义菜单，验证回滚不误删
        ['id' => 9, 'name' => '手工预置发消息节点', 'parentid' => 6, 'app' => 'admin', 'controller' => 'AdminMessage', 'action' => 'createMessage', 'parameter' => '', 'type' => 1, 'status' => 0, 'remark' => 'custom_preexisting', 'listorder' => 0, 'icon' => ''],
        // 模拟迁移前已存在同路由的 type=0 目录节点，验证迁移仍会创建 type=1 权限节点且不误删目录节点
        ['id' => 11, 'name' => '手工目录占位', 'parentid' => 1, 'app' => 'admin', 'controller' => 'Role', 'action' => 'createRole', 'parameter' => '', 'type' => 0, 'status' => 0, 'remark' => 'custom_dir_node', 'listorder' => 0, 'icon' => ''],
        // 模拟其他路由恰好带有相同备注标记，验证 down() 路由白名单不会误删非本迁移管理的菜单
        ['id' => 12, 'name' => '同标记无关菜单', 'parentid' => 0, 'app' => 'admin', 'controller' => 'Other', 'action' => 'keep', 'parameter' => '', 'type' => 1, 'status' => 0, 'remark' => SplitAdminRoleAndMessagePermissions::MIGRATION_REMARK_TAG, 'listorder' => 0, 'icon' => ''],
        // 高危菜单（角色4无此权限，用于验证越权授权拦截）
        ['id' => 10, 'name' => '高危菜单', 'parentid' => 0, 'app' => 'admin', 'controller' => 'Config', 'action' => 'save', 'parameter' => '', 'type' => 1, 'status' => 0, 'remark' => '', 'listorder' => 0, 'icon' => ''],
    ]);

    Db::execute('CREATE TABLE access (
        role_id INTEGER NOT NULL,
        app VARCHAR(64) NOT NULL,
        controller VARCHAR(64) NOT NULL,
        action VARCHAR(64) NOT NULL,
        status INTEGER NOT NULL DEFAULT 1
    )');
    Db::name('access')->insertAll([
        // 角色2：仅页面查看权限（含 Role/roleEdit，测试迁移会自动补齐 Role/roleDetail，但不自动补任何写权限）
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'Role', 'action' => 'index', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'Role', 'action' => 'roleAdd', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'Role', 'action' => 'roleEdit', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'Role', 'action' => 'authorize', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'AdminMessage', 'action' => 'index', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'AdminMessage', 'action' => 'sendMessage', 'status' => 1],
        // 角色4：单项写权限（仅 Role/updateRole + Role/saveAuthorize + AdminMessage/createMessage + 页面权限）
        ['role_id' => 4, 'app' => 'admin', 'controller' => 'Role', 'action' => 'index', 'status' => 1],
        ['role_id' => 4, 'app' => 'admin', 'controller' => 'Role', 'action' => 'roleEdit', 'status' => 1],
        ['role_id' => 4, 'app' => 'admin', 'controller' => 'Role', 'action' => 'updateRole', 'status' => 1],
        ['role_id' => 4, 'app' => 'admin', 'controller' => 'Role', 'action' => 'authorize', 'status' => 1],
        ['role_id' => 4, 'app' => 'admin', 'controller' => 'Role', 'action' => 'saveAuthorize', 'status' => 1],
        ['role_id' => 4, 'app' => 'admin', 'controller' => 'AdminMessage', 'action' => 'sendMessage', 'status' => 1],
        ['role_id' => 4, 'app' => 'admin', 'controller' => 'AdminMessage', 'action' => 'createMessage', 'status' => 1],
        // 角色6：通配权限
        ['role_id' => 6, 'app' => 'admin', 'controller' => 'Role', 'action' => '%', 'status' => 1],
        ['role_id' => 6, 'app' => 'admin', 'controller' => 'AdminMessage', 'action' => '%', 'status' => 1],
    ]);

    Db::execute('CREATE TABLE admin_message (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        title VARCHAR(255) NOT NULL DEFAULT "",
        content VARCHAR(255) NOT NULL DEFAULT "",
        target VARCHAR(255) NOT NULL DEFAULT "",
        target_type VARCHAR(255) NOT NULL DEFAULT "",
        sender VARCHAR(255) NOT NULL DEFAULT "",
        sender_type VARCHAR(255) NOT NULL DEFAULT "",
        receiver VARCHAR(255) NOT NULL DEFAULT "",
        receiver_type VARCHAR(255) NOT NULL DEFAULT "",
        type VARCHAR(255) NOT NULL DEFAULT "",
        read_time INTEGER NOT NULL DEFAULT 0,
        create_time INTEGER NOT NULL DEFAULT 0,
        read_status INTEGER NOT NULL DEFAULT 0
    )');
    Db::name('admin_message')->insertAll([
        ['id' => 1, 'title' => '只读用户的消息', 'content' => '内容1', 'receiver' => '2', 'type' => 'notice', 'read_status' => 0, 'create_time' => time()],
        ['id' => 2, 'title' => '超管的消息', 'content' => '内容2', 'receiver' => '1', 'type' => 'system', 'read_status' => 0, 'create_time' => time()],
    ]);

    // ==================== 1. 验证 install/Menu.php 节点注册 ====================
    $installMenu = require dirname(__DIR__) . '/app/admin/install/Menu.php';
    $flatRoutes = [];
    $collectRoutes = function (array $nodes) use (&$collectRoutes, &$flatRoutes): void {
        foreach ($nodes as $node) {
            if (!empty($node['route'])) {
                $flatRoutes[$node['route']] = $node;
            }
            if (!empty($node['child']) && is_array($node['child'])) {
                $collectRoutes($node['child']);
            }
        }
    };
    $collectRoutes($installMenu);
    foreach ([
        'admin/Role/createRole',
        'admin/Role/roleDetail',
        'admin/Role/updateRole',
        'admin/Role/saveAuthorize',
        'admin/AdminMessage/createMessage',
    ] as $requiredRoute) {
        assertRoleMsgSplitTrue(isset($flatRoutes[$requiredRoute]), "install/Menu.php 必须注册节点 {$requiredRoute}");
        assertRoleMsgSplitSame(1, (int) $flatRoutes[$requiredRoute]['type'], "{$requiredRoute} type 应为 1");
        assertRoleMsgSplitSame(0, (int) $flatRoutes[$requiredRoute]['status'], "{$requiredRoute} status 应为 0");
    }

    // ==================== 2. 验证升级迁移 up() 幂等、补齐只读权限、不自动授写权限 ====================
    // 先预热角色2的 RBAC 缓存，验证迁移 up() 会自动清理缓存
    $rbacService = new RbacService();
    $beforeDetail = $rbacService->enableRoleAccess(2, 'admin', 'Role', 'roleDetail');
    assertRoleMsgSplitSame(false, $beforeDetail['status'], '迁移前角色2不应拥有 Role/roleDetail');

    $migration = new class('test', 20261213002000) extends SplitAdminRoleAndMessagePermissions {
        public function hasTable(string $tableName): bool
        {
            return in_array($tableName, ['menu', 'access'], true);
        }
    };
    $migration->up();
    $migration->up(); // 幂等重复执行

    // 2.1 验证 4 个 Role 新节点已插入且仅插一条 type=1（同路由已有 type=0 目录节点也不应跳过），手工预置的 createMessage 保留原有 remark
    foreach (['createRole', 'roleDetail', 'updateRole', 'saveAuthorize'] as $roleAction) {
        $rows = Db::name('menu')->where(['app' => 'admin', 'controller' => 'Role', 'action' => $roleAction, 'type' => 1])->select()->toArray();
        assertRoleMsgSplitSame(1, count($rows), "Role/{$roleAction} (type=1) 应幂等仅插入 1 条");
        assertRoleMsgSplitSame(SplitAdminRoleAndMessagePermissions::MIGRATION_REMARK_TAG, $rows[0]['remark'], "Role/{$roleAction} 应带迁移标记");
    }
    assertRoleMsgSplitSame(
        1,
        Db::name('menu')->where(['app' => 'admin', 'controller' => 'Role', 'action' => 'createRole', 'type' => 0, 'remark' => 'custom_dir_node'])->count(),
        '同路由已有的 type=0 目录节点应保持原样'
    );
    $preexistingMsgRows = Db::name('menu')->where(['app' => 'admin', 'controller' => 'AdminMessage', 'action' => 'createMessage', 'type' => 1])->select()->toArray();
    assertRoleMsgSplitSame(1, count($preexistingMsgRows), '既有手工预置的 createMessage 节点不应重复插入');
    assertRoleMsgSplitSame('custom_preexisting', $preexistingMsgRows[0]['remark'], '既有手工预置节点的 remark 不应被覆盖');

    // 2.2 迁移后角色2应获得恰好 1 条 Role/roleDetail（缓存已刷新），但绝不能获得任何新写权限
    assertRoleMsgSplitSame(true, $rbacService->enableRoleAccess(2, 'admin', 'Role', 'roleDetail')['status'], '迁移后拥有 roleEdit 的角色2应自动获得 roleDetail');
    assertRoleMsgSplitSame(
        1,
        Db::name('access')->where(['role_id' => 2, 'app' => 'admin', 'controller' => 'Role', 'action' => 'roleDetail'])->count(),
        '幂等执行两次迁移后，角色2的 Role/roleDetail 授权记录应恰好为 1 条'
    );
    foreach ([
        ['Role', 'createRole'],
        ['Role', 'updateRole'],
        ['Role', 'saveAuthorize'],
        ['AdminMessage', 'createMessage'],
    ] as [$ctrl, $act]) {
        assertRoleMsgSplitSame(false, $rbacService->enableRoleAccess(2, 'admin', $ctrl, $act)['status'], "迁移不应自动授予普通角色 {$ctrl}/{$act}");
    }

    // ==================== 3. 只读角色（角色2）端到端测试 ====================
    setRoleMsgSplitUser(['id' => 2, 'username' => 'readonly_u', 'role_id' => 2, 'status' => 1]);

    // 3.1 可打开角色编辑页（不含保存按钮）、授权页（不含授权按钮）、发消息页（不含保存按钮）
    $editResp = dispatchRoleMsgRequest($app, 'Role', 'roleEdit', 'GET', ['id' => 3], [], false);
    $editHtml = $editResp instanceof \think\Response ? $editResp->getContent() : (string) $editResp;
    assertRoleMsgSplitTrue(strpos($editHtml, '/admin/Role/roleDetail') !== false, 'roleEdit 页面应调用 roleDetail');
    assertRoleMsgSplitTrue(strpos($editHtml, '@click="onSubmit"') === false, '只读角色打开 roleEdit 页面不应渲染保存按钮');

    $authResp = dispatchRoleMsgRequest($app, 'Role', 'authorize', 'GET', ['id' => 3], [], false);
    $authHtml = $authResp instanceof \think\Response ? $authResp->getContent() : (string) $authResp;
    assertRoleMsgSplitTrue(strpos($authHtml, '/admin/Role/saveAuthorize') !== false, 'authorize 页面应指向 saveAuthorize');
    assertRoleMsgSplitTrue(strpos($authHtml, '@click="submitForm()"') === false, '只读角色打开 authorize 页面不应渲染授权按钮');

    $sendResp = dispatchRoleMsgRequest($app, 'AdminMessage', 'sendMessage', 'GET', [], [], false);
    $sendHtml = $sendResp instanceof \think\Response ? $sendResp->getContent() : (string) $sendResp;
    assertRoleMsgSplitTrue(strpos($sendHtml, '/admin/AdminMessage/createMessage') !== false, 'sendMessage 页面应指向 createMessage');
    assertRoleMsgSplitTrue(strpos($sendHtml, '@click="submitForm"') === false, '只读角色打开 sendMessage 页面不应渲染保存按钮');

    // 3.2 只读角色可查询下级角色详情、角色列表与授权树；越权查询自己/超管被拒绝
    $detailOk = dispatchRoleMsgRequest($app, 'Role', 'roleDetail', 'GET', ['id' => 3])->getData();
    assertRoleMsgSplitSame(true, $detailOk['status'], '只读角色应能查询下级角色 3 详情');
    assertRoleMsgSplitSame('子角色A', $detailOk['data']['name'], 'roleDetail 返回名称应匹配');

    $detailSelf = dispatchRoleMsgRequest($app, 'Role', 'roleDetail', 'GET', ['id' => 2])->getData();
    assertRoleMsgSplitSame(false, $detailSelf['status'], '只读角色不应能查询自身角色详情');

    $listOk = dispatchRoleMsgRequest($app, 'Role', 'getRoleList', 'GET')->getData();
    assertRoleMsgSplitSame(true, $listOk['status'], '只读角色应能查询下级角色列表');
    assertRoleMsgSplitSame([3], array_map('intval', array_column($listOk['data'], 'id')), '角色2仅应看到下级角色 3');

    // 3.3 只读角色调用所有写接口均被 AdminAuth 403 拦截，数据库保持原值
    foreach ([
        ['Role', 'createRole', ['name' => '越权新建']],
        ['Role', 'updateRole', ['id' => 3, 'name' => '越权修改']],
        ['Role', 'saveAuthorize', ['roleid' => 3, 'menuid' => '2']],
        ['AdminMessage', 'createMessage', ['title' => '越权发消息', 'content' => '内容', 'receiver' => '1']],
    ] as [$ctrl, $act, $post]) {
        $resp = dispatchRoleMsgRequest($app, $ctrl, $act, 'POST', [], $post);
        $data = $resp->getData();
        assertRoleMsgSplitSame(false, $data['status'] ?? null, "只读角色调用 {$ctrl}/{$act} 应返回 status=false");
        assertRoleMsgSplitSame(403, $data['code'] ?? null, "只读角色调用 {$ctrl}/{$act} 应返回业务 code=403");
    }
    assertRoleMsgSplitSame('子角色A', Db::name('role')->where('id', 3)->value('name'), '被拒后角色3名称不得改变');
    assertRoleMsgSplitSame(0, Db::name('access')->where('role_id', 3)->count(), '被拒后角色3不得写入授权');
    assertRoleMsgSplitSame(2, Db::name('admin_message')->count(), '被拒后消息表不得新增记录');

    // 3.4 只读角色对个人消息的列表与已读操作仍仅限于自身（receiver=2）
    $myMsgList = dispatchRoleMsgRequest($app, 'AdminMessage', 'getAdminMsgList', 'GET')->getData();
    assertRoleMsgSplitSame(true, $myMsgList['status'], '登录用户应能读取本人消息列表');
    assertRoleMsgSplitSame(1, (int) $myMsgList['data']['total_items'], '用户2仅应看到自己的1条消息');

    $readRes = dispatchRoleMsgRequest($app, 'AdminMessage', 'readMsg', 'POST', [], ['ids' => [1, 2]])->getData();
    assertRoleMsgSplitSame(true, $readRes['status'], '登录用户应能标记本人消息已读');
    assertRoleMsgSplitSame(1, (int) Db::name('admin_message')->where('id', 1)->value('read_status'), '本人消息 id=1 应已读');
    assertRoleMsgSplitSame(0, (int) Db::name('admin_message')->where('id', 2)->value('read_status'), '他人消息 id=2 不得被标记已读');

    // ==================== 4. 单项写权限角色（角色4）边界、防越权与日志验证 ====================
    setRoleMsgSplitUser(['id' => 4, 'username' => 'writer_u', 'role_id' => 4, 'status' => 1]);

    // 4.0 对称按钮守卫与编辑详情防覆盖保护验证（P1-1）
    // 4a. 具备 roleEdit + roleDetail + updateRole：列表页显示修改按钮，编辑页显示带 :disabled="!detailLoaded" 的保存按钮
    $writerIndexResp = dispatchRoleMsgRequest($app, 'Role', 'index', 'GET', [], [], false);
    $writerIndexHtml = $writerIndexResp instanceof \think\Response ? $writerIndexResp->getContent() : (string) $writerIndexResp;
    assertRoleMsgSplitTrue(strpos($writerIndexHtml, '@click="roleEdit(scope.row.id)"') !== false, '具备 roleEdit+roleDetail 时列表页应渲染修改按钮');

    $writerEditResp = dispatchRoleMsgRequest($app, 'Role', 'roleEdit', 'GET', ['id' => 5], [], false);
    $writerEditHtml = $writerEditResp instanceof \think\Response ? $writerEditResp->getContent() : (string) $writerEditResp;
    assertRoleMsgSplitTrue(strpos($writerEditHtml, ':disabled="!detailLoaded" @click="onSubmit"') !== false, '具备 roleDetail+updateRole 时编辑页应渲染受 detailLoaded 保护的保存按钮');
    assertRoleMsgSplitTrue(strpos($writerEditHtml, 'detailLoaded: false') !== false, '编辑页初始化 detailLoaded 必须为 false');
    assertRoleMsgSplitTrue(strpos($writerEditHtml, 'if (this.form.id && !this.detailLoaded)') !== false, '编辑页 onSubmit 必须阻止详情未加载完成时的提交');

    $writerAuthResp = dispatchRoleMsgRequest($app, 'Role', 'authorize', 'GET', ['id' => 5], [], false);
    $writerAuthHtml = $writerAuthResp instanceof \think\Response ? $writerAuthResp->getContent() : (string) $writerAuthResp;
    assertRoleMsgSplitTrue(strpos($writerAuthHtml, '@click="submitForm()"') !== false, '具备 saveAuthorize 时授权页应渲染授权按钮');

    $writerSendResp = dispatchRoleMsgRequest($app, 'AdminMessage', 'sendMessage', 'GET', [], [], false);
    $writerSendHtml = $writerSendResp instanceof \think\Response ? $writerSendResp->getContent() : (string) $writerSendResp;
    assertRoleMsgSplitTrue(strpos($writerSendHtml, '@click="submitForm"') !== false, '具备 createMessage 时发消息页应渲染保存按钮');

    // 4b. 模拟仅有 roleEdit + updateRole 但缺少 roleDetail：列表页不展示修改入口，编辑页也不渲染保存按钮
    Db::name('access')->where(['role_id' => 4, 'controller' => 'Role', 'action' => 'roleDetail'])->delete();
    Cache::tag(RbacService::CacheTagName)->clear();
    $noDetailIndexResp = dispatchRoleMsgRequest($app, 'Role', 'index', 'GET', [], [], false);
    $noDetailIndexHtml = $noDetailIndexResp instanceof \think\Response ? $noDetailIndexResp->getContent() : (string) $noDetailIndexResp;
    assertRoleMsgSplitTrue(strpos($noDetailIndexHtml, '@click="roleEdit(scope.row.id)"') === false, '缺少 roleDetail 时列表页不应渲染修改按钮');
    $noDetailEditResp = dispatchRoleMsgRequest($app, 'Role', 'roleEdit', 'GET', ['id' => 5], [], false);
    $noDetailEditHtml = $noDetailEditResp instanceof \think\Response ? $noDetailEditResp->getContent() : (string) $noDetailEditResp;
    assertRoleMsgSplitTrue(strpos($noDetailEditHtml, '@click="onSubmit"') === false, '缺少 roleDetail 时编辑页不应渲染保存按钮，防止空白默认值覆盖原角色');
    // 恢复角色4的 roleDetail 权限
    Db::name('access')->insert(['role_id' => 4, 'app' => 'admin', 'controller' => 'Role', 'action' => 'roleDetail', 'status' => 1]);
    Cache::tag(RbacService::CacheTagName)->clear();

    // 4.1 具备 updateRole，但没有 createRole -> createRole 被 403 拦截；updateRole 缺少 id 不能新建角色
    $roleCountBeforeEmptyEdit = Db::name('role')->count();
    $noCreateData = dispatchRoleMsgRequest($app, 'Role', 'createRole', 'POST', [], ['name' => '无权新建'])->getData();
    assertRoleMsgSplitSame(false, $noCreateData['status'] ?? null, '无 createRole 权限时调用 createRole 应返回 status=false');
    assertRoleMsgSplitSame(403, $noCreateData['code'] ?? null, '无 createRole 权限时调用 createRole 应返回业务 code=403');

    $emptyIdEdit = dispatchRoleMsgRequest($app, 'Role', 'updateRole', 'POST', [], ['id' => '', 'name' => '试图借编辑新建'])->getData();
    assertRoleMsgSplitSame(false, $emptyIdEdit['status'], 'updateRole 缺少 id 时必须拒绝，不能执行新建');
    assertRoleMsgSplitSame('请指定要编辑的角色', $emptyIdEdit['msg'], 'updateRole 缺少 id 提示文案应准确');
    assertRoleMsgSplitSame($roleCountBeforeEmptyEdit, Db::name('role')->count(), '空 ID 编辑失败后角色总数应保持不变');

    $editOwnFail = dispatchRoleMsgRequest($app, 'Role', 'updateRole', 'POST', [], ['id' => 4, 'name' => '改自己'])->getData();
    assertRoleMsgSplitSame(false, $editOwnFail['status'], 'updateRole 不应允许修改自己所属角色');

    $editSubOk = dispatchRoleMsgRequest($app, 'Role', 'updateRole', 'POST', [], [
        'id' => 5, 'name' => '子角色B-已改', 'remark' => '更新说明', 'status' => '1', 'parentid' => '4',
    ])->getData();
    assertRoleMsgSplitSame(true, $editSubOk['status'], '具备 updateRole 应能编辑下级角色 5');
    assertRoleMsgSplitSame('子角色B-已改', Db::name('role')->where('id', 5)->value('name'), '数据库应写入新角色名');

    // 4.2 具备 saveAuthorize：先预置角色5的既有授权，验证越权/非法 menuid 均拒绝且完整保留原有授权
    Db::name('access')->insert([
        'role_id' => 5, 'app' => 'admin', 'controller' => 'Role', 'action' => 'roleEdit', 'status' => 1,
    ]);
    $snapshotRole5Access = function (): array {
        return Db::name('access')->where('role_id', 5)->order('controller,action')->select()->toArray();
    };
    $initialRole5Access = $snapshotRole5Access();

    $authOverScope = dispatchRoleMsgRequest($app, 'Role', 'saveAuthorize', 'POST', [], [
        'roleid' => 5, 'menuid' => '2,10',
    ])->getData();
    assertRoleMsgSplitSame(false, $authOverScope['status'], 'saveAuthorize 不应允许授予超出自身权限范围的菜单 10');
    assertRoleMsgSplitSame($initialRole5Access, $snapshotRole5Access(), '越权授权失败后角色5原有授权集合必须保持不变');

    // 非法 menuid（含混合字符、0、负数、嵌套数组、空数组元素、空串）全部拒绝且不破坏原有授权
    foreach (['2,abc', '2,12abc', '2,0', '2,-1', [['2']], ['2', ''], '', ','] as $badMenuId) {
        $badAuthResp = dispatchRoleMsgRequest($app, 'Role', 'saveAuthorize', 'POST', [], [
            'roleid' => 5, 'menuid' => $badMenuId,
        ])->getData();
        assertRoleMsgSplitSame(false, $badAuthResp['status'], '非法 menuid=' . var_export($badMenuId, true) . ' 必须被拒绝');
        assertRoleMsgSplitSame($initialRole5Access, $snapshotRole5Access(), '非法 menuid 被拒后角色5原有授权不得被清空或改写');
    }

    // 合法数组与尾逗号字符串均应成功
    $authValidArray = dispatchRoleMsgRequest($app, 'Role', 'saveAuthorize', 'POST', [], [
        'roleid' => 5, 'menuid' => ['2'],
    ])->getData();
    assertRoleMsgSplitSame(true, $authValidArray['status'], 'saveAuthorize 传入合法一维数组应成功');
    assertRoleMsgSplitSame(1, Db::name('access')->where(['role_id' => 5, 'controller' => 'Role', 'action' => 'index'])->count(), '角色5应写入 Role/index 权限');

    $authValidComma = dispatchRoleMsgRequest($app, 'Role', 'saveAuthorize', 'POST', [], [
        'roleid' => 5, 'menuid' => '2,',
    ])->getData();
    assertRoleMsgSplitSame(true, $authValidComma['status'], 'saveAuthorize 兼容尾逗号字符串应成功');

    // 4.3 具备 AdminMessage/createMessage：空字段返回业务错误无 PHP 警告，合法参数写入并记录操作日志
    $badMsg = dispatchRoleMsgRequest($app, 'AdminMessage', 'createMessage', 'POST', [], ['title' => '缺内容'])->getData();
    assertRoleMsgSplitSame(false, $badMsg['status'], 'createMessage 缺少必填项应返回业务失败');

    $beforeOpLogs = Db::name('operation_log')->count();
    $okMsg = dispatchRoleMsgRequest($app, 'AdminMessage', 'createMessage', 'POST', [], [
        'title' => '单项写测试通知',
        'content' => '测试正文',
        'receiver' => '2',
        'type' => 'notice',
    ])->getData();
    assertRoleMsgSplitSame(true, $okMsg['status'], '具备 createMessage 应能发送消息');
    assertRoleMsgSplitSame(3, Db::name('admin_message')->count(), '消息表应新增第3条记录');
    assertRoleMsgSplitTrue(Db::name('operation_log')->count() > $beforeOpLogs, 'POST createMessage 应记录操作日志');

    // ==================== 5. 通配角色（角色6）与超管（角色1）及防方法伪造测试 ====================
    setRoleMsgSplitUser(['id' => 6, 'username' => 'wildcard_u', 'role_id' => 6, 'status' => 1]);

    // 5.1 通配角色 createRole 即使携带 id=7 也不得修改既有角色7，必须作为新建处理
    $createWithId = dispatchRoleMsgRequest($app, 'Role', 'createRole', 'POST', [], [
        'id' => '7', 'name' => '通配新建子角色', 'remark' => 'r', 'status' => '1', 'parentid' => '6',
    ])->getData();
    assertRoleMsgSplitSame(true, $createWithId['status'], '通配角色应能通过 createRole 新增角色');
    assertRoleMsgSplitSame('子角色C', Db::name('role')->where('id', 7)->value('name'), 'createRole 携带 id=7 绝不得篡改既有角色7');
    assertRoleMsgSplitTrue(!empty(Db::name('role')->where('name', '通配新建子角色')->find()), 'createRole 应插入新角色记录');

    // 5.2 旧入口 POST 与 HTTP Method Override（独立验证 POST _method 与 Header Override）全部返回 405 且不修改数据库
    setRoleMsgSplitUser(['id' => 1, 'username' => 'admin', 'role_id' => 1, 'status' => 1]);
    $superAddHtml = dispatchRoleMsgRequest($app, 'Role', 'roleAdd', 'GET', [], [], false)->getContent();
    assertRoleMsgSplitTrue(strpos($superAddHtml, 'detailLoaded: true') !== false, '新增模式 detailLoaded 初始化应为 true');

    $roleCountBeforeSpoof = Db::name('role')->count();
    $msgCountBeforeSpoof = Db::name('admin_message')->count();
    foreach ([
        ['Role', 'roleAdd', 'POST', [], ['name' => '旧新增']],
        ['Role', 'roleEdit', 'POST', [], ['id' => 3, 'name' => '旧编辑']],
        ['Role', 'authorize', 'POST', [], ['roleid' => 3, 'menuid' => '2']],
        ['Role', 'roleDetail', 'POST', [], ['id' => 3]],
        ['Role', 'getRoleList', 'POST', [], []],
        ['Role', 'getAuthorizeList', 'POST', [], ['id' => 3]],
        ['AdminMessage', 'sendMessage', 'POST', [], ['title' => '旧发消息', 'content' => 'c', 'receiver' => '1']],
        ['AdminMessage', 'index', 'POST', [], ['_action' => 'readMsg', 'ids' => [1]]],
        ['AdminMessage', 'getAdminMsgList', 'POST', [], []],
        ['Role', 'createRole', 'GET', ['name' => 'GET新增'], []],
        ['Role', 'updateRole', 'GET', ['id' => 3, 'name' => 'GET编辑'], []],
        ['Role', 'saveAuthorize', 'GET', ['roleid' => 3, 'menuid' => '2'], []],
        ['Role', 'roleDelete', 'GET', ['id' => 3], []],
        ['AdminMessage', 'createMessage', 'GET', ['title' => 't', 'content' => 'c', 'receiver' => '1'], []],
        ['AdminMessage', 'readMsg', 'GET', ['ids' => [2]], []],
        ['AdminMessage', 'readMsgAll', 'GET', [], []],
    ] as [$ctrl, $act, $method, $get, $post]) {
        $resp = dispatchRoleMsgRequest($app, $ctrl, $act, $method, $get, $post);
        assertRoleMsgSplitSame(405, $resp->getCode(), "{$method} {$ctrl}/{$act} 应返回 405");
    }

    // 独立验证 POST body _method=GET 覆盖（ThinkPHP 仅从 POST 读取 _method）
    foreach ([
        ['Role', 'createRole', ['_method' => 'GET', 'name' => '伪造_method']],
        ['Role', 'updateRole', ['_method' => 'GET', 'id' => 3, 'name' => '伪造_method']],
        ['Role', 'saveAuthorize', ['_method' => 'GET', 'roleid' => 3, 'menuid' => '2']],
        ['Role', 'roleDelete', ['_method' => 'GET', 'id' => 3]],
        ['AdminMessage', 'createMessage', ['_method' => 'GET', 'title' => 't', 'content' => 'c', 'receiver' => '1']],
        ['AdminMessage', 'readMsg', ['_method' => 'GET', 'ids' => [2]]],
        ['AdminMessage', 'readMsgAll', ['_method' => 'GET']],
    ] as [$ctrl, $act, $post]) {
        $resp = dispatchRoleMsgRequest($app, $ctrl, $act, 'POST', [], $post);
        assertRoleMsgSplitSame(405, $resp->getCode(), "POST _method=GET 访问 {$ctrl}/{$act} 应返回 405");
    }

    // 独立验证 X-HTTP-Method-Override 头覆盖（GET->POST 与 POST->GET）
    foreach ([
        ['Role', 'createRole', 'GET', ['name' => 'Header伪造'], [], ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'POST']],
        ['Role', 'roleDelete', 'POST', [], ['id' => 3], ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'GET']],
        ['Role', 'roleDetail', 'GET', ['id' => 3], [], ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'POST']],
        ['AdminMessage', 'createMessage', 'GET', ['title' => 't', 'content' => 'c', 'receiver' => '1'], [], ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'POST']],
        ['AdminMessage', 'readMsg', 'POST', [], ['ids' => [2]], ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'GET']],
    ] as [$ctrl, $act, $method, $get, $post, $hdr]) {
        $resp = dispatchRoleMsgRequest($app, $ctrl, $act, $method, $get, $post, true, $hdr);
        assertRoleMsgSplitSame(405, $resp->getCode(), "Header Override 访问 {$ctrl}/{$act} 应返回 405");
    }
    assertRoleMsgSplitSame($roleCountBeforeSpoof, Db::name('role')->count(), '方法伪造被拒后角色表不得变动');
    assertRoleMsgSplitSame($msgCountBeforeSpoof, Db::name('admin_message')->count(), '方法伪造被拒后消息表不得变动');
    assertRoleMsgSplitSame(0, (int) Db::name('admin_message')->where('id', 2)->value('read_status'), '方法伪造被拒后消息 2 不得变已读');

    // 5.3 实时角色校验：被降权用户调用 getRoleList 不得凭旧 Session 查看超管角色树
    Db::name('user')->where('id', 6)->update(['role_id' => 2]);
    setRoleMsgSplitUser(['id' => 6, 'username' => 'wildcard_u', 'role_id' => 1, 'status' => 1]);
    $realtimeRoleList = dispatchRoleMsgRequest($app, 'Role', 'getRoleList', 'GET')->getData();
    assertRoleMsgSplitSame(true, $realtimeRoleList['status'], '降权用户查询 getRoleList 应按最新角色返回');
    assertRoleMsgSplitSame([3], array_map('intval', array_column($realtimeRoleList['data'], 'id')), '旧超管 Session 降权为角色2后，getRoleList 仅应返回角色2的下级(3)');
    Db::name('user')->where('id', 6)->update(['role_id' => 6]);

    // ==================== 6. 匿名与禁用账号边界 ====================
    setRoleMsgSplitUser(null);
    $anonData = dispatchRoleMsgRequest($app, 'Role', 'updateRole', 'POST', [], ['id' => 3, 'name' => '匿名'])->getData();
    assertRoleMsgSplitSame(false, $anonData['status'] ?? null, '匿名访问 updateRole 应返回 status=false');
    assertRoleMsgSplitSame(401, $anonData['code'] ?? null, '匿名访问 updateRole 应返回业务 code=401');

    setRoleMsgSplitUser(['id' => 8, 'username' => 'disabled_u', 'role_id' => 6, 'status' => 1]);
    $disabledData = dispatchRoleMsgRequest($app, 'AdminMessage', 'createMessage', 'POST', [], [
        'title' => '禁用账号发消息', 'content' => 'c', 'receiver' => '1',
    ])->getData();
    assertRoleMsgSplitSame(false, $disabledData['status'] ?? null, '已禁用账号访问 createMessage 应返回 status=false');
    assertRoleMsgSplitSame(403, $disabledData['code'] ?? null, '已禁用账号访问 createMessage 应返回业务 code=403');

    // 已禁用账号访问 noNeedPermission 接口同样被拦截
    foreach ([
        ['Role', 'getRoleList', 'GET', [], []],
        ['Role', 'getAuthorizeList', 'GET', ['id' => 7], []],
        ['AdminMessage', 'getAdminMsgList', 'GET', [], []],
        ['AdminMessage', 'readMsg', 'POST', [], ['ids' => [1]]],
        ['AdminMessage', 'readMsgAll', 'POST', [], []],
    ] as [$ctrl, $act, $method, $get, $post]) {
        setRoleMsgSplitUser(['id' => 8, 'username' => 'disabled_u', 'role_id' => 6, 'status' => 1]);
        $disResp = dispatchRoleMsgRequest($app, $ctrl, $act, $method, $get, $post)->getData();
        assertRoleMsgSplitSame(false, $disResp['status'] ?? null, "禁用账号访问 noNeedPermission {$ctrl}/{$act} 应返回 status=false");
        assertRoleMsgSplitSame(403, $disResp['code'] ?? null, "禁用账号访问 noNeedPermission {$ctrl}/{$act} 应返回业务 code=403");
    }

    // ==================== 7. 迁移 down() 安全回滚与全新建节点验证 ====================
    $accessBeforeDown = Db::name('access')->order('role_id,controller,action')->select()->toArray();
    $migration->down();
    foreach (['createRole', 'roleDetail', 'updateRole', 'saveAuthorize'] as $roleAction) {
        assertRoleMsgSplitSame(
            0,
            Db::name('menu')->where(['app' => 'admin', 'controller' => 'Role', 'action' => $roleAction, 'type' => 1])->count(),
            "down() 应删除迁移创建的 Role/{$roleAction} (type=1)"
        );
    }
    assertRoleMsgSplitSame(
        1,
        Db::name('menu')->where(['app' => 'admin', 'controller' => 'Role', 'action' => 'createRole', 'type' => 0, 'remark' => 'custom_dir_node'])->count(),
        'down() 必须保留同路由既有的 type=0 目录节点'
    );
    assertRoleMsgSplitSame(
        1,
        Db::name('menu')->where(['app' => 'admin', 'controller' => 'AdminMessage', 'action' => 'createMessage', 'remark' => 'custom_preexisting'])->count(),
        'down() 必须保留迁移前已存在的手工预置菜单节点'
    );
    assertRoleMsgSplitSame(
        1,
        Db::name('menu')->where(['app' => 'admin', 'controller' => 'Other', 'action' => 'keep'])->count(),
        'down() 路由白名单必须保留同标记的其他无关菜单节点'
    );
    assertRoleMsgSplitSame(
        $accessBeforeDown,
        Db::name('access')->order('role_id,controller,action')->select()->toArray(),
        'down() 必须完整保留授权表记录（含既有授权与只读 roleDetail 授权）'
    );

    // 7.1 验证在不存在手工预置 AdminMessage/createMessage 时，迁移 up() 会自动创建并可在 down() 中清理
    Db::name('menu')->where(['app' => 'admin', 'controller' => 'AdminMessage', 'action' => 'createMessage'])->delete();
    $migration->up();
    assertRoleMsgSplitSame(
        1,
        Db::name('menu')->where([
            'app' => 'admin', 'controller' => 'AdminMessage', 'action' => 'createMessage',
            'type' => 1, 'remark' => SplitAdminRoleAndMessagePermissions::MIGRATION_REMARK_TAG,
        ])->count(),
        '缺少预置节点时，up() 应自动创建 AdminMessage/createMessage (type=1)'
    );
    $migration->down();
    assertRoleMsgSplitSame(
        0,
        Db::name('menu')->where(['app' => 'admin', 'controller' => 'AdminMessage', 'action' => 'createMessage', 'type' => 1])->count(),
        'down() 应清理本次 up() 创建的 AdminMessage/createMessage'
    );
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    setRoleMsgSplitUser(null);
    restore_error_handler();
    removeRoleMsgSplitDir($tempRuntimeDir);
}

if ($exitCode !== 0) {
    exit($exitCode);
}

echo "admin_role_message_rbac_split_test passed\n";
