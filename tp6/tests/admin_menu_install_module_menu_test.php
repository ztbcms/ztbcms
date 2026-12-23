<?php

declare(strict_types=1);

use app\admin\model\MenuModel;
use think\App;
use think\facade\Config;
use think\facade\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

error_reporting(E_ALL);

set_error_handler(
    function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

function assertMenu(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

function assertMenuSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            sprintf(
                '断言失败: %s | 预期: %s | 实际: %s',
                $message,
                var_export($expected, true),
                var_export($actual, true)
            )
        );
    }
}

function cleanupMenuTestDir(string $dir): void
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
            cleanupMenuTestDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$suffix = getmypid() . '_' . substr(bin2hex(random_bytes(4)), 0, 6);
$tmpRuntimeDir = sys_get_temp_dir() . '/ztbcms_menu_install_' . $suffix . DIRECTORY_SEPARATOR;
@mkdir($tmpRuntimeDir . 'cache', 0777, true);

$exitCode = 0;

try {
    $app = new App(dirname(__DIR__));
    $app->setRuntimePath($tmpRuntimeDir);
    $app->initialize();
    configureIsolatedTestFileCache($tmpRuntimeDir . 'cache');

    Config::set([
        'default'         => 'menu_install_test',
        'auto_timestamp'  => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'menu_install_test' => [
                'type'          => 'sqlite',
                'database'      => ':memory:',
                'prefix'        => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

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

    $menuModel = new MenuModel();

    // 1. 空表下安装显式 parentid => 0 的菜单（模拟全新安装 admin）必须成功，不得因缺少默认父菜单报错
    $initAdminRes = $menuModel->installModuleMenu([
        [
            'parentid' => 0,
            'route'    => 'admin/Index/index',
            'type'     => 0,
            'status'   => 1,
            'name'     => '系统设置',
        ],
    ], ['modulename' => '管理后台']);
    assertMenuSame(true, $initAdminRes['status'], '空表下安装显式 parentid=0 菜单必须成功');

    // 2. 缺失默认父菜单 admin/Module/index（type=0）时，parentid=null 必须明确报错且不得回退魔法 ID 42
    Db::name('menu')->insert([
        'id'         => 42,
        'name'       => '扩展配置',
        'parentid'   => 1,
        'app'        => 'admin',
        'controller' => 'Config',
        'action'     => 'extend',
        'type'       => 1,
        'status'     => 1,
    ]);
    $missingDefaultRes = $menuModel->installModuleMenu([
        [
            'parentid' => null,
            'route'    => 'downloader/Panel/index',
            'type'     => 0,
            'status'   => 1,
            'name'     => '下载中心',
        ],
    ], ['modulename' => '下载中心']);
    assertMenuSame(false, $missingDefaultRes['status'], '缺失 admin/Module/index (type=0) 时必须返回失败');
    assertMenu(strpos($missingDefaultRes['msg'], 'admin/Module/index') !== false, '报错信息应指明默认父菜单 admin/Module/index');
    assertMenuSame(0, (int) Db::name('menu')->where('app', 'downloader')->count(), '默认父菜单缺失时不得写入残留菜单');

    // 3. 存在唯一 admin/Module/index (type=0, ID=54) 时，安装真实的 downloader/install/Menu.php 应准确挂载至 ID=54
    Db::name('menu')->insert([
        'id'         => 54,
        'name'       => '模块',
        'parentid'   => 0,
        'app'        => 'Admin',
        'controller' => 'module',
        'action'     => 'Index',
        'type'       => 0,
        'status'     => 1,
    ]);
    $downloaderMenu = include dirname(__DIR__) . '/app/downloader/install/Menu.php';
    $dlRes = $menuModel->installModuleMenu($downloaderMenu, ['modulename' => '下载中心']);
    assertMenuSame(true, $dlRes['status'], 'downloader 菜单安装应成功');
    $dlRoot = Db::name('menu')->where('app', 'downloader')->where('type', 0)->find();
    assertMenu(is_array($dlRoot) && (int) $dlRoot['parentid'] === 54, 'downloader 顶层菜单必须挂载到 ID=54 而非魔法 ID 42');
    assertMenuSame(3, (int) Db::name('menu')->where('parentid', (int) $dlRoot['id'])->count(), 'downloader 子菜单应挂载在顶层节点下');

    // 4. 省略 parentid 键（PHP 8 E_ALL 下不得抛 Undefined array key Warning）同样挂载到 ID=54
    $omitPidRes = $menuModel->installModuleMenu([
        [
            'route'  => 'sample/Panel/index',
            'type'   => 0,
            'status' => 1,
            'name'   => '无 parentid 模块',
        ],
    ], ['modulename' => 'sample']);
    assertMenuSame(true, $omitPidRes['status'], '省略 parentid 键时应无 Warning 且安装成功');
    assertMenuSame(54, (int) Db::name('menu')->where('app', 'sample')->value('parentid'), '省略 parentid 键应挂载到 ID=54');

    // 5. 存在多条 admin/Module/index (type=0) 重名歧义时必须报错拒绝
    $dupId = (int) Db::name('menu')->insertGetId([
        'name'       => '重复模块',
        'parentid'   => 0,
        'app'        => 'admin',
        'controller' => 'Module',
        'action'     => 'index',
        'type'       => 0,
        'status'     => 1,
    ]);
    $dupDefaultRes = $menuModel->installModuleMenu([
        [
            'parentid' => null,
            'route'    => 'ambig/Index/index',
            'type'     => 0,
            'status'   => 1,
            'name'     => '歧义测试',
        ],
    ], ['modulename' => 'ambig']);
    assertMenuSame(false, $dupDefaultRes['status'], '默认父菜单存在多条重名记录时必须报错拒绝');
    Db::name('menu')->where('id', $dupId)->delete();

    // 6. 非法路由校验（单段、空段、超 3 段）与子菜单失败原子回滚透传
    foreach (['onlyone', 'a/', '/b/c', 'a//c', 'a/b/c/d', 'a/b/   '] as $badRoute) {
        $badRouteRes = $menuModel->installModuleMenu([
            [
                'parentid' => 54,
                'route'    => $badRoute,
                'type'     => 0,
                'status'   => 1,
                'name'     => '非法路由测试',
            ],
        ], ['modulename' => 'badroute']);
        assertMenuSame(false, $badRouteRes['status'], "非法路由必须被拒绝: {$badRoute}");
    }

    $rollbackChildRes = $menuModel->installModuleMenu([
        [
            'parentid' => null,
            'route'    => 'atomicmod/Main/index',
            'type'     => 0,
            'status'   => 1,
            'name'     => '原子回滚父菜单',
            'child'    => [
                [
                    'route'  => 'atomicmod/Main/ok',
                    'type'   => 1,
                    'status' => 1,
                    'name'   => '正常子菜单',
                ],
                [
                    'route'  => 'broken_route',
                    'type'   => 1,
                    'status' => 1,
                    'name'   => '非法子菜单',
                ],
            ],
        ],
    ], ['modulename' => 'atomicmod']);
    assertMenuSame(false, $rollbackChildRes['status'], '子菜单失败时父调用必须透传返回失败');
    assertMenuSame(0, (int) Db::name('menu')->where('app', 'atomicmod')->count(), '子菜单失败时已插入的父/子菜单必须事务回滚无残留');

    // 7. 显式传入非零父菜单 ID（如 54）时同样开启事务，子菜单失败不残留父菜单
    $rollbackNonZeroPidRes = $menuModel->installModuleMenu([
        [
            'route'  => 'nonzero/Main/index',
            'type'   => 0,
            'status' => 1,
            'name'   => '非零父级测试',
            'child'  => [
                [
                    'route'  => 'broken_route',
                    'type'   => 1,
                    'status' => 1,
                    'name'   => '非法子菜单',
                ],
            ],
        ],
    ], ['modulename' => 'nonzero'], 54);
    assertMenuSame(false, $rollbackNonZeroPidRes['status'], '显式非零父菜单 ID 下子菜单失败必须返回失败');
    assertMenuSame(0, (int) Db::name('menu')->where('app', 'nonzero')->count(), '显式非零父菜单 ID 下失败时不得残留父菜单');

    echo "ALL TESTS PASSED: admin_menu_install_module_menu_test\n";
} catch (\Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    restore_error_handler();
    cleanupMenuTestDir($tmpRuntimeDir);
}

exit($exitCode);
