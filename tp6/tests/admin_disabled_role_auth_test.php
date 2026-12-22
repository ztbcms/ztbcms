<?php

declare(strict_types=1);

use app\admin\controller\Role as RoleController;
use app\admin\middleware\AdminAuth;
use app\admin\model\AdminUserModel;
use app\admin\model\RoleModel;
use app\admin\service\AccessService;
use app\admin\service\AdminUserService;
use app\admin\service\MenuService;
use app\admin\service\RbacService;
use app\admin\service\RoleService;
use app\common\libs\helper\PasswordHelper;
use think\App;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;
use think\facade\Session;
use think\Request;
use think\Response;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

error_reporting(E_ALL);
set_error_handler(
    static function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

function assertDisabledRole(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

function makeAdminAuthRequest(App $app, string $controller, string $action, array $noNeedPermission = [], bool $ajax = true): Request
{
    $server = [
        'REQUEST_METHOD' => 'GET',
        'REMOTE_ADDR'    => '127.0.0.1',
        'HTTP_HOST'      => 'localhost',
        'REQUEST_URI'    => "/admin/{$controller}/{$action}",
    ];
    if ($ajax) {
        $server['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    }
    $req = new Request();
    $req->withServer($server);
    $req->setMethod('GET');
    $req->setController($controller);
    $req->setAction($action);
    $req->setBaseUrl("/admin/{$controller}/{$action}");
    $req->setUrl("/admin/{$controller}/{$action}");
    $req->noNeedLogin = [];
    $req->noNeedPermission = $noNeedPermission;
    $app->instance('request', $req);
    return $req;
}

function removeDirRecursive(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir) ?: [];
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path) && !is_link($path)) {
            removeDirRecursive($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$tmpCacheDir = sys_get_temp_dir() . '/ztbcms_disabled_role_test_' . getmypid() . '_' . uniqid('', true);
$exitCode = 0;

try {
    $app = new App(dirname(__DIR__));
    $app->initialize();
    $app->http->name('admin');

    configureIsolatedTestFileCache($tmpCacheDir);
    Cache::clear();

    Config::set([
        'default'         => 'disabled_role_auth_test',
        'auto_timestamp'  => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'disabled_role_auth_test' => [
                'type'          => 'sqlite',
                'database'      => ':memory:',
                'prefix'        => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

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
        app VARCHAR(64) NOT NULL,
        controller VARCHAR(64) NOT NULL,
        action VARCHAR(64) NOT NULL,
        status INTEGER NOT NULL DEFAULT 1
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
    Db::execute('CREATE TABLE login_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username VARCHAR(64) NOT NULL DEFAULT "",
        logintime INTEGER NOT NULL DEFAULT 0,
        loginip VARCHAR(64) NOT NULL DEFAULT "",
        status INTEGER NOT NULL DEFAULT 0,
        password VARCHAR(64) NOT NULL DEFAULT "",
        info VARCHAR(255) NOT NULL DEFAULT ""
    )');

    $verify = 'ab12cd';
    Db::name('role')->insertAll([
        ['id' => 1, 'name' => '超级管理员', 'parentid' => 0, 'status' => RoleModel::STATUS_YES],
        ['id' => 2, 'name' => '内容编辑', 'parentid' => 1, 'status' => RoleModel::STATUS_YES],
        ['id' => 3, 'name' => '临时空角色', 'parentid' => 1, 'status' => RoleModel::STATUS_YES],
    ]);
    Db::name('user')->insertAll([
        [
            'id'       => 1,
            'username' => 'admin',
            'nickname' => '超管',
            'password' => PasswordHelper::hashPassword('AdminPass!123', $verify),
            'verify'   => $verify,
            'role_id'  => 1,
            'status'   => AdminUserModel::STATUS_ENABLE,
        ],
        [
            'id'       => 2,
            'username' => 'editor',
            'nickname' => '编辑员',
            'password' => PasswordHelper::hashPassword('EditorPass!123', $verify),
            'verify'   => $verify,
            'role_id'  => 2,
            'status'   => AdminUserModel::STATUS_ENABLE,
        ],
    ]);
    Db::name('menu')->insertAll([
        [
            'id'         => 10,
            'name'       => '日志查看',
            'parentid'   => 0,
            'app'        => 'Admin',
            'controller' => 'Logs',
            'action'     => 'index',
            'type'       => 1,
            'status'     => 1,
        ],
        [
            'id'         => 11,
            'name'       => '日志详情',
            'parentid'   => 0,
            'app'        => 'Admin',
            'controller' => 'Logs',
            'action'     => 'detail',
            'type'       => 1,
            'status'     => 1,
        ],
    ]);
    Db::name('access')->insertAll([
        ['role_id' => 2, 'app' => 'Admin', 'controller' => 'Logs', 'action' => 'index', 'status' => 1],
        ['role_id' => 3, 'app' => 'Admin', 'controller' => 'Logs', 'action' => 'index', 'status' => 1],
    ]);

    $adminUserService = AdminUserService::getInstance();
    $roleService = new RoleService();
    $accessService = new AccessService();
    $rbacService = new RbacService();
    $auth = new AdminAuth();

    // 1. 启用状态下登录、鉴权、菜单与 RBAC 缓存预热均正常
    makeAdminAuthRequest($app, 'Login', 'doLogin');
    assertDisabledRole($adminUserService->login('editor', 'EditorPass!123') === true, '启用角色成员应可正常登录');
    assertDisabledRole($rbacService->enableRoleAccess(2, 'Admin', 'Logs', 'index')['status'] === true, '启用角色应具备已授权路由权限');
    assertDisabledRole($rbacService->enableUserAccess(2, 'Admin', 'Logs', 'index')['status'] === true, '启用角色用户 enableUserAccess 应放行');
    assertDisabledRole($adminUserService->hasPermission('Admin', 'Logs', 'index') === true, '启用角色用户 hasPermission 应返回 true');
    assertDisabledRole(count(MenuService::getMenuByRole(2)['data']) === 1, '启用角色应可见已授权菜单');

    $passedEnabled = false;
    $reqEnabled = makeAdminAuthRequest($app, 'Logs', 'index');
    $auth->handle($reqEnabled, static function () use (&$passedEnabled): Response {
        $passedEnabled = true;
        return Response::create('ok');
    });
    assertDisabledRole($passedEnabled === true, '启用角色访问已授权路由应通过 AdminAuth');

    // 确认 RBAC 缓存已写入
    $role2CacheKey = 'RbacService_getRoleAccessList_rold_id_2';
    assertDisabledRole(is_array(Cache::get($role2CacheKey)) && !empty(Cache::get($role2CacheKey)), 'RBAC 权限缓存应已建立');

    // 2. 超管通过 RoleService::addOrEditRole() 禁用角色 2，验证缓存立即失效与全链路拦截
    $disableRes = $roleService->addOrEditRole([
        'id'       => 2,
        'name'     => '内容编辑',
        'remark'   => '已停用',
        'status'   => RoleModel::STATUS_NO,
        'parentid' => 1,
    ], 1);
    assertDisabledRole(($disableRes['status'] ?? false) === true, '超管禁用角色 2 应成功');
    assertDisabledRole(Cache::get($role2CacheKey) === null, 'RoleService::addOrEditRole() 禁用角色后必须立即清除 RBAC 缓存');

    // 2a. AccessService / RbacService / MenuService 均返回空权限并拒绝
    assertDisabledRole($accessService->getAccessListByRoleId(2)['data'] === [], '禁用角色 AccessService 必须返回空权限集');
    assertDisabledRole($rbacService->getRoleAccessList(2)['data'] === [], '禁用角色 getRoleAccessList 必须返回空权限集');
    assertDisabledRole($rbacService->enableRoleAccess(2, 'Admin', 'Logs', 'index')['status'] === false, '禁用角色 enableRoleAccess 必须拒绝');
    assertDisabledRole($rbacService->enableUserAccess(2, 'Admin', 'Logs', 'index')['status'] === false, '禁用角色用户 enableUserAccess 必须拒绝');
    assertDisabledRole(MenuService::getMenuByRole(2)['data'] === [], '禁用角色 getMenuByRole 必须返回空菜单');
    assertDisabledRole($adminUserService->hasPermission('Admin', 'Logs', 'index') === false, '禁用角色用户 hasPermission 必须返回 false');
    assertDisabledRole($adminUserService->getRealtimeOperatorInfo() === null, '禁用角色操作者 getRealtimeOperatorInfo 必须返回 null');

    // 2b. 已登录的禁用角色成员访问受控路由 -> AdminAuth 拒绝并强制登出
    $passedDisabledCtrl = false;
    $reqDisabled = makeAdminAuthRequest($app, 'Logs', 'index');
    $respDisabled = $auth->handle($reqDisabled, static function () use (&$passedDisabledCtrl): Response {
        $passedDisabledCtrl = true;
        return Response::create('ok');
    });
    assertDisabledRole($passedDisabledCtrl === false, '禁用角色成员访问受控路由不得放行');
    assertDisabledRole(($respDisabled->getData()['code'] ?? 0) === 403, '禁用角色 AJAX 请求应返回 403');
    assertDisabledRole(strpos((string) ($respDisabled->getData()['msg'] ?? ''), '角色已被禁用') !== false, '应返回角色已被禁用提示');
    assertDisabledRole($adminUserService->isLogin() === 0, '禁用角色被拦截后应自动注销会话');

    // 2c. 即便会话仍存在且请求访问 noNeedPermission 免权限接口（如 Dashboard/AdminApi），也必须被拦截并登出
    Session::set(AdminUserService::KEY_USER_ID, 2);
    Session::set(AdminUserService::KEY_USER_INFO, ['id' => 2, 'role_id' => 2, 'status' => 1]);
    $passedNoPerm = false;
    $reqNoPerm = makeAdminAuthRequest($app, 'Dashboard', 'index', ['*']);
    $respNoPerm = $auth->handle($reqNoPerm, static function () use (&$passedNoPerm): Response {
        $passedNoPerm = true;
        return Response::create('ok');
    });
    assertDisabledRole($passedNoPerm === false, '禁用角色成员访问免权限路由也必须被 AdminAuth 拦截');
    assertDisabledRole(($respNoPerm->getData()['code'] ?? 0) === 403, '禁用角色访问免权限路由应返回 403');
    assertDisabledRole($adminUserService->isLogin() === 0, '禁用角色访问免权限路由被拦截后应自动注销');

    // 2d. 禁用角色成员重新登录必须被拒绝并记录失败日志
    $failCountBefore = Db::name('login_log')->where('username', 'editor')->where('status', 0)->count();
    assertDisabledRole($adminUserService->login('editor', 'EditorPass!123') === false, '禁用角色成员不得登录后台');
    $failCountAfter = Db::name('login_log')->where('username', 'editor')->where('status', 0)->count();
    assertDisabledRole($failCountAfter === $failCountBefore + 1, '禁用角色登录被拒后应写入登录失败日志');

    // 2e. 禁用状态下，超管打开权限设置页仍能正确回显原有授权并增量保存，不会丢失已有权限
    assertDisabledRole($adminUserService->login('admin', 'AdminPass!123') === true, '超管登录应成功');
    $roleCtrlRef = new ReflectionClass(RoleController::class);
    /** @var RoleController $roleCtrl */
    $roleCtrl = $roleCtrlRef->newInstanceWithoutConstructor();

    $reqAuthList = makeAdminAuthRequest($app, 'Role', 'getAuthorizeList');
    $reqAuthList->withGet(['id' => 2]);
    $authListPayload = $roleCtrl->getAuthorizeList()->getData();
    assertDisabledRole(($authListPayload['status'] ?? false) === true, '超管读取禁用角色授权树应成功');
    assertDisabledRole(
        ($authListPayload['data']['select_menu_id'] ?? []) === [10],
        '禁用角色授权树必须正确回显原有已授权菜单 [10]，实际: ' . json_encode($authListPayload['data']['select_menu_id'] ?? null)
    );
    // 验证回显读取未污染运行时 RBAC 权限集（禁用角色仍无运行时权限）
    assertDisabledRole($rbacService->enableRoleAccess(2, 'Admin', 'Logs', 'index')['status'] === false, '读取禁用角色授权配置不得污染运行时鉴权');

    // 在禁用状态下基于回显结果新增勾选菜单 11 并保存
    $reqSaveAuth = new Request();
    $reqSaveAuth->withServer([
        'REQUEST_METHOD' => 'POST',
        'REMOTE_ADDR'    => '127.0.0.1',
        'HTTP_HOST'      => 'localhost',
        'REQUEST_URI'    => '/admin/Role/saveAuthorize',
    ]);
    $reqSaveAuth->setMethod('POST');
    $reqSaveAuth->withPost(['roleid' => '2', 'menuid' => [10, 11]]);
    $app->instance('request', $reqSaveAuth);
    $saveAuthPayload = $roleCtrl->saveAuthorize()->getData();
    assertDisabledRole(($saveAuthPayload['status'] ?? false) === true, '禁用状态下保存增量授权应成功');
    // 保存后禁用角色运行时仍无权访问菜单 10 与 11
    assertDisabledRole($rbacService->enableRoleAccess(2, 'Admin', 'Logs', 'detail')['status'] === false, '禁用角色保存授权后在启用前仍不得具备运行时权限');

    // 3. 重新启用角色 2 后，缓存立即失效，登录与原有+新增权限均完整生效
    $enableRes = $roleService->addOrEditRole([
        'id'       => 2,
        'name'     => '内容编辑',
        'remark'   => '已恢复',
        'status'   => RoleModel::STATUS_YES,
        'parentid' => 1,
    ], 1);
    assertDisabledRole(($enableRes['status'] ?? false) === true, '超管重新启用角色 2 应成功');
    assertDisabledRole(Cache::get($role2CacheKey) === null, '重新启用角色后必须清除 RBAC 缓存');
    assertDisabledRole($adminUserService->login('editor', 'EditorPass!123') === true, '角色恢复启用后成员应可重新登录');
    assertDisabledRole($rbacService->enableRoleAccess(2, 'Admin', 'Logs', 'index')['status'] === true, '角色恢复启用后原权限 Logs/index 应保留');
    assertDisabledRole($rbacService->enableRoleAccess(2, 'Admin', 'Logs', 'detail')['status'] === true, '角色恢复启用后新增权限 Logs/detail 应生效');

    // 3b. 独立验证角色实时状态检查：在非空旧 RBAC 缓存未清时直接将库中角色置为禁用，核心鉴权入口仍能拦截
    assertDisabledRole(!empty(Cache::get($role2CacheKey)), '此时应存在非空 RBAC 权限缓存');
    Db::name('role')->where('id', 2)->update(['status' => RoleModel::STATUS_NO]);
    assertDisabledRole(!empty(Cache::get($role2CacheKey)), '直接改库后旧非空权限缓存仍保留');
    assertDisabledRole($rbacService->enableUserAccess(2, 'Admin', 'Logs', 'index')['status'] === false, '即使旧权限缓存存在，enableUserAccess 仍须实时拦截禁用角色');
    assertDisabledRole($adminUserService->hasPermission('Admin', 'Logs', 'index') === false, '即使旧权限缓存存在，hasPermission 仍须实时拦截禁用角色');
    assertDisabledRole($adminUserService->getRealtimeOperatorInfo() === null, '即使旧权限缓存存在，getRealtimeOperatorInfo 仍须实时拦截禁用角色');
    $passedWithStaleCache = false;
    $reqStale = makeAdminAuthRequest($app, 'Logs', 'index');
    $respStale = $auth->handle($reqStale, static function () use (&$passedWithStaleCache): Response {
        $passedWithStaleCache = true;
        return Response::create('ok');
    });
    assertDisabledRole($passedWithStaleCache === false && ($respStale->getData()['code'] ?? 0) === 403, '即使旧权限缓存存在，AdminAuth 仍须实时拦截禁用角色');
    // 恢复角色 2 状态并清缓存供后续步骤使用
    Db::name('role')->where('id', 2)->update(['status' => RoleModel::STATUS_YES]);
    Cache::tag(RbacService::CacheTagName)->clear();

    // 4. 删除角色时也会清理 RBAC 缓存
    $rbacService->getRoleAccessList(3);
    $role3CacheKey = 'RbacService_getRoleAccessList_rold_id_3';
    assertDisabledRole(Cache::get($role3CacheKey) !== null, '角色 3 权限缓存应已建立');
    $delRes = $roleService->deleteRole(3, 1);
    assertDisabledRole(($delRes['status'] ?? false) === true, '删除空角色 3 应成功');
    assertDisabledRole(Cache::get($role3CacheKey) === null, 'RoleService::deleteRole() 删除角色后必须清除 RBAC 缓存');

    // 5. 超级管理员不受影响
    assertDisabledRole($roleService->isRoleEnabled(RoleModel::SUPER_ADMIN_ROLE_ID) === true, '超管角色恒为启用');
    assertDisabledRole($adminUserService->login('admin', 'AdminPass!123') === true, '超管应正常登录');

    echo "admin_disabled_role_auth_test: ALL PASSED\n";
} catch (Throwable $e) {
    fwrite(STDERR, '测试失败: ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    removeDirRecursive($tmpCacheDir);
}

exit($exitCode);
