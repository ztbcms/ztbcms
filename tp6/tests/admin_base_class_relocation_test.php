<?php

use think\App;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;
use think\facade\Session;
use think\facade\View;
use think\Request;
use think\Response;
use think\response\Json;

use app\admin\controller\AdminController as NewAdminController;
use app\admin\middleware\AdminAuth as NewAdminAuth;
use app\admin\middleware\OperationLog;
use app\admin\model\AdminUserModel;
use app\admin\service\AdminConfigService;
use app\admin\service\AdminUserService;
use app\common\controller\AdminController as LegacyAdminController;
use app\common\middleware\AdminAuth as LegacyAdminAuth;
use app\common\middleware\AdminCsrf;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

$app = new App(dirname(__DIR__));
$app->initialize();
$app->http->name('admin');
$app->setAppPath(dirname(__DIR__) . '/app/admin/');

error_reporting(E_ALL);

set_error_handler(
    function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

function assertRelocationTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

function assertRelocationSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            '断言失败: ' . $message . ' | 预期: ' . var_export($expected, true) . ' | 实际: ' . var_export($actual, true)
        );
    }
}

/**
 * 模拟继承旧命名空间基类的第三方扩展控制器
 */
class SampleLegacyExtensionController extends LegacyAdminController
{
    public $noNeedLogin = ['publicPing'];
    public $noNeedPermission = ['openRead'];

    public function callMethodNotAllowed(): Json
    {
        return self::returnMethodNotAllowedJson();
    }
}

function resetRelocationAuthState(): void
{
    $ref = new ReflectionClass(AdminUserService::class);
    $prop = $ref->getProperty('userInfo');
    $prop->setAccessible(true);
    $prop->setValue(null, []);
    Session::clear();
}

function createRelocationRequest(string $baseUrl, string $action, bool $isAjax, array $noNeedLogin = [], array $noNeedPermission = []): Request
{
    $server = [
        'REQUEST_METHOD' => 'GET',
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_HOST' => 'localhost',
        'REQUEST_URI' => $baseUrl,
    ];
    if ($isAjax) {
        $server['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    }
    $request = new Request();
    $request->withServer($server);
    $request->setMethod('GET');
    $request->setBaseUrl($baseUrl);
    $segments = explode('/', trim($baseUrl, '/'));
    $request->setController($segments[1] ?? '');
    $request->setAction($action);
    $request->noNeedLogin = $noNeedLogin;
    $request->noNeedPermission = $noNeedPermission;
    return $request;
}

function cleanupRelocationTempDir(string $dir): void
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
            cleanupRelocationTempDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$cacheDir = sys_get_temp_dir() . '/ztbcms_relocation_cache_' . uniqid('', true);
@mkdir($cacheDir, 0777, true);
$sqliteDb = sys_get_temp_dir() . '/ztbcms_relocation_' . uniqid('', true) . '.sqlite';

try {
    configureIsolatedTestFileCache($cacheDir);
    Config::set([
        'default' => 'sqlite',
        'connections' => [
            'sqlite' => [
                'type' => 'sqlite',
                'database' => $sqliteDb,
                'prefix' => '',
                'debug' => false,
            ],
        ],
    ], 'database');

    Db::execute('CREATE TABLE config (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        varname VARCHAR(64) NOT NULL DEFAULT "",
        info VARCHAR(128) NOT NULL DEFAULT "",
        groupid INTEGER NOT NULL DEFAULT 1,
        value TEXT NOT NULL DEFAULT ""
    )');
    Db::execute('CREATE TABLE role (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name VARCHAR(64) NOT NULL DEFAULT "",
        parentid INTEGER NOT NULL DEFAULT 0,
        status INTEGER NOT NULL DEFAULT 1,
        remark VARCHAR(255) NOT NULL DEFAULT "",
        listorder INTEGER NOT NULL DEFAULT 0
    )');
    Db::execute('CREATE TABLE access (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        role_id INTEGER NOT NULL DEFAULT 0,
        app VARCHAR(64) NOT NULL DEFAULT "",
        controller VARCHAR(128) NOT NULL DEFAULT "",
        action VARCHAR(64) NOT NULL DEFAULT "",
        status INTEGER NOT NULL DEFAULT 1
    )');
    Db::execute('CREATE TABLE user (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username VARCHAR(64) NOT NULL DEFAULT "",
        nickname VARCHAR(64) NOT NULL DEFAULT "",
        password VARCHAR(255) NOT NULL DEFAULT "",
        verify VARCHAR(32) NOT NULL DEFAULT "",
        role_id INTEGER NOT NULL DEFAULT 2,
        status INTEGER NOT NULL DEFAULT 1
    )');

    Db::name('config')->insert([
        'varname' => 'sitename',
        'info' => '站点名称',
        'groupid' => 1,
        'value' => 'ZTBCMS_RELOCATION_TEST',
    ]);
    Db::name('role')->insertAll([
        ['id' => 1, 'name' => '超级管理员', 'parentid' => 0, 'status' => 1],
        ['id' => 2, 'name' => '普通运维', 'parentid' => 1, 'status' => 1],
    ]);
    Db::name('access')->insert([
        'role_id' => 2,
        'app' => 'admin',
        'controller' => 'Menu',
        'action' => 'index',
        'status' => 1,
    ]);
    Db::name('user')->insertAll([
        ['id' => 1, 'username' => 'root', 'nickname' => '超管', 'role_id' => 1, 'status' => AdminUserModel::STATUS_ENABLE],
        ['id' => 2, 'username' => 'ops', 'nickname' => '运维', 'role_id' => 2, 'status' => AdminUserModel::STATUS_ENABLE],
        ['id' => 3, 'username' => 'disabled_ops', 'nickname' => '禁用账号', 'role_id' => 2, 'status' => AdminUserModel::STATUS_DISABLE],
    ]);

    AdminConfigService::getInstance()->clearConfigCache();

    // ==================== 1. 中间件顺序与薄兼容继承关系 ====================
    $expectedMiddleware = [
        \think\middleware\SessionInit::class,
        NewAdminAuth::class,
        AdminCsrf::class,
        OperationLog::class,
    ];

    $newRef = new ReflectionClass(NewAdminController::class);
    $newDefaults = $newRef->getDefaultProperties();
    assertRelocationSame($expectedMiddleware, $newDefaults['middleware'], '新 AdminController 中间件顺序必须保持一致');

    $legacyCtrlRef = new ReflectionClass(LegacyAdminController::class);
    assertRelocationTrue($legacyCtrlRef->isSubclassOf(NewAdminController::class), '旧 common AdminController 必须继承新 admin AdminController');
    $legacyDefaults = $legacyCtrlRef->getDefaultProperties();
    assertRelocationSame($expectedMiddleware, $legacyDefaults['middleware'], '旧 common AdminController 必须沿用完全一致的中间件顺序');

    $legacyAuthRef = new ReflectionClass(LegacyAdminAuth::class);
    assertRelocationTrue($legacyAuthRef->isSubclassOf(NewAdminAuth::class), '旧 common AdminAuth 必须继承新 admin AdminAuth');

    // ==================== 2. 第三方旧类名扩展控制器构造注入与 405 响应 ====================
    $sampleExt = new SampleLegacyExtensionController($app);
    assertRelocationTrue($sampleExt instanceof NewAdminController, '继承旧类名的扩展控制器必须同时满足 instanceof 新基类');
    assertRelocationSame(['publicPing'], $app->request->noNeedLogin, '构造函数必须正确注入 noNeedLogin');
    assertRelocationSame(['openRead'], $app->request->noNeedPermission, '构造函数必须正确注入 noNeedPermission');

    $viewDriverRef = new ReflectionClass(View::engine());
    $assignedConfig = null;
    $viewRef = new ReflectionClass(\think\View::class);
    $dataProp = $viewRef->getProperty('data');
    $dataProp->setAccessible(true);
    $viewData = $dataProp->getValue($app->view);
    $assignedConfig = $viewData['_Config'] ?? null;
    assertRelocationSame('ZTBCMS_RELOCATION_TEST', $assignedConfig['sitename'] ?? null, '构造函数必须向视图注入 _Config');

    $resp405 = $sampleExt->callMethodNotAllowed();
    assertRelocationSame(405, $resp405->getCode(), 'returnMethodNotAllowedJson HTTP 状态码应为 405');
    assertRelocationSame('POST', $resp405->getHeader('Allow'), 'returnMethodNotAllowedJson 应携带 Allow: POST');
    $resp405Data = $resp405->getData();
    assertRelocationSame(false, $resp405Data['status'] ?? null, '405 响应 status 应为 false');
    assertRelocationSame(405, $resp405Data['code'] ?? null, '405 响应业务 code 应为 405');

    // ==================== 3. 内置与可选模块控制器全部直接继承新基类 ====================
    $builtInControllers = [
        \app\admin\controller\AdminApi::class,
        \app\admin\controller\AdminManager::class,
        \app\admin\controller\AdminMessage::class,
        \app\admin\controller\Cache::class,
        \app\admin\controller\Checkcode::class,
        \app\admin\controller\Config::class,
        \app\admin\controller\Dashboard::class,
        \app\admin\controller\Iconfont::class,
        \app\admin\controller\Login::class,
        \app\admin\controller\Logs::class,
        \app\admin\controller\Main::class,
        \app\admin\controller\Menu::class,
        \app\admin\controller\Module::class,
        \app\admin\controller\Role::class,
        \app\admin\controller\cron\Dashboard::class,
        \app\admin\controller\email\Email::class,
        \app\admin\controller\queue\Dashboard::class,
        \app\admin\controller\redis\Admin::class,
        \app\admin\controller\upload\Panel::class,
        \app\admin\controller\upload\Upload::class,
        \app\demo\controller\admin\Iconfont::class,
        \app\demo\controller\admin\Image::class,
        \app\demo\controller\admin\Page::class,
        \app\demo\controller\admin\Router::class,
        \app\demo\controller\admin\Upload::class,
        \app\downloader\controller\Config::class,
        \app\downloader\controller\Log::class,
        \app\downloader\controller\Panel::class,
    ];
    foreach ($builtInControllers as $className) {
        $ref = new ReflectionClass($className);
        $parent = $ref->getParentClass();
        assertRelocationTrue($parent !== false, $className . ' 必须有父类');
        assertRelocationSame(NewAdminController::class, $parent->getName(), $className . ' 必须直接继承新 app\\admin\\controller\\AdminController');
    }

    // ==================== 4. 新旧 AdminAuth 运行时行为一致性（HTML 错误页 & AJAX JSON） ====================
    foreach ([new NewAdminAuth(), new LegacyAdminAuth()] as $middleware) {
        $label = get_class($middleware);

        // 4.1 免登录直接放行
        resetRelocationAuthState();
        $nextCalled = false;
        $req = createRelocationRequest('/admin/Login/index', 'index', true, ['index']);
        $res = $middleware->handle($req, function () use (&$nextCalled) {
            $nextCalled = true;
            return Response::create('ok');
        });
        assertRelocationTrue($nextCalled, $label . ' noNeedLogin 应放行');

        // 4.2 未登录：AJAX 返回 401 JSON，非 AJAX 返回 HTML 401 页面
        resetRelocationAuthState();
        $resAjax401 = $middleware->handle(createRelocationRequest('/admin/Menu/index', 'index', true), function () {
            return Response::create('unexpected');
        });
        assertRelocationSame(401, $resAjax401->getData()['code'] ?? null, $label . ' 未登录 AJAX 应返回 code=401');

        $resHtml401 = $middleware->handle(createRelocationRequest('/admin/Menu/index', 'index', false), function () {
            return Response::create('unexpected');
        });
        assertRelocationTrue(stripos((string) $resHtml401->getContent(), '401') !== false || stripos((string) $resHtml401->getContent(), '<html') !== false, $label . ' 未登录页面请求应渲染 HTML 401 视图');

        // 4.3 禁用账号：AJAX 返回 403 JSON，并清理登录态
        resetRelocationAuthState();
        Session::set(AdminUserService::KEY_USER_ID, 3);
        $resDisabled = $middleware->handle(createRelocationRequest('/admin/Menu/index', 'index', true), function () {
            return Response::create('unexpected');
        });
        assertRelocationSame(403, $resDisabled->getData()['code'] ?? null, $label . ' 禁用账号 AJAX 应返回 code=403');
        assertRelocationSame(0, AdminUserService::getInstance()->isLogin(), $label . ' 禁用账号拦截后应清理登录态');

        // 4.4 普通账号：无权限返回 403（AJAX 与 HTML），有权限与 noNeedPermission 放行
        resetRelocationAuthState();
        Session::set(AdminUserService::KEY_USER_ID, 2);

        $resNoPermAjax = $middleware->handle(createRelocationRequest('/admin/Config/index', 'index', true), function () {
            return Response::create('unexpected');
        });
        assertRelocationSame(403, $resNoPermAjax->getData()['code'] ?? null, $label . ' 无权限 AJAX 应返回 code=403');

        $resNoPermHtml = $middleware->handle(createRelocationRequest('/admin/Config/index', 'index', false), function () {
            return Response::create('unexpected');
        });
        assertRelocationTrue(stripos((string) $resNoPermHtml->getContent(), '403') !== false || stripos((string) $resNoPermHtml->getContent(), '<html') !== false, $label . ' 无权限页面请求应渲染 HTML 403 视图');

        $allowedCalled = false;
        $middleware->handle(createRelocationRequest('/admin/Menu/index', 'index', true), function () use (&$allowedCalled) {
            $allowedCalled = true;
            return Response::create('ok');
        });
        assertRelocationTrue($allowedCalled, $label . ' 已授权菜单应放行');

        $noNeedPermCalled = false;
        $middleware->handle(createRelocationRequest('/admin/Config/index', 'index', true, [], ['index']), function () use (&$noNeedPermCalled) {
            $noNeedPermCalled = true;
            return Response::create('ok');
        });
        assertRelocationTrue($noNeedPermCalled, $label . ' noNeedPermission 应放行');

        // 4.5 超级管理员任意权限放行
        resetRelocationAuthState();
        Session::set(AdminUserService::KEY_USER_ID, 1);
        $superCalled = false;
        $middleware->handle(createRelocationRequest('/admin/Config/index', 'index', true), function () use (&$superCalled) {
            $superCalled = true;
            return Response::create('ok');
        });
        assertRelocationTrue($superCalled, $label . ' 超级管理员应放行');
    }

    echo "ALL TESTS PASSED: admin_base_class_relocation_test\n";
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    exit(1);
} finally {
    resetRelocationAuthState();
    cleanupRelocationTempDir($cacheDir);
    if (is_file($sqliteDb)) {
        @unlink($sqliteDb);
    }
}
