<?php

declare(strict_types=1);

use app\admin\middleware\AdminAuth;
use app\admin\service\AdminUserService;
use think\App;
use think\app\MultiApp;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;
use think\facade\Session;
use think\Request;
use think\Response;
use think\Route;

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

function assertAuthRouteTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

function assertAuthRouteSame($expected, $actual, string $message): void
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

function cleanupAuthRouteTempDir(string $dir): void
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
            cleanupAuthRouteTempDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

function resetAuthRouteUserState(): void
{
    $ref = new ReflectionClass(AdminUserService::class);
    $prop = $ref->getProperty('userInfo');
    $prop->setAccessible(true);
    $prop->setValue(null, []);
    Session::clear();
}

/**
 * 经过真实 MultiApp + Route 解析后，交由 AdminAuth 执行鉴权
 *
 * @param App    $app            ThinkPHP 应用实例
 * @param string $tempRuntimeDir 隔离临时运行目录
 * @param string $requestUri     原始 REQUEST_URI
 * @param array  $get            GET 参数（会同步写入 $_GET 以复现 Request::pathinfo() 行为）
 * @param string $method         HTTP 方法
 * @param array  $extraServer    额外 SERVER 参数
 * @param int    $loginUserId    登录管理员 ID
 * @return array{passed: bool, response: Response, app: string, controller: string, action: string, baseUrl: string}
 */
function runMultiAppAndAdminAuth(
    App $app,
    string $tempRuntimeDir,
    string $requestUri,
    array $get = [],
    string $method = 'GET',
    array $extraServer = [],
    int $loginUserId = 2
): array {
    $origGet = $_GET;
    $origServer = $_SERVER;

    try {
        resetAuthRouteUserState();
        Session::set(AdminUserService::KEY_USER_ID, $loginUserId);

        $_GET = $get;
        $server = array_merge([
            'REQUEST_METHOD'        => strtoupper($method),
            'REMOTE_ADDR'           => '127.0.0.1',
            'HTTP_HOST'             => 'localhost',
            'REQUEST_URI'           => $requestUri,
            'SCRIPT_NAME'           => '/index.php',
            'SCRIPT_FILENAME'       => dirname(__DIR__) . '/public/index.php',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ], $extraServer);
        $_SERVER = array_merge($origServer, $server);

        $app->setRuntimePath($tempRuntimeDir);
        $app->http->name('');
        $app->http->setBind(false);

        $mwRef = new ReflectionClass($app->middleware);
        $mwProp = $mwRef->getProperty('queue');
        $mwProp->setAccessible(true);
        $queue = $mwProp->getValue($app->middleware);
        unset($queue['app']);
        $mwProp->setValue($app->middleware, $queue);

        $request = new Request();
        $request->withServer($server)
            ->withGet($get)
            ->setMethod(strtoupper($method));
        $request->noNeedLogin = [];
        $request->noNeedPermission = [];
        $app->instance('request', $request);

        $passed = false;
        $resolvedApp = '';
        $resolvedController = '';
        $resolvedAction = '';
        $baseUrlBeforeAuth = '';
        $innerException = null;

        $multiApp = new MultiApp($app);
        $response = $multiApp->handle($request, function (Request $req) use (
            $app,
            &$passed,
            &$resolvedApp,
            &$resolvedController,
            &$resolvedAction,
            &$baseUrlBeforeAuth,
            &$innerException
        ) {
            try {
                $route = new Route($app);
                $routeRef = new ReflectionClass(Route::class);
                $reqProp = $routeRef->getProperty('request');
                $reqProp->setAccessible(true);
                $reqProp->setValue($route, $req);

                $pathMethod = $routeRef->getMethod('path');
                $pathMethod->setAccessible(true);
                $path = $pathMethod->invoke($route);

                $dispatch = $route->url($path);
                $dispatch->init($app);

                $resolvedApp = (string) $app->http->getName();
                $resolvedController = (string) $req->controller();
                $resolvedAction = (string) $req->action();
                $baseUrlBeforeAuth = (string) $req->baseUrl();

                return (new AdminAuth())->handle($req, function () use (&$passed) {
                    $passed = true;
                    return json(['status' => true, 'code' => 200, 'msg' => 'ok']);
                });
            } catch (\Throwable $e) {
                $innerException = $e;
                throw $e;
            }
        });

        if ($innerException !== null) {
            throw $innerException;
        }

        return [
            'passed'     => $passed,
            'response'   => $response,
            'app'        => $resolvedApp,
            'controller' => $resolvedController,
            'action'     => $resolvedAction,
            'baseUrl'    => $baseUrlBeforeAuth,
        ];
    } finally {
        $_GET = $origGet;
        $_SERVER = $origServer;
    }
}

$tempRuntimeDir = sys_get_temp_dir() . '/ztbcms_admin_auth_route_bypass_' . uniqid('', true) . DIRECTORY_SEPARATOR;
@mkdir($tempRuntimeDir . 'cache', 0777, true);
@mkdir($tempRuntimeDir . 'temp', 0777, true);

$exitCode = 0;
$origGetGlobal = $_GET;
$origServerGlobal = $_SERVER;

try {
    $app = new App(dirname(__DIR__));
    $app->setRuntimePath($tempRuntimeDir);
    $app->initialize();
    configureIsolatedTestFileCache($tempRuntimeDir . 'cache');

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

    Db::execute('CREATE TABLE user (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username VARCHAR(64) NOT NULL DEFAULT "",
        nickname VARCHAR(64) NOT NULL DEFAULT "",
        password VARCHAR(128) NOT NULL DEFAULT "",
        verify VARCHAR(32) NOT NULL DEFAULT "",
        role_id INTEGER NOT NULL DEFAULT 2,
        status INTEGER NOT NULL DEFAULT 1,
        email VARCHAR(128) NOT NULL DEFAULT "",
        remark VARCHAR(255) NOT NULL DEFAULT "",
        last_login_time INTEGER NOT NULL DEFAULT 0,
        last_login_ip VARCHAR(64) NOT NULL DEFAULT "",
        create_time INTEGER NOT NULL DEFAULT 0,
        update_time INTEGER NOT NULL DEFAULT 0
    )');

    Db::execute('CREATE TABLE role (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name VARCHAR(64) NOT NULL DEFAULT "",
        parentid INTEGER NOT NULL DEFAULT 0,
        status INTEGER NOT NULL DEFAULT 1,
        remark VARCHAR(255) NOT NULL DEFAULT ""
    )');

    Db::execute('CREATE TABLE access (
        role_id INTEGER NOT NULL,
        app VARCHAR(64) NOT NULL,
        controller VARCHAR(128) NOT NULL,
        action VARCHAR(64) NOT NULL,
        status INTEGER NOT NULL DEFAULT 1
    )');

    Db::execute('CREATE TABLE config (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        varname VARCHAR(64) NOT NULL DEFAULT "",
        info VARCHAR(255) NOT NULL DEFAULT "",
        groupid INTEGER NOT NULL DEFAULT 1,
        value TEXT
    )');

    Db::execute('CREATE TABLE operationlog (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        uid INTEGER NOT NULL DEFAULT 0,
        time INTEGER NOT NULL DEFAULT 0,
        ip VARCHAR(64) NOT NULL DEFAULT "",
        status INTEGER NOT NULL DEFAULT 1,
        info TEXT,
        get TEXT
    )');

    Db::execute('CREATE TABLE module (
        module VARCHAR(64) PRIMARY KEY,
        modulename VARCHAR(64) NOT NULL DEFAULT "",
        disabled INTEGER NOT NULL DEFAULT 1,
        iscore INTEGER NOT NULL DEFAULT 0
    )');

    Db::name('module')->insert([
        'module'     => 'downloader',
        'modulename' => '下载中心',
        'disabled'   => 1,
        'iscore'     => 0,
    ]);

    Db::name('role')->insertAll([
        ['id' => 1, 'name' => '超级管理员', 'parentid' => 0, 'status' => 1],
        ['id' => 2, 'name' => '普通运营', 'parentid' => 1, 'status' => 1],
    ]);

    Db::name('user')->insertAll([
        ['id' => 1, 'username' => 'superadmin', 'nickname' => 'Super', 'role_id' => 1, 'status' => 1],
        ['id' => 2, 'username' => 'limited_admin', 'nickname' => 'Limited', 'role_id' => 2, 'status' => 1],
    ]);

    // 仅授予有限页面权限：Main/index、Role/index、AdminManager/index、upload.Panel/index、cron.Dashboard/cron
    Db::name('access')->insertAll([
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'Main', 'action' => 'index', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'Role', 'action' => 'index', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'AdminManager', 'action' => 'index', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'upload.Panel', 'action' => 'index', 'status' => 1],
        ['role_id' => 2, 'app' => 'admin', 'controller' => 'cron.Dashboard', 'action' => 'cron', 'status' => 1],
    ]);

    Cache::clear();

    // ==================== 1. ?s= 兼容参数绕过 RBAC 攻击全部必须拦截 ====================
    $bypassCases = [
        [
            'label'      => 'POST /admin/Main/index?s=/admin/Config/save',
            'uri'        => '/admin/Main/index?s=/admin/Config/save',
            'get'        => ['s' => '/admin/Config/save'],
            'method'     => 'POST',
            'expectApp'  => 'admin',
            'expectCtrl' => 'Config',
            'expectAct'  => 'save',
        ],
        [
            'label'      => 'POST /admin/Main/index?s=/admin/Menu/menuDelete',
            'uri'        => '/admin/Main/index?s=/admin/Menu/menuDelete',
            'get'        => ['s' => '/admin/Menu/menuDelete'],
            'method'     => 'POST',
            'expectApp'  => 'admin',
            'expectCtrl' => 'Menu',
            'expectAct'  => 'menuDelete',
        ],
        [
            'label'      => 'POST /admin/Main/index?s=/admin/cron.Dashboard/deleteCron',
            'uri'        => '/admin/Main/index?s=/admin/cron.Dashboard/deleteCron',
            'get'        => ['s' => '/admin/cron.Dashboard/deleteCron'],
            'method'     => 'POST',
            'expectApp'  => 'admin',
            'expectCtrl' => 'cron.Dashboard',
            'expectAct'  => 'deleteCron',
        ],
        [
            'label'      => 'GET /admin/Main/index?s=/downloader/Panel/index (跨应用)',
            'uri'        => '/admin/Main/index?s=/downloader/Panel/index',
            'get'        => ['s' => '/downloader/Panel/index'],
            'method'     => 'GET',
            'expectApp'  => 'downloader',
            'expectCtrl' => 'Panel',
            'expectAct'  => 'index',
        ],
    ];

    foreach ($bypassCases as $case) {
        $result = runMultiAppAndAdminAuth(
            $app,
            $tempRuntimeDir,
            $case['uri'],
            $case['get'],
            $case['method'],
            [],
            2
        );
        assertAuthRouteSame('/admin/Main/index', $result['baseUrl'], $case['label'] . ' 的 baseUrl 仍为 /admin/Main/index');
        assertAuthRouteSame($case['expectApp'], $result['app'], $case['label'] . ' 应解析出真实 app');
        assertAuthRouteSame($case['expectCtrl'], $result['controller'], $case['label'] . ' 应解析出真实 controller');
        assertAuthRouteSame($case['expectAct'], $result['action'], $case['label'] . ' 应解析出真实 action');
        assertAuthRouteSame(false, $result['passed'], $case['label'] . ' 严禁绕过 AdminAuth 放行');
        assertAuthRouteSame(403, (int) ($result['response']->getData()['code'] ?? 0), $case['label'] . ' 必须返回 403');
    }

    // ==================== 2. 合法路由格式（?s=、/index.php/、.html、短路径、下划线、多级控制器） ====================
    $allowedCases = [
        [
            'label'      => '兼容模式 /?s=/admin/Role/index',
            'uri'        => '/?s=/admin/Role/index',
            'get'        => ['s' => '/admin/Role/index'],
            'server'     => [],
            'expectCtrl' => 'Role',
            'expectAct'  => 'index',
        ],
        [
            'label'      => '非 Rewrite 入口 /index.php/admin/Role/index',
            'uri'        => '/index.php/admin/Role/index',
            'get'        => [],
            'server'     => ['PATH_INFO' => '/admin/Role/index'],
            'expectCtrl' => 'Role',
            'expectAct'  => 'index',
        ],
        [
            'label'      => '伪静态后缀 /admin/Role/index.html',
            'uri'        => '/admin/Role/index.html',
            'get'        => [],
            'server'     => [],
            'expectCtrl' => 'Role',
            'expectAct'  => 'index',
        ],
        [
            'label'      => '短路径 /admin/Role（省略默认 action）',
            'uri'        => '/admin/Role',
            'get'        => [],
            'server'     => [],
            'expectCtrl' => 'Role',
            'expectAct'  => 'index',
        ],
        [
            'label'      => '下划线控制器 /admin/admin_manager/index',
            'uri'        => '/admin/admin_manager/index',
            'get'        => [],
            'server'     => [],
            'expectCtrl' => 'AdminManager',
            'expectAct'  => 'index',
        ],
        [
            'label'      => '多级控制器 /admin/upload.Panel/index',
            'uri'        => '/admin/upload.Panel/index',
            'get'        => [],
            'server'     => [],
            'expectCtrl' => 'upload.Panel',
            'expectAct'  => 'index',
        ],
        [
            'label'      => '多级控制器 /admin/cron.Dashboard/cron',
            'uri'        => '/admin/cron.Dashboard/cron',
            'get'        => [],
            'server'     => [],
            'expectCtrl' => 'cron.Dashboard',
            'expectAct'  => 'cron',
        ],
    ];

    foreach ($allowedCases as $case) {
        $result = runMultiAppAndAdminAuth(
            $app,
            $tempRuntimeDir,
            $case['uri'],
            $case['get'],
            'GET',
            $case['server'],
            2
        );
        assertAuthRouteSame('admin', $result['app'], $case['label'] . ' 应解析出 admin 应用');
        assertAuthRouteSame($case['expectCtrl'], $result['controller'], $case['label'] . ' 应解析出预期控制器');
        assertAuthRouteSame($case['expectAct'], $result['action'], $case['label'] . ' 应解析出预期操作');
        assertAuthRouteSame(true, $result['passed'], $case['label'] . ' 已授权合法请求必须放行且无 PHP 警告');
    }

    // ==================== 3. 直调 AdminAuth 边界：伪造 baseUrl 与三元组空值 fail-closed ====================
    // 3.1 baseUrl 伪造为已授权路径，但 controller/action 为未授权目标 -> 拒绝
    resetAuthRouteUserState();
    Session::set(AdminUserService::KEY_USER_ID, 2);
    $app->http->name('admin');
    $forgedReq = new Request();
    $forgedReq->withServer([
        'REQUEST_METHOD'        => 'POST',
        'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        'REQUEST_URI'           => '/admin/Main/index',
    ]);
    $forgedReq->setBaseUrl('/admin/Main/index');
    $forgedReq->setController('Config');
    $forgedReq->setAction('save');
    $forgedReq->noNeedLogin = [];
    $forgedReq->noNeedPermission = [];
    $app->instance('request', $forgedReq);

    $forgedPassed = false;
    $forgedRes = (new AdminAuth())->handle($forgedReq, function () use (&$forgedPassed) {
        $forgedPassed = true;
        return json(['status' => true, 'code' => 200]);
    });
    assertAuthRouteSame(false, $forgedPassed, '伪造 baseUrl 为已授权路径时必须以 controller/action 鉴权并拒绝');
    assertAuthRouteSame(403, (int) ($forgedRes->getData()['code'] ?? 0), '伪造 baseUrl 应返回 403');

    // 3.2 三元组任一为空或空白时，普通账号和超级管理员都必须 fail-closed 拒绝
    $failClosedCases = [
        ['label' => 'app 为空', 'app' => '', 'controller' => 'Role', 'action' => 'index'],
        ['label' => 'app 为空白', 'app' => '   ', 'controller' => 'Role', 'action' => 'index'],
        ['label' => 'controller 为空', 'app' => 'admin', 'controller' => '', 'action' => 'index'],
        ['label' => 'action 为空', 'app' => 'admin', 'controller' => 'Role', 'action' => ''],
    ];

    foreach ([2 => '普通管理员', 1 => '超级管理员'] as $uid => $roleLabel) {
        foreach ($failClosedCases as $fc) {
            resetAuthRouteUserState();
            Session::set(AdminUserService::KEY_USER_ID, $uid);
            $app->http->name($fc['app']);

            $req = new Request();
            $req->withServer([
                'REQUEST_METHOD'        => 'GET',
                'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            ]);
            $req->setBaseUrl('/admin/Role/index');
            $req->setController($fc['controller']);
            $req->setAction($fc['action']);
            $req->noNeedLogin = [];
            $req->noNeedPermission = [];
            $app->instance('request', $req);

            $passed = false;
            $res = (new AdminAuth())->handle($req, function () use (&$passed) {
                $passed = true;
                return json(['status' => true, 'code' => 200]);
            });
            assertAuthRouteSame(false, $passed, $roleLabel . ' 在 ' . $fc['label'] . ' 时必须 fail-closed 拒绝');
            assertAuthRouteSame(403, (int) ($res->getData()['code'] ?? 0), $roleLabel . ' 在 ' . $fc['label'] . ' 时必须返回 403');
        }
    }

    // 3.3 超级管理员具备完整三元组时正常放行
    resetAuthRouteUserState();
    Session::set(AdminUserService::KEY_USER_ID, 1);
    $app->http->name('admin');
    $superReq = new Request();
    $superReq->withServer([
        'REQUEST_METHOD'        => 'POST',
        'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
    ]);
    $superReq->setController('Config');
    $superReq->setAction('save');
    $superReq->noNeedLogin = [];
    $superReq->noNeedPermission = [];
    $app->instance('request', $superReq);

    $superPassed = false;
    (new AdminAuth())->handle($superReq, function () use (&$superPassed) {
        $superPassed = true;
        return json(['status' => true, 'code' => 200]);
    });
    assertAuthRouteSame(true, $superPassed, '超级管理员具备完整三元组时应放行');

    echo "ALL TESTS PASSED: admin_auth_route_bypass_test\n";
} catch (\Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    $_GET = $origGetGlobal;
    $_SERVER = $origServerGlobal;
    resetAuthRouteUserState();
    cleanupAuthRouteTempDir($tempRuntimeDir);
}

exit($exitCode);
