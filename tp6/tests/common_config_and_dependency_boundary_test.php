<?php

use app\admin\service\AdminConfigService;
use app\common\model\ConfigModel;
use app\common\service\ConfigService;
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
 * @param bool   $condition 条件
 * @param string $message   失败提示
 * @return void
 */
function assertCommonBoundary(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * 递归删除临时测试目录
 *
 * @param string $dir 目录路径
 * @return void
 */
function removeCommonBoundaryDir(string $dir): void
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
            removeCommonBoundaryDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$exitCode = 0;
$tempDir = sys_get_temp_dir() . '/ztbcms_common_boundary_test_' . getmypid() . '_' . bin2hex(random_bytes(4));
$cacheDir = $tempDir . '/cache';
$sqliteFile = $tempDir . '/config_test.sqlite';
$testCache = null;

try {
    mkdir($cacheDir, 0755, true);

    $app = new class (dirname(__DIR__)) extends App {
        /**
         * 模拟 HTTP 请求上下文以验证两级缓存行为
         *
         * @return bool
         */
        public function runningInConsole(): bool
        {
            return false;
        }
    };
    $app->initialize();
    $app->instance('request', new Request());
    $testStoreName = configureIsolatedTestFileCache($cacheDir);
    $testCache = Cache::store($testStoreName);

    Config::set([
        'default'         => 'common_config_boundary_test',
        'auto_timestamp'  => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'common_config_boundary_test' => [
                'type'          => 'sqlite',
                'database'      => $sqliteFile,
                'prefix'        => '',
                'fields_strict' => true,
                'trigger_sql'   => true,
            ],
        ],
    ], 'database');

    Db::execute('PRAGMA journal_mode=WAL');
    Db::execute('PRAGMA busy_timeout=1000');
    Db::execute('CREATE TABLE config (varname TEXT COLLATE NOCASE PRIMARY KEY, value TEXT)');
    Db::execute("INSERT INTO config VALUES ('sitename', '初始站点'), ('mail_server', 'smtp.init.local'), ('nullable_key', NULL)");

    $selectCount = 0;
    $sqliteUpsertSeen = false;
    $concurrentHook = null;
    Db::listen(static function (string $sql) use (&$selectCount, &$sqliteUpsertSeen, &$concurrentHook): void {
        $trimmed = ltrim($sql);
        if (stripos($trimmed, 'SELECT ') === 0) {
            $selectCount++;
            if ($concurrentHook !== null && stripos($trimmed, 'FROM') !== false && stripos($trimmed, 'config') !== false) {
                $hook = $concurrentHook;
                $concurrentHook = null;
                $hook();
            }
        }
        if (stripos($trimmed, 'ON CONFLICT(varname) DO UPDATE') !== false) {
            $sqliteUpsertSeen = true;
        }
    });

    $commonSvc = ConfigService::getInstance();
    $adminSvc = AdminConfigService::getInstance();

    // 1. 验证公共与后台共享同一缓存标签
    assertCommonBoundary(
        ConfigService::CacheTagName === 'AdminConfig' && AdminConfigService::CacheTagName === ConfigService::CacheTagName,
        'ConfigService 与 AdminConfigService 必须共享同一 CacheTagName'
    );

    // 2. 双向验收 A：后台写 -> 公共读（同请求快照与跨请求共享缓存均立即生效）
    assertCommonBoundary($commonSvc->getConfig('sitename') === '初始站点', '预热公共配置缓存应读到初始值');
    $adminSvc->updateConfig(['sitename' => '后台更新后的站点', 'nonexistent_admin_key' => 'ignored']);
    assertCommonBoundary($commonSvc->getConfig('sitename') === '后台更新后的站点', '后台写后同请求公共服务应立即读到新值');
    assertCommonBoundary((ConfigModel::getConfigs(false)['sitename'] ?? '') === '后台更新后的站点', '后台写后 ConfigModel::getConfigs(false) 应读到新值');
    assertCommonBoundary($commonSvc->getConfig('nonexistent_admin_key', 'default') === 'default', 'AdminConfigService::updateConfig 应保持忽略不存在键语义');

    $app->instance('request', new Request());
    $selectBeforeCrossReq = $selectCount;
    $readsBeforeCrossReq = $testCache->getReadTimes();
    assertCommonBoundary($commonSvc->getConfig('sitename') === '后台更新后的站点', '后台写后新请求公共服务应读到新值');
    assertCommonBoundary(
        $selectCount === $selectBeforeCrossReq && $testCache->getReadTimes() === $readsBeforeCrossReq + 1,
        '跨请求热缓存命中应仅读取 1 次缓存驱动且 0 次 SQL 查询'
    );

    // 3. 双向验收 B：公共写（更新已有键 + 新增键）-> 后台读，并验证 SQLite 使用原子 ON CONFLICT upsert
    assertCommonBoundary($adminSvc->getConfig('mail_server')['data'] === 'smtp.init.local', '预热后台配置缓存应读到旧 SMTP');
    $commonSvc->updateConfig([
        'mail_server'       => 'smtp.common-updated.local',
        'common_custom_key' => 'created_by_common',
    ]);
    assertCommonBoundary($sqliteUpsertSeen, 'SQLite 配置写入应使用原子 ON CONFLICT upsert 语句');
    assertCommonBoundary($adminSvc->getConfig('mail_server')['data'] === 'smtp.common-updated.local', '公共写更新已有键后，后台读应立即生效');
    assertCommonBoundary($adminSvc->getConfig('common_custom_key')['data'] === 'created_by_common', '公共写新增配置键后，后台读应立即生效');
    assertCommonBoundary((ConfigModel::getConfigs()['common_custom_key'] ?? '') === 'created_by_common', '公共写新增配置键后，ConfigModel::getConfigs() 应立即生效');

    $app->instance('request', new Request());
    $selectBeforeAdminCrossReq = $selectCount;
    $readsBeforeAdminCrossReq = $testCache->getReadTimes();
    assertCommonBoundary($adminSvc->getConfig('mail_server')['data'] === 'smtp.common-updated.local', '公共写后跨请求后台读应命中最新值');
    assertCommonBoundary($adminSvc->getConfig('common_custom_key')['data'] === 'created_by_common', '公共写新增键跨请求后台读应生效');
    assertCommonBoundary(
        $selectCount === $selectBeforeAdminCrossReq && $testCache->getReadTimes() === $readsBeforeAdminCrossReq + 1,
        '同一新请求后续多次读取应直接命中请求快照（0 次新增 SQL、仅首次 1 次缓存读）'
    );

    // 4. 双向验收 C：ConfigModel::editConfigs() 写 -> 后台与公共读；严格区分请求快照、共享缓存与强制读库
    $afterEdit = ConfigModel::editConfigs(['sitename' => 'ConfigModel写入']);
    assertCommonBoundary(($afterEdit['sitename'] ?? '') === 'ConfigModel写入', 'ConfigModel::editConfigs 应返回刷新后的全量配置');
    assertCommonBoundary($adminSvc->getConfig('sitename')['data'] === 'ConfigModel写入', 'ConfigModel 写后后台服务应读到新值');
    assertCommonBoundary($commonSvc->getConfig('sitename') === 'ConfigModel写入', 'ConfigModel 写后公共服务应读到新值');

    // 验证公共服务启用缓存时保留精确匹配与零额外 SQL 语义，而后台保留排序规则兼容
    $selectBeforeMissing = $selectCount;
    $readsBeforeMissing = $testCache->getReadTimes();
    assertCommonBoundary($commonSvc->getConfig('SITENAME', 'fallback') === 'fallback', '公共服务启用缓存时应精确匹配键名并返回默认值');
    assertCommonBoundary($commonSvc->getConfig('truly_absent_key', 'fallback_absent') === 'fallback_absent', '公共服务读取不存在键应返回默认值');
    assertCommonBoundary(
        $selectCount === $selectBeforeMissing && $testCache->getReadTimes() === $readsBeforeMissing,
        '公共服务热快照下读取大小写不同或缺失的键不得触发额外 SQL 或缓存驱动读取'
    );
    assertCommonBoundary($adminSvc->getConfig('SITENAME')['data'] === 'ConfigModel写入', '后台单项读取应继续兼容数据库列排序规则');

    // 人为制造 DB、共享缓存与当前请求快照三层值差异，独立证明三层行为
    Db::name('config')->where('varname', 'sitename')->update(['value' => '直写数据库']);
    Cache::tag(ConfigService::CacheTagName)->set('AdminConfig_', [
        'sitename'     => '共享缓存注入值',
        'mail_server'  => 'smtp.common-updated.local',
        'nullable_key' => null,
    ]);

    $selectBeforeSnapshotHit = $selectCount;
    $readsBeforeSnapshotHit = $testCache->getReadTimes();
    assertCommonBoundary($commonSvc->getConfig('sitename') === 'ConfigModel写入', '当前请求应命中请求内快照，而非共享缓存或数据库');
    assertCommonBoundary(
        $selectCount === $selectBeforeSnapshotHit && $testCache->getReadTimes() === $readsBeforeSnapshotHit,
        '请求快照命中不应触发 SQL 或缓存驱动读取'
    );

    $selectBeforeForce = $selectCount;
    assertCommonBoundary((ConfigModel::getConfigs(true)['sitename'] ?? '') === '直写数据库', 'ConfigModel::getConfigs(true) 应绕过缓存读取最新库值');
    assertCommonBoundary($commonSvc->getConfig('sitename', '', false) === '直写数据库', 'ConfigService::getConfig(..., false) 应绕过缓存读取最新库值');
    assertCommonBoundary($selectCount === $selectBeforeForce + 2, '两次强制读库应各触发 1 次 SQL SELECT');
    assertCommonBoundary($commonSvc->getConfig('sitename') === 'ConfigModel写入', '强制读库不应污染当前请求快照');
    assertCommonBoundary($commonSvc->getConfig('nullable_key', 'fallback', false) === 'fallback', '强制读库对 null 值应保留默认值语义');
    assertCommonBoundary($adminSvc->getConfig('nullable_key', false)['data'] === null, '后台强制读库对 null 值应原样返回 null');

    // 切换新请求：应直接命中共享缓存注入值（0 SQL、+1 缓存读），而非数据库中的「直写数据库」
    $app->instance('request', new Request());
    $selectBeforeSharedHit = $selectCount;
    $readsBeforeSharedHit = $testCache->getReadTimes();
    assertCommonBoundary($commonSvc->getConfig('sitename') === '共享缓存注入值', '新请求应独立命中共享缓存而非直接读库');
    assertCommonBoundary(
        $selectCount === $selectBeforeSharedHit && $testCache->getReadTimes() === $readsBeforeSharedHit + 1,
        '新请求命中共享缓存时应 0 次 SQL、+1 次缓存驱动读取'
    );

    // 4.5 并发读写防陈旧回填回归：请求 A 冷缓存读到旧值后、回填共享缓存前，请求 B 通过独立连接更新配置并清缓存
    $commonSvc->clearConfigCache();
    Db::name('config')->where('varname', 'sitename')->update(['value' => '并发旧值']);
    $app->instance('request', new Request());
    $concurrentHook = static function () use ($commonSvc, $sqliteFile): void {
        $peerPdo = new PDO('sqlite:' . $sqliteFile);
        $peerPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $peerPdo->exec('PRAGMA busy_timeout=1000');
        $stmt = $peerPdo->prepare('UPDATE config SET value = :value WHERE varname = :varname');
        $stmt->execute([':value' => '并发新值', ':varname' => 'sitename']);
        $commonSvc->clearConfigCache();
    };
    $staleReadVal = $commonSvc->getConfig('sitename');
    assertCommonBoundary($staleReadVal === '并发旧值', '模拟请求 A 本次查询返回读库时的旧值');
    assertCommonBoundary(
        Cache::get('AdminConfig_') === null,
        '并发写导致缓存版本变化后，请求 A 不得将旧配置写入共享缓存'
    );

    $app->instance('request', new Request());
    assertCommonBoundary(
        $commonSvc->getConfig('sitename') === '并发新值',
        '请求 A 不得将旧配置回填至共享缓存，后续请求 C 必须读到并发写入的最新值'
    );
    assertCommonBoundary(
        is_array(Cache::get('AdminConfig_')) && (Cache::get('AdminConfig_')['sitename'] ?? '') === '并发新值',
        '请求 C 读取最新配置后应正常回填最新共享缓存'
    );

    // 4.6 脱离 Tag 索引的孤儿缓存清理回归：模拟 TagSet::clear 竞态导致 AdminConfig_ 脱离 AdminConfig 标签后，写配置仍可彻底失效
    Cache::tag(ConfigService::CacheTagName)->clear();
    Cache::set('AdminConfig_', ['sitename' => '孤儿旧缓存']);
    $app->instance('request', new Request());
    assertCommonBoundary($commonSvc->getConfig('sitename') === '孤儿旧缓存', '预置无标签归属的孤儿缓存应可被命中以构造复现前提');
    $commonSvc->updateConfig(['sitename' => '孤儿失效后新值']);
    assertCommonBoundary(Cache::get('AdminConfig_') === null, 'clearConfigCache 应显式删除主缓存键而非仅依赖标签索引');
    $app->instance('request', new Request());
    assertCommonBoundary(
        $commonSvc->getConfig('sitename') === '孤儿失效后新值',
        '即使主缓存键已脱离 AdminConfig 标签，配置更新后新请求也必须读到最新值'
    );

    // 5. 静态反向依赖核查：tp6/app/common 下除 #137 过渡兼容类外，不得存在任何 app\admin 引用
    $tp6Root = dirname(__DIR__);
    $commonDir = $tp6Root . '/app/common';
    $allowedCompatFiles = [
        realpath($commonDir . '/controller/AdminController.php'),
        realpath($commonDir . '/middleware/AdminAuth.php'),
    ];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($commonDir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $fileInfo) {
        if (!$fileInfo->isFile() || strtolower($fileInfo->getExtension()) !== 'php') {
            continue;
        }
        $realPath = realpath($fileInfo->getPathname());
        if (in_array($realPath, $allowedCompatFiles, true)) {
            continue;
        }
        $content = (string) file_get_contents($fileInfo->getPathname());
        assertCommonBoundary(
            stripos($content, 'app\\admin') === false,
            "common 模块业务实现不应反向依赖 app\\admin：{$fileInfo->getPathname()}"
        );
    }

    // 6. 验证 config/app.php 的 exception_tmpl 在切换子应用并模拟禁用 common 后仍可正确渲染错误页
    $app->http->name('admin');
    $app->setAppPath($app->getBasePath() . 'admin' . DIRECTORY_SEPARATOR);
    $reloadedAppConfig = require $tp6Root . '/config/app.php';
    $exceptionTmpl = (string) ($reloadedAppConfig['exception_tmpl'] ?? '');
    assertCommonBoundary(
        is_file($exceptionTmpl) && realpath($exceptionTmpl) === realpath($tp6Root . '/app/common/view/tpl_exception.php'),
        "多应用切换到 admin 后加载 config/app.php，exception_tmpl 仍必须指向 tp6/app/common/view/tpl_exception.php，实际: {$exceptionTmpl}"
    );

    Config::set(array_merge($reloadedAppConfig, [
        'deny_app_list'  => ['demo', 'common'],
        'show_error_msg' => false,
    ]), 'app');

    $handle = new ExceptionHandle($app);
    $errReq = new Request();
    $errReq->withServer(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/test/error']);
    $app->debug(false);
    $prodResp = $handle->render($errReq, new RuntimeException('模拟生产异常'));
    $prodHtml = (string) $prodResp->getContent();
    assertCommonBoundary(
        $prodResp->getCode() === 500
        && strpos($prodHtml, '<title>系统发生错误</title>') !== false
        && strpos($prodHtml, '页面错误！请稍后再试') !== false,
        '非调试模式下 tpl_exception.php 应正确渲染 500 错误页'
    );

    $app->debug(true);
    $debugResp = $handle->render($errReq, new RuntimeException('模拟调试异常消息'));
    $debugHtml = (string) $debugResp->getContent();
    assertCommonBoundary(
        $debugResp->getCode() === 500
        && strpos($debugHtml, '模拟调试异常消息') !== false
        && strpos($debugHtml, 'Call Stack') !== false,
        '调试模式下 tpl_exception.php 应正确渲染异常堆栈页'
    );

    echo "common_config_and_dependency_boundary_test passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . PHP_EOL . $e->getTraceAsString() . PHP_EOL);
    $exitCode = 1;
} finally {
    restore_error_handler();
    if ($testCache !== null) {
        try {
            $testCache->clear();
        } catch (Throwable $e) {
            // ignore cleanup error
        }
    }
    try {
        Db::connect()->close();
    } catch (Throwable $e) {
        // ignore cleanup error
    }
    removeCommonBoundaryDir($tempDir);
}

exit($exitCode);
