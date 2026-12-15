<?php

use app\admin\model\MenuModel;
use app\admin\service\AdminUserService;
use app\admin\service\MenuService;
use app\admin\service\RbacService;
use app\common\libs\helper\TreeHelper;
use think\App;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;
use think\facade\Session;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

$app = new App(dirname(__DIR__));
$app->initialize();

error_reporting(E_ALL);

set_error_handler(
    /**
     * 将 PHP 警告与提示转换为异常
     *
     * @param int $severity 错误级别
     * @param string $message 错误信息
     * @param string $file 错误文件
     * @param int $line 错误行号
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
 * @param bool $condition 条件结果
 * @param string $message 失败提示
 * @return void
 */
function assertRbacTreeBoundary(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$cacheDir = sys_get_temp_dir() . '/ztbcms_rbac_tree_boundary_cache_' . getmypid() . '_' . uniqid('', true) . '/';
$executedSqls = [];

try {
    configureIsolatedTestFileCache($cacheDir);

    Config::set([
        'default' => 'rbac_tree_boundary_test',
        'auto_timestamp' => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections' => [
            'rbac_tree_boundary_test' => [
                'type' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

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

    Db::execute('CREATE TABLE user (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username VARCHAR(64) NOT NULL,
        nickname VARCHAR(64) NOT NULL,
        password VARCHAR(32) NOT NULL DEFAULT "",
        verify VARCHAR(32) NOT NULL DEFAULT "",
        email VARCHAR(128) NOT NULL DEFAULT "",
        avatar VARCHAR(255) NOT NULL DEFAULT "",
        phone VARCHAR(32) NOT NULL DEFAULT "",
        role_id INTEGER NOT NULL,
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

    Db::name('role')->insertAll([
        ['id' => 1, 'name' => '超级管理员', 'parentid' => 0, 'status' => 1],
        ['id' => 2, 'name' => '有权限角色', 'parentid' => 1, 'status' => 1],
        ['id' => 3, 'name' => '空权限角色', 'parentid' => 1, 'status' => 1],
    ]);

    Db::name('user')->insert([
        'id' => 1,
        'username' => 'admin',
        'nickname' => '超管',
        'role_id' => 1,
        'status' => 1,
    ]);

    Db::name('menu')->insertAll([
        ['id' => 10, 'name' => '一级菜单', 'parentid' => 0, 'app' => 'Admin', 'controller' => 'Logs', 'action' => 'index', 'type' => 1, 'status' => 1],
        ['id' => 11, 'name' => '二级菜单', 'parentid' => 10, 'app' => 'Admin', 'controller' => 'Logs', 'action' => 'level2', 'type' => 1, 'status' => 1],
        ['id' => 12, 'name' => '三级菜单', 'parentid' => 11, 'app' => 'Admin', 'controller' => 'Logs', 'action' => 'level3', 'type' => 1, 'status' => 1],
        ['id' => 13, 'name' => '四级菜单', 'parentid' => 12, 'app' => 'Admin', 'controller' => 'Logs', 'action' => 'level4', 'type' => 1, 'status' => 1],
    ]);

    Db::name('access')->insert([
        'role_id' => 2,
        'app' => 'Admin',
        'controller' => 'Logs',
        'action' => 'index',
        'status' => 1,
    ]);

    Db::listen(function ($sql) use (&$executedSqls): void {
        if (is_string($sql)) {
            $executedSqls[] = strtolower($sql);
        }
    });

    $rbacService = new RbacService();
    $emptyRoleCacheKey = 'RbacService_getRoleAccessList_rold_id_3';
    $grantedRoleCacheKey = 'RbacService_getRoleAccessList_rold_id_2';

    // 1. 空权限角色首次查询会回源 role + access，第二次命中 [] 缓存不再回源
    $executedSqls = [];
    $firstRes = $rbacService->getRoleAccessList(3);
    assertRbacTreeBoundary(
        ($firstRes['status'] ?? false) === true && $firstRes['data'] === [],
        '空权限角色首次 getRoleAccessList 应返回空数组'
    );
    $firstRoleAndAccessSqls = array_values(array_filter($executedSqls, function (string $sql): bool {
        return strpos($sql, 'from `role`') !== false || strpos($sql, 'from `access`') !== false;
    }));
    assertRbacTreeBoundary(
        count($firstRoleAndAccessSqls) === 2,
        '空权限角色首次查询应各查询一次 role 与 access 表，实际次数: ' . count($firstRoleAndAccessSqls)
    );

    $executedSqls = [];
    $secondRes = $rbacService->getRoleAccessList(3);
    assertRbacTreeBoundary(
        ($secondRes['status'] ?? false) === true && $secondRes['data'] === [],
        '空权限角色第二次 getRoleAccessList 应命中缓存返回空数组'
    );
    assertRbacTreeBoundary(
        count($executedSqls) === 0,
        '空权限角色命中 [] 缓存后不应再触发任何 SQL，实际触发: ' . json_encode($executedSqls)
    );

    // MenuService::getMenuByRole 与 enableRoleAccess 也应复用空权限缓存，不查询 role / access
    $executedSqls = [];
    $emptyMenuRes = MenuService::getMenuByRole(3);
    assertRbacTreeBoundary(
        ($emptyMenuRes['status'] ?? false) === true && $emptyMenuRes['data'] === [],
        '空权限角色 getMenuByRole 应返回空菜单列表'
    );
    $roleOrAccessAfterMenu = array_values(array_filter($executedSqls, function (string $sql): bool {
        return strpos($sql, 'from `role`') !== false || strpos($sql, 'from `access`') !== false;
    }));
    assertRbacTreeBoundary(
        count($roleOrAccessAfterMenu) === 0,
        '空权限角色调用 getMenuByRole 应复用空权限缓存，不回源 role/access'
    );

    $executedSqls = [];
    $denyRes = $rbacService->enableRoleAccess(3, 'Admin', 'Logs', 'index');
    assertRbacTreeBoundary(
        ($denyRes['status'] ?? true) === false && count($executedSqls) === 0,
        '空权限角色调用 enableRoleAccess 应拒绝且不回源查库'
    );

    // 2. 缓存返回异常类型或损坏数组结构时，不抛 TypeError，自动回源并修复缓存
    $corruptedPayloads = [
        'corrupted-string',
        12345,
        true,
        false,
        new stdClass(),
        ['flat-invalid'],
        ['admin' => 'not-array'],
        ['admin' => ['logs' => 'not-array']],
        ['admin' => ['logs' => ['index' => 999]]],
    ];

    foreach ($corruptedPayloads as $idx => $payload) {
        Cache::tag(RbacService::CacheTagName)->set($emptyRoleCacheKey, $payload);
        $menuRes = MenuService::getMenuByRole(3);
        assertRbacTreeBoundary(
            ($menuRes['status'] ?? false) === true && $menuRes['data'] === [],
            "空权限角色在损坏缓存 #{$idx} 下调用 getMenuByRole 不应抛 TypeError 且应返回空数组"
        );
        assertRbacTreeBoundary(
            Cache::get($emptyRoleCacheKey) === [],
            "空权限角色在损坏缓存 #{$idx} 回源后应覆写为合法空数组缓存"
        );

        Cache::tag(RbacService::CacheTagName)->set($grantedRoleCacheKey, $payload);
        $grantedMenuRes = MenuService::getMenuByRole(2);
        assertRbacTreeBoundary(
            ($grantedMenuRes['status'] ?? false) === true
            && count($grantedMenuRes['data']) === 1
            && (int) $grantedMenuRes['data'][0]['id'] === 10,
            "有权限角色在损坏缓存 #{$idx} 下应自动回源重建正确权限并返回菜单 10"
        );
        $allowRes = $rbacService->enableRoleAccess(2, 'Admin', 'Logs', 'index');
        assertRbacTreeBoundary(
            ($allowRes['status'] ?? false) === true,
            "有权限角色在损坏缓存 #{$idx} 恢复后应通过鉴权"
        );
    }

    // 3. 授权变更清缓存后，空权限角色立即获得新权限
    Session::set(AdminUserService::KEY_USER_ID, 1);
    Session::set(AdminUserService::KEY_USER_INFO, ['id' => 1, 'role_id' => 1]);
    $authRes = $rbacService->authorizeRoleAccess(3, [10]);
    assertRbacTreeBoundary(($authRes['status'] ?? false) === true, '给角色 3 授权应成功');
    $afterAuthRes = $rbacService->getRoleAccessList(3);
    assertRbacTreeBoundary(
        isset($afterAuthRes['data']['admin']['logs']['index']),
        '授权清理缓存后角色 3 应获取到最新权限'
    );

    // 4. TreeHelper::arrayToTree(maxLevel) 边界验证（整数 ID 与字符串非整数 ID）
    $fourLevelNodes = [
        ['id' => 1, 'pid' => 0, 'name' => 'L1-A'],
        ['id' => 2, 'pid' => 1, 'name' => 'L2-A'],
        ['id' => 3, 'pid' => 2, 'name' => 'L3-A'],
        ['id' => 4, 'pid' => 3, 'name' => 'L4-A'],
        ['id' => 5, 'pid' => 0, 'name' => 'L1-B'],
    ];

    $treeMax1 = TreeHelper::arrayToTree($fourLevelNodes, 0, ['maxLevel' => 1]);
    assertRbacTreeBoundary(count($treeMax1) === 2, 'maxLevel=1 应返回 2 个顶层节点');
    assertRbacTreeBoundary(
        $treeMax1[0]['id'] === 1 && $treeMax1[0]['level'] === 0 && $treeMax1[0]['children'] === [],
        'maxLevel=1 顶层节点 L1-A 应包含 level=0 且 children=[]，不得泄露第二层'
    );
    assertRbacTreeBoundary(
        $treeMax1[1]['id'] === 5 && $treeMax1[1]['level'] === 0 && $treeMax1[1]['children'] === [],
        'maxLevel=1 顶层节点 L1-B 应包含 level=0 且 children=[]'
    );

    $treeMax1Str = TreeHelper::arrayToTree($fourLevelNodes, 0, ['maxLevel' => '1']);
    assertRbacTreeBoundary($treeMax1Str === $treeMax1, 'maxLevel="1" 字符串应与整数 1 行为一致');

    $treeMax2 = TreeHelper::arrayToTree($fourLevelNodes, 0, ['maxLevel' => 2]);
    assertRbacTreeBoundary(
        count($treeMax2[0]['children']) === 1
        && $treeMax2[0]['children'][0]['id'] === 2
        && $treeMax2[0]['children'][0]['level'] === 1
        && $treeMax2[0]['children'][0]['children'] === [],
        'maxLevel=2 应仅返回两层且第二层 children=[]'
    );

    $treeMax3 = TreeHelper::arrayToTree($fourLevelNodes, 0, ['maxLevel' => 3]);
    assertRbacTreeBoundary(
        count($treeMax3[0]['children'][0]['children']) === 1
        && $treeMax3[0]['children'][0]['children'][0]['id'] === 3
        && $treeMax3[0]['children'][0]['children'][0]['level'] === 2
        && $treeMax3[0]['children'][0]['children'][0]['children'] === [],
        'maxLevel=3 应仅返回三层且第三层 children=[]，不得泄露第四层'
    );

    $treeUnlimited = TreeHelper::arrayToTree($fourLevelNodes, 0, ['maxLevel' => 0]);
    assertRbacTreeBoundary(
        $treeUnlimited[0]['children'][0]['children'][0]['children'][0]['id'] === 4
        && $treeUnlimited[0]['children'][0]['children'][0]['children'][0]['level'] === 3
        && $treeUnlimited[0]['children'][0]['children'][0]['children'][0]['children'] === [],
        'maxLevel=0 应完整返回全部四层'
    );

    $treeNegative = TreeHelper::arrayToTree($fourLevelNodes, 0, ['maxLevel' => -1]);
    assertRbacTreeBoundary($treeNegative === [], 'maxLevel=-1 应安全返回空数组');

    // 非整数 ID fallback 分支的 maxLevel=1 边界验证
    $stringIdNodes = [
        ['id' => 'root_a', 'pid' => 'root', 'name' => 'SA'],
        ['id' => 'child_a', 'pid' => 'root_a', 'name' => 'SB'],
    ];
    $stringTreeMax1 = TreeHelper::arrayToTree($stringIdNodes, 'root', ['maxLevel' => 1]);
    assertRbacTreeBoundary(
        count($stringTreeMax1) === 1
        && $stringTreeMax1[0]['id'] === 'root_a'
        && $stringTreeMax1[0]['level'] === 0
        && $stringTreeMax1[0]['children'] === [],
        '非整数 ID fallback 分支在 maxLevel=1 时也不得泄露第二层'
    );

    // 5. MenuModel::getAdminUserMenuTree 仅输出三层菜单，不泄露第四层
    $menuModel = new MenuModel();
    $adminMenuTree = $menuModel->getAdminUserMenuTree(1);
    assertRbacTreeBoundary(
        count($adminMenuTree) === 1
        && count($adminMenuTree[0]['items']) === 1
        && count($adminMenuTree[0]['items'][0]['items']) === 1
        && $adminMenuTree[0]['items'][0]['items'][0]['items'] === [],
        'MenuModel::getAdminUserMenuTree 应严格限制为三层，第三层 items 为空数组且不泄露第四层'
    );

    // 6. TreeHelper::arrayToTreeList 同进程多次调用无状态污染，且 maxLevel 与 arrayToTree 语义一致
    $firstList = TreeHelper::arrayToTreeList([
        ['id' => 1, 'pid' => 0, 'name' => 'First-1'],
        ['id' => 2, 'pid' => 1, 'name' => 'First-2'],
    ], 0);
    $secondList = TreeHelper::arrayToTreeList([
        ['id' => 100, 'pid' => 0, 'name' => 'Second-1'],
        ['id' => 101, 'pid' => 100, 'name' => 'Second-2'],
    ], 0);
    assertRbacTreeBoundary(
        array_column($firstList, 'id') === [1, 2] && array_column($secondList, 'id') === [100, 101],
        'arrayToTreeList 同进程第二次调用不应残留第一次调用的节点'
    );

    $listMax1 = TreeHelper::arrayToTreeList($fourLevelNodes, 0, ['maxLevel' => 1]);
    assertRbacTreeBoundary(
        array_column($listMax1, 'id') === [1, 5] && array_column($listMax1, 'level') === [0, 0],
        'arrayToTreeList maxLevel=1 应仅返回顶层节点'
    );

    $listNegative = TreeHelper::arrayToTreeList($fourLevelNodes, 0, ['maxLevel' => -1]);
    assertRbacTreeBoundary($listNegative === [], 'arrayToTreeList maxLevel=-1 应返回空数组');
} catch (Throwable $e) {
    fwrite(STDERR, 'TEST FAILED: ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    exit(1);
} finally {
    Session::delete(AdminUserService::KEY_USER_ID);
    Session::delete(AdminUserService::KEY_USER_INFO);
    restore_error_handler();
    if (is_dir($cacheDir)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($cacheDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($cacheDir);
    }
}

echo "rbac_cache_and_tree_helper_test passed\n";
