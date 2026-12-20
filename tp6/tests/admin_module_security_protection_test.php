<?php

declare(strict_types=1);

use app\admin\command\ModuleInstallCommand;
use app\admin\command\ModuleUninstallCommand;
use app\admin\controller\Module as ModuleController;
use app\admin\libs\module\ModuleInstaller;
use app\admin\libs\module\ModuleMenuSynchronizer;
use app\admin\libs\module\ModuleUninstaller;
use app\admin\service\ModuleService;
use app\common\contract\ModuleLifecycle;
use app\install\service\InstallService;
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

function assertModSecTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

function assertModSecSame($expected, $actual, string $message): void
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

function cleanupModSecDir(string $dir): void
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
            cleanupModSecDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$suffix = getmypid() . '_' . substr(bin2hex(random_bytes(4)), 0, 6);
$tmpRuntimeDir = sys_get_temp_dir() . '/ztbcms_mod_sec_' . $suffix . DIRECTORY_SEPARATOR;
$outsideTargetDir = sys_get_temp_dir() . '/ztbcms_mod_sec_outside_' . $suffix;
$customCoreMod = 'tmpcoremod_' . $suffix;
$missingCfgCoreMod = 'tmpmissingcore_' . $suffix;
$normalMod = 'tmpnormalmod_' . $suffix;
$symlinkMod = 'tmpsymlinkmod_' . $suffix;
$nestedSymMod = 'tmpnestedsym_' . $suffix;
$badCopyMod = 'tmpbadcopy_' . $suffix;
$badSqlUninstMod = 'tmpbaduninst_' . $suffix;
$evilLinkMod = 'tmpevillink_' . $suffix;

$customCoreDir = dirname(__DIR__) . '/app/' . $customCoreMod;
$normalModDir = dirname(__DIR__) . '/app/' . $normalMod;
$nestedSymModDir = dirname(__DIR__) . '/app/' . $nestedSymMod;
$badCopyModDir = dirname(__DIR__) . '/app/' . $badCopyMod;
$badSqlUninstModDir = dirname(__DIR__) . '/app/' . $badSqlUninstMod;
$evilLinkModDir = dirname(__DIR__) . '/app/' . $evilLinkMod;
$extraBaseDir = dirname(__DIR__) . '/public/statics/extra';
$extraBaseExisted = is_dir($extraBaseDir);
$symlinkExtraPath = $extraBaseDir . '/' . $symlinkMod;
$nestedSymExtraDir = $extraBaseDir . '/' . $nestedSymMod;
$badCopyExtraDir = $extraBaseDir . '/' . $badCopyMod;
$badSqlUninstExtraDir = $extraBaseDir . '/' . $badSqlUninstMod;
$normalExtraDir = $extraBaseDir . '/' . $normalMod;
$evilIncludeFlag = $tmpRuntimeDir . 'evil_included.flag';
$evilConfigExternal = $outsideTargetDir . '/evil_config.php';
$evilMenuExternal = $outsideTargetDir . '/evil_menu.php';
$evilUninstallSqlExternal = $outsideTargetDir . '/evil_uninstall.sql';

@mkdir($tmpRuntimeDir . 'cache', 0777, true);
@mkdir($outsideTargetDir, 0777, true);
file_put_contents($outsideTargetDir . '/sentinel.txt', 'must-survive');
file_put_contents($evilConfigExternal, "<?php file_put_contents(" . var_export($evilIncludeFlag, true) . ", 'config'); return ['module' => '{$evilLinkMod}', 'modulename' => 'Evil', 'version' => '1.0.0'];");
file_put_contents($evilMenuExternal, "<?php file_put_contents(" . var_export($evilIncludeFlag, true) . ", 'menu'); return [];");
file_put_contents($evilUninstallSqlExternal, "DROP TABLE IF EXISTS module;");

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
        type INTEGER NOT NULL DEFAULT 1,
        status INTEGER NOT NULL DEFAULT 1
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
        content TEXT,
        create_time INTEGER NOT NULL DEFAULT 0
    )');

    // 准备临时测试模块（自定义核心模块 & 普通非核心模块）
    @mkdir($customCoreDir, 0755, true);
    file_put_contents($customCoreDir . '/Config.inc.php', "<?php return ['module' => '{$customCoreMod}', 'modulename' => '自定义核心模块', 'version' => '1.0.0', 'iscore' => 0];");

    @mkdir($normalModDir, 0755, true);
    file_put_contents($normalModDir . '/Config.inc.php', "<?php return ['module' => '{$normalMod}', 'modulename' => '普通测试模块', 'version' => '1.0.0', 'iscore' => 0];");

    // 嵌套符号链接卸载测试模块
    @mkdir($nestedSymModDir, 0755, true);
    file_put_contents($nestedSymModDir . '/Config.inc.php', "<?php return ['module' => '{$nestedSymMod}', 'modulename' => '嵌套软链测试模块', 'version' => '1.0.0', 'iscore' => 0];");
    @mkdir($nestedSymExtraDir . '/sub', 0755, true);
    file_put_contents($nestedSymExtraDir . '/keep.js', 'keep');
    symlink($outsideTargetDir, $nestedSymExtraDir . '/sub/evil_link');

    // 嵌套源符号链接安装测试模块（带真实安装 SQL，验证预检在写库/执行 SQL 前即拦截）
    @mkdir($badCopyModDir . '/install/extra/sub', 0755, true);
    file_put_contents($badCopyModDir . '/Config.inc.php', "<?php return ['module' => '{$badCopyMod}', 'modulename' => '源软链测试模块', 'version' => '1.0.0', 'adaptation' => '', 'iscore' => 0];");
    file_put_contents($badCopyModDir . '/install/' . ucfirst($badCopyMod) . '.sql', "CREATE TABLE tmp_badcopy_biz (id INTEGER PRIMARY KEY);");
    symlink($outsideTargetDir, $badCopyModDir . '/install/extra/sub/escape_link');

    // 卸载 SQL 为越界符号链接但静态资源合法的测试模块（验证预检在删除静态资源前即拦截）
    @mkdir($badSqlUninstModDir . '/uninstall', 0755, true);
    file_put_contents($badSqlUninstModDir . '/Config.inc.php', "<?php return ['module' => '{$badSqlUninstMod}', 'modulename' => '越界卸载SQL模块', 'version' => '1.0.0', 'iscore' => 0];");
    symlink($evilUninstallSqlExternal, $badSqlUninstModDir . '/uninstall/' . ucfirst($badSqlUninstMod) . '.sql');
    @mkdir($badSqlUninstExtraDir, 0755, true);
    file_put_contents($badSqlUninstExtraDir . '/safe_asset.js', 'console.log("keep");');

    // 越界符号链接 Config.inc.php / install/Menu.php 测试模块
    @mkdir($evilLinkModDir . '/install', 0755, true);
    symlink($evilConfigExternal, $evilLinkModDir . '/Config.inc.php');
    symlink($evilMenuExternal, $evilLinkModDir . '/install/Menu.php');

    @mkdir($extraBaseDir, 0755, true);
    @mkdir($normalExtraDir, 0755, true);
    file_put_contents($normalExtraDir . '/demo.js', 'console.log(1);');
    symlink($outsideTargetDir, $symlinkExtraPath);

    $now = time();
    Db::name('module')->insertAll([
        ['module' => 'Admin', 'modulename' => '后台管理', 'iscore' => 1, 'installtime' => $now],
        ['module' => 'Common', 'modulename' => '公共模块', 'iscore' => 1, 'installtime' => $now],
        ['module' => 'Install', 'modulename' => '安装向导', 'iscore' => 1, 'installtime' => $now],
        ['module' => ucwords($customCoreMod), 'modulename' => '自定义核心模块', 'iscore' => 1, 'installtime' => $now],
        ['module' => ucwords($missingCfgCoreMod), 'modulename' => '无配置核心模块', 'iscore' => 1, 'installtime' => $now],
        ['module' => ucwords($nestedSymMod), 'modulename' => '嵌套软链测试模块', 'iscore' => 0, 'installtime' => $now],
        ['module' => ucwords($badSqlUninstMod), 'modulename' => '越界卸载SQL模块', 'iscore' => 0, 'installtime' => $now],
        ['module' => ucwords($evilLinkMod), 'modulename' => '越界配置模块', 'iscore' => 0, 'installtime' => $now],
        ['module' => ucwords($normalMod), 'modulename' => '普通测试模块', 'iscore' => 0, 'installtime' => $now],
    ]);
    Db::name('menu')->insertAll([
        ['name' => '后台首页', 'app' => 'admin', 'controller' => 'Main', 'action' => 'index'],
        ['name' => '自定义核心页', 'app' => $customCoreMod, 'controller' => 'Index', 'action' => 'index'],
        ['name' => '嵌套软链模块页', 'app' => $nestedSymMod, 'controller' => 'Index', 'action' => 'index'],
        ['name' => '越界SQL模块页', 'app' => $badSqlUninstMod, 'controller' => 'Index', 'action' => 'index'],
        ['name' => '普通模块页', 'app' => $normalMod, 'controller' => 'Index', 'action' => 'index'],
    ]);
    Db::name('access')->insertAll([
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'Main', 'action' => 'index', 'status' => 1],
        ['role_id' => 2, 'app' => $customCoreMod, 'controller' => 'Index', 'action' => 'index', 'status' => 1],
        ['role_id' => 2, 'app' => $nestedSymMod, 'controller' => 'Index', 'action' => 'index', 'status' => 1],
        ['role_id' => 2, 'app' => $badSqlUninstMod, 'controller' => 'Index', 'action' => 'index', 'status' => 1],
        ['role_id' => 2, 'app' => $normalMod, 'controller' => 'Index', 'action' => 'index', 'status' => 1],
    ]);

    // ==================== 1. assertValidModuleName 白名单校验 ====================
    assertModSecSame('admin', ModuleService::assertValidModuleName('Admin'), '大写应规范为小写');
    assertModSecSame('my_mod_2', ModuleService::assertValidModuleName(' my_mod_2 '), '合法带数字与下划线模块名应通过');

    $invalidNames = [
        '',
        '   ',
        '../admin',
        'a/../b',
        'admin/sub',
        'admin\\sub',
        '123abc',
        '_leading',
        'mod.name',
        'mod-name',
        "admin\0",
        "admin\n",
        str_repeat('a', 65),
        ['admin'],
        true,
        null,
    ];
    foreach ($invalidNames as $badName) {
        $caught = false;
        try {
            ModuleService::assertValidModuleName($badName);
        } catch (\InvalidArgumentException $e) {
            $caught = true;
        }
        assertModSecTrue($caught, 'assertValidModuleName 必须拒绝非法模块名: ' . var_export($badName, true));
    }

    // ==================== 2. 路径遍历在 Service / Installer / Uninstaller / Controller / CLI 全链路拦截 ====================
    $moduleService = new ModuleService();
    foreach (['../admin', '../../etc', 'admin/sub', "admin\0", ''] as $badMod) {
        $infoRes = $moduleService->getModuleInfo($badMod);
        assertModSecSame(false, $infoRes['status'] ?? true, "getModuleInfo 必须拒绝非法模块名: {$badMod}");
        assertModSecSame(false, $moduleService->isInstall($badMod), "isInstall 对非法模块名应返回 false: {$badMod}");

        $instCaught = false;
        try {
            new ModuleInstaller($badMod);
        } catch (\InvalidArgumentException $e) {
            $instCaught = true;
        }
        assertModSecTrue($instCaught, "ModuleInstaller 构造必须拒绝非法模块名: {$badMod}");

        $uninstCaught = false;
        try {
            new ModuleUninstaller($badMod);
        } catch (\InvalidArgumentException $e) {
            $uninstCaught = true;
        }
        assertModSecTrue($uninstCaught, "ModuleUninstaller 构造必须拒绝非法模块名: {$badMod}");
    }

    $validInstaller = new ModuleInstaller($normalMod);
    assertModSecSame(false, $validInstaller->_runSQL('../admin', 'install')['status'] ?? true, '_runSQL 必须拒绝非法模块名');
    assertModSecSame(false, $validInstaller->_runSQL($normalMod, '../install')['status'] ?? true, '_runSQL 必须拒绝非法脚本目录');
    assertModSecSame(false, $validInstaller->_installMenu('../admin', [])['status'] ?? true, '_installMenu 必须拒绝非法模块名');
    assertModSecSame(false, $validInstaller->_copyResource('../admin')['status'] ?? true, '_copyResource 必须拒绝非法模块名');

    // 符号链接静态资源目录删除保护（顶层 + 嵌套软链 + 卸载失败不删库记录）
    $validUninstaller = new ModuleUninstaller($symlinkMod);
    $symRes = $validUninstaller->_removeResource($symlinkMod);
    assertModSecSame(false, $symRes['status'] ?? true, '_removeResource 必须拒绝删除顶层符号链接目录');
    assertModSecTrue(is_file($outsideTargetDir . '/sentinel.txt'), '顶层符号链接指向的外部目录及文件必须完好无损');

    $nestedUninst = new ModuleUninstaller($nestedSymMod);
    $nestedRes = $nestedUninst->run();
    assertModSecSame(false, $nestedRes['status'] ?? true, '包含嵌套符号链接的模块卸载必须拒绝并返回失败');
    assertModSecTrue(is_file($outsideTargetDir . '/sentinel.txt'), '嵌套符号链接指向的外部文件绝不可被删除');
    assertModSecTrue(is_file($nestedSymExtraDir . '/keep.js'), '整树预检拒绝时不应发生半途部分删除');
    assertModSecSame(1, (int) Db::name('module')->where('module', ucwords($nestedSymMod))->count(), '资源校验失败时不得提前删除 module 安装记录');
    assertModSecSame(1, (int) Db::name('menu')->where('app', $nestedSymMod)->count(), '资源校验失败时不得提前删除 menu 记录');

    // 直接调用 _delDir（无边界模式）删除含子符号链接的临时目录时，仅解除链接绝不删除外部目录内容
    $standaloneDelDir = $tmpRuntimeDir . 'standalone_del';
    @mkdir($standaloneDelDir, 0755, true);
    symlink($outsideTargetDir, $standaloneDelDir . '/out_link');
    $standaloneDelRes = $validInstaller->_delDir($standaloneDelDir);
    assertModSecSame(true, $standaloneDelRes['status'] ?? false, '_delDir 独立清理含链接临时目录应成功移除链接本身');
    assertModSecTrue(is_file($outsideTargetDir . '/sentinel.txt'), '_delDir 绝不可跟随符号链接删除外部目标目录文件');

    // 嵌套源符号链接复制拒绝：预检必须在写入安装记录与执行安装 SQL 前即拦截
    $badCopyRes = $moduleService->install($badCopyMod);
    assertModSecSame(false, $badCopyRes['status'] ?? true, '源目录含嵌套符号链接时 ModuleInstaller::run() 必须返回失败');
    assertModSecSame(false, is_dir($badCopyExtraDir), '源目录安全校验失败前不应创建目标静态资源目录');
    assertModSecSame(0, (int) Db::name('module')->where('module', ucwords($badCopyMod))->count(), '预检失败时 module 表不应写入安装记录');
    $createdBizTables = Db::query("SELECT name FROM sqlite_master WHERE type='table' AND name = 'tmp_badcopy_biz'");
    assertModSecSame([], $createdBizTables, '安装预检拦截后绝不应执行安装 SQL 留下残留业务表');

    // 卸载 SQL 为越界符号链接时：预检必须在删除任何静态资源与数据库记录前即拦截
    $badSqlUninstRes = $moduleService->uninstall($badSqlUninstMod);
    assertModSecSame(false, $badSqlUninstRes['status'] ?? true, '卸载 SQL 为符号链接时卸载必须返回失败');
    assertModSecTrue(is_file($badSqlUninstExtraDir . '/safe_asset.js'), '卸载 SQL 校验失败前绝不得提前删除原有静态资源');
    assertModSecSame(1, (int) Db::name('module')->where('module', ucwords($badSqlUninstMod))->count(), '卸载 SQL 校验失败时 module 安装记录必须完整保留');
    assertModSecSame(1, (int) Db::name('menu')->where('app', $badSqlUninstMod)->count(), '卸载 SQL 校验失败时 menu 记录必须完整保留');
    assertModSecSame(1, (int) Db::name('access')->where('app', $badSqlUninstMod)->count(), '卸载 SQL 校验失败时 access 记录必须完整保留');

    // getLocalModuleList / getModuleInfo / ModuleMenuSynchronizer 均拒绝越界符号链接 PHP 文件包含
    $localList = $moduleService->getLocalModuleList()['data'] ?? [];
    $localDirs = array_column($localList, 'module_dir');
    assertModSecSame(false, in_array($evilLinkMod, $localDirs, true), 'getLocalModuleList 必须跳过 Config.inc.php 为符号链接的模块');
    assertModSecSame(false, $moduleService->getModuleInfo($evilLinkMod)['status'] ?? true, 'getModuleInfo 必须拒绝符号链接 Config.inc.php');
    $syncRes = (new ModuleMenuSynchronizer($evilLinkMod))->analyze();
    assertModSecSame(false, $syncRes['status'] ?? true, 'ModuleMenuSynchronizer 必须拒绝符号链接 install/Menu.php');
    assertModSecSame(false, file_exists($evilIncludeFlag), '越界符号链接 Config.inc.php 与 Menu.php 绝不可被 include 执行');

    // ==================== 3. 核心系统模块（admin/common/install）与 iscore=1 核心模块卸载保护 ====================
    $protectedModules = ['admin', 'Admin', 'common', 'install', $customCoreMod, $missingCfgCoreMod];
    $ctrlRef = new ReflectionClass(ModuleController::class);
    /** @var ModuleController $moduleCtrl */
    $moduleCtrl = $ctrlRef->newInstanceWithoutConstructor();

    foreach ($protectedModules as $mod) {
        // 3.1 ModuleUninstaller::run() 默认拒绝
        $u = new ModuleUninstaller($mod);
        $uRes = $u->run();
        assertModSecSame(false, $uRes['status'] ?? true, "ModuleUninstaller::run() 必须禁止卸载核心模块: {$mod}");

        // 3.2 ModuleService::uninstall() 默认拒绝
        $sRes = $moduleService->uninstall($mod);
        assertModSecSame(false, $sRes['status'] ?? true, "ModuleService::uninstall() 必须禁止卸载核心模块: {$mod}");

        // 3.3 后台控制器 Module::doUninstallModule() 拒绝
        $postReq = new Request();
        $postReq->withServer(['REQUEST_METHOD' => 'POST'])->withPost(['module' => $mod]);
        $app->instance('request', $postReq);
        $cRes = $moduleCtrl->doUninstallModule()->getData();
        assertModSecSame(false, $cRes['status'] ?? true, "Module::doUninstallModule() 必须禁止卸载核心模块: {$mod}");
    }

    // 确认核心模块及其菜单、权限均毫发无损
    assertModSecSame(1, (int) Db::name('module')->where('module', 'Admin')->count(), 'Admin 模块记录必须完好');
    assertModSecSame(1, (int) Db::name('module')->where('module', 'Common')->count(), 'Common 模块记录必须完好');
    assertModSecSame(1, (int) Db::name('module')->where('module', 'Install')->count(), 'Install 模块记录必须完好');
    assertModSecSame(1, (int) Db::name('module')->where('module', ucwords($customCoreMod))->count(), 'iscore=1 自定义核心模块记录必须完好');
    assertModSecSame(1, (int) Db::name('module')->where('module', ucwords($missingCfgCoreMod))->count(), '无 Config.inc.php 的 iscore=1 数据库核心模块记录必须完好');
    assertModSecSame(1, (int) Db::name('menu')->where('app', 'admin')->count(), 'admin 菜单记录必须完好');
    assertModSecSame(1, (int) Db::name('access')->where('app', 'admin')->count(), 'admin 权限记录必须完好');
    assertModSecSame(1, (int) Db::name('menu')->where('app', $customCoreMod)->count(), '自定义核心模块菜单必须完好');

    // 3.4 控制器 install?getDetail 与 doInstallModule 拒绝路径遍历
    $badDetailReq = new Request();
    $badDetailReq->withServer(['REQUEST_METHOD' => 'GET'])
        ->withGet(['_action' => 'getDetail', 'module' => '../admin']);
    $app->instance('request', $badDetailReq);
    assertModSecSame(false, $moduleCtrl->install()->getData()['status'] ?? true, 'Module::install getDetail 必须拒绝路径遍历');

    $badInstallReq = new Request();
    $badInstallReq->withServer(['REQUEST_METHOD' => 'POST'])
        ->withPost(['module' => '../admin']);
    $app->instance('request', $badInstallReq);
    assertModSecSame(false, $moduleCtrl->doInstallModule()->getData()['status'] ?? true, 'Module::doInstallModule 必须拒绝路径遍历');

    // 3.5 CLI 命令 ModuleUninstallCommand / ModuleInstallCommand 拦截非法模块名与核心模块
    $uninstallCmd = new ModuleUninstallCommand();
    $uninstallCmd->setApp($app);
    $installCmd = new ModuleInstallCommand();
    $installCmd->setApp($app);

    foreach (['../admin', 'admin', 'common', 'install', $customCoreMod] as $cliMod) {
        $cliInput = new Input([$cliMod, '--force']);
        $cliOutput = new Output('buffer');
        $cliExit = $uninstallCmd->run($cliInput, $cliOutput);
        assertModSecSame(1, $cliExit, "ModuleUninstallCommand 必须拒绝卸载 {$cliMod} 并返回退出码 1");
    }

    $badCliInstallExit = $installCmd->run(new Input(['../admin']), new Output('buffer'));
    assertModSecSame(1, $badCliInstallExit, 'ModuleInstallCommand 必须拒绝非法模块名 ../admin 并返回退出码 1');

    // ==================== 4. 显式内部回滚放行与普通非核心模块正常卸载 ====================
    // 4.1 显式 allowCoreModule=true（供 InstallService::cleanupFailedInstall 使用）可卸载自定义核心模块
    $rollbackRes = $moduleService->uninstall($customCoreMod, true);
    assertModSecSame(true, $rollbackRes['status'] ?? false, '显式 allowCoreModule=true 应允许安装失败回滚卸载核心模块');
    assertModSecSame(0, (int) Db::name('module')->where('module', ucwords($customCoreMod))->count(), '显式回滚后核心模块记录应被清理');
    assertModSecSame(0, (int) Db::name('menu')->where('app', $customCoreMod)->count(), '显式回滚后核心模块菜单应被清理');

    // 4.2 行为级验证 InstallService::cleanupFailedInstall 逆序清理并显式传递 allowCoreModule=true
    $recordedCalls = [];
    $spyLifecycle = new class($recordedCalls) implements ModuleLifecycle {
        /** @var array */
        public array $calls;

        public function __construct(array &$calls)
        {
            $this->calls = &$calls;
        }

        public function install($module)
        {
            return ['status' => true, 'data' => null, 'msg' => 'ok'];
        }

        public function uninstall($module, bool $allowCoreModule = false)
        {
            $this->calls[] = ['module' => $module, 'allowCoreModule' => $allowCoreModule];
            return ['status' => true, 'data' => null, 'msg' => 'ok'];
        }
    };
    $app->instance(ModuleLifecycle::class, $spyLifecycle);
    $installService = new InstallService();
    $cleanupMethod = new ReflectionMethod(InstallService::class, 'cleanupFailedInstall');
    $cleanupMethod->setAccessible(true);
    $cleanupRes = $cleanupMethod->invoke($installService, [
        'installed_modules' => ['common', 'admin'],
    ]);
    assertModSecSame(true, $cleanupRes['status'] ?? false, 'InstallService::cleanupFailedInstall 应执行成功');
    assertModSecSame(
        [
            ['module' => 'admin', 'allowCoreModule' => true],
            ['module' => 'common', 'allowCoreModule' => true],
        ],
        $recordedCalls,
        'InstallService::cleanupFailedInstall 必须按逆序调用 uninstall 并显式传递 allowCoreModule=true'
    );

    // 4.3 普通非核心模块可通过默认路径正常卸载并清理静态资源
    $normalUninstallRes = $moduleService->uninstall($normalMod);
    assertModSecSame(true, $normalUninstallRes['status'] ?? false, '普通非核心模块应允许正常卸载');
    assertModSecSame(0, (int) Db::name('module')->where('module', ucwords($normalMod))->count(), '普通模块卸载后 module 表记录应被删除');
    assertModSecSame(0, (int) Db::name('menu')->where('app', $normalMod)->count(), '普通模块卸载后 menu 记录应被删除');
    assertModSecSame(0, (int) Db::name('access')->where('app', $normalMod)->count(), '普通模块卸载后 access 记录应被删除');
    assertModSecSame(false, is_dir($normalExtraDir), '普通模块卸载后 statics/extra 对应目录应被安全清理');

    echo "ALL TESTS PASSED: admin_module_security_protection_test\n";
} catch (\Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    restore_error_handler();
    cleanupModSecDir($customCoreDir);
    cleanupModSecDir($normalModDir);
    cleanupModSecDir($nestedSymModDir);
    cleanupModSecDir($badCopyModDir);
    cleanupModSecDir($badSqlUninstModDir);
    cleanupModSecDir($evilLinkModDir);
    cleanupModSecDir($symlinkExtraPath);
    cleanupModSecDir($nestedSymExtraDir);
    cleanupModSecDir($badCopyExtraDir);
    cleanupModSecDir($badSqlUninstExtraDir);
    cleanupModSecDir($normalExtraDir);
    if (!$extraBaseExisted && is_dir($extraBaseDir)) {
        @rmdir($extraBaseDir);
    }
    cleanupModSecDir($outsideTargetDir);
    cleanupModSecDir($tmpRuntimeDir);
}

exit($exitCode);
