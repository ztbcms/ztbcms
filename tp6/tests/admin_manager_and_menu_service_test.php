<?php

declare(strict_types=1);

use app\admin\controller\AdminManager;
use app\admin\model\AdminUserModel;
use app\admin\model\MenuModel;
use app\admin\model\RoleModel;
use app\admin\service\AdminManagerService;
use app\admin\service\AdminUserService;
use app\admin\service\MenuService;
use app\admin\service\RbacService;
use app\common\libs\helper\PasswordHelper;
use think\App;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;
use think\facade\Session;
use think\Request;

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

function assertMgrMenu(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

function cleanupMgrMenuDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path) && !is_link($path)) {
            cleanupMgrMenuDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$tmpCacheDir = sys_get_temp_dir() . '/ztbcms_mgr_menu_test_' . getmypid() . '_' . uniqid('', true);
$exitCode = 0;

try {
    $app = new App(dirname(__DIR__));
    $app->initialize();
    $app->http->name('admin');

    configureIsolatedTestFileCache($tmpCacheDir);
    Cache::clear();

    Config::set([
        'default'         => 'admin_mgr_menu_test',
        'auto_timestamp'  => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'admin_mgr_menu_test' => [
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
        role_id INTEGER NOT NULL,
        app VARCHAR(64) NOT NULL,
        controller VARCHAR(64) NOT NULL,
        action VARCHAR(64) NOT NULL,
        status INTEGER NOT NULL DEFAULT 1
    )');

    Db::name('role')->insertAll([
        ['id' => 1, 'name' => '超级管理员', 'parentid' => 0, 'status' => RoleModel::STATUS_YES],
        ['id' => 2, 'name' => '部门主管', 'parentid' => 1, 'status' => RoleModel::STATUS_YES],
        ['id' => 3, 'name' => '普通运营', 'parentid' => 2, 'status' => RoleModel::STATUS_YES],
    ]);

    $verify = 'ab12cd';
    Db::name('user')->insertAll([
        [
            'id'       => 1,
            'username' => 'root_admin',
            'nickname' => '初始超管',
            'password' => PasswordHelper::hashPassword('RootPass!123', $verify),
            'verify'   => $verify,
            'email'    => 'root@example.com',
            'role_id'  => 1,
            'status'   => AdminUserModel::STATUS_ENABLE,
        ],
        [
            'id'       => 2,
            'username' => 'second_super',
            'nickname' => '第二超管',
            'password' => PasswordHelper::hashPassword('SecPass!123', $verify),
            'verify'   => $verify,
            'email'    => 'second@example.com',
            'role_id'  => 1,
            'status'   => AdminUserModel::STATUS_ENABLE,
        ],
        [
            'id'       => 3,
            'username' => 'dept_mgr',
            'nickname' => '部门主管',
            'password' => PasswordHelper::hashPassword('MgrPass!123', $verify),
            'verify'   => $verify,
            'email'    => 'mgr@example.com',
            'role_id'  => 2,
            'status'   => AdminUserModel::STATUS_ENABLE,
        ],
    ]);

    $managerService = new AdminManagerService();
    $super1 = ['id' => 1, 'role_id' => 1];
    $super2 = ['id' => 2, 'role_id' => 1];

    // ==================== 一、AdminManagerService & AdminManager 修复验证 ====================

    // 1. 新增管理员保留传入的 info 字段，不再被无条件覆盖为空串
    $createRes = $managerService->addOrEditAdminManager([
        'username' => 'new_oper',
        'nickname' => '新运营',
        'password' => 'OperPass!123',
        'email'    => 'new_oper@example.com',
        'role_id'  => 3,
        'status'   => AdminUserModel::STATUS_ENABLE,
        'info'     => '负责内容审核',
    ], $super1);
    assertMgrMenu(($createRes['status'] ?? false) === true, '新增管理员应成功');
    $createdUser = Db::name('user')->where('username', 'new_oper')->findOrEmpty();
    assertMgrMenu(($createdUser['info'] ?? '') === '负责内容审核', '新增管理员必须保留传入的 info 字段');

    // 2. 失败兜底必须返回 status=false（修复原误返 status=true）
    Db::execute("CREATE TRIGGER prevent_user_insert
        BEFORE INSERT ON user
        WHEN NEW.username = 'trigger_insert_fail'
        BEGIN
            SELECT RAISE(IGNORE);
        END");
    $insertFailRes = $managerService->addOrEditAdminManager([
        'username' => 'trigger_insert_fail',
        'nickname' => '失败测试',
        'password' => 'FailPass!123',
        'email'    => 'fail@example.com',
        'role_id'  => 3,
        'status'   => AdminUserModel::STATUS_ENABLE,
    ], $super1);
    assertMgrMenu(
        ($insertFailRes['status'] ?? true) === false && ($insertFailRes['msg'] ?? '') === '操作失败',
        '新增失败兜底必须返回 status=false，实际: ' . json_encode($insertFailRes)
    );

    // 3. 编辑无字段变化（update_time 同秒且所有值相同返回 0 行受影响）仍应判定成功
    $fixedNow = time();
    Db::name('user')->where('id', $createdUser['id'])->update(['update_time' => $fixedNow]);
    $noChangeRes = $managerService->addOrEditAdminManager([
        'id'       => $createdUser['id'],
        'username' => 'new_oper',
        'nickname' => '新运营',
        'email'    => 'new_oper@example.com',
        'role_id'  => 3,
        'status'   => AdminUserModel::STATUS_ENABLE,
        'info'     => '负责内容审核',
    ], $super1);
    assertMgrMenu(($noChangeRes['status'] ?? false) === true, '编辑无变化返回 0 行影响时应判定为成功');

    // 4. 禁止禁用 id=1 初始超管（无论是自己还是其他超管），禁止操作者禁用自身
    $disableRootByOther = $managerService->addOrEditAdminManager([
        'id'     => 1,
        'status' => AdminUserModel::STATUS_DISABLE,
    ], $super2);
    assertMgrMenu(($disableRootByOther['status'] ?? true) === false, '禁止其他超管禁用初始超级管理员 id=1');
    assertMgrMenu((int) Db::name('user')->where('id', 1)->value('status') === AdminUserModel::STATUS_ENABLE, '初始超管状态不得被修改为禁用');

    $disableSelf = $managerService->addOrEditAdminManager([
        'id'     => 2,
        'status' => AdminUserModel::STATUS_DISABLE,
    ], $super2);
    assertMgrMenu(($disableSelf['status'] ?? true) === false, '禁止管理员禁用当前登录账号自身');
    assertMgrMenu((int) Db::name('user')->where('id', 2)->value('status') === AdminUserModel::STATUS_ENABLE, '操作者自身状态不得被修改为禁用');

    // 正常禁用下级管理员应允许
    $disableSub = $managerService->addOrEditAdminManager([
        'id'     => $createdUser['id'],
        'status' => AdminUserModel::STATUS_DISABLE,
    ], $super1);
    assertMgrMenu(($disableSub['status'] ?? false) === true, '超管禁用普通下级管理员应成功');
    assertMgrMenu((int) Db::name('user')->where('id', $createdUser['id'])->value('status') === AdminUserModel::STATUS_DISABLE, '下级管理员应已禁用');

    // 5. AdminManager::getManagerList 无权操作指定角色时必须返回 status=false（修复原误返 true）
    Session::set(AdminUserService::KEY_USER_ID, 3);
    Session::set(AdminUserService::KEY_USER_INFO, ['id' => 3, 'role_id' => 2]);
    /** @var AdminManager $mgrCtrl */
    $mgrCtrl = (new ReflectionClass(AdminManager::class))->newInstanceWithoutConstructor();
    $reqDenied = new Request();
    $reqDenied->setMethod('GET');
    $reqDenied->withServer(['REQUEST_METHOD' => 'GET']);
    $reqDenied->withGet(['role_id' => '1']);
    $app->instance('request', $reqDenied);
    $deniedResp = $mgrCtrl->getManagerList()->getData();
    assertMgrMenu(
        ($deniedResp['status'] ?? true) === false && ($deniedResp['msg'] ?? '') === '当前登录用户无权限操作',
        'AdminManager::getManagerList 无权访问指定角色必须返回 status=false，实际: ' . json_encode($deniedResp)
    );

    // ==================== 二、MenuService 修复验证 ====================

    // 6. 确认源码已彻底移除 TP5 废弃的 $MenuModel->getError() 调用
    $menuServiceSrc = file_get_contents(dirname(__DIR__) . '/app/admin/service/MenuService.php');
    assertMgrMenu(is_string($menuServiceSrc) && strpos($menuServiceSrc, 'MenuModel->getError()') === false, 'MenuService 不得再调用已移除的 MenuModel::getError()');

    // 7. 预置 3 层菜单树及授权记录
    Db::name('menu')->insertAll([
        ['id' => 10, 'name' => '一级目录', 'parentid' => 0, 'app' => 'Admin', 'controller' => 'Dir', 'action' => 'index', 'type' => MenuModel::TYPE_MENU, 'status' => 1],
        ['id' => 11, 'name' => '二级菜单', 'parentid' => 10, 'app' => 'Admin', 'controller' => 'Article', 'action' => 'index', 'type' => MenuModel::TYPE_PERMISSION_MENU, 'status' => 1],
        ['id' => 12, 'name' => '三级操作', 'parentid' => 11, 'app' => 'Admin', 'controller' => 'Article', 'action' => 'delete', 'type' => MenuModel::TYPE_PERMISSION_MENU, 'status' => 1],
        ['id' => 13, 'name' => '独立路由菜单', 'parentid' => 10, 'app' => 'Admin', 'controller' => 'Shared', 'action' => 'run', 'type' => MenuModel::TYPE_PERMISSION_MENU, 'status' => 1],
        ['id' => 14, 'name' => '共享路由菜单', 'parentid' => 10, 'app' => 'Admin', 'controller' => 'Shared', 'action' => 'run', 'type' => MenuModel::TYPE_PERMISSION_MENU, 'status' => 1],
    ]);
    Db::name('access')->insertAll([
        ['role_id' => 2, 'app' => 'Admin', 'controller' => 'Dir10', 'action' => 'index10', 'status' => 1],
        ['role_id' => 2, 'app' => 'Admin', 'controller' => 'Article', 'action' => 'index', 'status' => 1],
        ['role_id' => 2, 'app' => 'Admin', 'controller' => 'Article', 'action' => 'delete', 'status' => 1],
        ['role_id' => 2, 'app' => 'Admin', 'controller' => 'Shared', 'action' => 'run', 'status' => 1],
    ]);

    // 8. MenuService::getDetails 判空与非法 ID 防护
    foreach ([0, 99999, '', 'abc', ['10']] as $badId) {
        $det = MenuService::getDetails($badId);
        assertMgrMenu(($det['status'] ?? true) === false && $det['data'] === null, 'getDetails 对不存在/非法 ID 必须返回 status=false');
    }
    $validDet = MenuService::getDetails(11);
    assertMgrMenu(($validDet['status'] ?? false) === true && $validDet['data']['parentid'] === '10', 'getDetails 正常菜单应返回字符串化 parentid/status/type');

    // 9. addEditDetails 校验 parentid 存在性与防成环（自身成环、子节点成环、孙节点成环）
    $missingParent = MenuService::addEditDetails([
        'parentid'   => 9999,
        'name'       => '孤儿菜单',
        'app'        => 'Admin',
        'controller' => 'Orphan',
        'action'     => 'index',
        'type'       => 1,
        'status'     => 1,
    ]);
    assertMgrMenu(($missingParent['status'] ?? true) === false, '新增菜单指向不存在的 parentid 必须拒绝');

    $selfCycle = MenuService::addEditDetails([
        'id'         => 10,
        'parentid'   => 10,
        'name'       => '一级目录',
        'app'        => 'Admin',
        'controller' => 'Dir',
        'action'     => 'index',
        'type'       => 0,
        'status'     => 1,
    ]);
    assertMgrMenu(($selfCycle['status'] ?? true) === false, '禁止将菜单 parentid 设为自身');

    $childCycle = MenuService::addEditDetails([
        'id'         => 10,
        'parentid'   => 11,
        'name'       => '一级目录',
        'app'        => 'Admin',
        'controller' => 'Dir',
        'action'     => 'index',
        'type'       => 0,
        'status'     => 1,
    ]);
    assertMgrMenu(($childCycle['status'] ?? true) === false, '禁止将菜单 parentid 设为直接子菜单');

    $grandChildCycle = MenuService::addEditDetails([
        'id'         => 10,
        'parentid'   => 12,
        'name'       => '一级目录',
        'app'        => 'Admin',
        'controller' => 'Dir',
        'action'     => 'index',
        'type'       => 0,
        'status'     => 1,
    ]);
    assertMgrMenu(($grandChildCycle['status'] ?? true) === false, '禁止将菜单 parentid 设为孙子后代菜单');

    // 10. 编辑菜单路由变更时，事务同步更新 access 表并清除 RBAC 缓存
    $rbacService = new RbacService();
    $rbacService->getRoleAccessList(2);
    $role2CacheKey = 'RbacService_getRoleAccessList_rold_id_2';
    assertMgrMenu(!empty(Cache::get($role2CacheKey)), '编辑前角色 2 RBAC 缓存应已建立');

    $editRouteRes = MenuService::addEditDetails([
        'id'         => 11,
        'parentid'   => 10,
        'name'       => '二级菜单改名',
        'app'        => 'Admin',
        'controller' => 'Content',
        'action'     => 'list',
        'type'       => MenuModel::TYPE_PERMISSION_MENU,
        'status'     => 1,
    ]);
    assertMgrMenu(($editRouteRes['status'] ?? false) === true, '合法编辑菜单路由应成功');
    assertMgrMenu(Cache::get($role2CacheKey) === null, '编辑菜单成功后必须清理 RBAC 缓存');
    assertMgrMenu(
        empty(Db::name('access')->where(['role_id' => 2, 'app' => 'Admin', 'controller' => 'Article', 'action' => 'index'])->findOrEmpty()),
        '旧路由 access 记录应已同步更新移除'
    );
    assertMgrMenu(
        !empty(Db::name('access')->where(['role_id' => 2, 'app' => 'Admin', 'controller' => 'Content', 'action' => 'list'])->findOrEmpty()),
        '新路由 Content/list 应已同步写入 access 表'
    );
    assertMgrMenu($rbacService->enableRoleAccess(2, 'Admin', 'Content', 'list')['status'] === true, '刷新缓存后角色 2 应自动获得新路由权限');
    assertMgrMenu($rbacService->enableRoleAccess(2, 'Admin', 'Article', 'index')['status'] === false, '刷新缓存后旧路由权限应立即失效');

    // 11. 编辑 TYPE_MENU（菜单项拼接 id）路由变更同样同步 access 表
    $editTypeMenuRes = MenuService::addEditDetails([
        'id'         => 10,
        'parentid'   => 0,
        'name'       => '一级目录改路由',
        'app'        => 'Admin',
        'controller' => 'Folder',
        'action'     => 'home',
        'type'       => MenuModel::TYPE_MENU,
        'status'     => 1,
    ]);
    assertMgrMenu(($editTypeMenuRes['status'] ?? false) === true, '编辑 TYPE_MENU 菜单项路由应成功');
    assertMgrMenu(
        empty(Db::name('access')->where(['role_id' => 2, 'app' => 'Admin', 'controller' => 'Dir10', 'action' => 'index10'])->findOrEmpty())
        && !empty(Db::name('access')->where(['role_id' => 2, 'app' => 'Admin', 'controller' => 'Folder10', 'action' => 'home10'])->findOrEmpty()),
        'TYPE_MENU 菜单路由变更应同步更新带菜单 ID 后缀的 access 记录'
    );

    // 12. doDelete 同步清理孤立 access 并清 RBAC 缓存；若存在共享同路由菜单则保留 access
    $rbacService->getRoleAccessList(2);
    assertMgrMenu(!empty(Cache::get($role2CacheKey)), '删除前角色 2 RBAC 缓存应已建立');

    // 有子菜单拒绝删除
    assertMgrMenu((MenuService::doDelete(11)['status'] ?? true) === false, '存在子菜单的节点不得删除');

    // 删除叶子菜单 12（Article/delete）-> 清理 access 并清缓存
    $del12 = MenuService::doDelete(12);
    assertMgrMenu(($del12['status'] ?? false) === true, '删除叶子菜单 12 应成功');
    assertMgrMenu(Cache::get($role2CacheKey) === null, '删除菜单后必须清理 RBAC 缓存');
    assertMgrMenu(
        empty(Db::name('access')->where(['role_id' => 2, 'app' => 'Admin', 'controller' => 'Article', 'action' => 'delete'])->findOrEmpty()),
        '删除叶子菜单 12 后其孤立 access 记录应同步清理'
    );

    // 删除共享路由菜单 13（Shared/run）时因菜单 14 仍使用 Shared/run，access 记录应保留；删除 14 后再清理
    $del13 = MenuService::doDelete(13);
    assertMgrMenu(($del13['status'] ?? false) === true, '删除共享路由菜单 13 应成功');
    assertMgrMenu(
        !empty(Db::name('access')->where(['role_id' => 2, 'app' => 'Admin', 'controller' => 'Shared', 'action' => 'run'])->findOrEmpty()),
        '仍有其他菜单使用 Shared/run 时不得误删 access 记录'
    );
    $del14 = MenuService::doDelete(14);
    assertMgrMenu(($del14['status'] ?? false) === true, '删除最后一个 Shared/run 菜单 14 应成功');
    assertMgrMenu(
        empty(Db::name('access')->where(['role_id' => 2, 'app' => 'Admin', 'controller' => 'Shared', 'action' => 'run'])->findOrEmpty()),
        '删除最后一个使用 Shared/run 的菜单后应清理对应 access 记录'
    );

    echo "admin_manager_and_menu_service_test: ALL PASSED\n";
} catch (Throwable $e) {
    fwrite(STDERR, '测试失败: ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    Session::clear();
    cleanupMgrMenuDir($tmpCacheDir);
}

exit($exitCode);
