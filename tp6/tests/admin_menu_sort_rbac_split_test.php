<?php

use think\App;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;
use think\facade\Session;
use think\Request;
use think\Response;

use app\admin\controller\Menu;
use app\admin\middleware\AdminAuth;
use app\admin\middleware\OperationLog;
use app\admin\model\AdminUserModel;
use app\admin\service\AdminConfigService;
use app\admin\service\AdminUserService;
use app\admin\service\MenuService;
use app\admin\service\RbacService;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';
require_once dirname(__DIR__) . '/database/migrations/20261213000000_split_admin_menu_sort_permissions.php';

$tempRuntimeDir = sys_get_temp_dir() . '/ztbcms_menu_sort_rt_' . uniqid('', true) . DIRECTORY_SEPARATOR;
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

function assertMenuSplitTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

function assertMenuSplitSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            '断言失败: ' . $message . ' | 预期: ' . var_export($expected, true) . ' | 实际: ' . var_export($actual, true)
        );
    }
}

function cleanupMenuSplitDir(string $dir): void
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
            cleanupMenuSplitDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

function resetMenuSplitAuthState(): void
{
    $ref = new ReflectionClass(AdminUserService::class);
    $prop = $ref->getProperty('userInfo');
    $prop->setAccessible(true);
    $prop->setValue(null, []);
    Session::clear();
}

function resetTreeHelperCache(): void
{
    $ref = new ReflectionClass(\app\common\libs\helper\TreeHelper::class);
    if ($ref->hasProperty('treeList')) {
        $prop = $ref->getProperty('treeList');
        $prop->setAccessible(true);
        $prop->setValue(null, []);
    }
}

function dispatchMenuAction(
    App $app,
    string $method,
    string $action,
    array $get = [],
    array $post = [],
    bool $isAjax = true,
    ?int $loginUserId = null,
    array $extraServer = []
): Response {
    resetMenuSplitAuthState();
    resetTreeHelperCache();
    if ($loginUserId !== null) {
        Session::set(AdminUserService::KEY_USER_ID, $loginUserId);
    }

    $baseUrl = '/admin/Menu/' . $action;
    $server = array_merge([
        'REQUEST_METHOD' => strtoupper($method),
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_HOST' => 'localhost',
        'REQUEST_URI' => $baseUrl,
    ], $extraServer);
    if ($isAjax) {
        $server['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    }

    $request = new Request();
    $request->withServer($server)
        ->withGet($get)
        ->withPost($post);
    $request->setController('Menu');
    $request->setAction($action);
    $request->setBaseUrl($baseUrl);
    $request->noNeedLogin = [];
    $request->noNeedPermission = [];
    $app->instance('request', $request);

    $ref = new ReflectionClass(Menu::class);
    /** @var Menu $controller */
    $controller = $ref->newInstanceWithoutConstructor();

    return (new AdminAuth())->handle($request, function () use ($controller, $action) {
        return $controller->{$action}();
    });
}

/**
 * 在内存 SQLite 上运行迁移类的适配器子类
 */
class TestableSplitAdminMenuSortPermissions extends SplitAdminMenuSortPermissions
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
    Config::set([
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
        value TEXT NOT NULL DEFAULT ""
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

    Db::name('config')->insert([
        'varname' => 'admin_operation_switch',
        'info' => '操作日志开关',
        'groupid' => 1,
        'value' => '1',
    ]);
    AdminConfigService::getInstance()->clearConfigCache();

    // 构造升级前存量数据
    Db::name('role')->insertAll([
        ['id' => 1, 'name' => '超级管理员', 'parentid' => 0, 'status' => 1],
        ['id' => 2, 'name' => '菜单只读角色', 'parentid' => 1, 'status' => 1],
        ['id' => 3, 'name' => '菜单排序授权角色', 'parentid' => 1, 'status' => 1],
        ['id' => 4, 'name' => '菜单通配授权角色', 'parentid' => 1, 'status' => 1],
        ['id' => 5, 'name' => '仅新增菜单角色', 'parentid' => 1, 'status' => 1],
        ['id' => 6, 'name' => '仅编辑菜单角色', 'parentid' => 1, 'status' => 1],
    ]);
    Db::name('user')->insertAll([
        ['id' => 1, 'username' => 'super', 'nickname' => '超管', 'role_id' => 1, 'status' => AdminUserModel::STATUS_ENABLE],
        ['id' => 2, 'username' => 'reader', 'nickname' => '只读', 'role_id' => 2, 'status' => AdminUserModel::STATUS_ENABLE],
        ['id' => 3, 'username' => 'sorter', 'nickname' => '排序员', 'role_id' => 3, 'status' => AdminUserModel::STATUS_ENABLE],
        ['id' => 4, 'username' => 'wildcard', 'nickname' => '通配员', 'role_id' => 4, 'status' => AdminUserModel::STATUS_ENABLE],
        ['id' => 5, 'username' => 'disabled', 'nickname' => '禁用员', 'role_id' => 3, 'status' => AdminUserModel::STATUS_DISABLE],
        ['id' => 6, 'username' => 'adder', 'nickname' => '新增员', 'role_id' => 5, 'status' => AdminUserModel::STATUS_ENABLE],
        ['id' => 7, 'username' => 'editor', 'nickname' => '编辑员', 'role_id' => 6, 'status' => AdminUserModel::STATUS_ENABLE],
    ]);
    Db::name('menu')->insertAll([
        ['id' => 10, 'name' => '设置', 'parentid' => 0, 'app' => 'admin', 'controller' => 'Setting', 'action' => 'index', 'type' => 0, 'status' => 1, 'listorder' => 1],
        ['id' => 11, 'name' => '菜单管理', 'parentid' => 10, 'app' => 'admin', 'controller' => 'Menu', 'action' => 'index', 'type' => 1, 'status' => 1, 'listorder' => 10],
        ['id' => 12, 'name' => '添加菜单', 'parentid' => 11, 'app' => 'admin', 'controller' => 'Menu', 'action' => 'menuAdd', 'type' => 1, 'status' => 0, 'listorder' => 20],
    ]);
    Db::name('access')->insertAll([
        // 角色 2：升级前拥有 admin/Menu/index
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'Menu', 'action' => 'index', 'status' => 1],
        // 角色 3：升级前拥有 admin/Menu/index（稍后由管理员显式授予 updateSort）
        ['role_id' => 3, 'app' => 'admin', 'controller' => 'Menu', 'action' => 'index', 'status' => 1],
        // 角色 4：拥有通配授权 admin/Menu/%
        ['role_id' => 4, 'app' => 'admin', 'controller' => 'Menu', 'action' => '%', 'status' => 1],
        // 角色 5：升级前仅拥有 admin/Menu/menuAdd
        ['role_id' => 5, 'app' => 'admin', 'controller' => 'Menu', 'action' => 'menuAdd', 'status' => 1],
        // 角色 6：升级前仅拥有 admin/Menu/menuEdit
        ['role_id' => 6, 'app' => 'admin', 'controller' => 'Menu', 'action' => 'menuEdit', 'status' => 1],
    ]);

    // ==================== 1. 验证新安装菜单定义包含 menuList 与 updateSort ====================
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
    assertMenuSplitTrue(isset($foundRoutes['admin/Menu/menuList']), 'install/Menu.php 应注册 admin/Menu/menuList');
    assertMenuSplitSame(1, $foundRoutes['admin/Menu/menuList']['type'] ?? null, 'admin/Menu/menuList 应需鉴权 type=1');
    assertMenuSplitSame(0, $foundRoutes['admin/Menu/menuList']['status'] ?? null, 'admin/Menu/menuList 应隐藏展示 status=0');
    assertMenuSplitTrue(isset($foundRoutes['admin/Menu/updateSort']), 'install/Menu.php 应注册 admin/Menu/updateSort');
    assertMenuSplitSame(1, $foundRoutes['admin/Menu/updateSort']['type'] ?? null, 'admin/Menu/updateSort 应需鉴权 type=1');
    assertMenuSplitSame(0, $foundRoutes['admin/Menu/updateSort']['status'] ?? null, 'admin/Menu/updateSort 应隐藏展示 status=0');

    // ==================== 2. 验证升级迁移幂等执行、精确授权映射与 RBAC 缓存自动失效 ====================
    // 先预热角色 2 和角色 6 的 RBAC 缓存（升级前两者尚无 menuList 权限）
    assertMenuSplitSame(403, dispatchMenuAction($app, 'GET', 'menuList', [], [], true, 2)->getData()['code'] ?? null, '升级前角色 2 访问 menuList 应为 403 并写入 RBAC 缓存');
    assertMenuSplitSame(403, dispatchMenuAction($app, 'GET', 'menuList', [], [], true, 7)->getData()['code'] ?? null, '升级前角色 6 访问 menuList 应为 403 并写入 RBAC 缓存');

    $migration = new TestableSplitAdminMenuSortPermissions('test', 20261213000000);
    $migration->up();
    // 再次执行验证幂等（无重复节点或重复授权）
    $migration->up();

    assertMenuSplitSame(1, Db::name('menu')->where('action', 'menuList')->count(), '迁移后 menuList 节点应唯一存在');
    assertMenuSplitSame(1, Db::name('menu')->where('action', 'updateSort')->count(), '迁移后 updateSort 节点应唯一存在');

    // 角色 2、3、5、6 均自动补授 menuList，且均未自动授予 updateSort
    foreach ([2, 3, 5, 6] as $rid) {
        assertMenuSplitSame(1, Db::name('access')->where(['role_id' => $rid, 'action' => 'menuList'])->count(), "角色 {$rid} 应自动补授 admin/Menu/menuList");
        assertMenuSplitSame(0, Db::name('access')->where(['role_id' => $rid, 'action' => 'updateSort'])->count(), "角色 {$rid} 绝不能自动授予写权限 admin/Menu/updateSort");
    }

    // 不手动清缓存，直接验证迁移自身清理 RBAC 缓存后角色 2 与角色 6 立即生效
    assertMenuSplitSame(true, dispatchMenuAction($app, 'GET', 'menuList', [], [], true, 2)->getData()['status'] ?? null, '迁移清缓存后角色 2 应立刻可访问 menuList');
    assertMenuSplitSame(true, dispatchMenuAction($app, 'GET', 'menuList', [], [], true, 7)->getData()['status'] ?? null, '迁移清缓存后仅具 menuEdit 的角色 6 应立刻可访问 menuList');

    // 管理员显式为角色 3 授予 updateSort 写权限并清 RBAC 缓存
    Db::name('access')->insert([
        'role_id' => 3,
        'app' => 'admin',
        'controller' => 'Menu',
        'action' => 'updateSort',
        'status' => 1,
    ]);
    Cache::tag(RbacService::CacheTagName)->clear();

    // ==================== 3. 只读角色（用户 2）验证：可读列表、写排序被拒、旧入口被拒 ====================
    $resList = dispatchMenuAction($app, 'GET', 'menuList', [], [], true, 2);
    $resListData = $resList->getData();
    assertMenuSplitSame(true, $resListData['status'] ?? null, '只读角色应能通过 GET /admin/Menu/menuList 查询列表');
    assertMenuSplitTrue(is_array($resListData['data'] ?? null) && count($resListData['data']) >= 5, '只读角色应获取到完整菜单列表');

    $resReadOnlySort = dispatchMenuAction($app, 'POST', 'updateSort', [], ['id' => 11, 'listorder' => 99], true, 2);
    assertMenuSplitSame(403, $resReadOnlySort->getData()['code'] ?? null, '只读角色调用 POST /admin/Menu/updateSort 应返回 403');
    assertMenuSplitSame(10, (int) Db::name('menu')->where('id', 11)->value('listorder'), '只读角色排序被拒后数据库排序值应保持原值 10');

    $resLegacySortReadOnly = dispatchMenuAction($app, 'POST', 'index', ['_action' => 'updateSort'], ['id' => 11, 'listorder' => 99], true, 2);
    assertMenuSplitSame(405, $resLegacySortReadOnly->getCode(), '只读角色访问旧写入口 POST /admin/Menu/index?_action=updateSort 应被 405 拒绝');
    assertMenuSplitSame(10, (int) Db::name('menu')->where('id', 11)->value('listorder'), '旧写入口被拒后数据库排序值应保持原值 10');

    // 仅新增菜单角色（用户 6）升级后也能读取 menuList
    $resAdderList = dispatchMenuAction($app, 'GET', 'menuList', [], [], true, 6);
    assertMenuSplitSame(true, $resAdderList->getData()['status'] ?? null, '仅具备 menuAdd 的存量角色升级后应可查询 menuList');

    // ==================== 4. 具排序权限角色（用户 3）：POST 成功，GET/方法覆盖与旧入口均无法写入 ====================
    $resWrongMethod = dispatchMenuAction($app, 'GET', 'updateSort', ['id' => 11, 'listorder' => 77], [], true, 3);
    assertMenuSplitSame(405, $resWrongMethod->getCode(), '错误方法 GET /admin/Menu/updateSort 应返回 HTTP 405');
    assertMenuSplitSame('POST', $resWrongMethod->getHeader('Allow'), 'GET /admin/Menu/updateSort 应返回 Allow: POST');
    assertMenuSplitSame(10, (int) Db::name('menu')->where('id', 11)->value('listorder'), 'GET 错误方法不得修改数据库排序值');

    // 伪造方法覆盖：原始 GET + X-HTTP-Method-Override: POST 或 _method=POST 必须被拒绝
    $resOverrideHeader = dispatchMenuAction($app, 'GET', 'updateSort', [], ['id' => 11, 'listorder' => 88], true, 3, ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'POST']);
    assertMenuSplitSame(405, $resOverrideHeader->getCode(), 'GET + X-HTTP-Method-Override: POST 必须被严格拦截返回 405');
    assertMenuSplitSame(10, (int) Db::name('menu')->where('id', 11)->value('listorder'), '方法覆盖被拒后排序值应保持 10');

    $resOverrideParam = dispatchMenuAction($app, 'PUT', 'updateSort', [], ['_method' => 'POST', 'id' => 11, 'listorder' => 88], true, 3);
    assertMenuSplitSame(405, $resOverrideParam->getCode(), 'PUT + _method=POST 必须被严格拦截返回 405');
    assertMenuSplitSame(10, (int) Db::name('menu')->where('id', 11)->value('listorder'), 'PUT 方法覆盖被拒后排序值应保持 10');

    $resLegacySortAuth = dispatchMenuAction($app, 'POST', 'index', ['_action' => 'updateSort'], ['id' => 11, 'listorder' => 77], true, 3);
    assertMenuSplitSame(405, $resLegacySortAuth->getCode(), '有权限角色访问旧写入口 POST /admin/Menu/index?_action=updateSort 亦应被 405 拒绝');
    assertMenuSplitSame(10, (int) Db::name('menu')->where('id', 11)->value('listorder'), '旧入口退役后有权限角色亦无法通过 index 写入');

    $resSortOk = dispatchMenuAction($app, 'POST', 'updateSort', [], ['id' => 11, 'listorder' => 55], true, 3);
    assertMenuSplitSame(true, $resSortOk->getData()['status'] ?? null, '具排序权限角色 POST /admin/Menu/updateSort 应成功');
    assertMenuSplitSame(55, (int) Db::name('menu')->where('id', 11)->value('listorder'), '排序成功后数据库应更新为 55');

    // 模拟 OperationLog::end 审计写入并校验关键字段
    $opLog = new OperationLog();
    $opLog->end($resSortOk);
    $lastLog = Db::name('operation_log')->order('id', 'DESC')->find();
    assertMenuSplitTrue(!empty($lastLog), 'POST /admin/Menu/updateSort 应正常记录操作审计日志');
    assertMenuSplitSame(3, (int) ($lastLog['uid'] ?? 0), '操作日志 uid 应记录为操作人 3');
    assertMenuSplitSame('POST', $lastLog['method'] ?? '', '操作日志 method 应记录为 POST');
    assertMenuSplitSame(1, (int) ($lastLog['status'] ?? 0), '操作日志 status 应记录为成功 1');
    assertMenuSplitTrue(strpos((string) ($lastLog['url'] ?? ''), '/admin/Menu/updateSort') !== false, '操作日志 url 应包含 /admin/Menu/updateSort');

    // ==================== 4.5 隔离验证：仅 menuAdd / 仅 menuEdit 角色不得通过新增/编辑篡改排序 ====================
    $resAddTamper = dispatchMenuAction($app, 'POST', 'menuAdd', [], [
        'id' => 11,
        'parentid' => 10,
        'name' => '企图篡改菜单11',
        'app' => 'admin',
        'controller' => 'Menu',
        'action' => 'customAdded',
        'status' => 1,
        'type' => 1,
        'listorder' => 999,
    ], true, 6);
    assertMenuSplitSame(true, $resAddTamper->getData()['status'] ?? null, 'menuAdd 应按新增分支执行');
    assertMenuSplitSame(55, (int) Db::name('menu')->where('id', 11)->value('listorder'), 'menuAdd 传入已有 id 与 listorder 不得篡改菜单 11 的排序');
    assertMenuSplitSame('菜单管理', Db::name('menu')->where('id', 11)->value('name'), 'menuAdd 传入已有 id 不得覆盖菜单 11 名称');

    $resEditTamper = dispatchMenuAction($app, 'POST', 'menuEdit', [], [
        'id' => 11,
        'parentid' => 10,
        'name' => '菜单管理（已编辑）',
        'app' => 'admin',
        'controller' => 'Menu',
        'action' => 'index',
        'status' => 1,
        'type' => 1,
        'listorder' => 888,
    ], true, 7);
    assertMenuSplitSame(true, $resEditTamper->getData()['status'] ?? null, '仅具 menuEdit 的角色编辑菜单基础信息应成功');
    assertMenuSplitSame('菜单管理（已编辑）', Db::name('menu')->where('id', 11)->value('name'), 'menuEdit 应正常更新菜单名称');
    assertMenuSplitSame(55, (int) Db::name('menu')->where('id', 11)->value('listorder'), 'menuEdit 即使提交 listorder 也绝不能覆写已有排序值');

    // ==================== 5. 通配角色（用户 4）、超管（用户 1）、匿名、禁用账号验证 ====================
    $resWildcard = dispatchMenuAction($app, 'POST', 'updateSort', [], ['id' => 11, 'listorder' => 66], true, 4);
    assertMenuSplitSame(true, $resWildcard->getData()['status'] ?? null, '通配授权角色 admin/Menu/% 应允许排序');
    assertMenuSplitSame(66, (int) Db::name('menu')->where('id', 11)->value('listorder'), '通配角色排序后数据库应更新为 66');

    $resSuper = dispatchMenuAction($app, 'POST', 'updateSort', [], ['id' => 11, 'listorder' => 77], true, 1);
    assertMenuSplitSame(true, $resSuper->getData()['status'] ?? null, '超级管理员应允许排序');
    assertMenuSplitSame(77, (int) Db::name('menu')->where('id', 11)->value('listorder'), '超管排序后数据库应更新为 77');

    $resGuest = dispatchMenuAction($app, 'POST', 'updateSort', [], ['id' => 11, 'listorder' => 1], true, null);
    assertMenuSplitSame(401, $resGuest->getData()['code'] ?? null, '匿名请求应返回 401');
    assertMenuSplitSame(77, (int) Db::name('menu')->where('id', 11)->value('listorder'), '匿名请求不得修改数据');

    $resDisabled = dispatchMenuAction($app, 'POST', 'updateSort', [], ['id' => 11, 'listorder' => 2], true, 5);
    assertMenuSplitSame(403, $resDisabled->getData()['code'] ?? null, '禁用账号应返回 403');
    assertMenuSplitSame(77, (int) Db::name('menu')->where('id', 11)->value('listorder'), '禁用账号不得修改数据');

    // ==================== 6. Service 参数校验与上下界边界 ====================
    assertMenuSplitSame(true, MenuService::updateSort(11, 0)['status'], '排序下界 0 应允许');
    assertMenuSplitSame(0, (int) Db::name('menu')->where('id', 11)->value('listorder'), '排序应更新为下界 0');
    assertMenuSplitSame(true, MenuService::updateSort(11, 65535)['status'], '排序上界 65535 应允许');
    assertMenuSplitSame(65535, (int) Db::name('menu')->where('id', 11)->value('listorder'), '排序应更新为上界 65535');
    assertMenuSplitSame(true, MenuService::updateSort(11, 77)['status'], '恢复排序为 77 应成功');

    assertMenuSplitSame(false, MenuService::updateSort('', 10)['status'], '空 ID 应拦截');
    assertMenuSplitSame(false, MenuService::updateSort(65536, 10)['status'], '超过 smallint 上限 65535 的 ID 应拦截');
    assertMenuSplitSame(false, MenuService::updateSort('99999999999999999999999', 10)['status'], '超长数字串 ID 应拦截防止整数饱和');
    assertMenuSplitSame(false, MenuService::updateSort([11], 10)['status'], '数组 ID 应拦截');
    assertMenuSplitSame(false, MenuService::updateSort(true, 10)['status'], '布尔 ID 应拦截');
    assertMenuSplitSame(false, MenuService::updateSort(11, -1)['status'], '负数排序应拦截');
    assertMenuSplitSame(false, MenuService::updateSort(11, 'abc')['status'], '非数字排序应拦截');
    assertMenuSplitSame(false, MenuService::updateSort(11, 65536)['status'], '超过 smallint 上限 65535 排序应拦截');
    assertMenuSplitSame(false, MenuService::updateSort(11, '99999999999999999999999')['status'], '超长数字串排序应拦截');
    assertMenuSplitSame(false, MenuService::updateSort(11, [10])['status'], '数组排序应拦截');
    assertMenuSplitSame(false, MenuService::updateSort(11, false)['status'], '布尔排序应拦截');
    assertMenuSplitSame(false, MenuService::updateSort(65535, 10)['status'], '不存在但范围内的菜单 ID 应返回菜单不存在');
    assertMenuSplitSame(77, (int) Db::name('menu')->where('id', 11)->value('listorder'), '非法参数后原值应保持 77');

    // ==================== 7. 验证迁移回滚 down() 清理干净 ====================
    $migration->down();
    assertMenuSplitSame(0, Db::name('menu')->whereIn('action', ['menuList', 'updateSort'])->count(), '回滚后新增菜单节点应清理');
    assertMenuSplitSame(0, Db::name('access')->whereIn('action', ['menuList', 'updateSort'])->count(), '回滚后新增精确授权记录应清理');
    assertMenuSplitSame(1, Db::name('access')->where(['role_id' => 4, 'action' => '%'])->count(), '回滚不得误删原有通配授权');

    // ==================== 8. 验证前端模板已切到独立路由并受权限保护 ====================
    $indexTpl = file_get_contents(dirname(__DIR__) . '/app/admin/view/menu/index.php');
    $addEditTpl = file_get_contents(dirname(__DIR__) . '/app/admin/view/menu/menuAddOrEdit.php');
    assertMenuSplitTrue(strpos($indexTpl, '/admin/Menu/menuList') !== false, 'menu/index.php 应调用 /admin/Menu/menuList');
    assertMenuSplitTrue(strpos($indexTpl, '/admin/Menu/updateSort') !== false, 'menu/index.php 应调用 /admin/Menu/updateSort');
    assertMenuSplitTrue(strpos($indexTpl, "hasPermission('admin', 'menu', 'updateSort')") !== false, 'menu/index.php 排序按钮应校验 updateSort 权限');
    assertMenuSplitTrue(strpos($indexTpl, '_action=updateSort') === false, 'menu/index.php 不应残留 _action=updateSort');
    assertMenuSplitTrue(strpos($addEditTpl, '/admin/Menu/menuList') !== false, 'menuAddOrEdit.php 应调用 /admin/Menu/menuList');

    echo "ALL TESTS PASSED: admin_menu_sort_rbac_split_test\n";
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    resetMenuSplitAuthState();
    restore_error_handler();
    cleanupMenuSplitDir($tempRuntimeDir);
}

if ($exitCode !== 0) {
    exit($exitCode);
}
