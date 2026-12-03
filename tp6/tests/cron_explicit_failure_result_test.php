<?php

use app\common\controller\cron\Dashboard;
use app\common\cronscript\CronScript;
use app\common\model\cron\CronConfigModel;
use app\common\model\cron\CronLogModel;
use app\common\model\cron\CronModel;
use app\common\model\cron\CronSchedulingLogModel;
use app\common\service\cron\CronService;
use think\App;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;
use think\Request;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

/**
 * 返回 createReturn(false, ...) 的失败脚本
 */
class CronExplicitStatusFalseTask extends CronScript
{
    public function run($cronId): array
    {
        return self::createReturn(false, ['cron_id' => $cronId, 'reason' => 'remote_timeout'], '业务校验失败');
    }
}

/**
 * 返回 ['status' => 0] 的失败脚本
 */
class CronExplicitStatusZeroTask extends CronScript
{
    public function run($cronId): array
    {
        return ['status' => 0, 'msg' => 'status为0'];
    }
}

/**
 * 直接返回 bool false 的失败脚本
 */
class CronExplicitBoolFalseTask extends CronScript
{
    public function run($cronId)
    {
        return false;
    }
}

/**
 * 兼容旧版仅返回统计数组（不含 status 键）的脚本
 */
class CronLegacyStatsArrayTask extends CronScript
{
    public function run($cronId): array
    {
        return ['total' => 5, 'success' => 3, 'error' => 2];
    }
}

/**
 * 兼容旧版仅返回全零统计数组的脚本
 */
class CronLegacyEmptyStatsArrayTask extends CronScript
{
    public function run($cronId): array
    {
        return ['total' => 0, 'success' => 0, 'error' => 0];
    }
}

/**
 * 返回 createReturn(true, ...) 的成功脚本
 */
class CronExplicitStatusTrueTask extends CronScript
{
    public function run($cronId): array
    {
        return self::createReturn(true, ['ok' => 1], '执行成功');
    }
}

/**
 * 无返回值（null）的兼容脚本
 */
class CronNullReturnTask extends CronScript
{
    public function run($cronId)
    {
        return null;
    }
}

/**
 * 返回标量 0 的兼容脚本
 */
class CronScalarZeroReturnTask extends CronScript
{
    public function run($cronId)
    {
        return 0;
    }
}

/**
 * 抛出 RuntimeException 的脚本
 */
class CronExceptionTask extends CronScript
{
    public function run($cronId)
    {
        throw new RuntimeException('boom_exception');
    }
}

/**
 * 抛出 Error 的脚本
 */
class CronPhpErrorTask extends CronScript
{
    public function run($cronId)
    {
        throw new TypeError('boom_type_error');
    }
}

/**
 * 断言条件成立
 *
 * @param bool   $condition 条件表达式
 * @param string $message   失败提示
 * @return void
 */
function assertExplicitFailure(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$app = null;
$originalDbConfig = null;
$originalCacheConfig = null;
$originalRuntimePath = null;
$tempRoot = sys_get_temp_dir() . '/ztbcms_cron_explicit_fail_test_' . uniqid('', true);
$tempRuntimeDir = $tempRoot . '/runtime';
$tempCacheDir = $tempRoot . '/cache';
$exitCode = 0;

error_reporting(E_ALL);

set_error_handler(
    function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

try {
    if (!mkdir($tempRuntimeDir, 0777, true) && !is_dir($tempRuntimeDir)) {
        throw new RuntimeException('无法创建临时 runtime 目录');
    }
    if (!mkdir($tempCacheDir, 0777, true) && !is_dir($tempCacheDir)) {
        throw new RuntimeException('无法创建临时缓存目录');
    }

    $app = new App(dirname(__DIR__));
    $app->initialize();
    $originalDbConfig = Config::get('database');
    $originalCacheConfig = Config::get('cache');
    $originalRuntimePath = $app->getRuntimePath();
    $app->setRuntimePath($tempRuntimeDir . DIRECTORY_SEPARATOR);

    Config::set([
        'default' => 'cron_explicit_fail_test',
        'auto_timestamp' => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections' => [
            'cron_explicit_fail_test' => [
                'type' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    configureIsolatedTestFileCache($tempCacheDir);
    Cache::clear();

    Db::execute('CREATE TABLE cron_config (
        key VARCHAR(32) NOT NULL DEFAULT "",
        value VARCHAR(256) NOT NULL DEFAULT "",
        title VARCHAR(32) NOT NULL DEFAULT "",
        descrption VARCHAR(32) NOT NULL DEFAULT ""
    )');
    Db::execute('CREATE TABLE cron (
        cron_id INTEGER PRIMARY KEY AUTOINCREMENT,
        type INTEGER DEFAULT 0,
        subject VARCHAR(50) NOT NULL DEFAULT "",
        loop_type VARCHAR(10) NOT NULL DEFAULT "",
        loop_daytime VARCHAR(50) NOT NULL DEFAULT "",
        cron_file VARCHAR(512) NOT NULL DEFAULT "",
        isopen INTEGER NOT NULL DEFAULT 1,
        created_time INTEGER NOT NULL DEFAULT 0,
        modified_time INTEGER NOT NULL DEFAULT 0,
        next_time INTEGER NOT NULL DEFAULT 0,
        data TEXT
    )');
    Db::execute('CREATE TABLE cron_scheduling_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        start_time INTEGER NOT NULL,
        end_time INTEGER NOT NULL,
        use_time INTEGER NOT NULL,
        error_count INTEGER NOT NULL,
        cron_count INTEGER NOT NULL
    )');
    Db::execute('CREATE TABLE cron_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        cron_id INTEGER NOT NULL DEFAULT 0,
        start_time INTEGER NOT NULL DEFAULT 0,
        end_time INTEGER NOT NULL DEFAULT 0,
        result INTEGER NOT NULL DEFAULT 0,
        use_time INTEGER NOT NULL DEFAULT 0,
        result_msg TEXT
    )');

    Db::name('cron_config')->insertAll([
        ['key' => CronConfigModel::KEY_ENABLE_CRON, 'value' => (string) CronConfigModel::ENABLE_YES, 'title' => '是否启用', 'descrption' => ''],
        ['key' => CronConfigModel::KEY_ENABLE_SECRET_KEY, 'value' => 'fail_test_secret', 'title' => '私钥', 'descrption' => ''],
    ]);

    $dashboardRef = new ReflectionClass(Dashboard::class);
    /** @var Dashboard $dashboard */
    $dashboard = $dashboardRef->newInstanceWithoutConstructor();

    $runManual = function (int $cronId) use ($app, $dashboard): array {
        $req = new Request();
        $req->withServer(['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1']);
        $req->setMethod('POST');
        $req->withPost([
            '_action' => 'runAction',
            'cron_id' => $cronId,
        ]);
        $app->instance('request', $req);
        return $dashboard->cron($req);
    };

    $seedCron = function (string $className, bool $due = true): int {
        $now = time();
        return (int) Db::name('cron')->insertGetId([
            'type' => 0,
            'subject' => $className,
            'loop_type' => 'now',
            'loop_daytime' => '0-0-5',
            'cron_file' => $className,
            'isopen' => CronModel::OPEN_STATUS_ON,
            'created_time' => $now - 100,
            'modified_time' => 0,
            'next_time' => $due ? ($now - 60) : ($now + 3600),
            'data' => '',
        ]);
    };

    // 1. 显式返回失败（createReturn(false, ...) / ['status' => 0] / false）与异常处理：手动执行失败 + 日志失败 + 调度 error_count +1
    $failureClasses = [
        [CronExplicitStatusFalseTask::class, '业务校验失败'],
        [CronExplicitStatusZeroTask::class, 'status为0'],
        [CronExplicitBoolFalseTask::class, '执行失败'],
        [CronExceptionTask::class, 'boom_exception'],
        [CronPhpErrorTask::class, 'boom_type_error'],
    ];

    foreach ($failureClasses as [$cls, $expectedMsgSubstr]) {
        Db::execute('DELETE FROM cron');
        Db::execute('DELETE FROM cron_log');
        Db::execute('DELETE FROM cron_scheduling_log');

        $id = $seedCron($cls, true);

        // 手动执行验证
        $manualRes = $runManual($id);
        assertExplicitFailure(
            ($manualRes['status'] ?? true) === false && ($manualRes['msg'] ?? '') === '执行失败',
            $cls . ' 手动执行应返回失败，实际: ' . json_encode($manualRes, JSON_UNESCAPED_UNICODE)
        );
        $manualLog = CronLogModel::where('cron_id', $id)->order('id', 'DESC')->find();
        assertExplicitFailure(
            $manualLog && (int) $manualLog->result === CronLogModel::RESULT_FAIL
            && strpos((string) $manualLog->result_msg, $expectedMsgSubstr) !== false,
            $cls . ' 手动执行日志应记为 FAIL 且保留错误信息'
        );

        // 调度器执行验证（error_amount = 1, cron_scheduling_log.error_count = 1）
        $schedRes = CronService::runScheduler([]);
        assertExplicitFailure(
            ($schedRes['data']['total_amount'] ?? -1) === 1
            && ($schedRes['data']['error_amount'] ?? -1) === 1,
            $cls . ' 调度器 error_amount 必须为 1，实际: ' . json_encode($schedRes, JSON_UNESCAPED_UNICODE)
        );
        $schedLog = CronSchedulingLogModel::order('id', 'DESC')->find();
        assertExplicitFailure(
            $schedLog && (int) $schedLog->error_count === 1 && (int) $schedLog->cron_count === 1,
            $cls . ' 调度汇总日志 error_count 必须为 1'
        );
        $cronLogLatest = CronLogModel::where('cron_id', $id)->order('id', 'DESC')->find();
        assertExplicitFailure(
            $cronLogLatest && (int) $cronLogLatest->result === CronLogModel::RESULT_FAIL
            && strpos((string) $cronLogLatest->result_msg, $expectedMsgSubstr) !== false,
            $cls . ' 调度后最新任务日志应记为 FAIL'
        );
    }

    // 2. 向后兼容（统计数组不含 status 键、createReturn(true)、null、标量 0）：手动执行成功 + 日志成功 + 调度 error_count = 0
    $successClasses = [
        [CronLegacyStatsArrayTask::class, '"error":2'],
        [CronLegacyEmptyStatsArrayTask::class, '"total":0'],
        [CronExplicitStatusTrueTask::class, '执行成功'],
        [CronNullReturnTask::class, '未返回结果'],
        [CronScalarZeroReturnTask::class, '0'],
    ];

    foreach ($successClasses as [$cls, $expectedMsgSubstr]) {
        Db::execute('DELETE FROM cron');
        Db::execute('DELETE FROM cron_log');
        Db::execute('DELETE FROM cron_scheduling_log');

        $id = $seedCron($cls, true);

        $manualRes = $runManual($id);
        assertExplicitFailure(
            ($manualRes['status'] ?? false) === true && ($manualRes['msg'] ?? '') === '执行成功',
            $cls . ' 手动执行应兼容成功，实际: ' . json_encode($manualRes, JSON_UNESCAPED_UNICODE)
        );
        $manualLog = CronLogModel::where('cron_id', $id)->order('id', 'DESC')->find();
        assertExplicitFailure(
            $manualLog && (int) $manualLog->result === CronLogModel::RESULT_SUCCESS
            && strpos((string) $manualLog->result_msg, $expectedMsgSubstr) !== false,
            $cls . ' 日志应记为 SUCCESS 且保留正文，实际: ' . ($manualLog ? $manualLog->result_msg : 'null')
        );

        $schedRes = CronService::runScheduler([]);
        assertExplicitFailure(
            ($schedRes['data']['total_amount'] ?? -1) === 1
            && ($schedRes['data']['error_amount'] ?? -1) === 0,
            $cls . ' 调度器 error_amount 必须为 0，实际: ' . json_encode($schedRes, JSON_UNESCAPED_UNICODE)
        );
        $schedLog = CronSchedulingLogModel::order('id', 'DESC')->find();
        assertExplicitFailure(
            $schedLog && (int) $schedLog->error_count === 0,
            $cls . ' 调度汇总日志 error_count 必须为 0'
        );
    }

    echo "cron_explicit_failure_result_test passed\n";
} catch (\Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    if ($app !== null && $originalRuntimePath !== null) {
        $app->setRuntimePath($originalRuntimePath);
    }
    if (is_array($originalDbConfig)) {
        Config::set($originalDbConfig, 'database');
    }
    if (is_array($originalCacheConfig)) {
        Config::set($originalCacheConfig, 'cache');
    }
    restore_error_handler();
    if (is_dir($tempRoot)) {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tempRoot, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isLink() || !$item->isDir()) {
                @unlink($item->getPathname());
            } else {
                @rmdir($item->getPathname());
            }
        }
        @rmdir($tempRoot);
    }
}

if ($exitCode !== 0) {
    exit($exitCode);
}
