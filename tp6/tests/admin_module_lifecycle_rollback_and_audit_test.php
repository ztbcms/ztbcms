<?php

declare(strict_types=1);

use app\admin\command\ModuleInstallCommand;
use app\admin\command\ModuleUninstallCommand;
use app\admin\controller\Module as ModuleController;
use app\admin\libs\module\ModuleInstaller;
use app\admin\libs\module\ModuleUninstaller;
use app\admin\service\RbacService;
use think\App;
use think\console\Input;
use think\console\Output;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;
use think\Request;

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

function assertLife(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

function assertLifeSame($expected, $actual, string $message): void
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

function cleanupLifeDir(string $dir): void
{
    if (is_link($dir)) {
        @unlink($dir);
        return;
    }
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
        if (is_link($path)) {
            @unlink($path);
        } elseif (is_dir($path)) {
            cleanupLifeDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$suffix = getmypid() . '_' . substr(bin2hex(random_bytes(4)), 0, 6);
$tmpRuntimeDir = sys_get_temp_dir() . '/ztbcms_mod_life_' . $suffix . DIRECTORY_SEPARATOR;
$appDir = dirname(__DIR__) . '/app/';
$extraBaseDir = dirname(__DIR__) . '/public/statics/extra';
$extraBaseExisted = is_dir($extraBaseDir);

$sqlFailMod = 'tmplifesqlfail_' . $suffix;
$menuFailMod = 'tmplifemenufail_' . $suffix;
$okMod = 'tmplifeok_' . $suffix;
$depMod = 'tmplifedep_' . $suffix;
$ghostMod = 'tmplifeghost_' . $suffix;

$createdModDirs = [
    $appDir . $sqlFailMod,
    $appDir . $menuFailMod,
    $appDir . $okMod,
    $appDir . $depMod,
];
$createdExtraDirs = [
    $extraBaseDir . '/' . $sqlFailMod,
    $extraBaseDir . '/' . $menuFailMod,
    $extraBaseDir . '/' . $okMod,
    $extraBaseDir . '/' . $depMod,
];

@mkdir($tmpRuntimeDir . 'cache', 0777, true);
$exitCode = 0;

try {
    $app = new App(dirname(__DIR__));
    $app->setRuntimePath($tmpRuntimeDir);
    $app->initialize();
    $app->http->name('admin');
    configureIsolatedTestFileCache($tmpRuntimeDir . 'cache');

    Config::set([
        'default'         => 'sqlite',
        'auto_timestamp'  => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'sqlite' => [
                'type'          => 'sqlite',
                'database'      => ':memory:',
                'prefix'        => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Db::execute('CREATE TABLE module (
        module VARCHAR(64) PRIMARY KEY,
        modulename VARCHAR(64) NOT NULL DEFAULT "",
        sign VARCHAR(64) NOT NULL DEFAULT "",
        iscore INTEGER NOT NULL DEFAULT 0,
        disabled INTEGER NOT NULL DEFAULT 0,
        version VARCHAR(32) NOT NULL DEFAULT "1.0.0",
        setting TEXT,
        installtime INTEGER NOT NULL DEFAULT 0,
        updatetime INTEGER NOT NULL DEFAULT 0,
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
        icon VARCHAR(255) NOT NULL DEFAULT ""
    )');
    Db::execute('CREATE TABLE access (
        role_id INTEGER NOT NULL,
        app VARCHAR(64) NOT NULL,
        controller VARCHAR(64) NOT NULL,
        action VARCHAR(64) NOT NULL,
        status INTEGER NOT NULL DEFAULT 1
    )');
    Db::execute('CREATE TABLE user_operate_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL DEFAULT 0,
        user_name VARCHAR(64) NOT NULL DEFAULT "",
        ip VARCHAR(64) NOT NULL DEFAULT "",
        source_type VARCHAR(64) NOT NULL DEFAULT "",
        source VARCHAR(128) NOT NULL DEFAULT "",
        content VARCHAR(255) NOT NULL DEFAULT "",
        create_time INTEGER NOT NULL DEFAULT 0
    )');

    Db::name('menu')->insert([
        'id'         => 54,
        'name'       => '模块',
        'parentid'   => 0,
        'app'        => 'admin',
        'controller' => 'Module',
        'action'     => 'index',
        'type'       => 0,
        'status'     => 1,
    ]);

    // 1. SQL 异常不逃逸、不写入 module 残留，仅回滚本次新建表且绝不执行完整卸载 SQL 误删既有业务表
    @mkdir($appDir . $sqlFailMod . '/install', 0755, true);
    @mkdir($appDir . $sqlFailMod . '/uninstall', 0755, true);
    file_put_contents($appDir . $sqlFailMod . '/Config.inc.php', "<?php return ['modulename' => 'SQL失败模块', 'version' => '1.0.0', 'adaptation' => '4.0.0', 'depend' => []];");
    file_put_contents($appDir . $sqlFailMod . '/install/' . ucfirst($sqlFailMod) . '.sql', "CREATE TABLE tmp_life_partial (id INTEGER PRIMARY KEY);\nINVALID SQL SYNTAX HERE;");
    file_put_contents($appDir . $sqlFailMod . '/uninstall/' . ucfirst($sqlFailMod) . '.sql', "DROP TABLE IF EXISTS tmp_life_partial;\nDROP TABLE IF EXISTS tmp_life_existing_keep;");

    // 预建已有业务表与已有混合大小写菜单，验证 SQL 首句失败/部分失败绝不误删既有业务数据与菜单
    Db::execute('CREATE TABLE tmp_life_existing_keep (id INTEGER PRIMARY KEY, note TEXT)');
    Db::execute("INSERT INTO tmp_life_existing_keep (id, note) VALUES (42, 'must-survive')");
    Db::name('menu')->insert([
        'name'       => '既有混合大小写菜单',
        'parentid'   => 54,
        'app'        => ucfirst($sqlFailMod),
        'controller' => 'Keep',
        'action'     => 'index',
        'type'       => 0,
        'status'     => 1,
    ]);

    $sqlFailRes = (new ModuleInstaller($sqlFailMod))->run();
    assertLifeSame(false, $sqlFailRes['status'], '安装 SQL 抛异常时必须捕获并返回 status=false');
    assertLife(strpos($sqlFailRes['msg'], 'SQL执行失败') !== false, '错误信息应包含 SQL执行失败');
    assertLifeSame(0, (int) Db::name('module')->whereRaw('LOWER(module) = ?', [$sqlFailMod])->count(), 'SQL 失败后 module 表不得有残留');
    assertLifeSame([], Db::query("SELECT name FROM sqlite_master WHERE type='table' AND name='tmp_life_partial'"), 'SQL 失败回滚应仅删除本次新建的半成品表');
    assertLifeSame('must-survive', Db::table('tmp_life_existing_keep')->where('id', 42)->value('note'), 'SQL 失败回滚绝不得执行卸载 SQL 误删既有业务表及数据');
    assertLifeSame(1, (int) Db::name('menu')->whereRaw('LOWER(app) = ?', [$sqlFailMod])->count(), 'SQL 阶段失败不得误删此前已有的同模块菜单');
    Db::name('menu')->whereRaw('LOWER(app) = ?', [$sqlFailMod])->delete();

    // 1b. 首句 CREATE TABLE 因表已存在而失败时，原有表数据 100% 完好
    $existMod = 'tmplifeexist_' . $suffix;
    $createdModDirs[] = $appDir . $existMod;
    @mkdir($appDir . $existMod . '/install', 0755, true);
    @mkdir($appDir . $existMod . '/uninstall', 0755, true);
    file_put_contents($appDir . $existMod . '/Config.inc.php', "<?php return ['modulename' => '既有表保护模块', 'version' => '1.0.0', 'adaptation' => '4.0.0', 'depend' => []];");
    file_put_contents($appDir . $existMod . '/install/' . ucfirst($existMod) . '.sql', "CREATE TABLE tmp_life_existing_keep (id INTEGER PRIMARY KEY);");
    file_put_contents($appDir . $existMod . '/uninstall/' . ucfirst($existMod) . '.sql', "DROP TABLE IF EXISTS tmp_life_existing_keep;");
    $existFailRes = (new ModuleInstaller($existMod))->run();
    assertLifeSame(false, $existFailRes['status'], '首句建表冲突时安装必须失败');
    assertLifeSame('must-survive', Db::table('tmp_life_existing_keep')->where('id', 42)->value('note'), '首句失败后已有业务表及数据 id=42 必须完好无损');

    // 1c. 混合大小写已有表 + CREATE TABLE IF NOT EXISTS + 后续失败回滚：不得误删原有表（R2-2）
    Db::execute('CREATE TABLE TmpLifeMixedCase (id INTEGER PRIMARY KEY, note TEXT)');
    Db::execute("INSERT INTO TmpLifeMixedCase (id, note) VALUES (42, 'mixed-must-survive')");
    $mixedTblMod = 'tmplifemixedtbl_' . $suffix;
    $createdModDirs[] = $appDir . $mixedTblMod;
    @mkdir($appDir . $mixedTblMod . '/install', 0755, true);
    file_put_contents($appDir . $mixedTblMod . '/Config.inc.php', "<?php return ['modulename' => '大小写表保护模块', 'version' => '1.0.0', 'adaptation' => '4.0.0', 'depend' => []];");
    file_put_contents($appDir . $mixedTblMod . '/install/' . ucfirst($mixedTblMod) . '.sql', "CREATE TABLE IF NOT EXISTS tmplifemixedcase (id INTEGER PRIMARY KEY);");
    $mixedTblInstaller = new class($mixedTblMod) extends ModuleInstaller {
        protected function clearRbacCache(): bool
        {
            return false;
        }
    };
    $mixedTblFailRes = $mixedTblInstaller->run();
    assertLifeSame(false, $mixedTblFailRes['status'], '缓存失败时安装必须失败');
    assertLifeSame('mixed-must-survive', Db::table('TmpLifeMixedCase')->where('id', 42)->value('note'), '大小写不一致已有表 + IF NOT EXISTS 在回滚后必须完好无损');

    // 1d. 空 Menu.php 或非空 Menu.php 回滚时均不得误删历史菜单与历史权限（R2-3）
    $histMenuMod = 'tmplifehistmenu_' . $suffix;
    $createdModDirs[] = $appDir . $histMenuMod;
    @mkdir($appDir . $histMenuMod . '/install', 0755, true);
    file_put_contents($appDir . $histMenuMod . '/Config.inc.php', "<?php return ['modulename' => '历史菜单保护模块', 'version' => '1.0.0', 'adaptation' => '4.0.0', 'depend' => []];");
    $histMenuId = (int) Db::name('menu')->insertGetId([
        'name'       => '历史遗留菜单',
        'parentid'   => 54,
        'app'        => ucfirst($histMenuMod),
        'controller' => 'Old',
        'action'     => 'index',
        'type'       => 0,
        'status'     => 1,
    ]);
    Db::name('access')->insert(['role_id' => 2, 'app' => ucfirst($histMenuMod), 'controller' => 'Old', 'action' => 'index', 'status' => 1]);

    $histFailInstaller = new class($histMenuMod) extends ModuleInstaller {
        protected function clearRbacCache(): bool
        {
            return false;
        }
    };
    // 场景 A: 空 Menu.php
    file_put_contents($appDir . $histMenuMod . '/install/Menu.php', "<?php return [];");
    assertLifeSame(false, $histFailInstaller->run()['status'], '空 Menu.php 下缓存失败应返回失败');
    assertLifeSame(1, (int) Db::name('menu')->where('id', $histMenuId)->count(), '空 Menu.php 回滚不得误删历史菜单');
    assertLifeSame(1, (int) Db::name('access')->whereRaw('LOWER(app) = ?', [$histMenuMod])->count(), '空 Menu.php 回滚不得误删历史权限');
    // 场景 B: 新增菜单 Menu.php
    file_put_contents($appDir . $histMenuMod . '/install/Menu.php', "<?php return [['parentid' => null, 'route' => '{$histMenuMod}/NewPage/index', 'type' => 0, 'status' => 1, 'name' => '新增菜单']];");
    assertLifeSame(false, $histFailInstaller->run()['status'], '新增 Menu.php 下缓存失败应返回失败');
    assertLifeSame(1, (int) Db::name('menu')->where('id', $histMenuId)->count(), '非空 Menu.php 回滚不得误删历史菜单');
    assertLifeSame(0, (int) Db::name('menu')->whereRaw('LOWER(app) = ?', [$histMenuMod])->where('controller', 'NewPage')->count(), '非空 Menu.php 回滚必须删除本次新增菜单');
    assertLifeSame(1, (int) Db::name('access')->whereRaw('LOWER(app) = ?', [$histMenuMod])->count(), '安装回滚不得误删历史权限');
    Db::name('menu')->where('id', $histMenuId)->delete();
    Db::name('access')->whereRaw('LOWER(app) = ?', [$histMenuMod])->delete();

    // 2. 菜单安装失败时逆序回滚（不残留 module 记录与已建表）
    @mkdir($appDir . $menuFailMod . '/install', 0755, true);
    @mkdir($appDir . $menuFailMod . '/uninstall', 0755, true);
    file_put_contents($appDir . $menuFailMod . '/Config.inc.php', "<?php return ['modulename' => '菜单失败模块', 'version' => '1.0.0', 'adaptation' => '4.0.0', 'depend' => []];");
    file_put_contents($appDir . $menuFailMod . '/install/' . ucfirst($menuFailMod) . '.sql', "CREATE TABLE tmp_life_menufail (id INTEGER PRIMARY KEY);");
    file_put_contents($appDir . $menuFailMod . '/uninstall/' . ucfirst($menuFailMod) . '.sql', "DROP TABLE IF EXISTS tmp_life_menufail;");
    file_put_contents($appDir . $menuFailMod . '/install/Menu.php', "<?php return [['parentid' => null, 'route' => 'broken', 'name' => '坏菜单']];");

    $menuFailRes = (new ModuleInstaller($menuFailMod))->run();
    assertLifeSame(false, $menuFailRes['status'], '菜单安装失败必须返回失败');
    assertLifeSame(0, (int) Db::name('module')->whereRaw('LOWER(module) = ?', [$menuFailMod])->count(), '菜单安装失败不得残留 module 记录');
    assertLifeSame([], Db::query("SELECT name FROM sqlite_master WHERE type='table' AND name='tmp_life_menufail'"), '菜单安装失败回滚应清理安装 SQL 建的表');

    // 2b. 回滚自身抛出 DB 异常时：真实进入 menu 删除分支触发异常，不逃逸、不覆盖原始错误、继续执行后续新建表清理（R2-5）
    $rbErrMod = 'tmpliferberr_' . $suffix;
    $createdModDirs[] = $appDir . $rbErrMod;
    @mkdir($appDir . $rbErrMod . '/install', 0755, true);
    file_put_contents($appDir . $rbErrMod . '/Config.inc.php', "<?php return ['modulename' => '回滚异常隔离模块', 'version' => '1.0.0', 'adaptation' => '4.0.0', 'depend' => []];");
    file_put_contents($appDir . $rbErrMod . '/install/' . ucfirst($rbErrMod) . '.sql', "CREATE TABLE tmp_life_rberr_tbl (id INTEGER PRIMARY KEY);");
    file_put_contents($appDir . $rbErrMod . '/install/Menu.php', "<?php return [['parentid' => null, 'route' => '{$rbErrMod}/Main/index', 'type' => 0, 'status' => 1, 'name' => '回滚测试菜单']];");
    $savedMenuRows = Db::name('menu')->select()->toArray();
    $rbErrInstaller = new class($rbErrMod) extends ModuleInstaller {
        protected function clearRbacCache(): bool
        {
            Db::execute('DROP TABLE menu');
            return false;
        }
    };
    $rbErrRes = $rbErrInstaller->run();
    assertLifeSame(false, $rbErrRes['status'], '回滚期间 menu 表异常时 run() 仍应返回 status=false 而非抛出异常');
    assertLife(strpos($rbErrRes['msg'], 'RBAC 缓存清理失败') !== false, '回滚自身异常不得覆盖原始安装失败原因');
    assertLifeSame([], Db::query("SELECT name FROM sqlite_master WHERE type='table' AND name='tmp_life_rberr_tbl'"), '回滚菜单删除抛异常后仍必须继续清理后续新建表');
    assertLifeSame(0, (int) Db::name('module')->whereRaw('LOWER(module) = ?', [$rbErrMod])->count(), '回滚后 module 记录应已被删除');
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
        icon VARCHAR(255) NOT NULL DEFAULT ""
    )');
    foreach ($savedMenuRows as $row) {
        Db::name('menu')->insert($row);
    }

    // 2c. 已有静态资源目录备份与回滚恢复（安装失败时原文件完好，无半成品残留）
    $resBackupMod = 'tmpliferesbak_' . $suffix;
    $createdModDirs[] = $appDir . $resBackupMod;
    $createdExtraDirs[] = $extraBaseDir . '/' . $resBackupMod;
    @mkdir($appDir . $resBackupMod . '/install/extra', 0755, true);
    file_put_contents($appDir . $resBackupMod . '/Config.inc.php', "<?php return ['modulename' => '资源备份模块', 'version' => '1.0.0', 'adaptation' => '4.0.0', 'depend' => []];");
    file_put_contents($appDir . $resBackupMod . '/install/extra/orig.js', 'NEW_OVERWRITE_CONTENT');
    file_put_contents($appDir . $resBackupMod . '/install/extra/added.js', 'SHOULD_BE_REMOVED');
    @mkdir($extraBaseDir . '/' . $resBackupMod, 0755, true);
    file_put_contents($extraBaseDir . '/' . $resBackupMod . '/orig.js', 'ORIGINAL_SAFE_CONTENT');

    $resBakInstaller = new class($resBackupMod) extends ModuleInstaller {
        protected function clearRbacCache(): bool
        {
            return false;
        }
    };
    $resBakFail = $resBakInstaller->run();
    assertLifeSame(false, $resBakFail['status'], '缓存清理失败时安装必须触发回滚并返回失败');
    assertLifeSame(0, (int) Db::name('module')->whereRaw('LOWER(module) = ?', [$resBackupMod])->count(), '缓存失败回滚应删除 module 记录');
    assertLifeSame('ORIGINAL_SAFE_CONTENT', file_get_contents($extraBaseDir . '/' . $resBackupMod . '/orig.js'), '安装失败回滚必须原样恢复既有静态资源文件');
    assertLifeSame(false, file_exists($extraBaseDir . '/' . $resBackupMod . '/added.js'), '安装失败回滚不得残留新复制的静态文件');

    // 3. 正常安装：清理 RBAC 缓存 + 静态资源目录权限非 0700
    @mkdir($appDir . $okMod . '/install/extra/sub', 0755, true);
    file_put_contents($appDir . $okMod . '/Config.inc.php', "<?php return ['modulename' => '正常模块', 'version' => '1.0.0', 'adaptation' => '4.0.0', 'depend' => []];");
    file_put_contents($appDir . $okMod . '/install/Menu.php', "<?php return [['parentid' => null, 'route' => '{$okMod}/Index/index', 'type' => 0, 'status' => 1, 'name' => '正常模块']];");
    file_put_contents($appDir . $okMod . '/install/extra/sub/a.js', 'console.log(1);');

    Cache::tag(RbacService::CacheTagName)->set('rbac_probe_install', ['ok' => true], 300);
    $okRes = (new ModuleInstaller($okMod))->run();
    assertLifeSame(true, $okRes['status'], '正常模块安装应成功');
    assertLifeSame(false, Cache::has('rbac_probe_install'), '安装完成后必须清理 RBAC 缓存');
    $okExtraDir = $extraBaseDir . '/' . $okMod;
    assertLife(is_dir($okExtraDir), '静态资源目录应已创建');
    $perms = fileperms($okExtraDir) & 0777;
    assertLife(($perms & 0055) !== 0, '新建静态资源目录权限不得为 0700（实际八进制: ' . decoct($perms) . '）');
    $subPerms = fileperms($okExtraDir . '/sub') & 0777;
    assertLife(($subPerms & 0055) !== 0, '新建静态资源子目录权限不得为 0700（实际八进制: ' . decoct($subPerms) . '）');

    // 4. 混合大小写数据库记录回滚与卸载（LOWER 匹配）+ 逆向依赖保护
    $mixedMod = 'TmpLifeOk_' . $suffix;
    Db::name('module')->whereRaw('LOWER(module) = ?', [$okMod])->update(['module' => $mixedMod]);
    Db::name('menu')->whereRaw('LOWER(app) = ?', [$okMod])->update(['app' => $mixedMod]);
    Db::name('access')->insert(['role_id' => 2, 'app' => $mixedMod, 'controller' => 'Index', 'action' => 'index', 'status' => 1]);

    // 创建依赖 okMod 的已安装模块 depMod
    @mkdir($appDir . $depMod, 0755, true);
    file_put_contents($appDir . $depMod . '/Config.inc.php', "<?php return ['modulename' => '依赖方模块', 'version' => '1.0.0', 'adaptation' => '4.0.0', 'depend' => ['{$mixedMod}' => '^1.0.0']];");
    Db::name('module')->insert(['module' => ucwords($depMod), 'modulename' => '依赖方模块', 'version' => '1.0.0', 'installtime' => time()]);

    $blockedUninst = (new ModuleUninstaller($okMod))->run();
    assertLifeSame(false, $blockedUninst['status'], '存在已安装逆向依赖模块时必须拒绝卸载');
    assertLife(strpos($blockedUninst['msg'], $depMod) !== false, '报错信息应列出依赖方模块名');
    assertLifeSame(1, (int) Db::name('module')->whereRaw('LOWER(module) = ?', [$okMod])->count(), '被逆向依赖拦截时不得删除原模块记录');

    // 卸载依赖方模块后允许卸载原模块，且清理混合大小写记录和 RBAC 缓存
    assertLifeSame(true, (new ModuleUninstaller($depMod))->run()['status'], '卸载依赖方模块应成功');
    Cache::tag(RbacService::CacheTagName)->set('rbac_probe_uninstall', ['ok' => true], 300);
    $okUninst = (new ModuleUninstaller($okMod))->run();
    assertLifeSame(true, $okUninst['status'], '无逆向依赖后卸载原模块应成功');
    assertLifeSame(0, (int) Db::name('module')->whereRaw('LOWER(module) = ?', [$okMod])->count(), '混合大小写 module 记录必须被删除');
    assertLifeSame(0, (int) Db::name('menu')->whereRaw('LOWER(app) = ?', [$okMod])->count(), '混合大小写 menu 记录必须被删除');
    assertLifeSame(0, (int) Db::name('access')->whereRaw('LOWER(app) = ?', [$okMod])->count(), '混合大小写 access 记录必须被删除');
    assertLifeSame(false, Cache::has('rbac_probe_uninstall'), '卸载完成后必须清理 RBAC 缓存');

    // 5. 模块目录已删除（无 Config.inc.php）时仍可卸载数据库残留
    Db::name('module')->insert(['module' => 'TmpLifeGhost_' . $suffix, 'modulename' => '残留模块', 'version' => '1.0.0', 'installtime' => time()]);
    $ghostRes = (new ModuleUninstaller($ghostMod))->run();
    assertLifeSame(true, $ghostRes['status'], '无 Config.inc.php 的残留模块仍应支持卸载');
    assertLifeSame(0, (int) Db::name('module')->whereRaw('LOWER(module) = ?', [$ghostMod])->count(), '残留模块记录应已清空');

    // 5b. 卸载时 RBAC 缓存清理失败必须明确返回 status=false 与 cache_cleared=false
    Db::name('module')->insert(['module' => 'TmpLifeGhost_' . $suffix, 'modulename' => '残留模块', 'version' => '1.0.0', 'installtime' => time()]);
    $cacheFailUninstaller = new class($ghostMod) extends ModuleUninstaller {
        protected function clearRbacCache(): bool
        {
            throw new RuntimeException('redis down');
        }
    };
    $cacheFailUninstRes = $cacheFailUninstaller->run();
    assertLifeSame(false, $cacheFailUninstRes['status'], '卸载后 RBAC 缓存清理异常时不得误报成功');
    assertLifeSame(false, $cacheFailUninstRes['data']['cache_cleared'] ?? true, '返回值应明确标示 cache_cleared=false');
    assertLifeSame(true, $cacheFailUninstRes['data']['data_committed'] ?? false, '返回值应明确标示 data_committed=true');

    // 6. Web 控制器与 CLI 命令审计日志后置写入并记录真实成败
    $ctrlRef = new ReflectionClass(ModuleController::class);
    /** @var ModuleController $moduleCtrl */
    $moduleCtrl = $ctrlRef->newInstanceWithoutConstructor();

    $failReq = new Request();
    $failReq->withServer(['REQUEST_METHOD' => 'POST'])->withPost(['module' => $sqlFailMod]);
    $app->instance('request', $failReq);
    $webFail = $moduleCtrl->doInstallModule()->getData();
    assertLifeSame(false, $webFail['status'], 'Web 安装失败模块应返回失败');
    $lastLog = Db::name('user_operate_log')->order('id', 'desc')->find();
    assertLife(is_array($lastLog) && strpos($lastLog['content'], '失败') !== false, 'Web 安装失败后应写入包含失败结果的审计日志');

    $okReq = new Request();
    $okReq->withServer(['REQUEST_METHOD' => 'POST'])->withPost(['module' => $okMod]);
    $app->instance('request', $okReq);
    $webOk = $moduleCtrl->doInstallModule()->getData();
    assertLifeSame(true, $webOk['status'], 'Web 安装正常模块应成功');
    $lastLog2 = Db::name('user_operate_log')->order('id', 'desc')->find();
    assertLife(is_array($lastLog2) && strpos($lastLog2['content'], '成功') !== false, 'Web 安装成功后应写入包含成功结果的审计日志');

    $uninstallCmd = new ModuleUninstallCommand();
    $uninstallCmd->setApp($app);
    $cliExit = $uninstallCmd->run(new Input([$okMod, '--force']), new Output('buffer'));
    assertLifeSame(0, $cliExit, 'CLI 卸载正常模块应返回 0');
    $lastLog3 = Db::name('user_operate_log')->order('id', 'desc')->find();
    assertLife(is_array($lastLog3) && strpos($lastLog3['content'], '卸载模块') !== false && strpos($lastLog3['content'], '成功') !== false, 'CLI 卸载成功后应记录成功审计日志');

    $installCmd = new ModuleInstallCommand();
    $installCmd->setApp($app);
    $cliFailExit = $installCmd->run(new Input([$sqlFailMod]), new Output('buffer'));
    assertLifeSame(1, $cliFailExit, 'CLI 安装失败模块应返回 1');
    $lastLog4 = Db::name('user_operate_log')->order('id', 'desc')->find();
    assertLife(is_array($lastLog4) && strpos($lastLog4['content'], '安装模块') !== false && strpos($lastLog4['content'], '失败') !== false, 'CLI 安装失败后应记录失败审计日志');

    echo "ALL TESTS PASSED: admin_module_lifecycle_rollback_and_audit_test\n";
} catch (\Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    restore_error_handler();
    foreach ($createdModDirs as $d) {
        cleanupLifeDir($d);
    }
    foreach ($createdExtraDirs as $d) {
        cleanupLifeDir($d);
    }
    if (!$extraBaseExisted && is_dir($extraBaseDir)) {
        @rmdir($extraBaseDir);
    }
    cleanupLifeDir($tmpRuntimeDir);
}

exit($exitCode);
