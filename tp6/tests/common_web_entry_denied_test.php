<?php

use app\common\controller\AdminController as CommonAdminCompatController;
use app\common\middleware\AdminAuth as CommonAdminCompatMiddleware;
use app\common\model\cron\CronConfigModel;
use app\ExceptionHandle;
use think\App;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;
use think\Request;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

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
 * @param bool   $condition 条件表达式
 * @param string $message   失败说明
 * @return void
 */
function assertCommonDenied(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * 递归删除临时测试目录（不跟随符号链接）
 *
 * @param string $dir 目录路径
 * @return void
 */
function removeCommonDeniedDir(string $dir): void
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
        if (is_link($path) || is_file($path)) {
            @unlink($path);
        } elseif (is_dir($path)) {
            removeCommonDeniedDir($path);
        }
    }
    @rmdir($dir);
}

/**
 * 构造多应用 HTTP 请求并执行分发
 *
 * @param App    $app        ThinkPHP 应用实例
 * @param string $runtimeDir 根 runtime 目录
 * @param string $method     HTTP 方法
 * @param string $pathinfo   不含前导斜杠的 pathinfo
 * @param array  $get        查询参数
 * @return \think\Response
 */
function dispatchMultiApp(App $app, string $runtimeDir, string $method, string $pathinfo, array $get = [])
{
    $app->setRuntimePath($runtimeDir . DIRECTORY_SEPARATOR);
    $app->http->name('');
    $app->http->setBind(false);
    // 清理上一轮请求残留的 app 级中间件，确保多应用切换隔离
    $ref = new ReflectionProperty($app->middleware, 'queue');
    $ref->setAccessible(true);
    $queue = $ref->getValue($app->middleware);
    if (is_array($queue)) {
        unset($queue['app']);
        $ref->setValue($app->middleware, $queue);
    }

    $req = new Request();
    $query = $get === [] ? '' : ('?' . http_build_query($get));
    $req->withServer([
        'SCRIPT_FILENAME' => $_SERVER['SCRIPT_FILENAME'],
        'REQUEST_METHOD'  => strtoupper($method),
        'REQUEST_URI'     => '/' . ltrim($pathinfo, '/') . $query,
        'REMOTE_ADDR'     => '127.0.0.1',
    ]);
    $req->setMethod(strtoupper($method));
    $req->setPathinfo(ltrim($pathinfo, '/'));
    if ($get !== []) {
        $req->withGet($get);
    }

    return $app->http->run($req);
}

$tp6Root = dirname(__DIR__);
$tempRoot = sys_get_temp_dir() . '/ztbcms_common_web_denied_test_' . getmypid() . '_' . bin2hex(random_bytes(4));
$tempProject = $tempRoot . '/project';
$tempRuntime = $tempProject . '/runtime';
$tempCache = $tempRoot . '/cache';
$originalScriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
$testCache = null;
$exitCode = 0;

try {
    // 1. 文件与目录边界核查：旧 Web 入口控制器已移除，#137 PHP 继承兼容层与异常模板保留
    assertCommonDenied(
        !file_exists($tp6Root . '/app/common/controller/upload/Api.php'),
        '旧上传兼容控制器 common/controller/upload/Api.php 应已移除'
    );
    assertCommonDenied(
        !file_exists($tp6Root . '/app/common/controller/cron/Index.php'),
        '旧计划任务 Web 控制器 common/controller/cron/Index.php 应已移除'
    );
    assertCommonDenied(
        is_file($tp6Root . '/app/common/middleware.php'),
        'common/middleware.php 纵深防御中间件文件应存在'
    );
    assertCommonDenied(
        is_file($tp6Root . '/app/common/view/tpl_exception.php'),
        'common/view/tpl_exception.php 异常渲染模板必须保留'
    );
    assertCommonDenied(
        class_exists(CommonAdminCompatController::class) && class_exists(CommonAdminCompatMiddleware::class),
        '#137 过渡期 PHP 继承/中间件兼容类必须保留可自动加载'
    );

    $remainingCommonControllers = [];
    $ctrlIter = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tp6Root . '/app/common/controller', FilesystemIterator::SKIP_DOTS)
    );
    foreach ($ctrlIter as $fileInfo) {
        if ($fileInfo->isFile() && strtolower($fileInfo->getExtension()) === 'php') {
            $remainingCommonControllers[] = str_replace($tp6Root . '/app/common/controller/', '', $fileInfo->getPathname());
        }
    }
    assertCommonDenied(
        $remainingCommonControllers === ['AdminController.php'],
        'common/controller 下应仅保留 #137 兼容基类 AdminController.php，实际: ' . json_encode($remainingCommonControllers, JSON_UNESCAPED_UNICODE)
    );

    // 2. 在隔离项目目录中验证默认态（demo_enabled() === false）的 deny_app_list 与真实多应用 HTTP 分发
    mkdir($tempRuntime, 0755, true);
    mkdir($tempCache, 0755, true);
    symlink($tp6Root . '/app', $tempProject . '/app');
    symlink($tp6Root . '/config', $tempProject . '/config');
    symlink($tp6Root . '/vendor', $tempProject . '/vendor');
    file_put_contents($tempProject . '/.env', "APP_DEBUG = false\nDEMO_ENABLED = false\n");

    $_SERVER['SCRIPT_FILENAME'] = $tp6Root . '/public/index.php';

    $app = new App($tempProject);
    $app->initialize();
    $storeName = configureIsolatedTestFileCache($tempCache);
    $testCache = Cache::store($storeName);

    assertCommonDenied(demo_enabled() === false, '默认配置下 demo_enabled() 应为 false');
    assertCommonDenied(
        Config::get('app.deny_app_list') === ['demo', 'common'],
        'demo_enabled() === false 时 deny_app_list 应为 [demo, common]，实际: ' . json_encode(Config::get('app.deny_app_list'))
    );

    // 配置内存 SQLite 供 /api/cron/run 正常执行验证
    Config::set([
        'default'         => 'common_denied_test',
        'auto_timestamp'  => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'common_denied_test' => [
                'type'          => 'sqlite',
                'database'      => ':memory:',
                'prefix'        => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Db::execute('CREATE TABLE cron_config (
        key VARCHAR(32) NOT NULL PRIMARY KEY,
        value VARCHAR(256) NOT NULL DEFAULT "",
        title VARCHAR(32) NOT NULL DEFAULT "",
        descrption VARCHAR(32) NOT NULL DEFAULT ""
    )');
    Db::execute('CREATE TABLE cron (
        cron_id INTEGER PRIMARY KEY AUTOINCREMENT,
        type INTEGER NOT NULL DEFAULT 0,
        subject VARCHAR(64) NOT NULL DEFAULT "",
        loop_type VARCHAR(16) NOT NULL DEFAULT "",
        loop_daytime VARCHAR(64) NOT NULL DEFAULT "",
        cron_file VARCHAR(128) NOT NULL DEFAULT "",
        isopen INTEGER NOT NULL DEFAULT 1,
        created_time INTEGER NOT NULL DEFAULT 0,
        modified_time INTEGER NOT NULL DEFAULT 0,
        next_time INTEGER NOT NULL DEFAULT 0,
        data TEXT
    )');
    Db::execute('CREATE TABLE cron_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        cron_id INTEGER NOT NULL DEFAULT 0,
        start_time INTEGER NOT NULL DEFAULT 0,
        end_time INTEGER NOT NULL DEFAULT 0,
        result INTEGER NOT NULL DEFAULT 0,
        result_msg TEXT,
        use_time INTEGER NOT NULL DEFAULT 0
    )');
    Db::execute('CREATE TABLE cron_scheduling_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        start_time INTEGER NOT NULL DEFAULT 0,
        end_time INTEGER NOT NULL DEFAULT 0,
        use_time INTEGER NOT NULL DEFAULT 0,
        error_count INTEGER NOT NULL DEFAULT 0,
        cron_count INTEGER NOT NULL DEFAULT 0
    )');
    Db::name('cron_config')->insertAll([
        ['key' => CronConfigModel::KEY_ENABLE_CRON, 'value' => (string) CronConfigModel::ENABLE_YES, 'title' => '启用', 'descrption' => ''],
        ['key' => CronConfigModel::KEY_ENABLE_SECRET_KEY, 'value' => 'denied_test_secret', 'title' => '私钥', 'descrption' => ''],
    ]);

    // 2.1 所有旧 common Web 路径均被 deny_app_list 拦截返回 404
    $deniedPaths = [
        'common/cron.index/index',
        'common/upload.api/getUploadConfig',
        'common/upload.api/upload',
        'common/upload.panel/index',
        'common/cron.dashboard/index',
        'common/queue.dashboard/index',
        'common/admin_controller/index',
        'demo/admin.upload/demo',
    ];
    foreach ($deniedPaths as $path) {
        $resp = dispatchMultiApp($app, $tempRuntime, 'GET', $path);
        assertCommonDenied(
            $resp->getCode() === 404,
            "关闭态下访问 /{$path} 必须返回 404，实际状态码: " . $resp->getCode()
        );
    }

    // 2.2 即使通过 app_map 绕过 deny_app_list 强制映射到 common 应用，common/middleware.php 纵深防御仍拦截返回 404
    $originalAppConfig = Config::get('app');
    Config::set(array_merge($originalAppConfig, [
        'app_map' => ['legacy_common_alias' => 'common'],
    ]), 'app');
    $mappedResp = dispatchMultiApp($app, $tempRuntime, 'GET', 'legacy_common_alias/admin_controller/index');
    assertCommonDenied(
        $mappedResp->getCode() === 404,
        '通过 app_map 强行映射到 common 应用时，common/middleware.php 仍必须返回 404，实际状态码: ' . $mappedResp->getCode()
    );
    Config::set($originalAppConfig, 'app');

    // 2.3 验证现行 /api/cron/run 与 /api/upload/config 正常分发不受关闭 common 影响
    $cronResp = dispatchMultiApp($app, $tempRuntime, 'GET', 'api/cron/run', ['cron_secret_key' => 'denied_test_secret']);
    $cronData = json_decode((string) $cronResp->getContent(), true);
    assertCommonDenied(
        $cronResp->getCode() === 200 && is_array($cronData) && ($cronData['msg'] ?? '') === 'Cron status: finish',
        '/api/cron/run 在关闭 common 后应正常调度返回 200，实际: code=' . $cronResp->getCode() . ' body=' . $cronResp->getContent()
    );

    $uploadConfigResp = dispatchMultiApp($app, $tempRuntime, 'GET', 'api/upload/config');
    $uploadConfigData = json_decode((string) $uploadConfigResp->getContent(), true);
    assertCommonDenied(
        is_array($uploadConfigData) && intval($uploadConfigData['code'] ?? 0) === 401,
        '未携带上传 JWT 访问 /api/upload/config 应正常进入 ApiAuth 返回业务 401（而非 404），实际: code=' . $uploadConfigResp->getCode() . ' body=' . $uploadConfigResp->getContent()
    );

    // 2.4 验证异常模板 tpl_exception.php 在关闭 common 后依然可正常渲染
    $handle = new ExceptionHandle($app);
    $errReq = new Request();
    $errReq->withServer(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/api/test/err']);
    $errResp = $handle->render($errReq, new RuntimeException('模拟异常'));
    assertCommonDenied(
        $errResp->getCode() === 500 && strpos((string) $errResp->getContent(), '<title>系统发生错误</title>') !== false,
        '关闭 common Web 入口后，tpl_exception.php 仍必须正常渲染 500 错误页'
    );

    // 3. 在独立子进程中验证开启态（APP_DEBUG=true 且 DEMO_ENABLED=true）时：demo 允许、common 仍禁止
    $demoOnProject = $tempRoot . '/project_demo_on';
    $demoOnRuntime = $demoOnProject . '/runtime';
    mkdir($demoOnRuntime, 0755, true);
    symlink($tp6Root . '/app', $demoOnProject . '/app');
    symlink($tp6Root . '/config', $demoOnProject . '/config');
    symlink($tp6Root . '/vendor', $demoOnProject . '/vendor');
    file_put_contents($demoOnProject . '/.env', "APP_DEBUG = true\nDEMO_ENABLED = true\n");

    $probeCode = <<<'PHP'
<?php
require %s;
$_SERVER['SCRIPT_FILENAME'] = %s;
$app = new \think\App(%s);
$app->initialize();
if (demo_enabled() !== true) {
    fwrite(STDERR, "demo_enabled expected true\n");
    exit(2);
}
$deny = \think\facade\Config::get('app.deny_app_list');
if ($deny !== ['common']) {
    fwrite(STDERR, 'deny_app_list mismatch: ' . json_encode($deny) . "\n");
    exit(3);
}
foreach (['common/cron.index/index', 'common/upload.api/getUploadConfig', 'common/upload.panel/index'] as $path) {
    $app->setRuntimePath(%s . DIRECTORY_SEPARATOR);
    $app->http->name('');
    $app->http->setBind(false);
    $req = new \think\Request();
    $req->withServer([
        'SCRIPT_FILENAME' => $_SERVER['SCRIPT_FILENAME'],
        'REQUEST_METHOD'  => 'GET',
        'REQUEST_URI'     => '/' . $path,
        'REMOTE_ADDR'     => '127.0.0.1',
    ]);
    $req->setMethod('GET');
    $req->setPathinfo($path);
    $resp = $app->http->run($req);
    if ($resp->getCode() !== 404 || strpos((string) $resp->getContent(), 'app not exists:common') === false) {
        fwrite(STDERR, "common path not denied when demo enabled: {$path} code={$resp->getCode()}\n");
        exit(4);
    }
}
$app->setRuntimePath(%s . DIRECTORY_SEPARATOR);
$app->http->name('');
$app->http->setBind(false);
$demoReq = new \think\Request();
$demoReq->withServer([
    'SCRIPT_FILENAME' => $_SERVER['SCRIPT_FILENAME'],
    'REQUEST_METHOD'  => 'GET',
    'REQUEST_URI'     => '/demo/index/index',
    'REMOTE_ADDR'     => '127.0.0.1',
]);
$demoReq->setMethod('GET');
$demoReq->setPathinfo('demo/index/index');
$demoResp = $app->http->run($demoReq);
if (strpos((string) $demoResp->getContent(), 'app not exists:demo') !== false) {
    fwrite(STDERR, "demo should not be denied when demo_enabled() is true\n");
    exit(5);
}
echo "DEMO_ON_COMMON_DENIED_OK\n";
PHP;
    $probeFile = $tempRoot . '/demo_on_probe.php';
    file_put_contents($probeFile, sprintf(
        $probeCode,
        var_export($tp6Root . '/vendor/autoload.php', true),
        var_export($tp6Root . '/public/index.php', true),
        var_export($demoOnProject, true),
        var_export($demoOnRuntime, true),
        var_export($demoOnRuntime, true)
    ));
    $probeOut = [];
    $probeCodeExit = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probeFile) . ' 2>&1', $probeOut, $probeCodeExit);
    $probeText = implode("\n", $probeOut);
    assertCommonDenied(
        $probeCodeExit === 0 && strpos($probeText, 'DEMO_ON_COMMON_DENIED_OK') !== false,
        '开启 demo_enabled() 开关后应放行 demo 且仍封禁 common，实际 exit=' . $probeCodeExit . ' out=' . $probeText
    );

    echo "common_web_entry_denied_test passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . PHP_EOL . $e->getTraceAsString() . PHP_EOL);
    $exitCode = 1;
} finally {
    restore_error_handler();
    if ($originalScriptFilename === null) {
        unset($_SERVER['SCRIPT_FILENAME']);
    } else {
        $_SERVER['SCRIPT_FILENAME'] = $originalScriptFilename;
    }
    if ($testCache !== null) {
        try {
            $testCache->clear();
        } catch (Throwable $e) {
            // ignore cleanup error
        }
    }
    removeCommonDeniedDir($tempRoot);
}

exit($exitCode);
