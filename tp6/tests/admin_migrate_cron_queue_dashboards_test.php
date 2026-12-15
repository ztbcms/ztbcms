<?php

use app\admin\controller\AdminController;
use app\admin\controller\cron\Dashboard as CronDashboard;
use app\admin\controller\queue\Dashboard as QueueDashboard;
use app\admin\libs\module\ModuleInstaller;
use app\admin\middleware\AdminAuth;
use app\admin\service\AdminUserService;
use app\common\model\cron\CronConfigModel;
use app\common\model\cron\CronModel;
use app\common\service\cron\CronService;
use app\common\service\queue\QueueFailedJobService;
use app\common\service\queue\QueueMonitorService;
use app\common\service\queue\QueueMonitorStatService;
use app\common\subscribe\queue\QueueSubscribe;
use think\App;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;
use think\facade\Session;
use think\facade\View;
use think\Request;
use think\response\View as ViewResponse;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

$app = new App(dirname(__DIR__));
$app->initialize();
$app->http->name('admin');
$app->setAppPath($app->getBasePath() . 'admin' . DIRECTORY_SEPARATOR);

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
function assertCronQueueDashboards(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * 递归删除测试临时目录
 *
 * @param string $dir 目录路径
 * @return void
 */
function removeCronQueueTestDir(string $dir): void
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
            removeCronQueueTestDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$exitCode = 0;
$tempDir = sys_get_temp_dir() . '/ztbcms_cron_queue_dashboards_test_' . getmypid() . '_' . bin2hex(random_bytes(4));
$cacheDir = $tempDir . '/cache';

try {
    mkdir($cacheDir, 0755, true);
    configureIsolatedTestFileCache($cacheDir);

    $tp6Root = dirname(__DIR__);
    $repoRoot = dirname($tp6Root);

    // 1. 验证两个看板控制器已迁入 admin 且直接继承新 AdminController
    foreach ([CronDashboard::class, QueueDashboard::class] as $className) {
        assertCronQueueDashboards(class_exists($className), "迁移后看板控制器应存在：{$className}");
        $ref = new ReflectionClass($className);
        $parent = $ref->getParentClass();
        assertCronQueueDashboards(
            $parent !== false && $parent->getName() === AdminController::class,
            "{$className} 必须直接继承 app\\admin\\controller\\AdminController"
        );
    }

    // 2. 验证旧 common 看板控制器与视图已移除，底层调度/队列核心服务与模型完整保留在 common
    $removedLegacyFiles = [
        $tp6Root . '/app/common/controller/cron/Dashboard.php',
        $tp6Root . '/app/common/controller/queue/Dashboard.php',
        $tp6Root . '/app/common/view/cron/dashboard/index.php',
        $tp6Root . '/app/common/view/cron/dashboard/cron.php',
        $tp6Root . '/app/common/view/cron/dashboard/addOrEditCron.php',
        $tp6Root . '/app/common/view/cron/dashboard/schedulingLog.php',
        $tp6Root . '/app/common/view/cron/dashboard/cronLog.php',
        $tp6Root . '/app/common/view/queue/dashboard/index.php',
        $tp6Root . '/app/common/view/queue/dashboard/monitorLog.php',
        $tp6Root . '/app/common/view/queue/dashboard/monitorDetail.php',
        $tp6Root . '/app/common/view/queue/dashboard/failedJobs.php',
        $tp6Root . '/app/common/view/queue/dashboard/failedJobDetail.php',
    ];
    foreach ($removedLegacyFiles as $legacyFile) {
        assertCronQueueDashboards(!file_exists($legacyFile), "旧文件应已迁出：{$legacyFile}");
    }

    foreach ([
        CronService::class,
        CronModel::class,
        CronConfigModel::class,
        QueueFailedJobService::class,
        QueueMonitorService::class,
        QueueMonitorStatService::class,
        QueueSubscribe::class,
    ] as $commonClass) {
        assertCronQueueDashboards(class_exists($commonClass), "底层调度/队列核心类应保留在 common：{$commonClass}");
    }

    // 3. 验证全部 10 个视图已迁入 admin 且不再包含旧 /common/{cron,queue}.dashboard 路由
    $migratedViews = [
        $tp6Root . '/app/admin/view/cron/dashboard/index.php'           => '/admin/cron.dashboard/index',
        $tp6Root . '/app/admin/view/cron/dashboard/cron.php'            => '/admin/cron.dashboard/cron',
        $tp6Root . '/app/admin/view/cron/dashboard/addOrEditCron.php'   => '/admin/cron.dashboard/addOrEditCron',
        $tp6Root . '/app/admin/view/cron/dashboard/schedulingLog.php'   => '/admin/cron.dashboard/schedulingLog',
        $tp6Root . '/app/admin/view/cron/dashboard/cronLog.php'         => '/admin/cron.dashboard/cronLog',
        $tp6Root . '/app/admin/view/queue/dashboard/index.php'          => '/admin/queue.dashboard/index',
        $tp6Root . '/app/admin/view/queue/dashboard/monitorLog.php'     => '/admin/queue.dashboard/monitorLog',
        $tp6Root . '/app/admin/view/queue/dashboard/monitorDetail.php'  => '/admin/queue.dashboard/monitorDetail',
        $tp6Root . '/app/admin/view/queue/dashboard/failedJobs.php'     => '/admin/queue.dashboard/failedJobs',
        $tp6Root . '/app/admin/view/queue/dashboard/failedJobDetail.php' => '/admin/queue.dashboard/failedJobDetail',
    ];
    foreach ($migratedViews as $viewPath => $expectedRoute) {
        assertCronQueueDashboards(is_file($viewPath), "迁移后视图应存在：{$viewPath}");
        $content = (string) file_get_contents($viewPath);
        assertCronQueueDashboards(strpos($content, $expectedRoute) !== false, "{$viewPath} 应包含新路由 {$expectedRoute}");
        assertCronQueueDashboards(
            preg_match('#common/(cron|queue)\.dashboard#i', $content) === 0,
            "{$viewPath} 不应再残留旧 common 看板路由"
        );
    }

    // 验证 cron.php 权限判断全部切换至 admin（包含 runAction 与 deleteCron 独立写按钮）
    $cronView = (string) file_get_contents($tp6Root . '/app/admin/view/cron/dashboard/cron.php');
    assertCronQueueDashboards(
        strpos($cronView, "hasPermission('admin', 'cron.dashboard', 'addOrEditCron')") !== false
        && strpos($cronView, "hasPermission('admin', 'cron.dashboard', 'schedulingLog')") !== false
        && strpos($cronView, "hasPermission('admin', 'cron.dashboard', 'cronLog')") !== false
        && strpos($cronView, "hasPermission('admin', 'cron.dashboard', 'runAction')") !== false
        && strpos($cronView, "hasPermission('admin', 'cron.dashboard', 'deleteCron')") !== false
        && strpos($cronView, "/admin/cron.dashboard/runAction") !== false
        && strpos($cronView, "/admin/cron.dashboard/deleteCron") !== false
        && strpos($cronView, "hasPermission('common'") === false,
        'cron.php 全部权限按钮判断与执行/删除请求地址应已切换至 admin 独立节点'
    );

    // 验证文档路径已同步更新
    $queueDoc = (string) file_get_contents($repoRoot . '/docs/framework/components/QueueComponent.md');
    assertCronQueueDashboards(strpos($queueDoc, 'admin/queue.dashboard/index') !== false, 'QueueComponent.md 应更新为 admin/queue.dashboard/index');
    $frontendDoc = (string) file_get_contents($repoRoot . '/docs/framework/frontend/frontend.md');
    assertCronQueueDashboards(
        strpos($frontendDoc, "hasPermission('admin', 'cron.dashboard', 'addOrEditCron')") !== false
        && strpos($frontendDoc, '/admin/cron.dashboard/cronLog') !== false,
        'frontend.md 应同步更新计划任务权限与页签示例'
    );
    $routeDoc = (string) file_get_contents($repoRoot . '/docs/framework/dev-guides/RouteGuide.md');
    assertCronQueueDashboards(strpos($routeDoc, '/admin/cron.dashboard/index') !== false, 'RouteGuide.md 示例路由应更新为 /admin/cron.dashboard/index');

    // 4. 在内存 SQLite 下验证：全量菜单安装（admin + common）无重复顶层目录，且 10 个视图均可正常渲染
    Config::set([
        'default'         => 'cron_queue_dashboards_test',
        'auto_timestamp'  => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'cron_queue_dashboards_test' => [
                'type'          => 'sqlite',
                'database'      => ':memory:',
                'prefix'        => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Db::execute('CREATE TABLE config (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        varname VARCHAR(128) NOT NULL DEFAULT "",
        info VARCHAR(255) NOT NULL DEFAULT "",
        groupid INTEGER NOT NULL DEFAULT 1,
        value TEXT
    )');
    Db::name('config')->insert(['varname' => 'sitename', 'value' => 'ZTBCMS Test']);

    Db::execute('CREATE TABLE cron (
        cron_id INTEGER PRIMARY KEY AUTOINCREMENT,
        type INTEGER NOT NULL DEFAULT 0,
        subject VARCHAR(100) NOT NULL DEFAULT "",
        loop_type VARCHAR(20) NOT NULL DEFAULT "",
        loop_daytime VARCHAR(50) NOT NULL DEFAULT "",
        cron_file VARCHAR(255) NOT NULL DEFAULT "",
        isopen INTEGER NOT NULL DEFAULT 1,
        created_time INTEGER NOT NULL DEFAULT 0,
        modified_time INTEGER NOT NULL DEFAULT 0,
        next_time INTEGER NOT NULL DEFAULT 0,
        data TEXT
    )');

    Db::execute('CREATE TABLE module (
        module VARCHAR(32) PRIMARY KEY,
        modulename VARCHAR(64) NOT NULL DEFAULT "",
        disabled INTEGER NOT NULL DEFAULT 0
    )');
    Db::name('module')->insertAll([
        ['module' => 'Admin', 'modulename' => '后台管理', 'disabled' => 0],
        ['module' => 'Common', 'modulename' => '公共模块', 'disabled' => 0],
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

    // 模拟全新安装依次安装 admin 和 common 的菜单
    $adminInstaller = new ModuleInstaller('admin');
    $adminMenuRes = $adminInstaller->_installMenu('admin', ['module' => 'admin']);
    assertCronQueueDashboards(($adminMenuRes['status'] ?? false) === true, 'admin 菜单安装应成功');

    $commonInstaller = new ModuleInstaller('common');
    $commonMenuRes = $commonInstaller->_installMenu('common', ['module' => 'common']);
    assertCronQueueDashboards(($commonMenuRes['status'] ?? false) === true, 'common 空菜单安装应成功跳过');

    assertCronQueueDashboards(
        Db::name('menu')->where('parentid', 0)->where('name', '系统管理')->count() === 1,
        '全新安装后顶层“系统管理”菜单必须唯一'
    );
    assertCronQueueDashboards(
        Db::name('menu')->where('app', 'common')->count() === 0,
        '全新安装后 cms_menu 不应再注册任何 common 应用路由'
    );

    // 验证 10 个迁移后视图均可正常渲染
    $viewConfig = Config::get('view');
    $viewConfig['cache_path'] = $tempDir . '/view_cache/';
    $viewConfig['view_path'] = $tp6Root . '/app/admin/view/';
    Config::set($viewConfig, 'view');
    View::assign('_Config', ['sitename' => 'ZTBCMS Test']);

    $renderTargets = [
        [CronDashboard::class, 'cron.Dashboard', 'index', '/admin/cron.dashboard/index'],
        [CronDashboard::class, 'cron.Dashboard', 'cron', '/admin/cron.dashboard/cron'],
        [CronDashboard::class, 'cron.Dashboard', 'addOrEditCron', '/admin/cron.dashboard/addOrEditCron'],
        [CronDashboard::class, 'cron.Dashboard', 'schedulingLog', '/admin/cron.dashboard/schedulingLog'],
        [CronDashboard::class, 'cron.Dashboard', 'cronLog', '/admin/cron.dashboard/cronLog'],
        [QueueDashboard::class, 'queue.Dashboard', 'index', '/admin/queue.dashboard/index'],
        [QueueDashboard::class, 'queue.Dashboard', 'monitorLog', '/admin/queue.dashboard/monitorLog'],
        [QueueDashboard::class, 'queue.Dashboard', 'monitorDetail', '/admin/queue.dashboard/monitorDetail'],
        [QueueDashboard::class, 'queue.Dashboard', 'failedJobs', '/admin/queue.dashboard/failedJobs'],
        [QueueDashboard::class, 'queue.Dashboard', 'failedJobDetail', '/admin/queue.dashboard/failedJobDetail'],
    ];

    foreach ($renderTargets as [$controllerClass, $controllerName, $actionName, $expectedSnippet]) {
        $req = new Request();
        $req->withServer(['REQUEST_METHOD' => 'GET', 'SCRIPT_NAME' => '/index.php', 'HTTP_HOST' => 'localhost']);
        $req->setController($controllerName);
        $req->setAction($actionName);
        $app->instance('request', $req);

        $controller = new $controllerClass($app);
        $resp = $controller->$actionName($req);
        $html = $resp instanceof ViewResponse ? (string) $resp->getContent() : (string) $resp;
        assertCronQueueDashboards(
            strpos($html, $expectedSnippet) !== false,
            "渲染 {$controllerClass}::{$actionName} 失败或未包含预期内容 {$expectedSnippet}"
        );
    }

    // 5. 计划任务独立 RBAC 权限回归测试（只读列表 / 仅执行 / 仅删除 / 完整权限 + 防 POST _action 绕过）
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
    Db::execute('CREATE TABLE user (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username VARCHAR(64) NOT NULL DEFAULT "",
        role_id INTEGER NOT NULL DEFAULT 0,
        status INTEGER NOT NULL DEFAULT 1
    )');
    Db::execute('CREATE TABLE access (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        role_id INTEGER NOT NULL DEFAULT 0,
        app VARCHAR(255) NOT NULL DEFAULT "",
        controller VARCHAR(255) NOT NULL DEFAULT "",
        action VARCHAR(255) NOT NULL DEFAULT "",
        status INTEGER NOT NULL DEFAULT 1
    )');
    Db::name('role')->insertAll([
        ['id' => 2, 'name' => '仅列表只读角色', 'parentid' => 1, 'status' => 1],
        ['id' => 3, 'name' => '仅执行角色', 'parentid' => 1, 'status' => 1],
        ['id' => 4, 'name' => '仅删除角色', 'parentid' => 1, 'status' => 1],
        ['id' => 5, 'name' => '完整计划任务角色', 'parentid' => 1, 'status' => 1],
    ]);
    Db::name('user')->insertAll([
        ['id' => 102, 'username' => 'cron_readonly', 'role_id' => 2, 'status' => 1],
        ['id' => 103, 'username' => 'cron_runner', 'role_id' => 3, 'status' => 1],
        ['id' => 104, 'username' => 'cron_deleter', 'role_id' => 4, 'status' => 1],
        ['id' => 105, 'username' => 'cron_full', 'role_id' => 5, 'status' => 1],
    ]);
    Db::name('access')->insertAll([
        // 角色 2：仅任务列表只读
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'cron.dashboard', 'action' => 'cron', 'status' => 1],
        // 角色 3：列表 + 执行
        ['role_id' => 3, 'app' => 'admin', 'controller' => 'cron.dashboard', 'action' => 'cron', 'status' => 1],
        ['role_id' => 3, 'app' => 'admin', 'controller' => 'cron.dashboard', 'action' => 'runAction', 'status' => 1],
        // 角色 4：列表 + 删除
        ['role_id' => 4, 'app' => 'admin', 'controller' => 'cron.dashboard', 'action' => 'cron', 'status' => 1],
        ['role_id' => 4, 'app' => 'admin', 'controller' => 'cron.dashboard', 'action' => 'deleteCron', 'status' => 1],
        // 角色 5：完整权限
        ['role_id' => 5, 'app' => 'admin', 'controller' => 'cron.dashboard', 'action' => 'cron', 'status' => 1],
        ['role_id' => 5, 'app' => 'admin', 'controller' => 'cron.dashboard', 'action' => 'runAction', 'status' => 1],
        ['role_id' => 5, 'app' => 'admin', 'controller' => 'cron.dashboard', 'action' => 'deleteCron', 'status' => 1],
    ]);

    $seedCronId = (int) Db::name('cron')->insertGetId([
        'type'          => 0,
        'subject'       => 'RBAC测试任务',
        'loop_type'     => 'now',
        'loop_daytime'  => '0-0-5',
        'cron_file'     => 'app\\common\\cronscript\\DeleteCronLogScript',
        'isopen'        => 1,
        'created_time'  => time(),
        'modified_time' => 0,
        'next_time'     => time() + 300,
        'data'          => '',
    ]);

    $switchUser = function (int $uid, int $roleId, string $username): void {
        $ref = new ReflectionClass(AdminUserService::class);
        $prop = $ref->getProperty('userInfo');
        $prop->setAccessible(true);
        $prop->setValue(null, []);
        Session::set(AdminUserService::KEY_USER_ID, $uid);
        Session::set(AdminUserService::KEY_USER_INFO, [
            'id'       => $uid,
            'role_id'  => $roleId,
            'username' => $username,
            'status'   => 1,
        ]);
        Cache::clear();
    };

    $checkAdminAuth = function (string $action, string $method = 'POST') use ($app): bool {
        $req = new Request();
        $req->withServer(['REQUEST_METHOD' => $method, 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $req->setController('cron.Dashboard');
        $req->setAction($action);
        $req->noNeedLogin = [];
        $req->noNeedPermission = [];
        $app->instance('request', $req);

        $passed = false;
        $auth = new AdminAuth();
        $auth->handle($req, function () use (&$passed) {
            $passed = true;
            return json(['status' => true]);
        });
        return $passed;
    };

    // 5.1 只读角色：仅允许 cron，拒绝 runAction 与 deleteCron；通过 cron POST _action 绕过必须返回 405 且数据不变
    $switchUser(102, 2, 'cron_readonly');
    assertCronQueueDashboards($checkAdminAuth('cron', 'GET') === true, '只读角色应允许访问 cron 列表');
    assertCronQueueDashboards($checkAdminAuth('runAction', 'POST') === false, '只读角色必须被拒绝访问 runAction');
    assertCronQueueDashboards($checkAdminAuth('deleteCron', 'POST') === false, '只读角色必须被拒绝访问 deleteCron');

    $cronCtrl = new CronDashboard($app);
    foreach (['runAction', 'deleteCron'] as $bypassAction) {
        $bypassReq = new Request();
        $bypassReq->withServer(['REQUEST_METHOD' => 'POST'])
            ->withPost(['_action' => $bypassAction, 'cron_id' => $seedCronId]);
        $bypassReq->setMethod('POST');
        $app->instance('request', $bypassReq);
        $bypassResp = $cronCtrl->cron($bypassReq);
        assertCronQueueDashboards(
            $bypassResp->getCode() === 405,
            "向 cron() 发送 POST _action={$bypassAction} 必须返回 405 拒绝写操作"
        );
    }
    assertCronQueueDashboards(Db::name('cron')->where('cron_id', $seedCronId)->count() === 1, '被拒后计划任务数据必须保持不变');

    // 只读角色渲染 cron.php 不应输出立即执行与删除按钮
    $roRenderReq = new Request();
    $roRenderReq->withServer(['REQUEST_METHOD' => 'GET', 'SCRIPT_NAME' => '/index.php', 'HTTP_HOST' => 'localhost']);
    $roRenderReq->setController('cron.Dashboard');
    $roRenderReq->setAction('cron');
    $app->instance('request', $roRenderReq);
    $roHtml = (string) $cronCtrl->cron($roRenderReq);
    assertCronQueueDashboards(
        strpos($roHtml, '立即执行') === false && strpos($roHtml, '@click="deleteCron(') === false,
        '只读角色渲染 cron.php 时不得展示立即执行与删除按钮'
    );

    // 5.2 仅执行角色：允许 runAction，拒绝 deleteCron
    $switchUser(103, 3, 'cron_runner');
    assertCronQueueDashboards($checkAdminAuth('runAction', 'POST') === true, '仅执行角色应允许访问 runAction');
    assertCronQueueDashboards($checkAdminAuth('deleteCron', 'POST') === false, '仅执行角色必须被拒绝访问 deleteCron');

    // 5.3 仅删除角色：允许 deleteCron，拒绝 runAction
    $switchUser(104, 4, 'cron_deleter');
    assertCronQueueDashboards($checkAdminAuth('runAction', 'POST') === false, '仅删除角色必须被拒绝访问 runAction');
    assertCronQueueDashboards($checkAdminAuth('deleteCron', 'POST') === true, '仅删除角色应允许访问 deleteCron');

    // 5.4 完整权限角色：允许 runAction 与 deleteCron，页面展示两个按钮且可正常删除任务
    $switchUser(105, 5, 'cron_full');
    assertCronQueueDashboards($checkAdminAuth('runAction', 'POST') === true, '完整权限角色应允许 runAction');
    assertCronQueueDashboards($checkAdminAuth('deleteCron', 'POST') === true, '完整权限角色应允许 deleteCron');
    $fullHtml = (string) $cronCtrl->cron($roRenderReq);
    assertCronQueueDashboards(
        strpos($fullHtml, '立即执行') !== false && strpos($fullHtml, '@click="deleteCron(') !== false,
        '完整权限角色渲染 cron.php 应展示立即执行与删除按钮'
    );
    $delReq = new Request();
    $delReq->withServer(['REQUEST_METHOD' => 'POST'])->withPost(['cron_id' => $seedCronId]);
    $delReq->setMethod('POST');
    $app->instance('request', $delReq);
    $delRes = $cronCtrl->deleteCron($delReq);
    assertCronQueueDashboards(
        ($delRes['status'] ?? false) === true && Db::name('cron')->where('cron_id', $seedCronId)->count() === 0,
        '授权角色通过独立 POST deleteCron 应成功删除任务'
    );

    echo "admin_migrate_cron_queue_dashboards_test passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . PHP_EOL . $e->getTraceAsString() . PHP_EOL);
    $exitCode = 1;
} finally {
    restore_error_handler();
    removeCronQueueTestDir($tempDir);
}

exit($exitCode);
