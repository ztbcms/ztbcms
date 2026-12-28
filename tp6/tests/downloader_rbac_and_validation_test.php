<?php

use think\App;
use think\facade\Cache;
use think\facade\Config as ThinkConfig;
use think\facade\Db;
use think\facade\Session;
use think\Request;
use think\Response;

use app\admin\middleware\AdminAuth;
use app\admin\model\MenuModel;
use app\admin\service\AdminConfigService;
use app\admin\service\AdminUserService;
use app\admin\service\RbacService;
use app\common\libs\helper\PaginationHelper;
use app\downloader\controller\Config as DownloaderConfigController;
use app\downloader\controller\Log as DownloaderLogController;
use app\downloader\controller\Panel as DownloaderPanelController;
use app\downloader\model\DownloaderModel;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';
require_once dirname(__DIR__) . '/database/migrations/20261229000000_split_downloader_write_permissions.php';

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
 * @param string $message   失败说明
 * @return void
 */
function assertDlRbacTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

/**
 * 断言两值严格相等
 *
 * @param mixed  $expected 预期值
 * @param mixed  $actual   实际值
 * @param string $message  失败说明
 * @return void
 */
function assertDlRbacSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            '断言失败: ' . $message . ' | 预期: ' . var_export($expected, true) . ' | 实际: ' . var_export($actual, true)
        );
    }
}

/**
 * 递归删除测试临时目录
 *
 * @param string $dir 目录路径
 * @return string|null
 */
function cleanupDlRbacDir(string $dir): ?string
{
    if (!is_dir($dir)) {
        return null;
    }
    $items = scandir($dir);
    if (!is_array($items)) {
        return '无法读取目录: ' . $dir;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path) && !is_link($path)) {
            $err = cleanupDlRbacDir($path);
            if ($err !== null) {
                return $err;
            }
        } elseif (!unlink($path)) {
            return '无法删除文件: ' . $path;
        }
    }
    if (!rmdir($dir)) {
        return '无法删除目录: ' . $dir;
    }
    return is_dir($dir) ? ('目录删除后仍存在: ' . $dir) : null;
}

/**
 * 适配 SQLite 内存库的迁移子类
 */
class TestableSplitDownloaderWritePermissions extends SplitDownloaderWritePermissions
{
    /**
     * 检查 SQLite 表是否存在
     *
     * @param string $tableName 表名
     * @return bool
     */
    public function hasTable(string $tableName): bool
    {
        $rows = Db::query("SELECT name FROM sqlite_master WHERE type='table' AND name = ?", [$tableName]);
        return !empty($rows);
    }
}

/**
 * 重置登录态静态缓存
 *
 * @return void
 */
function resetDlRbacAuth(): void
{
    $ref = new ReflectionClass(AdminUserService::class);
    $prop = $ref->getProperty('userInfo');
    $prop->setAccessible(true);
    $prop->setValue(null, []);
    Session::clear();
}

/**
 * 经过 AdminAuth 调度 downloader 控制器动作
 *
 * @param App         $app             应用实例
 * @param string      $controllerClass 控制器类名
 * @param string      $controllerName  控制器路由名（Config/Log/Panel）
 * @param string      $rawMethod       原始 HTTP 方法
 * @param string      $action          动作名
 * @param array       $get             GET 参数
 * @param array       $post            POST 参数
 * @param int         $loginUserId     登录用户 ID
 * @param string|null $resolvedMethod  解析后 HTTP 方法（用于模拟 _method / X-HTTP-Method-Override 绕过）
 * @return Response
 */
function dispatchDlAction(
    App $app,
    string $controllerClass,
    string $controllerName,
    string $rawMethod,
    string $action,
    array $get,
    array $post,
    int $loginUserId,
    ?string $resolvedMethod = null
): Response {
    resetDlRbacAuth();
    Session::set(AdminUserService::KEY_USER_ID, $loginUserId);

    $baseUrl = '/downloader/' . $controllerName . '/' . $action;
    $request = new Request();
    $request->withServer([
        'REQUEST_METHOD'        => strtoupper($rawMethod),
        'REMOTE_ADDR'           => '127.0.0.1',
        'HTTP_HOST'             => 'localhost',
        'REQUEST_URI'           => $baseUrl,
        'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
    ])->withGet($get)->withPost($post);
    $request->setMethod(strtoupper($resolvedMethod ?? $rawMethod));
    $request->setController($controllerName);
    $request->setAction($action);
    $request->setBaseUrl($baseUrl);
    $request->noNeedLogin = [];
    $request->noNeedPermission = [];
    $app->instance('request', $request);

    $ref = new ReflectionClass($controllerClass);
    $controller = $ref->newInstanceWithoutConstructor();

    return (new AdminAuth())->handle($request, function () use ($controller, $action, $request): Response {
        $result = $controller->{$action}($request);
        if ($result instanceof Response) {
            return $result;
        }
        if (is_array($result)) {
            return json($result);
        }
        return Response::create((string) $result, 'html');
    });
}

/**
 * 解码 JSON 响应内容
 *
 * @param Response $response 响应对象
 * @return array
 */
function decodeDlJson(Response $response): array
{
    $data = json_decode($response->getContent(), true);
    assertDlRbacTrue(is_array($data), '响应必须为合法 JSON，实际内容: ' . $response->getContent());
    return $data;
}

$tempDir = sys_get_temp_dir() . '/ztbcms_downloader_rbac_test_' . getmypid() . '_' . uniqid('', true);
$cacheDir = $tempDir . '/cache';
$cacheConfigured = false;
$exitCode = 0;

try {
    mkdir($cacheDir, 0755, true);

    $app = new App(dirname(__DIR__));
    $app->setRuntimePath($tempDir . '/runtime/');
    $app->initialize();
    $app->http->name('downloader');
    $app->setAppPath($app->getBasePath() . 'downloader' . DIRECTORY_SEPARATOR);
    configureIsolatedTestFileCache($cacheDir);
    $cacheConfigured = true;

    ThinkConfig::set([
        'default'         => 'downloader_rbac_test',
        'auto_timestamp'  => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'downloader_rbac_test' => [
                'type'          => 'sqlite',
                'database'      => ':memory:',
                'prefix'        => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    // 初始化表结构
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
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        role_id INTEGER NOT NULL,
        app VARCHAR(64) NOT NULL DEFAULT "",
        controller VARCHAR(64) NOT NULL DEFAULT "",
        action VARCHAR(64) NOT NULL DEFAULT "",
        status INTEGER NOT NULL DEFAULT 1
    )');
    Db::execute('CREATE TABLE menu (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name VARCHAR(50) NOT NULL DEFAULT "",
        parentid INTEGER NOT NULL DEFAULT 0,
        app VARCHAR(255) NOT NULL DEFAULT "",
        controller VARCHAR(255) NOT NULL DEFAULT "",
        action VARCHAR(255) NOT NULL DEFAULT "",
        parameter VARCHAR(255) NOT NULL DEFAULT "",
        type INTEGER NOT NULL DEFAULT 1,
        status INTEGER NOT NULL DEFAULT 0,
        remark VARCHAR(255) NOT NULL DEFAULT "",
        listorder INTEGER NOT NULL DEFAULT 0,
        icon VARCHAR(255) NOT NULL DEFAULT ""
    )');
    Db::execute('CREATE TABLE config (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        varname VARCHAR(128) NOT NULL UNIQUE DEFAULT "",
        info VARCHAR(255) NOT NULL DEFAULT "",
        groupid INTEGER NOT NULL DEFAULT 1,
        value TEXT
    )');
    Db::execute('CREATE TABLE downloader (
        downloader_id INTEGER PRIMARY KEY AUTOINCREMENT,
        downloader_url VARCHAR(512) NOT NULL DEFAULT "",
        downloader_url_hash VARCHAR(64) NOT NULL DEFAULT "",
        downloader_state INTEGER NOT NULL DEFAULT 10,
        downloader_result VARCHAR(255) NOT NULL DEFAULT "",
        downloader_implement_num INTEGER NOT NULL DEFAULT 0,
        downloader_next_implement_time INTEGER NOT NULL DEFAULT 0,
        downloader_duration INTEGER NOT NULL DEFAULT 0,
        process_start_time INTEGER NOT NULL DEFAULT 0,
        process_end_time INTEGER NOT NULL DEFAULT 0,
        file_name VARCHAR(255) NOT NULL DEFAULT "",
        file_path VARCHAR(255) NOT NULL DEFAULT "",
        file_url VARCHAR(255) NOT NULL DEFAULT "",
        file_thumb VARCHAR(255) NOT NULL DEFAULT "",
        file_hash VARCHAR(64) NOT NULL DEFAULT "",
        file_size INTEGER NOT NULL DEFAULT 0,
        file_ext VARCHAR(32) NOT NULL DEFAULT "",
        create_time INTEGER NOT NULL DEFAULT 0,
        update_time INTEGER NOT NULL DEFAULT 0,
        delete_time INTEGER NOT NULL DEFAULT 0
    )');

    // 预置角色与管理员：角色 1 超级管理员；角色 2 只读查看角色；角色 3 拥有完整写权限角色；角色 4 仅拥有 Panel/submit 与 Log/implement
    Db::name('role')->insertAll([
        ['id' => 1, 'name' => '超级管理员', 'status' => 1],
        ['id' => 2, 'name' => '下载中心只读角色', 'status' => 1],
        ['id' => 3, 'name' => '下载中心读写角色', 'status' => 1],
        ['id' => 4, 'name' => '下载中心部分写权限角色', 'status' => 1],
    ]);
    Db::name('user')->insertAll([
        ['id' => 1, 'username' => 'admin', 'role_id' => 1, 'status' => 1],
        ['id' => 2, 'username' => 'viewer', 'role_id' => 2, 'status' => 1],
        ['id' => 3, 'username' => 'operator', 'role_id' => 3, 'status' => 1],
        ['id' => 4, 'username' => 'partial', 'role_id' => 4, 'status' => 1],
    ]);
    Db::name('access')->insertAll([
        // 只读角色仅拥有 index 权限
        ['role_id' => 2, 'app' => 'downloader', 'controller' => 'Config', 'action' => 'index', 'status' => 1],
        ['role_id' => 2, 'app' => 'downloader', 'controller' => 'Log', 'action' => 'index', 'status' => 1],
        ['role_id' => 2, 'app' => 'downloader', 'controller' => 'Panel', 'action' => 'index', 'status' => 1],
        // 读写角色拥有全部写权限
        ['role_id' => 3, 'app' => 'downloader', 'controller' => 'Config', 'action' => 'index', 'status' => 1],
        ['role_id' => 3, 'app' => 'downloader', 'controller' => 'Config', 'action' => 'save', 'status' => 1],
        ['role_id' => 3, 'app' => 'downloader', 'controller' => 'Log', 'action' => 'index', 'status' => 1],
        ['role_id' => 3, 'app' => 'downloader', 'controller' => 'Log', 'action' => 'implement', 'status' => 1],
        ['role_id' => 3, 'app' => 'downloader', 'controller' => 'Log', 'action' => 'retry', 'status' => 1],
        ['role_id' => 3, 'app' => 'downloader', 'controller' => 'Log', 'action' => 'delete', 'status' => 1],
        ['role_id' => 3, 'app' => 'downloader', 'controller' => 'Panel', 'action' => 'index', 'status' => 1],
        ['role_id' => 3, 'app' => 'downloader', 'controller' => 'Panel', 'action' => 'submit', 'status' => 1],
        ['role_id' => 3, 'app' => 'downloader', 'controller' => 'Panel', 'action' => 'implement', 'status' => 1],
        ['role_id' => 3, 'app' => 'downloader', 'controller' => 'Panel', 'action' => 'retry', 'status' => 1],
        ['role_id' => 3, 'app' => 'downloader', 'controller' => 'Panel', 'action' => 'delete', 'status' => 1],
        // 部分写权限角色：仅拥有 Panel/index + Panel/submit（无 Panel/retry）及 Log/index + Log/implement（无 Log/delete）
        ['role_id' => 4, 'app' => 'downloader', 'controller' => 'Panel', 'action' => 'index', 'status' => 1],
        ['role_id' => 4, 'app' => 'downloader', 'controller' => 'Panel', 'action' => 'submit', 'status' => 1],
        ['role_id' => 4, 'app' => 'downloader', 'controller' => 'Log', 'action' => 'index', 'status' => 1],
        ['role_id' => 4, 'app' => 'downloader', 'controller' => 'Log', 'action' => 'implement', 'status' => 1],
    ]);

    Db::name('config')->insertAll([
        ['varname' => 'downloader_retry_switch', 'info' => '重试开关', 'groupid' => 1, 'value' => '0'],
        ['varname' => 'downloader_retry_num', 'info' => '重试次数', 'groupid' => 1, 'value' => '3'],
        ['varname' => 'downloader_timeout', 'info' => '超时时间', 'groupid' => 1, 'value' => '300'],
        ['varname' => 'downloader_domain', 'info' => '访问域名', 'groupid' => 1, 'value' => ''],
    ]);

    // 插入 120 条测试记录用于验证分页上限与 downloader_ids 筛选
    $seedRows = [];
    $baseTime = 1700000000;
    for ($i = 1; $i <= 120; $i++) {
        $seedRows[] = [
            'downloader_url'      => 'https://example.com/file_' . $i . '.png',
            'downloader_url_hash' => md5('https://example.com/file_' . $i . '.png'),
            'downloader_state'    => $i % 2 === 0 ? DownloaderModel::STATE_SUCCESS : DownloaderModel::STATE_WAIT,
            'downloader_result'   => '',
            'file_name'           => 'file_' . $i . '.png',
            'create_time'         => $baseTime + $i,
            'update_time'         => $baseTime + $i,
        ];
    }
    Db::name('downloader')->insertAll($seedRows);

    // -------------------------------------------------------------------------
    // 1. 测试 Menu.php 安装结果及增量迁移脚本
    // -------------------------------------------------------------------------
    $migration = new TestableSplitDownloaderWritePermissions('sqlite', '20261229000000');
    // 1.1 未安装 downloader 模块时迁移不写入任何菜单
    $migration->up();
    assertDlRbacSame(0, (int) Db::name('menu')->where('app', 'downloader')->count(), '未安装 downloader 时迁移不应写入菜单');

    // 1.2 写入默认“模块”父菜单后安装 downloader/install/Menu.php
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
    $downloaderMenu = include dirname(__DIR__) . '/app/downloader/install/Menu.php';
    $installRes = (new MenuModel())->installModuleMenu($downloaderMenu, ['modulename' => '下载中心']);
    assertDlRbacSame(true, $installRes['status'], 'downloader Menu.php 安装应成功');

    $dlRoot = Db::name('menu')->where('app', 'downloader')->where('type', 0)->find();
    assertDlRbacTrue(is_array($dlRoot) && (int) $dlRoot['parentid'] === 54, 'downloader 顶层菜单应挂载至默认父菜单 54');
    assertDlRbacSame(3, (int) Db::name('menu')->where('parentid', (int) $dlRoot['id'])->count(), '顶层节点下仍保留 3 个直接子菜单');

    $expectedWriteNodes = [
        ['Config', 'save'],
        ['Panel', 'submit'],
        ['Panel', 'implement'],
        ['Panel', 'retry'],
        ['Panel', 'delete'],
        ['Log', 'implement'],
        ['Log', 'retry'],
        ['Log', 'delete'],
    ];
    foreach ($expectedWriteNodes as [$ctrl, $act]) {
        $node = Db::name('menu')
            ->where('app', 'downloader')
            ->where('controller', $ctrl)
            ->where('action', $act)
            ->where('type', 1)
            ->find();
        assertDlRbacTrue(is_array($node) && (int) $node['status'] === 0, "Menu.php 必须注册隐藏权限节点 downloader/{$ctrl}/{$act}");
    }

    // 1.3 验证存量站点（仅旧 3 个菜单）执行迁移 up/幂等/down 精准回滚
    Db::name('menu')->where('app', 'downloader')->where('status', 0)->delete();
    // 人工添加一个既有节点验证 down() 不会误删
    Db::name('menu')->insert([
        'name'       => '手工保存配置节点',
        'parentid'   => (int) Db::name('menu')->where('app', 'downloader')->where('controller', 'Config')->where('action', 'index')->value('id'),
        'app'        => 'downloader',
        'controller' => 'Config',
        'action'     => 'save',
        'type'       => 1,
        'status'     => 0,
        'remark'     => 'manual',
    ]);
    $migration->up();
    $migration->up(); // 幂等重复执行
    assertDlRbacSame(
        1,
        (int) Db::name('menu')->where('app', 'downloader')->where('controller', 'Config')->where('action', 'save')->count(),
        '迁移应对已存在的 Config/save 保持幂等不重复插入'
    );
    assertDlRbacSame(
        7,
        (int) Db::name('menu')->where('remark', SplitDownloaderWritePermissions::MIGRATION_REMARK_TAG)->count(),
        '迁移应补齐其余 7 个写权限节点'
    );
    $migration->down();
    assertDlRbacSame(
        0,
        (int) Db::name('menu')->where('remark', SplitDownloaderWritePermissions::MIGRATION_REMARK_TAG)->count(),
        '迁移 down() 应清理本次创建的 7 个节点'
    );
    assertDlRbacSame(
        1,
        (int) Db::name('menu')->where('app', 'downloader')->where('controller', 'Config')->where('action', 'save')->where('remark', 'manual')->count(),
        '迁移 down() 不得误删手工既有节点'
    );

    // -------------------------------------------------------------------------
    // 2. RBAC 权限隔离与严格 HTTP 方法校验（含 _method / Override 防绕过）
    // -------------------------------------------------------------------------
    Cache::tag(RbacService::CacheTagName)->clear();

    // 2.1 只读角色可 GET 访问三个 index 查询接口
    $res = dispatchDlAction($app, DownloaderConfigController::class, 'Config', 'GET', 'index', ['_action' => 'getDetail'], [], 2);
    assertDlRbacSame(200, $res->getCode(), '只读角色 GET Config/index?_action=getDetail 应成功');
    assertDlRbacSame(true, decodeDlJson($res)['status'], '只读角色应能获取下载配置详情');

    $res = dispatchDlAction($app, DownloaderLogController::class, 'Log', 'GET', 'index', ['_action' => 'list'], [], 2);
    assertDlRbacSame(200, $res->getCode(), '只读角色 GET Log/index?_action=list 应成功');
    assertDlRbacSame(true, decodeDlJson($res)['status'], '只读角色应能查询下载记录');

    $res = dispatchDlAction($app, DownloaderPanelController::class, 'Panel', 'GET', 'index', ['_action' => 'list'], [], 2);
    assertDlRbacSame(200, $res->getCode(), '只读角色 GET Panel/index?_action=list 应成功');
    assertDlRbacSame(true, decodeDlJson($res)['status'], '只读角色应能查询下载中心列表');

    // 2.2 只读角色访问任意 POST index（试图走旧 _action 写操作）返回 405
    foreach ([
        [DownloaderConfigController::class, 'Config', ['downloader_domain' => 'http://evil.com']],
        [DownloaderLogController::class, 'Log', ['_action' => 'delete', 'downloader_id' => 1]],
        [DownloaderPanelController::class, 'Panel', ['_action' => 'submit', 'url' => 'https://example.com/a.png']],
    ] as [$cls, $ctrl, $post]) {
        $resp = dispatchDlAction($app, $cls, $ctrl, 'POST', 'index', [], $post, 2);
        assertDlRbacSame(405, $resp->getCode(), "POST {$ctrl}/index 必须返回 405");
        assertDlRbacSame(false, decodeDlJson($resp)['status'], "POST {$ctrl}/index 必须被拒绝");
    }

    // 2.3 只读角色调用全部 8 个独立写接口均被 AdminAuth RBAC 拦截（非 200 或 status=false 无权限）
    foreach ([
        [DownloaderConfigController::class, 'Config', 'save', ['downloader_retry_switch' => '0', 'downloader_retry_num' => '0', 'downloader_timeout' => '300', 'downloader_domain' => '']],
        [DownloaderLogController::class, 'Log', 'implement', ['downloader_id' => 1]],
        [DownloaderLogController::class, 'Log', 'retry', ['downloader_id' => 1]],
        [DownloaderLogController::class, 'Log', 'delete', ['downloader_id' => 1]],
        [DownloaderPanelController::class, 'Panel', 'submit', ['url' => 'https://example.com/a.png']],
        [DownloaderPanelController::class, 'Panel', 'implement', ['downloader_id' => 1]],
        [DownloaderPanelController::class, 'Panel', 'retry', ['downloader_id' => 1]],
        [DownloaderPanelController::class, 'Panel', 'delete', ['downloader_id' => 1]],
    ] as [$cls, $ctrl, $act, $post]) {
        $resp = dispatchDlAction($app, $cls, $ctrl, 'POST', $act, [], $post, 2);
        $body = decodeDlJson($resp);
        assertDlRbacSame(false, $body['status'], "只读角色调用 {$ctrl}/{$act} 必须被 RBAC 拒绝");
    }

    // 2.4 有权限角色用 GET 或方法覆盖绕过访问 POST 写接口必须返回 405
    foreach ([
        [DownloaderConfigController::class, 'Config', 'save'],
        [DownloaderLogController::class, 'Log', 'implement'],
        [DownloaderLogController::class, 'Log', 'retry'],
        [DownloaderLogController::class, 'Log', 'delete'],
        [DownloaderPanelController::class, 'Panel', 'submit'],
        [DownloaderPanelController::class, 'Panel', 'implement'],
        [DownloaderPanelController::class, 'Panel', 'retry'],
        [DownloaderPanelController::class, 'Panel', 'delete'],
    ] as [$cls, $ctrl, $act]) {
        $respGet = dispatchDlAction($app, $cls, $ctrl, 'GET', $act, [], [], 3);
        assertDlRbacSame(405, $respGet->getCode(), "GET {$ctrl}/{$act} 必须返回 405");
        $respOverride = dispatchDlAction($app, $cls, $ctrl, 'GET', $act, [], [], 3, 'POST');
        assertDlRbacSame(405, $respOverride->getCode(), "GET 伪装 POST 访问 {$ctrl}/{$act} 必须返回 405");
    }
    // index 方法同样防 POST 伪装 GET 绕过
    $respFakeGet = dispatchDlAction($app, DownloaderConfigController::class, 'Config', 'POST', 'index', ['_action' => 'getDetail'], [], 3, 'GET');
    assertDlRbacSame(405, $respFakeGet->getCode(), 'POST 伪装 GET 访问 Config/index 必须返回 405');

    // 2.5 细粒度授权隔离：仅授 Panel/submit（无 Panel/retry）提交已有失败记录 URL 时不得触发重试，状态保持不变
    $failedUrl = 'https://93.184.216.34/already_failed.png';
    $failedId = (int) Db::name('downloader')->insertGetId([
        'downloader_url'      => $failedUrl,
        'downloader_url_hash' => md5($failedUrl),
        'downloader_state'    => DownloaderModel::STATE_FAIL,
        'downloader_result'   => '历史下载失败',
        'process_start_time'  => 1700001000,
        'process_end_time'    => 1700001010,
        'create_time'         => 1700001000,
        'update_time'         => 1700001010,
    ]);
    $partialSubmitResp = dispatchDlAction($app, DownloaderPanelController::class, 'Panel', 'POST', 'submit', [], [
        'url' => $failedUrl,
    ], 4);
    $partialSubmitBody = decodeDlJson($partialSubmitResp);
    assertDlRbacSame(false, $partialSubmitBody['status'], '仅有 Panel/submit 无 Panel/retry 权限的角色提交失败 URL 不得触发重试');
    $failedAfter = Db::name('downloader')->where('downloader_id', $failedId)->find();
    assertDlRbacSame(DownloaderModel::STATE_FAIL, (int) $failedAfter['downloader_state'], '拒绝重试后失败任务状态必须保持 STATE_FAIL');
    assertDlRbacSame('历史下载失败', (string) $failedAfter['downloader_result'], '拒绝重试后失败任务原因不得被篡改');
    assertDlRbacSame(1700001000, (int) $failedAfter['process_start_time'], '拒绝重试后 process_start_time 不得被清零');

    // 仅授 Log/implement 无 Log/delete 权限的角色调用 Log/delete 必须被 RBAC 拒绝
    $partialDeleteResp = dispatchDlAction($app, DownloaderLogController::class, 'Log', 'POST', 'delete', [], [
        'downloader_id' => $failedId,
    ], 4);
    assertDlRbacSame(false, decodeDlJson($partialDeleteResp)['status'], '仅有 Log/implement 无 Log/delete 权限的角色不得删除记录');
    assertDlRbacSame(1, (int) Db::name('downloader')->where('downloader_id', $failedId)->count(), '被拒绝删除的记录应仍存在');

    // -------------------------------------------------------------------------
    // 3. Config::save 域名协议校验（防 XSS）、畸形端口/非法 IPv4 与数值参数范围校验
    // -------------------------------------------------------------------------
    // 先保存一个已知合法配置用于断言非法输入不会覆写配置
    $baselineSaveResp = dispatchDlAction($app, DownloaderConfigController::class, 'Config', 'POST', 'save', [], [
        'downloader_retry_switch' => '1',
        'downloader_retry_num'    => '3',
        'downloader_timeout'      => '300',
        'downloader_domain'       => 'https://baseline.example.com',
    ], 3);
    assertDlRbacSame(true, decodeDlJson($baselineSaveResp)['status'], '预置合法配置应成功');

    $invalidDomains = [
        'javascript:alert(1)',
        'JAVASCRIPT:alert(1)',
        'data:text/html,<script>alert(1)</script>',
        'ftp://example.com',
        '//evil.com',
        'http://user:pass@example.com',
        'http://example.com/subpath',
        'http://example.com?a=1',
        'http://example.com#frag',
        'http://example.com" onclick="alert(1)',
        "http://example.com\nX-Injected: 1",
        'https://example.com:12ab',
        'http://example.com:+80',
        'http://example.com:080',
        'http://example.com:0',
        'http://example.com:99999',
        'http://999.999.999.999',
        'http://1.2.3.4.5',
        'http://foo.123',
        'http://bad_host',
        ['http://example.com'],
    ];
    foreach ($invalidDomains as $badDomain) {
        $resp = dispatchDlAction($app, DownloaderConfigController::class, 'Config', 'POST', 'save', [], [
            'downloader_retry_switch' => '1',
            'downloader_retry_num'    => '3',
            'downloader_timeout'      => '300',
            'downloader_domain'       => $badDomain,
        ], 3);
        $body = decodeDlJson($resp);
        assertDlRbacSame(false, $body['status'], '非法域名必须被拒绝: ' . var_export($badDomain, true));
        assertDlRbacSame(
            'https://baseline.example.com',
            AdminConfigService::getInstance()->getConfig('downloader_domain', false)['data'],
            '非法域名保存失败后原配置不得被篡改: ' . var_export($badDomain, true)
        );
    }

    // 非法数值参数
    $invalidConfigs = [
        ['downloader_retry_switch' => '2', 'downloader_retry_num' => '3', 'downloader_timeout' => '300', 'downloader_domain' => ''],
        ['downloader_retry_switch' => ['1'], 'downloader_retry_num' => '3', 'downloader_timeout' => '300', 'downloader_domain' => ''],
        ['downloader_retry_switch' => '1', 'downloader_retry_num' => '0', 'downloader_timeout' => '300', 'downloader_domain' => ''],
        ['downloader_retry_switch' => '1', 'downloader_retry_num' => '101', 'downloader_timeout' => '300', 'downloader_domain' => ''],
        ['downloader_retry_switch' => '0', 'downloader_retry_num' => '-1', 'downloader_timeout' => '300', 'downloader_domain' => ''],
        ['downloader_retry_switch' => '0', 'downloader_retry_num' => '1.5', 'downloader_timeout' => '300', 'downloader_domain' => ''],
        ['downloader_retry_switch' => '0', 'downloader_retry_num' => '3', 'downloader_timeout' => '0', 'downloader_domain' => ''],
        ['downloader_retry_switch' => '0', 'downloader_retry_num' => '3', 'downloader_timeout' => '86401', 'downloader_domain' => ''],
        ['downloader_retry_switch' => '0', 'downloader_retry_num' => '3', 'downloader_timeout' => 'abc', 'downloader_domain' => ''],
    ];
    foreach ($invalidConfigs as $idx => $badCfg) {
        $resp = dispatchDlAction($app, DownloaderConfigController::class, 'Config', 'POST', 'save', [], $badCfg, 3);
        assertDlRbacSame(false, decodeDlJson($resp)['status'], '非法配置组合 #' . $idx . ' 必须被拒绝');
    }

    // 合法配置保存并规范化（大写 scheme + 尾部 / 自动清理）
    $validDomainCases = [
        'HTTPS://CDN.Example.com:8443/' => 'https://CDN.Example.com:8443',
        'http://127.0.0.1:8081'         => 'http://127.0.0.1:8081',
        'http://[::1]:8080/'            => 'http://[::1]:8080',
        ''                              => '',
    ];
    foreach ($validDomainCases as $inputDomain => $expectedSaved) {
        $resp = dispatchDlAction($app, DownloaderConfigController::class, 'Config', 'POST', 'save', [], [
            'downloader_retry_switch' => '1',
            'downloader_retry_num'    => '5',
            'downloader_timeout'      => '120',
            'downloader_domain'       => $inputDomain,
        ], 3);
        $body = decodeDlJson($resp);
        assertDlRbacSame(true, $body['status'], '合法配置保存应成功: ' . $inputDomain);
        $savedDomain = AdminConfigService::getInstance()->getConfig('downloader_domain', false)['data'];
        assertDlRbacSame($expectedSaved, $savedDomain, '保存的域名应已规范化: ' . $inputDomain);
    }

    // 关闭重试开关时允许空 downloader_retry_num 归一为 '0'
    $resp = dispatchDlAction($app, DownloaderConfigController::class, 'Config', 'POST', 'save', [], [
        'downloader_retry_switch' => '0',
        'downloader_retry_num'    => '',
        'downloader_timeout'      => '60',
        'downloader_domain'       => 'https://ztbcms.com',
    ], 3);
    assertDlRbacSame(true, decodeDlJson($resp)['status'], '关闭重试开关时允许空重试次数');
    assertDlRbacSame('0', AdminConfigService::getInstance()->getConfig('downloader_retry_num', false)['data'], '关闭重试开关时应归一为 0');

    // -------------------------------------------------------------------------
    // 4. 分页上限校验与 Panel downloader_ids 整数数组校验
    // -------------------------------------------------------------------------
    $logMaxResp = dispatchDlAction($app, DownloaderLogController::class, 'Log', 'GET', 'index', [
        '_action'  => 'list',
        'limit'    => '99999',
        'keywords' => ['array_injection'],
    ], [], 2);
    $logMaxBody = decodeDlJson($logMaxResp);
    assertDlRbacSame(true, $logMaxBody['status'], 'Log 列表超大 limit 请求应正常返回并限流');
    assertDlRbacSame(PaginationHelper::MAX_LIMIT, (int) $logMaxBody['data']['per_page'], 'Log 列表每页上限不得超过 MAX_LIMIT');
    assertDlRbacSame(PaginationHelper::MAX_LIMIT, count($logMaxBody['data']['data']), 'Log 列表实际返回条数不得超过 MAX_LIMIT');

    $logDefaultResp = dispatchDlAction($app, DownloaderLogController::class, 'Log', 'GET', 'index', [
        '_action' => 'list',
        'limit'   => '-5',
    ], [], 2);
    assertDlRbacSame(20, (int) decodeDlJson($logDefaultResp)['data']['per_page'], 'Log 列表非法 limit 应回退默认 20');

    // Panel 未传 downloader_ids 返回空列表
    $panelEmptyResp = dispatchDlAction($app, DownloaderPanelController::class, 'Panel', 'GET', 'index', [
        '_action' => 'list',
    ], [], 2);
    $panelEmptyBody = decodeDlJson($panelEmptyResp);
    assertDlRbacSame(true, $panelEmptyBody['status'], 'Panel 未传 downloader_ids 应正常返回空列表');
    assertDlRbacSame(0, (int) $panelEmptyBody['data']['total'], 'Panel 未传 downloader_ids 应返回 0 条');

    // Panel 合法正整数数组（超过 100 个不同 ID 及 101 个重复 ID 均应正常去重并受分页上限 100 约束）
    $panelManyIds = range(1, 105);
    $panelListResp = dispatchDlAction($app, DownloaderPanelController::class, 'Panel', 'GET', 'index', [
        '_action'        => 'list',
        'downloader_ids' => $panelManyIds,
        'limit'          => '5000',
    ], [], 2);
    $panelListBody = decodeDlJson($panelListResp);
    assertDlRbacSame(true, $panelListBody['status'], 'Panel 传入超过 100 个合法 downloader_ids 应正常查询不回归');
    assertDlRbacSame(105, (int) $panelListBody['data']['total'], 'Panel 传入 105 个不同 ID 应命中 105 条');
    assertDlRbacSame(PaginationHelper::MAX_LIMIT, (int) $panelListBody['data']['per_page'], 'Panel limit 应限制在 MAX_LIMIT');
    assertDlRbacSame(PaginationHelper::MAX_LIMIT, count($panelListBody['data']['data']), 'Panel 单页返回数据条数不得超过 MAX_LIMIT');

    $panelDupIds = array_fill(0, 101, '2');
    $panelDupResp = dispatchDlAction($app, DownloaderPanelController::class, 'Panel', 'GET', 'index', [
        '_action'        => 'list',
        'downloader_ids' => $panelDupIds,
    ], [], 2);
    $panelDupBody = decodeDlJson($panelDupResp);
    assertDlRbacSame(true, $panelDupBody['status'], 'Panel 传入 101 个重复 ID 应去重成功');
    assertDlRbacSame(1, (int) $panelDupBody['data']['total'], 'Panel 101 个重复 ID 去重后应命中 1 条');

    // Panel 非法 downloader_ids 必须被拒绝
    $badIdsCases = [
        '1,2,3',
        '1',
        ['0'],
        ['-1'],
        ['1', 'abc'],
        ['1', '1.5'],
        ['1', ['2']],
    ];
    foreach ($badIdsCases as $idx => $badIds) {
        $resp = dispatchDlAction($app, DownloaderPanelController::class, 'Panel', 'GET', 'index', [
            '_action'        => 'list',
            'downloader_ids' => $badIds,
        ], [], 2);
        assertDlRbacSame(false, decodeDlJson($resp)['status'], 'Panel 非法 downloader_ids #' . $idx . ' 必须被拒绝');
    }

    // -------------------------------------------------------------------------
    // 5. Log/Panel 写操作 downloader_id 校验与删除行为
    // -------------------------------------------------------------------------
    foreach (['', '0', '-3', 'abc', ['1']] as $badId) {
        $resp1 = dispatchDlAction($app, DownloaderLogController::class, 'Log', 'POST', 'delete', [], ['downloader_id' => $badId], 3);
        assertDlRbacSame(false, decodeDlJson($resp1)['status'], 'Log/delete 非法 downloader_id 必须拒绝: ' . var_export($badId, true));
        $resp2 = dispatchDlAction($app, DownloaderPanelController::class, 'Panel', 'POST', 'implement', [], ['downloader_id' => $badId], 3);
        assertDlRbacSame(false, decodeDlJson($resp2)['status'], 'Panel/implement 非法 downloader_id 必须拒绝: ' . var_export($badId, true));
        $resp3 = dispatchDlAction($app, DownloaderPanelController::class, 'Panel', 'POST', 'retry', [], ['downloader_id' => $badId], 3);
        assertDlRbacSame(false, decodeDlJson($resp3)['status'], 'Panel/retry 非法 downloader_id 必须拒绝: ' . var_export($badId, true));
    }

    // Panel/submit 传入数组 url 不得抛 TypeError
    $respBadUrl = dispatchDlAction($app, DownloaderPanelController::class, 'Panel', 'POST', 'submit', [], ['url' => ['https://example.com']], 3);
    assertDlRbacSame(false, decodeDlJson($respBadUrl)['status'], 'Panel/submit 传入数组 url 应返回参数错误');

    // 正常删除及不存在任务校验
    $respDelOk = dispatchDlAction($app, DownloaderLogController::class, 'Log', 'POST', 'delete', [], ['downloader_id' => '1'], 3);
    assertDlRbacSame(true, decodeDlJson($respDelOk)['status'], 'Log/delete 删除存在任务应成功');
    $respDelMissing = dispatchDlAction($app, DownloaderPanelController::class, 'Panel', 'POST', 'delete', [], ['downloader_id' => 1], 3);
    assertDlRbacSame(false, decodeDlJson($respDelMissing)['status'], 'Panel/delete 删除不存在任务应返回失败');

    // -------------------------------------------------------------------------
    // 6. 前端视图写操作路由与按钮权限显隐控制核查
    // -------------------------------------------------------------------------
    $configView = (string) file_get_contents(dirname(__DIR__) . '/app/downloader/view/config/index.php');
    assertDlRbacTrue(strpos($configView, '/downloader/Config/save') !== false, 'config/index.php 必须提交到 /downloader/Config/save');
    assertDlRbacTrue(strpos($configView, "hasPermission('downloader', 'Config', 'save')") !== false, 'config/index.php 必须校验 Config/save 权限');

    $logView = (string) file_get_contents(dirname(__DIR__) . '/app/downloader/view/log/index.php');
    assertDlRbacTrue(strpos($logView, '/downloader/Log/implement') !== false, 'log/index.php 必须调用 /downloader/Log/implement');
    assertDlRbacTrue(strpos($logView, '/downloader/Log/retry') !== false, 'log/index.php 必须调用 /downloader/Log/retry');
    assertDlRbacTrue(strpos($logView, '/downloader/Log/delete') !== false, 'log/index.php 必须调用 /downloader/Log/delete');
    assertDlRbacTrue(strpos($logView, "hasPermission('downloader', 'Log', 'implement')") !== false, 'log/index.php 必须校验 Log/implement 权限');
    assertDlRbacTrue(strpos($logView, "hasPermission('downloader', 'Log', 'retry')") !== false, 'log/index.php 必须校验 Log/retry 权限');
    assertDlRbacTrue(strpos($logView, "hasPermission('downloader', 'Log', 'delete')") !== false, 'log/index.php 必须校验 Log/delete 权限');
    assertDlRbacTrue(strpos($logView, 'httpPost("{:api_url(\'/downloader/Log/index\')}"') === false, 'log/index.php 不应再向 Log/index 发送写请求');

    $panelView = (string) file_get_contents(dirname(__DIR__) . '/app/downloader/view/panel/index.php');
    assertDlRbacTrue(strpos($panelView, '/downloader/Panel/submit') !== false, 'panel/index.php 必须调用 /downloader/Panel/submit');
    assertDlRbacTrue(strpos($panelView, '/downloader/Panel/implement') !== false, 'panel/index.php 必须调用 /downloader/Panel/implement');
    assertDlRbacTrue(strpos($panelView, '/downloader/Panel/delete') !== false, 'panel/index.php 必须调用 /downloader/Panel/delete');
    assertDlRbacTrue(strpos($panelView, "hasPermission('downloader', 'Panel', 'submit')") !== false, 'panel/index.php 必须校验 Panel/submit 权限');
    assertDlRbacTrue(strpos($panelView, "hasPermission('downloader', 'Panel', 'implement')") !== false, 'panel/index.php 必须校验 Panel/implement 权限');
    assertDlRbacTrue(strpos($panelView, "hasPermission('downloader', 'Panel', 'delete')") !== false, 'panel/index.php 必须校验 Panel/delete 权限');
    assertDlRbacTrue(strpos($panelView, 'httpPost("{:api_url(\'/downloader/Panel/index\')}"') === false, 'panel/index.php 不应再向 Panel/index 发送写请求');

    echo "ALL TESTS PASSED: downloader_rbac_and_validation_test\n";
} catch (Throwable $e) {
    fwrite(STDERR, '测试失败: ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    if ($cacheConfigured) {
        try {
            Cache::clear();
        } catch (Throwable $ignored) {
        }
    }
    $cleanupError = cleanupDlRbacDir($tempDir);
    if ($cleanupError !== null) {
        fwrite(STDERR, '清理临时目录失败: ' . $cleanupError . "\n");
        $exitCode = 1;
    }
}

exit($exitCode);
