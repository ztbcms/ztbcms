<?php

use app\admin\command\MigrateCommonMenuCommand;
use app\admin\libs\migration\CommonMenuMigrator;
use app\admin\model\MenuModel;
use app\admin\service\MenuService;
use app\admin\service\RbacService;
use think\App;
use think\console\Input;
use think\console\Output;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

$app = new App(dirname(__DIR__));
$app->initialize();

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
function assertCommonMigration(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * 初始化 SQLite 内存测试库
 *
 * @return void
 */
function setupMigrationTestDatabase(): void
{
    Config::set([
        'default'         => 'common_menu_migration_test',
        'auto_timestamp'  => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'common_menu_migration_test' => [
                'type'          => 'sqlite',
                'database'      => ':memory:',
                'prefix'        => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Db::execute('DROP TABLE IF EXISTS menu');
    Db::execute('DROP TABLE IF EXISTS access');
    Db::execute('DROP TABLE IF EXISTS role');
    Db::execute('DROP TABLE IF EXISTS user_operate_log');

    Db::execute('CREATE TABLE role (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name VARCHAR(50) NOT NULL DEFAULT "",
        parentid INTEGER NOT NULL DEFAULT 0,
        status INTEGER NOT NULL DEFAULT 1,
        remark VARCHAR(255) NOT NULL DEFAULT "",
        create_time INTEGER NOT NULL DEFAULT 0,
        update_time INTEGER NOT NULL DEFAULT 0,
        listorder INTEGER NOT NULL DEFAULT 0
    )');
    Db::name('role')->insertAll([
        ['id' => 1, 'name' => '超级管理员', 'parentid' => 0, 'status' => 1],
        ['id' => 2, 'name' => '运维角色', 'parentid' => 1, 'status' => 1],
        ['id' => 3, 'name' => '通配角色', 'parentid' => 1, 'status' => 1],
    ]);

    Db::execute('CREATE TABLE menu (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name VARCHAR(50) NOT NULL DEFAULT "",
        parentid INTEGER NOT NULL DEFAULT 0,
        app VARCHAR(255) NOT NULL DEFAULT "",
        controller VARCHAR(255) NOT NULL DEFAULT "",
        action VARCHAR(255) NOT NULL DEFAULT "",
        parameter VARCHAR(255) NOT NULL DEFAULT "",
        type INTEGER NOT NULL DEFAULT 0,
        status INTEGER NOT NULL DEFAULT 0,
        remark VARCHAR(255) NOT NULL DEFAULT "",
        listorder INTEGER NOT NULL DEFAULT 0,
        icon VARCHAR(255) NOT NULL DEFAULT ""
    )');

    Db::execute('CREATE TABLE access (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        role_id INTEGER NOT NULL DEFAULT 0,
        app VARCHAR(255) NOT NULL DEFAULT "",
        controller VARCHAR(255) NOT NULL DEFAULT "",
        action VARCHAR(255) NOT NULL DEFAULT "",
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
}

/**
 * 收集 Menu.php 中全部节点（展平）
 *
 * @param array $tree 菜单树
 * @return array
 */
function flattenMenuNodes(array $tree): array
{
    $flat = [];
    foreach ($tree as $item) {
        $flat[] = [
            'route' => (string) ($item['route'] ?? ''),
            'type'  => (int) ($item['type'] ?? 1),
            'name'  => (string) ($item['name'] ?? ''),
        ];
        if (!empty($item['child']) && is_array($item['child'])) {
            $flat = array_merge($flat, flattenMenuNodes($item['child']));
        }
    }
    return $flat;
}

/**
 * 迁入 admin 后新拆分的独立写操作权限节点（历史 common 模块中不存在，不属于 common->admin 迁移范围）
 *
 * @return array<int, string>
 */
function getPostMigrationAdminOnlySplitRoutes(): array
{
    return [
        'admin/cron.dashboard/setcronenable',
        'admin/cron.dashboard/setcronsecretkey',
        'admin/cron.dashboard/submitcron',
        'admin/upload.upload/savesetting',
        'admin/upload.upload/deleteattachment',
        'admin/upload.upload/batchdeleteattachments',
        'admin/email.email/saveconfig',
        'admin/email.email/dosendemail',
    ];
}

/**
 * 构建存量旧版站点（迁入 admin 之前）的 26 个内置 common 菜单树，用于模拟升级前数据库状态
 *
 * @param array $currentTree 当前系统管理菜单树
 * @return array
 */
function buildLegacyCommonMenuTree(array $currentTree): array
{
    $adminOnlyRoutes = getPostMigrationAdminOnlySplitRoutes();
    $convert = function (array $items) use (&$convert, $adminOnlyRoutes): array {
        $result = [];
        foreach ($items as $item) {
            if (!empty($item['route']) && in_array(strtolower((string) $item['route']), $adminOnlyRoutes, true)) {
                continue;
            }
            if (!empty($item['route']) && strpos($item['route'], 'admin/') === 0) {
                $item['route'] = 'common/' . substr($item['route'], strlen('admin/'));
            }
            if (!empty($item['child']) && is_array($item['child'])) {
                $item['child'] = $convert($item['child']);
            }
            $result[] = $item;
        }
        return $result;
    };
    return $convert($currentTree);
}

/**
 * 运行 CLI 命令并捕获退出码与输出
 *
 * @param App   $app  应用实例
 * @param array $argv 参数列表（不含命令名）
 * @return array{code:int,output:string}
 */
function runMigrateCommand(App $app, array $argv): array
{
    $command = new MigrateCommonMenuCommand();
    $command->setApp($app);
    $input = new Input($argv);
    $input->setInteractive(false);
    $output = new Output('buffer');
    $code = (int) $command->run($input, $output);
    return [
        'code'   => $code,
        'output' => $output->fetch(),
    ];
}

/**
 * 递归删除测试临时目录
 *
 * @param string $dir 目录路径
 * @return void
 */
function removeMigrationTestDir(string $dir): void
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
            removeMigrationTestDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$exitCode = 0;
$tempDir = sys_get_temp_dir() . '/ztbcms_common_menu_migration_test_' . getmypid() . '_' . bin2hex(random_bytes(4));
$cacheDir = $tempDir . '/cache';
$snapshotPath = $tempDir . '/snapshot.json';

try {
    mkdir($cacheDir, 0755, true);
    configureIsolatedTestFileCache($cacheDir);

    // 1. 核查权威映射表与 admin/install/Menu.php 中的“系统管理”26 个内置菜单节点完全对齐，且全部目标控制器方法真实存在
    $repoAdminMenuTree = require dirname(__DIR__) . '/app/admin/install/Menu.php';
    $repoSystemMenuTree = array_values(array_filter($repoAdminMenuTree, function (array $item): bool {
        return ($item['name'] ?? '') === '系统管理' && (int) ($item['parentid'] ?? -1) === 0;
    }));
    assertCommonMigration(count($repoSystemMenuTree) === 1, 'admin/install/Menu.php 应包含唯一的顶层“系统管理”菜单');
    $commonMenuTree = buildLegacyCommonMenuTree($repoSystemMenuTree);
    $flatRepoNodes = flattenMenuNodes($repoSystemMenuTree);
    $flatNodes = flattenMenuNodes($commonMenuTree);
    assertCommonMigration(count($flatNodes) === 26, '系统管理内置菜单树应包含 26 个内置菜单节点');

    $ruleOldIndex = [];
    $ruleNewIndex = [];
    foreach (CommonMenuMigrator::getRouteMappings() as $rule) {
        $oldKey = strtolower($rule['old_app'] . '/' . $rule['old_controller'] . '/' . $rule['old_action']);
        $newKey = strtolower($rule['new_app'] . '/' . $rule['new_controller'] . '/' . $rule['new_action']);
        foreach ($rule['allowed_types'] as $t) {
            $ruleOldIndex[$t . '|' . $oldKey] = $rule;
            $ruleNewIndex[$t . '|' . $newKey] = $rule;
        }
        // 验证每个映射目标对应的 admin 控制器与非静态 public 方法真实存在
        $ctrlParts = explode('.', $rule['new_controller']);
        $className = ucfirst((string) array_pop($ctrlParts));
        $subNs = implode('\\', $ctrlParts);
        $targetClass = 'app\\' . $rule['new_app'] . '\\controller\\' . ($subNs !== '' ? $subNs . '\\' : '') . $className;
        assertCommonMigration(
            class_exists($targetClass) && method_exists($targetClass, $rule['new_action']),
            "迁移映射目标控制器方法不存在：{$targetClass}::{$rule['new_action']}"
        );
        $targetMethodRef = new ReflectionMethod($targetClass, $rule['new_action']);
        assertCommonMigration(
            $targetMethodRef->isPublic() && !$targetMethodRef->isStatic(),
            "迁移映射目标控制器方法必须为非静态 public 方法：{$targetClass}::{$rule['new_action']}"
        );
    }
    foreach ($flatNodes as $node) {
        $lookup = $node['type'] . '|' . strtolower($node['route']);
        assertCommonMigration(
            isset($ruleOldIndex[$lookup]),
            "CommonMenuMigrator 旧路由映射表缺少内置菜单节点：{$node['name']} ({$node['route']}, type={$node['type']})"
        );
    }
    $adminOnlySplitRoutes = getPostMigrationAdminOnlySplitRoutes();
    foreach ($flatRepoNodes as $node) {
        if (in_array(strtolower($node['route']), $adminOnlySplitRoutes, true)) {
            continue;
        }
        $lookup = $node['type'] . '|' . strtolower($node['route']);
        assertCommonMigration(
            isset($ruleNewIndex[$lookup]),
            "CommonMenuMigrator 目标路由映射表未覆盖 admin/install/Menu.php 节点：{$node['name']} ({$node['route']}, type={$node['type']})"
        );
    }

    // 2. 校验命令已注册在 admin/config/console.php
    $adminConsole = require dirname(__DIR__) . '/app/admin/config/console.php';
    assertCommonMigration(
        ($adminConsole['admin:migrate-common-menu'] ?? '') === MigrateCommonMenuCommand::class,
        'admin/config/console.php 必须注册 admin:migrate-common-menu 命令'
    );

    // 3. 构建存量站点测试数据（含历史 common/index/index 根菜单、自定义菜单、通配授权、重复授权）
    setupMigrationTestDatabase();
    $menuModel = new MenuModel();
    $installRes = $menuModel->installModuleMenu($commonMenuTree, ['module' => 'common']);
    assertCommonMigration(($installRes['status'] ?? false) === true, '导入内置 common 菜单应成功');

    // 将“系统管理”顶层目录模拟为历史旧版 common/index/index，验证历史兼容与快照精确还原
    $rootMenu = Db::name('menu')->where('parentid', 0)->where('name', '系统管理')->find();
    assertCommonMigration(!empty($rootMenu), '应存在系统管理顶层菜单');
    $rootMenuId = (int) $rootMenu['id'];
    Db::name('menu')->where('id', $rootMenuId)->update([
        'app'        => 'common',
        'controller' => 'index',
        'action'     => 'index',
        'listorder'  => 99,
        'remark'     => 'keep-remark',
    ]);

    // 模拟历史大小写变体：common/upload.Upload/attachments
    $attMenu = Db::name('menu')
        ->where('app', 'common')
        ->where('controller', 'upload.upload')
        ->where('action', 'attachments')
        ->find();
    assertCommonMigration(!empty($attMenu), '应存在附件管理菜单');
    $attMenuId = (int) $attMenu['id'];
    Db::name('menu')->where('id', $attMenuId)->update(['controller' => 'upload.Upload']);

    // 插入自定义 common 菜单（含非菜单内置参考提示与完全自定义两类）
    $customPanelMenuId = (int) Db::name('menu')->insertGetId([
        'name'       => '自定义上传面板快捷入口',
        'parentid'   => $rootMenuId,
        'app'        => 'common',
        'controller' => 'upload.panel',
        'action'     => 'index',
        'type'       => 1,
        'status'     => 1,
    ]);
    $customBizMenuId = (int) Db::name('menu')->insertGetId([
        'name'       => '自研扩展页',
        'parentid'   => $rootMenuId,
        'app'        => 'common',
        'controller' => 'custom.biz',
        'action'     => 'index',
        'type'       => 1,
        'status'     => 1,
    ]);

    // 查找计划任务分组目录与“概况”权限节点
    $cronGroupMenu = Db::name('menu')
        ->where('parentid', $rootMenuId)
        ->where('name', '计划任务')
        ->where('type', 0)
        ->find();
    $cronIndexMenu = Db::name('menu')
        ->where('parentid', (int) $cronGroupMenu['id'])
        ->where('name', '概况')
        ->where('type', 1)
        ->find();
    $cronGroupId = (int) $cronGroupMenu['id'];

    // 为角色 2 构造授权：
    // - 顶层系统管理（历史 common/index{id}/index{id}）
    // - 计划任务目录（common/cron.dashboard{id}/index{id}）
    // - 计划任务概况（type=1）
    // - 附件管理（旧路由 status=1，同时已有目标路由 admin/upload.upload/attachments status=0，测试去重并提升状态）
    // - 自定义 common 授权
    // 为角色 3 构造通配授权（common/%/% 与 %）
    $role2AccessSeed = [
        ['role_id' => 2, 'app' => 'common', 'controller' => 'index' . $rootMenuId, 'action' => 'index' . $rootMenuId, 'status' => 1],
        ['role_id' => 2, 'app' => 'common', 'controller' => 'cron.dashboard' . $cronGroupId, 'action' => 'index' . $cronGroupId, 'status' => 1],
        ['role_id' => 2, 'app' => 'common', 'controller' => 'cron.dashboard', 'action' => 'index', 'status' => 1],
        ['role_id' => 2, 'app' => 'common', 'controller' => 'upload.Upload', 'action' => 'attachments', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'upload.upload', 'action' => 'attachments', 'status' => 0],
        ['role_id' => 2, 'app' => 'common', 'controller' => 'custom.biz', 'action' => 'index', 'status' => 1],
        ['role_id' => 3, 'app' => 'common', 'controller' => '%', 'action' => '%', 'status' => 1],
        ['role_id' => 3, 'app' => '%', 'controller' => '%', 'action' => '%', 'status' => 1],
    ];
    Db::name('access')->insertAll($role2AccessSeed);

    $beforeMenus = Db::name('menu')->order('id', 'ASC')->select()->toArray();
    $beforeAccesses = Db::name('access')->order('id', 'ASC')->select()->toArray();

    // 预热角色 2 RBAC 缓存，用于验证迁移后缓存被自动清理
    $rbacService = new RbacService();
    assertCommonMigration(
        $rbacService->enableRoleAccess(2, 'common', 'cron.dashboard', 'index')['status'] === true,
        '迁移前角色 2 应拥有 common/cron.dashboard/index 权限'
    );
    assertCommonMigration(
        $rbacService->enableRoleAccess(2, 'admin', 'cron.dashboard', 'index')['status'] === false,
        '迁移前角色 2 不应拥有 admin/cron.dashboard/index 权限'
    );

    // 4. Dry-run 预览测试（不得修改数据库）
    $migrator = new CommonMenuMigrator();
    $dryRes = $migrator->analyze(false);
    assertCommonMigration($dryRes['status'] === true, 'dry-run 分析应成功: ' . ($dryRes['msg'] ?? ''));
    $dryPlan = $dryRes['data'];
    assertCommonMigration($dryPlan['summary']['menu_update'] === 26, '应识别 26 条待迁移内置菜单，实际=' . $dryPlan['summary']['menu_update']);
    assertCommonMigration($dryPlan['summary']['menu_custom'] === 2, '应识别 2 条自定义 common 菜单');
    assertCommonMigration($dryPlan['summary']['access_update'] === 4, '应识别 3 条改写 + 1 条状态提升（共 4 条 access_update），实际=' . $dryPlan['summary']['access_update']);
    assertCommonMigration($dryPlan['summary']['access_dedup'] === 1, '应识别 1 条重复授权去重，实际=' . $dryPlan['summary']['access_dedup']);
    assertCommonMigration($dryPlan['summary']['access_custom'] === 1, '应识别 1 条自定义授权');
    assertCommonMigration($dryPlan['summary']['access_wildcard'] === 2, '应识别 2 条通配授权');
    assertCommonMigration($dryPlan['summary']['conflict'] === 0, '无冲突项');
    assertCommonMigration(
        Db::name('menu')->order('id', 'ASC')->select()->toArray() === $beforeMenus
        && Db::name('access')->order('id', 'ASC')->select()->toArray() === $beforeAccesses,
        'dry-run 不得修改数据库'
    );

    // 5. 正向执行迁移并保存回滚快照
    $execRes = $migrator->execute(false, $snapshotPath, $dryPlan['fingerprint']);
    assertCommonMigration($execRes['status'] === true, '正向执行迁移应成功: ' . ($execRes['msg'] ?? ''));
    assertCommonMigration(($execRes['data']['data_committed'] ?? false) === true, '应标记数据已提交');
    assertCommonMigration(($execRes['data']['cache_cleared'] ?? false) === true, '应清理 RBAC 缓存');
    assertCommonMigration(is_file($snapshotPath), '应生成回滚快照文件');

    // 验证菜单总数不变且原位更新（ID、listorder、remark 均保留）
    assertCommonMigration(Db::name('menu')->count() === count($beforeMenus), '迁移不得新增或删除菜单节点');
    $migratedRoot = Db::name('menu')->where('id', $rootMenuId)->find();
    assertCommonMigration(
        $migratedRoot['app'] === 'admin'
        && $migratedRoot['controller'] === 'cron.dashboard'
        && $migratedRoot['action'] === 'index'
        && (int) $migratedRoot['listorder'] === 99
        && $migratedRoot['remark'] === 'keep-remark',
        '顶层系统管理菜单应原位迁移并保留原属性'
    );
    $migratedAtt = Db::name('menu')->where('id', $attMenuId)->find();
    assertCommonMigration(
        $migratedAtt['app'] === 'admin' && $migratedAtt['controller'] === 'upload.upload' && $migratedAtt['action'] === 'attachments',
        '大小写变体附件管理菜单应原位规范迁移至 admin/upload.upload/attachments'
    );
    // 验证自定义菜单原样保留
    $customPanelAfter = Db::name('menu')->where('id', $customPanelMenuId)->find();
    $customBizAfter = Db::name('menu')->where('id', $customBizMenuId)->find();
    assertCommonMigration($customPanelAfter['app'] === 'common' && $customBizAfter['app'] === 'common', '自定义 common 菜单不得被改写');

    // 验证角色 2 权限（缓存已失效，新权限立即生效，旧权限不再保留，去重保留 status=1，未授权写操作仍拒绝）
    assertCommonMigration(
        $rbacService->enableRoleAccess(2, 'admin', 'cron.dashboard', 'index')['status'] === true,
        '迁移后角色 2 应立即拥有 admin/cron.dashboard/index 权限'
    );
    assertCommonMigration(
        $rbacService->enableRoleAccess(2, 'admin', 'cron.dashboard', 'deleteCron')['status'] === false,
        '迁移后角色 2 对未授权写操作 deleteCron 仍应被拒绝'
    );
    assertCommonMigration(
        $rbacService->enableRoleAccess(2, 'admin', 'upload.upload', 'attachments')['status'] === true,
        '去重合并后角色 2 应保留有效的 admin/upload.upload/attachments 权限'
    );
    $attAccessRows = Db::name('access')
        ->where('role_id', 2)
        ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'upload.upload' AND LOWER(action) = 'attachments'")
        ->select()
        ->toArray();
    assertCommonMigration(count($attAccessRows) === 1 && (int) $attAccessRows[0]['status'] === 1, '重复授权应合并为唯一有效行');

    // 验证 MenuService::getMenuByRole 对 type=0 目录菜单（带 ID 后缀）的联动恢复正确
    $role2Menus = MenuService::getMenuByRole(2)['data'];
    $role2MenuIds = array_map('intval', array_column($role2Menus, 'id'));
    assertCommonMigration(in_array($rootMenuId, $role2MenuIds, true), '角色 2 应可见原位更新后的系统管理目录');
    assertCommonMigration(in_array($cronGroupId, $role2MenuIds, true), '角色 2 应可见原位更新后的计划任务目录');
    assertCommonMigration(in_array((int) $cronIndexMenu['id'], $role2MenuIds, true), '角色 2 应可见计划任务概况菜单');
    assertCommonMigration(in_array($attMenuId, $role2MenuIds, true), '角色 2 应可见附件管理菜单');
    assertCommonMigration(in_array($customBizMenuId, $role2MenuIds, true), '角色 2 应仍保留自定义菜单授权');

    // 验证通配授权保持原样
    $role3Wildcards = Db::name('access')->where('role_id', 3)->order('id', 'ASC')->select()->toArray();
    assertCommonMigration(count($role3Wildcards) === 2 && $role3Wildcards[0]['app'] === 'common', '通配授权不得被修改');

    // 6. 重复执行幂等验证
    $secondRes = $migrator->execute(false);
    assertCommonMigration($secondRes['status'] === true, '重复执行应成功');
    assertCommonMigration(($secondRes['data']['summary']['executable'] ?? -1) === 0, '重复执行可执行变更数必须为 0');
    assertCommonMigration(($secondRes['data']['data_committed'] ?? true) === false, '重复执行不应产生写提交');
    assertCommonMigration(Db::name('menu')->count() === count($beforeMenus), '重复执行不得新增菜单');

    // 7. 基于快照精确回滚验证（含恢复历史 common/index/index、大小写与被去重删除的行）
    $snapDryRes = $migrator->analyze(true, $snapshotPath);
    assertCommonMigration($snapDryRes['status'] === true, '快照回滚 dry-run 应成功: ' . ($snapDryRes['msg'] ?? ''));
    assertCommonMigration($snapDryRes['data']['summary']['menu_update'] === 26, '快照回滚应计划还原 26 条菜单');
    assertCommonMigration($snapDryRes['data']['summary']['access_restore'] === 1, '快照回滚应计划恢复 1 条被去重删除的授权');

    $snapExecRes = $migrator->execute(true, $snapshotPath, $snapDryRes['data']['fingerprint']);
    assertCommonMigration($snapExecRes['status'] === true, '快照回滚执行应成功: ' . ($snapExecRes['msg'] ?? ''));

    $restoredRoot = Db::name('menu')->where('id', $rootMenuId)->find();
    assertCommonMigration(
        $restoredRoot['app'] === 'common' && $restoredRoot['controller'] === 'index' && $restoredRoot['action'] === 'index',
        '快照回滚应精确还原历史 common/index/index 根菜单'
    );
    $restoredAtt = Db::name('menu')->where('id', $attMenuId)->find();
    assertCommonMigration(
        $restoredAtt['app'] === 'common' && $restoredAtt['controller'] === 'upload.Upload',
        '快照回滚应精确还原原始大小写 upload.Upload'
    );
    $restoredAdminAttAccess = Db::name('access')
        ->where('role_id', 2)
        ->where('app', 'admin')
        ->where('controller', 'upload.upload')
        ->where('action', 'attachments')
        ->find();
    $restoredCommonAttAccess = Db::name('access')
        ->where('role_id', 2)
        ->where('app', 'common')
        ->where('controller', 'upload.Upload')
        ->where('action', 'attachments')
        ->find();
    assertCommonMigration(
        !empty($restoredAdminAttAccess) && (int) $restoredAdminAttAccess['status'] === 0
        && !empty($restoredCommonAttAccess) && (int) $restoredCommonAttAccess['status'] === 1,
        '快照回滚应恢复原 status=0 的目标行与被去重删除的 status=1 旧行'
    );
    // 重复快照回滚幂等
    $snapSecondRes = $migrator->execute(true, $snapshotPath);
    assertCommonMigration($snapSecondRes['status'] === true && ($snapSecondRes['data']['summary']['executable'] ?? -1) === 0, '重复快照回滚必须幂等');

    // 8. 冲突检测与阻断验证（新旧路由同时存在时禁止写入）
    $conflictMenuId = (int) Db::name('menu')->insertGetId([
        'name'       => '预先手工建好的新队列概况',
        'parentid'   => (int) $cronGroupMenu['id'],
        'app'        => 'admin',
        'controller' => 'queue.dashboard',
        'action'     => 'index',
        'type'       => 1,
        'status'     => 1,
    ]);
    $conflictDry = $migrator->analyze(false);
    assertCommonMigration($conflictDry['status'] === false, '存在目标冲突时 dry-run 必须返回失败');
    assertCommonMigration(($conflictDry['data']['summary']['conflict'] ?? 0) >= 1, '应报告冲突数量 >= 1');
    $conflictExec = $migrator->execute(false);
    assertCommonMigration($conflictExec['status'] === false, '存在目标冲突时 execute 必须阻断写入');
    Db::name('menu')->where('id', $conflictMenuId)->delete();

    // 9. 标准正向迁移 + 快照防覆盖验证 + 手工修改后快照冲突保护 + 无快照通用逆向回滚
    // 默认拒绝覆盖已有快照，且原快照文件内容保持不变
    $originalSnapshotRaw = file_get_contents($snapshotPath);
    $overwriteDenied = $migrator->execute(false, $snapshotPath);
    assertCommonMigration($overwriteDenied['status'] === false, '默认应拒绝覆盖已存在的回滚快照文件');
    assertCommonMigration(file_get_contents($snapshotPath) === $originalSnapshotRaw, '拒绝覆盖后原有快照内容必须保持不变');

    // 显式开启 overwriteSnapshot 允许覆盖
    $forwardAgain = $migrator->execute(false, $snapshotPath, null, true);
    assertCommonMigration($forwardAgain['status'] === true, '显式允许覆盖快照时正向迁移应成功');

    // 手工改写一条菜单后，快照回滚必须识别并阻止覆盖人工修改
    Db::name('menu')->where('id', $attMenuId)->update(['action' => 'customAttachments']);
    $tamperRollback = $migrator->analyze(true, $snapshotPath);
    assertCommonMigration($tamperRollback['status'] === false && ($tamperRollback['data']['summary']['conflict'] ?? 0) === 1, '快照回滚应阻止覆盖人工改写过的菜单');
    Db::name('menu')->where('id', $attMenuId)->update(['action' => 'attachments']);

    // 手工修改授权的 role_id 与 status 后，快照回滚必须识别并阻断（防止覆盖人工修改）
    $cronIndexAccess = Db::name('access')
        ->where('role_id', 2)
        ->where('app', 'admin')
        ->where('controller', 'cron.dashboard')
        ->where('action', 'index')
        ->find();
    assertCommonMigration(!empty($cronIndexAccess), '应存在迁移后的 cron.dashboard/index 授权记录');
    Db::name('access')->where('id', (int) $cronIndexAccess['id'])->update(['role_id' => 3, 'status' => 0]);
    $tamperAccessRollback = $migrator->analyze(true, $snapshotPath);
    assertCommonMigration($tamperAccessRollback['status'] === false && ($tamperAccessRollback['data']['summary']['conflict'] ?? 0) >= 1, '修改授权 role_id/status 后快照回滚必须报冲突阻断');
    Db::name('access')->where('id', (int) $cronIndexAccess['id'])->update(['role_id' => 2, 'status' => 1]);

    // 预览快照回滚后，若快照文件被替换，旧指纹必须被拒绝
    $snapPreviewBeforeReplace = $migrator->analyze(true, $snapshotPath);
    assertCommonMigration($snapPreviewBeforeReplace['status'] === true, '替换快照前预览应成功');
    $savedSnapshotContent = (string) file_get_contents($snapshotPath);
    $mutatedSnapshot = json_decode($savedSnapshotContent, true);
    $mutatedSnapshot['menus'] = array_slice($mutatedSnapshot['menus'], 0, 1);
    file_put_contents($snapshotPath, json_encode($mutatedSnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $staleSnapExec = $migrator->execute(true, $snapshotPath, $snapPreviewBeforeReplace['data']['fingerprint']);
    assertCommonMigration(
        $staleSnapExec['status'] === false && (($staleSnapExec['data']['reason'] ?? '') === 'fingerprint_changed'),
        '预览后快照文件被修改必须触发 fingerprint_changed 阻断'
    );
    file_put_contents($snapshotPath, $savedSnapshotContent);

    // 验证快照回滚完整恢复（逐字段与迁移前一致）
    $exactBack = $migrator->execute(true, $snapshotPath);
    assertCommonMigration($exactBack['status'] === true, '快照回滚应成功');
    assertCommonMigration(
        Db::name('menu')->order('id', 'ASC')->select()->toArray() === $beforeMenus,
        '快照回滚后菜单全集必须与迁移前逐字段一致'
    );
    assertCommonMigration(
        Db::name('access')->order('id', 'ASC')->select()->toArray() === $beforeAccesses,
        '快照回滚后授权全集（含主键与状态）必须与迁移前逐字段一致'
    );

    // 9.1 专项回归：当前 common 目录路由与历史 index{id} 授权不一致 + 多条源/目标重复授权合并与精确回滚 + 主键占用阻断
    setupMigrationTestDatabase();
    $menuModel->installModuleMenu($commonMenuTree, ['module' => 'common']);
    $newRoot = Db::name('menu')->where('parentid', 0)->where('name', '系统管理')->find();
    $newRootId = (int) $newRoot['id'];
    // 目录路由已经是 common/cron.dashboard/index，但历史授权仍保留 common/index{id}/index{id}
    Db::name('access')->insertAll([
        ['id' => 101, 'role_id' => 2, 'app' => 'common', 'controller' => 'index' . $newRootId, 'action' => 'index' . $newRootId, 'status' => 1],
        // 多条源 + 多条目标混合状态：cron.dashboard/index
        ['id' => 201, 'role_id' => 2, 'app' => 'common', 'controller' => 'cron.dashboard', 'action' => 'index', 'status' => 1],
        ['id' => 202, 'role_id' => 2, 'app' => 'admin', 'controller' => 'cron.dashboard', 'action' => 'index', 'status' => 1],
        ['id' => 203, 'role_id' => 2, 'app' => 'admin', 'controller' => 'cron.dashboard', 'action' => 'index', 'status' => 0],
        // 多条源授权（无既有目标行），status 混合（0 和 1）
        ['id' => 301, 'role_id' => 2, 'app' => 'common', 'controller' => 'upload.upload', 'action' => 'setting', 'status' => 0],
        ['id' => 302, 'role_id' => 2, 'app' => 'common', 'controller' => 'upload.Upload', 'action' => 'setting', 'status' => 1],
        // 仅存在多条目标授权（无源授权）时的冗余去重与快照精确回滚
        ['id' => 401, 'role_id' => 2, 'app' => 'admin', 'controller' => 'queue.dashboard', 'action' => 'index', 'status' => 1],
        ['id' => 402, 'role_id' => 2, 'app' => 'admin', 'controller' => 'queue.dashboard', 'action' => 'index', 'status' => 0],
    ]);
    $edgeBeforeMenus = Db::name('menu')->order('id', 'ASC')->select()->toArray();
    $edgeBeforeAccesses = Db::name('access')->order('id', 'ASC')->select()->toArray();
    $edgeSnapshot = $tempDir . '/edge_snapshot.json';

    $edgeExec = $migrator->execute(false, $edgeSnapshot);
    assertCommonMigration($edgeExec['status'] === true, '边界场景正向迁移应成功: ' . ($edgeExec['msg'] ?? ''));
    // 历史 index{id} 授权与纯目标重复授权必须在第一次执行即收敛，第二次执行零变更
    $edgeSecond = $migrator->execute(false);
    assertCommonMigration(($edgeSecond['data']['summary']['executable'] ?? -1) === 0, '含历史 index{id} 与纯目标重复授权的场景第一次执行后必须完全幂等');
    $migratedRootAcc = Db::name('access')->where('id', 101)->find();
    assertCommonMigration(
        $migratedRootAcc['app'] === 'admin'
        && $migratedRootAcc['controller'] === 'cron.dashboard' . $newRootId
        && $migratedRootAcc['action'] === 'index' . $newRootId,
        '历史目录授权应一次性迁移至 admin/cron.dashboard{id}/index{id}'
    );
    // 多条已有目标行 + 源行应合并为唯一有效行（保留 id=202，删除 201 与 203）
    $cronAccRows = Db::name('access')
        ->where('role_id', 2)
        ->whereRaw("LOWER(controller) = 'cron.dashboard' AND LOWER(action) = 'index'")
        ->select()
        ->toArray();
    assertCommonMigration(count($cronAccRows) === 1 && (int) $cronAccRows[0]['id'] === 202 && (int) $cronAccRows[0]['status'] === 1, '多条源/目标重复授权应合并为唯一有效行 id=202');
    // 多条源授权混合状态应合并为唯一有效行（保留 id=302 status=1，删除 id=301）
    $settingAccRows = Db::name('access')
        ->where('role_id', 2)
        ->whereRaw("LOWER(controller) = 'upload.upload' AND LOWER(action) = 'setting'")
        ->select()
        ->toArray();
    assertCommonMigration(count($settingAccRows) === 1 && (int) $settingAccRows[0]['status'] === 1, '多条源授权混合状态合并后应保留唯一有效行');
    // 纯多条目标授权应去重为唯一有效行（保留 id=401，删除 id=402）
    $queueAccRows = Db::name('access')
        ->where('role_id', 2)
        ->whereRaw("LOWER(controller) = 'queue.dashboard' AND LOWER(action) = 'index'")
        ->select()
        ->toArray();
    assertCommonMigration(count($queueAccRows) === 1 && (int) $queueAccRows[0]['id'] === 401 && (int) $queueAccRows[0]['status'] === 1, '纯目标多条重复授权应去重保留唯一有效行 id=401');

    // 去重保留主行（id=202，迁移时未经 update）被禁用、改角色、改路由或删除时，快照回滚必须阻断
    Db::name('access')->where('id', 202)->update(['status' => 0]);
    $keptDisabledRollback = $migrator->analyze(true, $edgeSnapshot);
    assertCommonMigration($keptDisabledRollback['status'] === false && ($keptDisabledRollback['data']['summary']['conflict'] ?? 0) >= 1, '保留主行被禁用后快照回滚必须阻断');

    Db::name('access')->where('id', 202)->update(['status' => 1, 'role_id' => 3]);
    $keptRoleChangedRollback = $migrator->analyze(true, $edgeSnapshot);
    assertCommonMigration($keptRoleChangedRollback['status'] === false && ($keptRoleChangedRollback['data']['summary']['conflict'] ?? 0) >= 1, '保留主行修改 role_id 后快照回滚必须阻断');

    Db::name('access')->where('id', 202)->update(['role_id' => 2, 'action' => 'cron']);
    $keptRouteChangedRollback = $migrator->analyze(true, $edgeSnapshot);
    assertCommonMigration($keptRouteChangedRollback['status'] === false && ($keptRouteChangedRollback['data']['summary']['conflict'] ?? 0) >= 1, '保留主行修改路由后快照回滚必须阻断');

    Db::name('access')->where('id', 202)->delete();
    $keptDeletedRollback = $migrator->analyze(true, $edgeSnapshot);
    assertCommonMigration($keptDeletedRollback['status'] === false && ($keptDeletedRollback['data']['summary']['conflict'] ?? 0) >= 1, '保留主行被撤销删除后快照回滚必须阻断');

    // 还原主行 id=202 后继续验证主键占用阻断与完整恢复
    Db::name('access')->insert(['id' => 202, 'role_id' => 2, 'app' => 'admin', 'controller' => 'cron.dashboard', 'action' => 'index', 'status' => 1]);

    // 占用被删主键 id=301 后，快照回滚必须检测冲突并阻断
    Db::name('access')->insert(['id' => 301, 'role_id' => 3, 'app' => 'demo', 'controller' => 'other', 'action' => 'index', 'status' => 1]);
    $pkCollisionRollback = $migrator->analyze(true, $edgeSnapshot);
    assertCommonMigration($pkCollisionRollback['status'] === false && ($pkCollisionRollback['data']['summary']['conflict'] ?? 0) >= 1, '原授权主键被占用时必须阻断快照回滚');
    Db::name('access')->where('id', 301)->delete();

    // 正常执行快照回滚，完整集合（含主键、大小写与状态）必须与迁移前 100% 逐字段一致，且重复回滚幂等
    $edgeRollback = $migrator->execute(true, $edgeSnapshot);
    assertCommonMigration($edgeRollback['status'] === true, '边界场景快照回滚应成功: ' . ($edgeRollback['msg'] ?? ''));
    assertCommonMigration(
        Db::name('menu')->order('id', 'ASC')->select()->toArray() === $edgeBeforeMenus
        && Db::name('access')->order('id', 'ASC')->select()->toArray() === $edgeBeforeAccesses,
        '边界场景快照精确回滚后菜单与授权全集必须与迁移前逐字段一致'
    );
    $edgeRollbackAgain = $migrator->execute(true, $edgeSnapshot);
    assertCommonMigration($edgeRollbackAgain['status'] === true && ($edgeRollbackAgain['data']['summary']['executable'] ?? -1) === 0, '边界场景重复快照回滚必须幂等');

    // 9.2 无快照通用逆向回滚（admin -> common）
    $migrator->execute(false);
    $ruleRollback = $migrator->execute(true);
    assertCommonMigration($ruleRollback['status'] === true, '无快照通用逆向回滚应成功: ' . ($ruleRollback['msg'] ?? ''));
    $rootAfterRuleRollback = Db::name('menu')->where('id', $newRootId)->find();
    assertCommonMigration(
        $rootAfterRuleRollback['app'] === 'common'
        && $rootAfterRuleRollback['controller'] === 'cron.dashboard'
        && $rootAfterRuleRollback['action'] === 'index',
        '无快照逆向回滚应使用标准映射还原为 common/cron.dashboard/index'
    );
    $ruleRollbackAgain = $migrator->execute(true);
    assertCommonMigration($ruleRollbackAgain['status'] === true && ($ruleRollbackAgain['data']['summary']['executable'] ?? -1) === 0, '重复无快照逆向回滚必须幂等');

    // 10. CLI 命令端到端验证（含空 --snapshot 拒绝与 --overwrite-snapshot）
    $noFlagCli = runMigrateCommand($app, []);
    assertCommonMigration($noFlagCli['code'] === 1, '非交互环境未传 --dry-run 或 --force 必须返回退出码 1');

    $emptySnapForwardCli = runMigrateCommand($app, ['--force', '--snapshot=']);
    assertCommonMigration($emptySnapForwardCli['code'] === 1, '正向执行显式传入空 --snapshot= 必须拒绝并返回退出码 1');
    $blankSnapRollbackCli = runMigrateCommand($app, ['--rollback', '--force', '--snapshot=   ']);
    assertCommonMigration($blankSnapRollbackCli['code'] === 1, '回滚显式传入纯空白 --snapshot 必须拒绝并返回退出码 1');

    $dryCli = runMigrateCommand($app, ['--dry-run']);
    assertCommonMigration($dryCli['code'] === 0 && strpos($dryCli['output'], '仅预览差异') !== false, 'CLI --dry-run 应成功并输出预览提示');

    $cliSnapshot = $tempDir . '/cli_snapshot.json';
    $forceCli = runMigrateCommand($app, ['--force', '--snapshot=' . $cliSnapshot]);
    assertCommonMigration($forceCli['code'] === 0 && is_file($cliSnapshot), 'CLI --force --snapshot 应成功并生成快照: ' . $forceCli['output']);
    assertCommonMigration(Db::name('user_operate_log')->where('source_type', 'admin_menu_migration')->count() === 1, 'CLI 迁移应记录操作日志');

    $rollbackCli = runMigrateCommand($app, ['--rollback', '--force', '--snapshot=' . $cliSnapshot]);
    assertCommonMigration($rollbackCli['code'] === 0, 'CLI --rollback --force --snapshot 应成功: ' . $rollbackCli['output']);
    assertCommonMigration(Db::name('user_operate_log')->where('source_type', 'admin_menu_migration')->count() === 2, 'CLI 回滚应记录操作日志');

    // 已有快照不传 --overwrite-snapshot 必须拒绝，传入则允许覆盖
    $cliDenyOverwrite = runMigrateCommand($app, ['--force', '--snapshot=' . $cliSnapshot]);
    assertCommonMigration($cliDenyOverwrite['code'] === 1, 'CLI 已有快照文件未传 --overwrite-snapshot 应拒绝执行');
    $cliAllowOverwrite = runMigrateCommand($app, ['--force', '--overwrite-snapshot', '--snapshot=' . $cliSnapshot]);
    assertCommonMigration($cliAllowOverwrite['code'] === 0, 'CLI 显式传 --overwrite-snapshot 应允许覆盖执行: ' . $cliAllowOverwrite['output']);

    echo "common_menu_migration_test passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . PHP_EOL . $e->getTraceAsString() . PHP_EOL);
    $exitCode = 1;
} finally {
    restore_error_handler();
    try {
        Cache::clear();
    } catch (Throwable $e) {
        // ignore cleanup error
    }
    removeMigrationTestDir($tempDir);
}

exit($exitCode);
