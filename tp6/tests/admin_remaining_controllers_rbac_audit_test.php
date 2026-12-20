<?php

use think\App;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;
use think\facade\Session;
use think\Request;
use think\Response;

use app\admin\controller\AdminApi;
use app\admin\controller\AdminManager;
use app\admin\controller\AdminMessage;
use app\admin\controller\Cache as CacheController;
use app\admin\controller\Dashboard;
use app\admin\controller\Iconfont;
use app\admin\controller\Login;
use app\admin\controller\Main;
use app\admin\controller\Module;
use app\admin\controller\Role;
use app\admin\middleware\AdminAuth;
use app\admin\middleware\OperationLog;
use app\admin\service\AdminUserService;
use app\admin\service\RbacService;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';
require_once dirname(__DIR__) . '/database/migrations/20261213003000_split_admin_manager_cache_and_module_permissions.php';

$tempRuntimeDir = sys_get_temp_dir() . '/ztbcms_remaining_rbac_audit_' . getmypid() . '_' . uniqid('', true) . '/';
$isolatedCacheTargetDir = sys_get_temp_dir() . '/ztbcms_remaining_cache_target_' . getmypid() . '_' . uniqid('', true) . '/';
mkdir($tempRuntimeDir, 0777, true);
mkdir($isolatedCacheTargetDir . 'cache', 0777, true);
file_put_contents($isolatedCacheTargetDir . 'cache/demo.txt', 'cached');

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
 * 断言条件成立
 *
 * @param bool   $condition 条件
 * @param string $message   说明
 * @return void
 */
function assertAuditTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

/**
 * 断言两值严格相等
 *
 * @param mixed  $expected 期望
 * @param mixed  $actual   实际
 * @param string $message  说明
 * @return void
 */
function assertAuditSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            '断言失败: ' . $message . ' | 期望: ' . var_export($expected, true) . ' | 实际: ' . var_export($actual, true)
        );
    }
}

/**
 * 递归删除临时目录
 *
 * @param string $dir 目录路径
 * @return void
 */
function removeAuditDir(string $dir): void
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
function setAuditUser(?array $userInfo): void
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
 * 分发带 AdminAuth 与 OperationLog 中间件的请求
 *
 * @param App    $app                    应用实例
 * @param string $controller             控制器名
 * @param string $action                 动作名
 * @param string $method                 HTTP 方法
 * @param array  $get                    GET 参数
 * @param array  $post                   POST 参数
 * @param bool   $isAjax                 是否 AJAX
 * @param array  $extraServer            附加 SERVER 变量
 * @param string $isolatedCacheTargetDir 隔离的 Cache 目录
 * @return mixed
 */
function dispatchAuditRequest(
    App $app,
    string $controller,
    string $action,
    string $method = 'GET',
    array $get = [],
    array $post = [],
    bool $isAjax = true,
    array $extraServer = [],
    string $isolatedCacheTargetDir = ''
) {
    $server = array_merge([
        'REQUEST_METHOD' => strtoupper($method),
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

    switch ($controller) {
        case 'AdminManager':
            $ctrl = new AdminManager($app);
            break;
        case 'Cache':
            $ctrl = new class($app, $isolatedCacheTargetDir) extends CacheController {
                /** @var string */
                private $rootDir;
                public function __construct(App $app, string $rootDir)
                {
                    parent::__construct($app);
                    $this->rootDir = $rootDir;
                }
                protected function getRuntimeRootPath(): string
                {
                    return $this->rootDir;
                }
            };
            break;
        case 'Module':
            $ctrl = new Module($app);
            break;
        case 'Main':
            $ctrl = new Main($app);
            break;
        case 'AdminApi':
            $ctrl = new AdminApi($app);
            break;
        case 'Dashboard':
            $ctrl = new Dashboard($app);
            break;
        case 'Iconfont':
            $ctrl = new Iconfont($app);
            break;
        case 'Login':
            $ctrl = new Login($app);
            break;
        case 'Role':
            $ctrl = new Role($app);
            break;
        case 'AdminMessage':
            $ctrl = new AdminMessage($app);
            break;
        default:
            throw new InvalidArgumentException('Unknown controller: ' . $controller);
    }

    $adminAuth = new AdminAuth();
    $opLog = new OperationLog();
    $resp = $adminAuth->handle($request, function ($req) use ($opLog, $ctrl, $action) {
        return $opLog->handle($req, function () use ($ctrl, $action) {
            return $ctrl->{$action}();
        });
    });
    if ($resp instanceof Response) {
        $opLog->end($resp);
    }
    return $resp;
}

$exitCode = 0;

try {
    configureIsolatedTestFileCache($tempRuntimeDir . 'cache');

    Config::set([
        'default'         => 'admin_remaining_rbac_audit_test',
        'auto_timestamp'  => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'admin_remaining_rbac_audit_test' => [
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
        ['id' => 1, 'name' => '超级管理员', 'parentid' => 0, 'status' => 1],
        ['id' => 2, 'name' => '只读管理员', 'parentid' => 1, 'status' => 1],
        ['id' => 3, 'name' => '下级角色A', 'parentid' => 2, 'status' => 1],
        ['id' => 4, 'name' => '单项写管理员', 'parentid' => 1, 'status' => 1],
        ['id' => 5, 'name' => '下级角色B', 'parentid' => 4, 'status' => 1],
        ['id' => 6, 'name' => '通配角色', 'parentid' => 1, 'status' => 1],
        ['id' => 7, 'name' => '下级角色C', 'parentid' => 6, 'status' => 1],
    ]);

    Db::execute('CREATE TABLE user (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username VARCHAR(64) NOT NULL,
        nickname VARCHAR(64) NOT NULL DEFAULT "",
        password VARCHAR(64) NOT NULL DEFAULT "",
        verify VARCHAR(32) NOT NULL DEFAULT "",
        email VARCHAR(128) NOT NULL DEFAULT "",
        avatar VARCHAR(255) NOT NULL DEFAULT "",
        phone VARCHAR(32) NOT NULL DEFAULT "",
        role_id INTEGER NOT NULL,
        info VARCHAR(255) NOT NULL DEFAULT "",
        status INTEGER NOT NULL DEFAULT 1,
        remark VARCHAR(255) NOT NULL DEFAULT "",
        last_login_ip VARCHAR(64) NOT NULL DEFAULT "",
        last_login_time INTEGER NOT NULL DEFAULT 0,
        create_time INTEGER NOT NULL DEFAULT 0,
        update_time INTEGER NOT NULL DEFAULT 0
    )');
    Db::name('user')->insertAll([
        ['id' => 1, 'username' => 'admin', 'nickname' => '超管', 'email' => 'admin@t.com', 'role_id' => 1, 'status' => 1],
        ['id' => 2, 'username' => 'ro_mgr', 'nickname' => '只读', 'email' => 'ro@t.com', 'role_id' => 2, 'status' => 1],
        ['id' => 3, 'username' => 'sub_a', 'nickname' => '下级A', 'email' => 'a@t.com', 'role_id' => 3, 'status' => 1],
        ['id' => 4, 'username' => 'wr_mgr', 'nickname' => '单项写', 'email' => 'wr@t.com', 'role_id' => 4, 'status' => 1],
        ['id' => 5, 'username' => 'sub_b', 'nickname' => '下级B', 'email' => 'b@t.com', 'role_id' => 5, 'status' => 1],
        ['id' => 6, 'username' => 'wc_mgr', 'nickname' => '通配', 'email' => 'wc@t.com', 'role_id' => 6, 'status' => 1],
        ['id' => 7, 'username' => 'sub_c', 'nickname' => '下级C', 'email' => 'c@t.com', 'role_id' => 7, 'status' => 1],
        ['id' => 8, 'username' => 'dis_mgr', 'nickname' => '禁用', 'email' => 'dis@t.com', 'role_id' => 6, 'status' => 0],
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
        ['id' => 1, 'name' => '管理员管理', 'parentid' => 0, 'app' => 'admin', 'controller' => 'AdminManager', 'action' => 'index', 'parameter' => '', 'type' => 0, 'status' => 1, 'remark' => '', 'listorder' => 0, 'icon' => ''],
        ['id' => 2, 'name' => '管理员列表', 'parentid' => 1, 'app' => 'admin', 'controller' => 'AdminManager', 'action' => 'index', 'parameter' => '', 'type' => 1, 'status' => 1, 'remark' => '', 'listorder' => 0, 'icon' => ''],
        ['id' => 3, 'name' => '添加管理员', 'parentid' => 1, 'app' => 'admin', 'controller' => 'AdminManager', 'action' => 'managerAdd', 'parameter' => '', 'type' => 1, 'status' => 1, 'remark' => '', 'listorder' => 0, 'icon' => ''],
        ['id' => 4, 'name' => '编辑管理员', 'parentid' => 1, 'app' => 'admin', 'controller' => 'AdminManager', 'action' => 'managerEdit', 'parameter' => '', 'type' => 1, 'status' => 0, 'remark' => '', 'listorder' => 0, 'icon' => ''],
        ['id' => 5, 'name' => '清除缓存', 'parentid' => 0, 'app' => 'admin', 'controller' => 'Cache', 'action' => 'cache', 'parameter' => '', 'type' => 1, 'status' => 0, 'remark' => '', 'listorder' => 0, 'icon' => ''],
        ['id' => 10, 'name' => '模块', 'parentid' => 0, 'app' => 'admin', 'controller' => 'Module', 'action' => 'index', 'parameter' => '', 'type' => 0, 'status' => 1, 'remark' => '', 'listorder' => 0, 'icon' => ''],
        ['id' => 6, 'name' => '本地模块', 'parentid' => 10, 'app' => 'admin', 'controller' => 'Module', 'action' => 'index', 'parameter' => '', 'type' => 1, 'status' => 1, 'remark' => '', 'listorder' => 0, 'icon' => ''],
        ['id' => 7, 'name' => '手工目录占位', 'parentid' => 1, 'app' => 'admin', 'controller' => 'AdminManager', 'action' => 'createManager', 'parameter' => '', 'type' => 0, 'status' => 0, 'remark' => 'dir_placeholder', 'listorder' => 0, 'icon' => ''],
        ['id' => 8, 'name' => '手工预置清理节点', 'parentid' => 0, 'app' => 'admin', 'controller' => 'Cache', 'action' => 'clear', 'parameter' => '', 'type' => 1, 'status' => 0, 'remark' => 'custom_cache_clear', 'listorder' => 0, 'icon' => ''],
        ['id' => 9, 'name' => '同标记无关菜单', 'parentid' => 0, 'app' => 'admin', 'controller' => 'Keep', 'action' => 'me', 'parameter' => '', 'type' => 1, 'status' => 0, 'remark' => SplitAdminManagerCacheAndModulePermissions::MIGRATION_REMARK_TAG, 'listorder' => 0, 'icon' => ''],
    ]);

    Db::execute('CREATE TABLE access (
        role_id INTEGER NOT NULL,
        app VARCHAR(64) NOT NULL,
        controller VARCHAR(64) NOT NULL,
        action VARCHAR(64) NOT NULL,
        status INTEGER NOT NULL DEFAULT 1
    )');
    Db::name('access')->insertAll([
        // 角色2：只读页面角色（含目录授权与 managerEdit -> 迁移自动补齐 managerDetail；含 Cache/cache & Module/index -> 不自动授写权限）
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'AdminManager1', 'action' => 'index1', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'AdminManager', 'action' => 'index', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'AdminManager', 'action' => 'managerAdd', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'AdminManager', 'action' => 'managerEdit', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'Cache', 'action' => 'cache', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'Module10', 'action' => 'index10', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'Module', 'action' => 'index', 'status' => 1],
        // 角色4：单项写角色（拥有 updateManager & Cache/clear，不含 createManager）
        ['role_id' => 4, 'app' => 'admin', 'controller' => 'AdminManager', 'action' => 'index', 'status' => 1],
        ['role_id' => 4, 'app' => 'admin', 'controller' => 'AdminManager', 'action' => 'managerEdit', 'status' => 1],
        ['role_id' => 4, 'app' => 'admin', 'controller' => 'AdminManager', 'action' => 'updateManager', 'status' => 1],
        ['role_id' => 4, 'app' => 'admin', 'controller' => 'Cache', 'action' => 'cache', 'status' => 1],
        ['role_id' => 4, 'app' => 'admin', 'controller' => 'Cache', 'action' => 'clear', 'status' => 1],
        // 角色6：通配授权
        ['role_id' => 6, 'app' => 'admin', 'controller' => 'AdminManager', 'action' => '%', 'status' => 1],
        ['role_id' => 6, 'app' => 'admin', 'controller' => 'Cache', 'action' => '%', 'status' => 1],
        ['role_id' => 6, 'app' => 'admin', 'controller' => 'Module', 'action' => '%', 'status' => 1],
        ['role_id' => 6, 'app' => 'admin', 'controller' => 'Role', 'action' => '%', 'status' => 1],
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
        ['id' => 1, 'title' => '系统消息', 'content' => 'c1', 'receiver' => '1', 'type' => 'system', 'read_status' => 0, 'create_time' => time()],
        ['id' => 2, 'title' => '普通消息', 'content' => 'c2', 'receiver' => '1', 'type' => 'notice', 'read_status' => 0, 'create_time' => time()],
    ]);

    // ==================== 1. 全量静态盘点：所有 admin 控制器均无 _action 写操作分发 ====================
    $controllerFiles = glob(dirname(__DIR__) . '/app/admin/controller/*.php') ?: [];
    assertAuditTrue(count($controllerFiles) >= 14, '应扫描到全部 admin 控制器');
    $allowedReadOnlyActionMatches = [
        'Config.php' => ['getDetail'],
        'Logs.php'   => ['getList'],
        'Main.php'   => ['getMainInfo'],
        'Menu.php'   => ['getDetail'],
        'Module.php' => ['getModuleList', 'getDetail'],
        'Role.php'   => ['getList'],
    ];
    foreach ($controllerFiles as $file) {
        $base = basename($file);
        $src = file_get_contents($file);
        assertAuditTrue(is_string($src), "无法读取 {$base}");
        if (preg_match_all('/_action[^;\n]*[\'\"]([a-zA-Z0-9_]+)[\'\"]/', $src, $matches)) {
            $foundActions = array_values(array_unique(array_diff($matches[1], ['_action', 'trim'])));
            $allowed = $allowedReadOnlyActionMatches[$base] ?? [];
            $unexpected = array_diff($foundActions, $allowed);
            assertAuditSame([], array_values($unexpected), "{$base} 不应存在未批准的 _action 分发分支");
        }
    }

    // 检查 AdminManager::$noNeedPermission 不再包含无效的 editMyBasicsInfo
    $mgrNoNeed = (new AdminManager($app))->noNeedPermission;
    assertAuditTrue(!in_array('editMyBasicsInfo', $mgrNoNeed, true), 'AdminManager::$noNeedPermission 不应残留无效的 editMyBasicsInfo');

    // ==================== 2. install/Menu.php 与迁移 up() 幂等验证 ====================
    $installMenu = require dirname(__DIR__) . '/app/admin/install/Menu.php';
    $flatRoutes = [];
    $collect = function (array $nodes) use (&$collect, &$flatRoutes): void {
        foreach ($nodes as $n) {
            if (!empty($n['route'])) {
                $flatRoutes[$n['route']] = $n;
            }
            if (!empty($n['child']) && is_array($n['child'])) {
                $collect($n['child']);
            }
        }
    };
    $collect($installMenu);
    foreach ([
        'admin/AdminManager/createManager',
        'admin/AdminManager/managerDetail',
        'admin/AdminManager/updateManager',
        'admin/Cache/clear',
        'admin/Module/install',
        'admin/Module/doInstallModule',
        'admin/Module/doUninstallModule',
    ] as $route) {
        assertAuditTrue(isset($flatRoutes[$route]), "install/Menu.php 应注册 {$route}");
        assertAuditSame(1, (int) $flatRoutes[$route]['type'], "{$route} type 应为 1");
        assertAuditSame(0, (int) $flatRoutes[$route]['status'], "{$route} status 应为 0");
    }

    $rbacService = new RbacService();
    assertAuditSame(false, $rbacService->enableRoleAccess(2, 'admin', 'AdminManager', 'managerDetail')['status'], '迁移前角色2不应有 managerDetail');

    $migration = new class('test', 20261213003000) extends SplitAdminManagerCacheAndModulePermissions {
        public function hasTable(string $tableName): bool
        {
            return in_array($tableName, ['menu', 'access'], true);
        }
    };
    $migration->up();
    $migration->up(); // 幂等重复

    // 同路由已有 type=0 目录占位节点时，仍创建 type=1 权限节点且保留目录节点
    assertAuditSame(1, Db::name('menu')->where(['controller' => 'AdminManager', 'action' => 'createManager', 'type' => 1])->count(), '应创建 type=1 的 createManager');
    assertAuditSame(1, Db::name('menu')->where(['controller' => 'AdminManager', 'action' => 'createManager', 'type' => 0, 'remark' => 'dir_placeholder'])->count(), '应保留 type=0 占位节点');
    assertAuditSame(1, Db::name('menu')->where(['controller' => 'Cache', 'action' => 'clear', 'type' => 1, 'remark' => 'custom_cache_clear'])->count(), '应保留手工预置 Cache/clear');
    assertAuditSame(true, $rbacService->enableRoleAccess(2, 'admin', 'AdminManager', 'managerDetail')['status'], '迁移后角色2应获得 managerDetail');
    assertAuditSame(1, Db::name('access')->where(['role_id' => 2, 'controller' => 'AdminManager', 'action' => 'managerDetail'])->count(), 'managerDetail 授权记录应恰好为 1 条');
    foreach ([
        ['AdminManager', 'createManager'],
        ['AdminManager', 'updateManager'],
        ['Cache', 'clear'],
        ['Module', 'install'],
        ['Module', 'doInstallModule'],
        ['Module', 'doUninstallModule'],
    ] as [$c, $a]) {
        assertAuditSame(false, $rbacService->enableRoleAccess(2, 'admin', $c, $a)['status'], "迁移不应自动授普通角色写权限 {$c}/{$a}");
    }

    // ==================== 3. 只读角色（角色2）端到端测试 ====================
    setAuditUser(['id' => 2, 'username' => 'ro_mgr', 'role_id' => 2, 'status' => 1]);

    // 页面可访问，写按钮隐藏，详情接口可用
    $mgrEditHtml = dispatchAuditRequest($app, 'AdminManager', 'managerEdit', 'GET', ['id' => 3], [], false)->getContent();
    assertAuditTrue(strpos($mgrEditHtml, '/admin/AdminManager/managerDetail') !== false, 'managerEdit 页面应指向 managerDetail');
    assertAuditTrue(strpos($mgrEditHtml, '@click="onSubmit"') === false, '只读角色打开 managerEdit 不应渲染保存按钮');

    $cacheHtml = (string) dispatchAuditRequest($app, 'Cache', 'cache', 'GET', [], [], false, [], $isolatedCacheTargetDir);
    assertAuditTrue(strpos($cacheHtml, '/admin/Cache/clear') !== false, 'cache 页面应指向 Cache/clear');
    assertAuditTrue(strpos($cacheHtml, '@click="submit(') === false, '只读角色打开 cache 页面不应渲染立即清理按钮');

    $modHtml = dispatchAuditRequest($app, 'Module', 'index', 'GET', [], [], false)->getContent();
    assertAuditTrue(strpos($modHtml, '@click="toInstall(') === false, '无 Module/install 权限时模块列表不应渲染安装/卸载按钮');

    $detailOk = dispatchAuditRequest($app, 'AdminManager', 'managerDetail', 'GET', ['id' => 3])->getData();
    assertAuditSame(true, $detailOk['status'], '只读角色应能查看下级管理员 3 详情');

    // 所有写接口均 403 且数据/缓存文件保持原值
    foreach ([
        ['AdminManager', 'createManager', ['username' => 'x', 'nickname' => 'x', 'email' => 'x@t.com', 'role_id' => 3, 'password' => '123456', 'pwdconfirm' => '123456']],
        ['AdminManager', 'updateManager', ['id' => 3, 'username' => 'sub_a', 'nickname' => '篡改', 'email' => 'a@t.com', 'role_id' => 3]],
        ['Cache', 'clear', ['type' => 'site']],
        ['Module', 'doInstallModule', ['module' => 'demo']],
        ['Module', 'doUninstallModule', ['module' => 'demo']],
    ] as [$c, $a, $post]) {
        $d = dispatchAuditRequest($app, $c, $a, 'POST', [], $post, true, [], $isolatedCacheTargetDir)->getData();
        assertAuditSame(false, $d['status'] ?? null, "只读角色调用 {$c}/{$a} 应返回 status=false");
        assertAuditSame(403, $d['code'] ?? null, "只读角色调用 {$c}/{$a} 应返回 code=403");
    }
    assertAuditSame('下级A', Db::name('user')->where('id', 3)->value('nickname'), '被拒后管理员3昵称不得改变');
    assertAuditTrue(is_file($isolatedCacheTargetDir . 'cache/demo.txt'), '被拒后缓存文件不得被删除');

    // ==================== 4. 单项写角色（角色4）与编辑详情防覆盖守卫 ====================
    setAuditUser(['id' => 4, 'username' => 'wr_mgr', 'role_id' => 4, 'status' => 1]);

    // 有 managerDetail + updateManager 时渲染受 detailLoaded 保护的保存按钮
    $wrEditHtml = dispatchAuditRequest($app, 'AdminManager', 'managerEdit', 'GET', ['id' => 5], [], false)->getContent();
    assertAuditTrue(strpos($wrEditHtml, ':disabled="!detailLoaded" @click="onSubmit"') !== false, '具备 managerDetail+updateManager 应渲染受保护的保存按钮');
    assertAuditTrue(strpos($wrEditHtml, 'detailLoaded: false') !== false, '编辑态 detailLoaded 初始应为 false');

    // 移除 managerDetail 后，列表修改入口和编辑保存按钮均隐藏
    Db::name('access')->where(['role_id' => 4, 'controller' => 'AdminManager', 'action' => 'managerDetail'])->delete();
    Cache::tag(RbacService::CacheTagName)->clear();
    $wrIndexNoDetail = dispatchAuditRequest($app, 'AdminManager', 'index', 'GET', [], [], false)->getContent();
    assertAuditTrue(strpos($wrIndexNoDetail, '@click="editItem(scope.row.id)"') === false, '缺少 managerDetail 时列表页不应渲染修改按钮');
    $wrEditNoDetail = dispatchAuditRequest($app, 'AdminManager', 'managerEdit', 'GET', ['id' => 5], [], false)->getContent();
    assertAuditTrue(strpos($wrEditNoDetail, '@click="onSubmit"') === false, '缺少 managerDetail 时编辑页不应渲染保存按钮');
    Db::name('access')->insert(['role_id' => 4, 'app' => 'admin', 'controller' => 'AdminManager', 'action' => 'managerDetail', 'status' => 1]);
    Cache::tag(RbacService::CacheTagName)->clear();

    // updateManager 缺 ID 必须拒绝，不得新建
    $userCountBefore = Db::name('user')->count();
    $emptyEdit = dispatchAuditRequest($app, 'AdminManager', 'updateManager', 'POST', [], [
        'id' => '', 'username' => 'hack', 'nickname' => 'hack', 'email' => 'h@t.com', 'role_id' => 5,
    ])->getData();
    assertAuditSame(false, $emptyEdit['status'], 'updateManager 缺 id 应拒绝');
    assertAuditSame($userCountBefore, Db::name('user')->count(), 'updateManager 缺 id 不得新增用户');

    // 正常 updateManager & Cache/clear 成功且记录操作日志
    $beforeLogs = Db::name('operation_log')->count();
    $okUpdate = dispatchAuditRequest($app, 'AdminManager', 'updateManager', 'POST', [], [
        'id' => 5, 'username' => 'sub_b', 'nickname' => '下级B-更新', 'email' => 'b@t.com', 'role_id' => 5, 'status' => 1,
    ])->getData();
    assertAuditSame(true, $okUpdate['status'], '具备 updateManager 应能更新下级管理员 5');
    assertAuditSame('下级B-更新', Db::name('user')->where('id', 5)->value('nickname'), '数据库应更新管理员 5 昵称');

    $wrCacheHtml = (string) dispatchAuditRequest($app, 'Cache', 'cache', 'GET', [], [], false, [], $isolatedCacheTargetDir);
    assertAuditTrue(strpos($wrCacheHtml, '@click="submit(\'site\'') !== false, '具备 Cache/clear 时应渲染立即清理按钮');
    $okClear = dispatchAuditRequest($app, 'Cache', 'clear', 'POST', [], ['type' => 'site'], true, [], $isolatedCacheTargetDir)->getData();
    assertAuditSame(true, $okClear['status'], '具备 Cache/clear 应能清理站点缓存');
    assertAuditTrue(!is_file($isolatedCacheTargetDir . 'cache/demo.txt'), 'POST Cache/clear 应删除临时缓存文件');
    assertAuditTrue(Db::name('operation_log')->count() > $beforeLogs, '写操作应记录操作日志');

    // ==================== 5. 通配角色（角色6）createManager 强制忽略 id 与实时角色校验 ====================
    setAuditUser(['id' => 6, 'username' => 'wc_mgr', 'role_id' => 6, 'status' => 1]);
    $createWithId = dispatchAuditRequest($app, 'AdminManager', 'createManager', 'POST', [], [
        'id' => '7', 'username' => 'brand_new_u', 'nickname' => '新员工', 'email' => 'new@t.com',
        'role_id' => 7, 'password' => 'Pass1234', 'pwdconfirm' => 'Pass1234', 'status' => 1,
    ])->getData();
    assertAuditSame(true, $createWithId['status'], '通配角色应能通过 createManager 新增下级管理员');
    assertAuditSame('下级C', Db::name('user')->where('id', 7)->value('nickname'), 'createManager 携带 id=7 不得修改既有管理员 7');
    assertAuditTrue(!empty(Db::name('user')->where('username', 'brand_new_u')->find()), 'createManager 应新增 brand_new_u');

    // 实时角色校验：降权后持旧超管 Session 调用 getManagerList & AdminApi::getPermissionInfo 不得越权
    Db::name('user')->where('id', 6)->update(['role_id' => 2]);
    setAuditUser(['id' => 6, 'username' => 'wc_mgr', 'role_id' => 1, 'status' => 1]);
    $rtMgrList = dispatchAuditRequest($app, 'AdminManager', 'getManagerList', 'GET')->getData();
    $rtMgrRows = is_object($rtMgrList['data']) ? $rtMgrList['data']->toArray() : $rtMgrList['data'];
    assertAuditSame([3], array_map('intval', array_column($rtMgrRows, 'id')), '降权后 getManagerList 仅应返回角色2下级管理员 3');
    $rtPerm = dispatchAuditRequest($app, 'AdminApi', 'getPermissionInfo', 'GET')->getData();
    assertAuditSame(true, $rtPerm['status'], 'AdminApi::getPermissionInfo 应正常返回');
    assertAuditTrue(
        !in_array('%', array_column($rtPerm['data']['roleAccessList'], 'app'), true),
        '降权后 AdminApi::getPermissionInfo 不得凭旧 Session 返回超管通配权限'
    );
    Db::name('user')->where('id', 6)->update(['role_id' => 6]);

    // ==================== 6. 全量其余控制器方法严格校验 + Role/AdminMessage R2 P2 边界加固 ====================
    setAuditUser(['id' => 1, 'username' => 'admin', 'role_id' => 1, 'status' => 1]);

    // 6.1 其余控制器 GET/POST 严格限制与方法伪造拦截
    foreach ([
        ['AdminManager', 'index', 'POST', [], []],
        ['AdminManager', 'managerAdd', 'POST', [], ['username' => 'old']],
        ['AdminManager', 'managerEdit', 'POST', [], ['id' => 3]],
        ['AdminManager', 'managerDetail', 'POST', [], ['id' => 3]],
        ['AdminManager', 'getManagerList', 'POST', [], []],
        ['AdminManager', 'createManager', 'GET', ['username' => 'get'], []],
        ['AdminManager', 'updateManager', 'GET', ['id' => 3], []],
        ['AdminManager', 'managerDelete', 'GET', ['id' => 3], []],
        ['Cache', 'cache', 'POST', [], ['type' => 'site']],
        ['Cache', 'cache', 'GET', ['type' => ''], []],
        ['Cache', 'cache', 'GET', ['type' => '   '], []],
        ['Cache', 'clear', 'GET', ['type' => 'site'], []],
        ['Module', 'index', 'POST', [], []],
        ['Module', 'install', 'POST', [], ['module' => 'demo']],
        ['Module', 'doInstallModule', 'GET', ['module' => 'demo'], []],
        ['Module', 'doUninstallModule', 'GET', ['module' => 'demo'], []],
        ['Main', 'index', 'POST', [], []],
        ['AdminApi', 'getPermissionInfo', 'POST', [], []],
        ['AdminApi', 'getAdminUserInfo', 'POST', [], []],
        ['Dashboard', 'index', 'POST', [], []],
        ['Iconfont', 'index', 'POST', [], []],
        ['Login', 'index', 'POST', [], []],
        ['Login', 'doLogin', 'GET', [], []],
        ['Login', 'doLogout', 'GET', [], []],
    ] as [$c, $a, $m, $g, $p]) {
        $resp = dispatchAuditRequest($app, $c, $a, $m, $g, $p, true, [], $isolatedCacheTargetDir);
        assertAuditSame(405, $resp->getCode(), "{$m} {$c}/{$a} 应返回 405");
    }

    // 6.1b 权限树平级结构与“打开授权页 → 不修改 → 保存”往返回归测试（P1-1）
    // 验证 Cache/clear 与 Cache/cache 平级（parentid=0），Module 新增节点与 Module/index 平级（parentid=10）
    assertAuditSame(0, (int) Db::name('menu')->where(['controller' => 'Cache', 'action' => 'clear', 'type' => 1])->value('parentid'), 'Cache/clear 必须与 Cache/cache 平级(parentid=0)');
    foreach (['install', 'doInstallModule', 'doUninstallModule'] as $modAct) {
        assertAuditSame(10, (int) Db::name('menu')->where(['controller' => 'Module', 'action' => $modAct, 'type' => 1])->value('parentid'), "Module/{$modAct} 必须与 Module/index 平级挂在模块目录(id=10)下");
    }
    $authListRes = dispatchAuditRequest($app, 'Role', 'getAuthorizeList', 'GET', ['id' => 2])->getData();
    assertAuditSame(true, $authListRes['status'], '超管读取角色2授权树应成功');
    $selectedIds = array_map('intval', $authListRes['data']['select_menu_id']);
    // 校验所有被默认选中的节点在树中均为叶子节点（children 为空），确保 el-tree 级联绝不会误勾选新增写节点
    $nodeMap = [];
    $indexTree = function (array $nodes) use (&$indexTree, &$nodeMap): void {
        foreach ($nodes as $n) {
            $nodeMap[(int) $n['id']] = $n;
            if (!empty($n['children'])) {
                $indexTree($n['children']);
            }
        }
    };
    $indexTree($authListRes['data']['list']);
    foreach ($selectedIds as $selId) {
        assertAuditSame([], $nodeMap[$selId]['children'] ?? [], "默认勾选节点 id={$selId} 必须为叶子节点，防止 el-tree 级联误授子写权限");
    }
    // 模拟 el-tree 收集选中叶子 + 半选目录 [1, 10] 原样提交保存
    $roundTripKeys = array_merge($selectedIds, [1, 10]);
    $roundTripResp = dispatchAuditRequest($app, 'Role', 'saveAuthorize', 'POST', [], [
        'roleid' => 2,
        'menuid' => implode(',', $roundTripKeys),
    ])->getData();
    assertAuditSame(true, $roundTripResp['status'], '只读角色授权页不修改原样保存应成功');
    foreach ([
        ['Cache', 'clear'],
        ['Module', 'install'],
        ['Module', 'doInstallModule'],
        ['Module', 'doUninstallModule'],
        ['AdminManager', 'createManager'],
        ['AdminManager', 'updateManager'],
    ] as [$c, $a]) {
        assertAuditSame(false, $rbacService->enableRoleAccess(2, 'admin', $c, $a)['status'], "授权页往返保存后，只读角色2绝不得被误授 {$c}/{$a}");
    }

    // 6.1c 验证 P2-3 / P2-5 / P3-1：changePassword 拒绝空/缺失/数组新密码；createManager 拒绝 "0" 密码；managerEdit 拒绝非法/数组 ID
    foreach ([
        ['password' => 'oldpass', 'new_password' => '', 'new_pwdconfirm' => ''],
        ['password' => 'oldpass'],
        ['password' => 'oldpass', 'new_password' => ['x'], 'new_pwdconfirm' => ['x']],
        ['password' => 'oldpass', 'new_password' => '0', 'new_pwdconfirm' => '0'],
        ['password' => 'oldpass', 'new_password' => 'NewPass1', 'new_pwdconfirm' => 'NewPass2'],
    ] as $badPwdPost) {
        $pwdRes = dispatchAuditRequest($app, 'AdminManager', 'changePassword', 'POST', [], $badPwdPost)->getData();
        assertAuditSame(false, $pwdRes['status'], 'changePassword 应拒绝非法新密码: ' . var_export($badPwdPost, true));
    }
    $zeroPwdCreate = dispatchAuditRequest($app, 'AdminManager', 'createManager', 'POST', [], [
        'username' => 'zero_pwd_u', 'nickname' => '零密码', 'email' => 'zero@t.com',
        'role_id' => 3, 'password' => '0', 'pwdconfirm' => '0', 'status' => 1,
    ])->getData();
    assertAuditSame(false, $zeroPwdCreate['status'], 'createManager 应与服务层一致拒绝 "0" 密码');
    assertAuditTrue(empty(Db::name('user')->where('username', 'zero_pwd_u')->find()), 'createManager 拒绝 "0" 密码后不得写入用户');

    foreach ([['id' => ['1']], ['id' => '0'], ['id' => 'abc'], []] as $badEditGet) {
        $badEditRes = dispatchAuditRequest($app, 'AdminManager', 'managerEdit', 'GET', $badEditGet)->getData();
        assertAuditSame(false, $badEditRes['status'], 'managerEdit 收到非法 ID 时应返回业务错误而非新增页');
    }

    // POST _method=GET 与 Header Override 拦截
    assertAuditSame(405, dispatchAuditRequest($app, 'Cache', 'clear', 'POST', [], ['_method' => 'GET', 'type' => 'site'], true, [], $isolatedCacheTargetDir)->getCode(), 'Cache/clear POST _method=GET 应返回 405');
    assertAuditSame(405, dispatchAuditRequest($app, 'Login', 'doLogout', 'POST', [], ['_method' => 'GET'])->getCode(), 'Login/doLogout POST _method=GET 应返回 405');
    assertAuditSame(405, dispatchAuditRequest($app, 'AdminManager', 'myBasicsInfo', 'POST', [], ['_method' => 'PUT', 'nickname' => 'x'])->getCode(), 'myBasicsInfo POST _method=PUT 应返回 405');
    assertAuditSame(405, dispatchAuditRequest($app, 'AdminManager', 'changePassword', 'GET', [], [], true, ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'DELETE'])->getCode(), 'changePassword Header Override=DELETE 应返回 405');

    // 6.2 Role::saveAuthorize 拒绝浮点/关联数组/中间双逗号，保留原有授权
    Db::name('access')->insert(['role_id' => 3, 'app' => 'admin', 'controller' => 'Module', 'action' => 'index', 'status' => 1]);
    $beforeRole3Access = Db::name('access')->where('role_id', 3)->order('controller,action')->select()->toArray();
    foreach ([[2.0], ['k' => 2], '2,,2'] as $badMenuId) {
        $badResp = dispatchAuditRequest($app, 'Role', 'saveAuthorize', 'POST', [], ['roleid' => 3, 'menuid' => $badMenuId])->getData();
        assertAuditSame(false, $badResp['status'], 'saveAuthorize 应拒绝非法 menuid=' . var_export($badMenuId, true));
        assertAuditSame($beforeRole3Access, Db::name('access')->where('role_id', 3)->order('controller,action')->select()->toArray(), 'saveAuthorize 拒绝后不得篡改原有授权');
    }

    // 6.3 AdminMessage::readMsgAll 拒绝数组/显式 null type，并支持 type='0' 精确筛选
    Db::name('admin_message')->insert(['id' => 3, 'title' => '零类型消息', 'content' => 'c3', 'receiver' => '1', 'type' => '0', 'read_status' => 0, 'create_time' => time()]);
    foreach ([['type' => ['system']], ['type' => null]] as $badReadPost) {
        $badReadAll = dispatchAuditRequest($app, 'AdminMessage', 'readMsgAll', 'POST', [], $badReadPost)->getData();
        assertAuditSame(false, $badReadAll['status'], 'readMsgAll 传入非法 type 应拒绝: ' . var_export($badReadPost, true));
    }
    assertAuditSame(0, (int) Db::name('admin_message')->where('id', 1)->value('read_status'), '拒绝后消息 1 不应被标已读');
    assertAuditSame(0, (int) Db::name('admin_message')->where('id', 2)->value('read_status'), '拒绝后消息 2 不应被标已读');
    assertAuditSame(0, (int) Db::name('admin_message')->where('id', 3)->value('read_status'), '拒绝后消息 3 不应被标已读');

    $zeroTypeRes = dispatchAuditRequest($app, 'AdminMessage', 'readMsgAll', 'POST', [], ['type' => '0'])->getData();
    assertAuditSame(true, $zeroTypeRes['status'], 'readMsgAll 传入 type="0" 应成功');
    assertAuditSame(1, (int) Db::name('admin_message')->where('id', 3)->value('read_status'), 'type="0" 应仅标记 type="0" 消息 3 为已读');
    assertAuditSame(0, (int) Db::name('admin_message')->where('id', 1)->value('read_status'), 'type="0" 不得扩大标记 system 消息 1');
    assertAuditSame(0, (int) Db::name('admin_message')->where('id', 2)->value('read_status'), 'type="0" 不得扩大标记 notice 消息 2');

    // ==================== 7. 匿名与禁用账号边界 + 迁移 down() 安全回滚 ====================
    setAuditUser(null);
    $anon = dispatchAuditRequest($app, 'Cache', 'clear', 'POST', [], ['type' => 'site'], true, [], $isolatedCacheTargetDir)->getData();
    assertAuditSame(401, $anon['code'] ?? null, '匿名访问 Cache/clear 应返回 401');

    setAuditUser(['id' => 8, 'username' => 'dis_mgr', 'role_id' => 6, 'status' => 1]);
    $dis = dispatchAuditRequest($app, 'AdminManager', 'getManagerList', 'GET')->getData();
    assertAuditSame(403, $dis['code'] ?? null, '禁用账号访问 getManagerList 应返回 403');

    $accessBeforeDown = Db::name('access')->order('role_id,controller,action')->select()->toArray();
    $migration->down();
    assertAuditSame(0, Db::name('menu')->where(['controller' => 'AdminManager', 'action' => 'createManager', 'type' => 1])->count(), 'down() 应删除迁移新建的 createManager');
    assertAuditSame(0, Db::name('menu')->where(['controller' => 'Module', 'action' => 'doInstallModule', 'type' => 1])->count(), 'down() 应删除迁移新建的 doInstallModule');
    assertAuditSame(1, Db::name('menu')->where(['controller' => 'AdminManager', 'action' => 'createManager', 'type' => 0, 'remark' => 'dir_placeholder'])->count(), 'down() 应保留 type=0 目录节点');
    assertAuditSame(1, Db::name('menu')->where(['controller' => 'Cache', 'action' => 'clear', 'remark' => 'custom_cache_clear'])->count(), 'down() 应保留手工预置 Cache/clear');
    assertAuditSame(1, Db::name('menu')->where(['controller' => 'Keep', 'action' => 'me'])->count(), 'down() 白名单应保留同标记无关菜单');
    assertAuditSame($accessBeforeDown, Db::name('access')->order('role_id,controller,action')->select()->toArray(), 'down() 应完整保留授权记录');
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    setAuditUser(null);
    restore_error_handler();
    removeAuditDir($tempRuntimeDir);
    removeAuditDir($isolatedCacheTargetDir);
}

if ($exitCode !== 0) {
    exit($exitCode);
}

echo "admin_remaining_controllers_rbac_audit_test passed\n";
