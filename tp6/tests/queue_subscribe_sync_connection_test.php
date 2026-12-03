<?php

namespace tests\queue_subscribe_sync_connection_test;

use ErrorException;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;
use app\common\libs\queue\connector\MonitorDatabase;
use app\common\model\queue\QueueMonitorModel;
use think\App;
use think\exception\Handle;
use think\facade\Config;
use think\facade\Db;
use think\facade\Queue;
use think\queue\Job;
use think\queue\Worker;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = new App(dirname(__DIR__));
$app->initialize();
Config::set(['close' => true], 'log');
Db::setLog(new NullLogger());

error_reporting(E_ALL);

set_error_handler(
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
 * @param bool $condition 条件结果
 * @param string $message 失败提示
 * @return void
 */
function assertQueueSubscribeSync(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

class SyncStringTestJob
{
    public static int $runs = 0;
    public static array $receivedData = [];

    public function fire(Job $job, $data): void
    {
        self::$runs++;
        self::$receivedData[] = $data;
    }
}

class SyncObjectTestJob
{
    public static int $runs = 0;
    public static array $tags = [];
    public string $tag;
    public bool $shouldFail;

    public function __construct(string $tag = '', bool $shouldFail = false)
    {
        $this->tag = $tag;
        $this->shouldFail = $shouldFail;
    }

    public function handle(): void
    {
        self::$runs++;
        self::$tags[] = $this->tag;
        if ($this->shouldFail) {
            throw new RuntimeException('sync_object_job_business_failure:' . $this->tag);
        }
    }
}

class SyncFailingTestJob
{
    public static int $runs = 0;

    public function fire(Job $job, $data): void
    {
        self::$runs++;
        throw new RuntimeException('sync_job_business_failure');
    }
}

class DatabaseRecordedTestJob
{
    public static int $runs = 0;

    public function fire(Job $job, $data): void
    {
        self::$runs++;
        if (!empty($data['nested_sync'])) {
            Queue::connection('sync')->push(SyncStringTestJob::class, ['nested' => 'ok']);
            Queue::connection('sync')->push(new SyncObjectTestJob('nested_obj_ok', false));
            try {
                Queue::connection('sync')->push(SyncFailingTestJob::class, ['nested' => 'fail']);
            } catch (RuntimeException $ignored) {
                // 预期捕获子同步任务异常，验证外层上下文不受干扰
            }
            try {
                Queue::connection('sync')->push(new SyncObjectTestJob('nested_obj_fail', true));
            } catch (RuntimeException $ignored) {
                // 预期捕获子同步对象任务异常，验证外层上下文不受干扰
            }
        }
        $job->delete();
    }
}

/**
 * 构建支持 SQLite :memory: 的队列配置
 *
 * @param App $app 应用实例
 * @param bool $monitorEnable 是否启用监控
 * @return void
 */
function applyQueueTestConfig(App $app, bool $monitorEnable): void
{
    Config::set([
        'default' => 'database',
        'connections' => [
            'sync' => [
                'type' => 'sync',
            ],
            'database' => [
                'type' => MonitorDatabase::class,
                'queue' => 'default',
                'table' => 'queue_jobs',
                'connection' => 'queue_sync_test',
                'retry_after' => 180,
            ],
        ],
        'failed' => [
            'type' => 'database',
            'table' => 'queue_failed_jobs',
        ],
        'monitor' => [
            'enable' => $monitorEnable,
            'table' => 'queue_monitor',
            'keep_days' => 7,
            'exception_max_length' => 8000,
            'payload_max_length' => 16000,
            'lost_after_seconds' => 3600,
            'worker_active_seconds' => 300,
        ],
    ], 'queue');
    $app->delete('queue');
}

/**
 * 在指定监控开关下执行完整 sync 与 database 测试矩阵
 *
 * @param App $app 应用实例
 * @param bool $monitorEnable 是否启用监控
 * @return void
 */
function runSyncAndDatabaseSuite(App $app, bool $monitorEnable): void
{
    $modeLabel = $monitorEnable ? '监控开启' : '监控关闭';
    applyQueueTestConfig($app, $monitorEnable);
    $worker = new Worker($app->make('queue'), $app->event, $app->make(Handle::class), $app->cache);
    $initialMonitorCount = Db::name('queue_monitor')->count();

    // 1. sync 类名任务（成功）
    SyncStringTestJob::$runs = 0;
    SyncStringTestJob::$receivedData = [];
    Queue::connection('sync')->push(SyncStringTestJob::class, ['mode' => $modeLabel]);
    assertQueueSubscribeSync(SyncStringTestJob::$runs === 1, "{$modeLabel}时 sync 类名任务应执行 1 次");
    assertQueueSubscribeSync(
        SyncStringTestJob::$receivedData === [['mode' => $modeLabel]],
        "{$modeLabel}时 sync 类名任务参数应透传"
    );
    assertQueueSubscribeSync(
        Db::name('queue_monitor')->count() === $initialMonitorCount,
        "{$modeLabel}时 sync 类名任务不应写入 queue_monitor"
    );

    // 2. sync 对象任务（成功）
    SyncObjectTestJob::$runs = 0;
    SyncObjectTestJob::$tags = [];
    Queue::connection('sync')->push(new SyncObjectTestJob('obj_' . ($monitorEnable ? 'on' : 'off'), false));
    assertQueueSubscribeSync(SyncObjectTestJob::$runs === 1, "{$modeLabel}时 sync 对象任务应执行 1 次");
    assertQueueSubscribeSync(
        Db::name('queue_monitor')->count() === $initialMonitorCount,
        "{$modeLabel}时 sync 对象任务不应写入 queue_monitor"
    );

    // 3. sync 类名任务（抛异常）
    SyncFailingTestJob::$runs = 0;
    $caughtMessage = '';
    try {
        Queue::connection('sync')->push(SyncFailingTestJob::class, ['mode' => $modeLabel]);
    } catch (RuntimeException $e) {
        $caughtMessage = $e->getMessage();
    }
    assertQueueSubscribeSync(SyncFailingTestJob::$runs === 1, "{$modeLabel}时失败的 sync 类名任务应执行 1 次");
    assertQueueSubscribeSync(
        $caughtMessage === 'sync_job_business_failure',
        "{$modeLabel}时 sync 类名任务抛错应保留原始异常，实际: {$caughtMessage}"
    );
    assertQueueSubscribeSync(
        Db::name('queue_monitor')->count() === $initialMonitorCount,
        "{$modeLabel}时失败的 sync 类名任务不应写入 queue_monitor"
    );

    // 4. sync 对象任务（抛异常）
    SyncObjectTestJob::$runs = 0;
    SyncObjectTestJob::$tags = [];
    $caughtObjectMessage = '';
    try {
        Queue::connection('sync')->push(new SyncObjectTestJob('fail_obj', true));
    } catch (RuntimeException $e) {
        $caughtObjectMessage = $e->getMessage();
    }
    assertQueueSubscribeSync(SyncObjectTestJob::$runs === 1, "{$modeLabel}时失败的 sync 对象任务应执行 1 次");
    assertQueueSubscribeSync(
        $caughtObjectMessage === 'sync_object_job_business_failure:fail_obj',
        "{$modeLabel}时 sync 对象任务抛错应保留原始异常，实际: {$caughtObjectMessage}"
    );
    assertQueueSubscribeSync(
        Db::name('queue_monitor')->count() === $initialMonitorCount,
        "{$modeLabel}时失败的 sync 对象任务不应写入 queue_monitor"
    );

    // 5. 普通 database 任务
    DatabaseRecordedTestJob::$runs = 0;
    $pushedId1 = Queue::connection('database')->push(DatabaseRecordedTestJob::class, ['nested_sync' => false]);
    $popped1 = Queue::connection('database')->pop('default');
    assertQueueSubscribeSync($popped1 !== null, "{$modeLabel}时应弹出第 1 条 database 任务");
    $worker->process('database', $popped1, 3, 0);
    assertQueueSubscribeSync(DatabaseRecordedTestJob::$runs === 1, "{$modeLabel}时第 1 条 database 任务应执行 1 次");

    if ($monitorEnable) {
        $row1 = Db::name('queue_monitor')->where('queue_job_id', intval($pushedId1))->find();
        assertQueueSubscribeSync(
            is_array($row1) && ($row1['status'] ?? '') === QueueMonitorModel::STATUS_SUCCEEDED,
            "{$modeLabel}时 database 任务应记录为 succeeded"
        );
    } else {
        assertQueueSubscribeSync(
            Db::name('queue_monitor')->count() === $initialMonitorCount,
            "{$modeLabel}时 database 任务不应新增 queue_monitor 记录"
        );
    }

    // 6. database 任务内嵌成功与失败的 sync（类名及对象）任务
    SyncStringTestJob::$runs = 0;
    SyncObjectTestJob::$runs = 0;
    SyncObjectTestJob::$tags = [];
    SyncFailingTestJob::$runs = 0;
    DatabaseRecordedTestJob::$runs = 0;
    $pushedId2 = Queue::connection('database')->push(DatabaseRecordedTestJob::class, ['nested_sync' => true]);
    $popped2 = Queue::connection('database')->pop('default');
    assertQueueSubscribeSync($popped2 !== null, "{$modeLabel}时应弹出嵌套 sync 的 database 任务");
    $worker->process('database', $popped2, 3, 0);
    assertQueueSubscribeSync(DatabaseRecordedTestJob::$runs === 1, "{$modeLabel}时外层 database 任务应执行 1 次");
    assertQueueSubscribeSync(SyncStringTestJob::$runs === 1, "{$modeLabel}时内层 sync 类名任务应执行 1 次");
    assertQueueSubscribeSync(SyncObjectTestJob::$runs === 2, "{$modeLabel}时内层 sync 对象任务（成功+失败）应执行 2 次");
    assertQueueSubscribeSync(SyncFailingTestJob::$runs === 1, "{$modeLabel}时内层失败 sync 类名任务应执行 1 次");

    if ($monitorEnable) {
        $row2 = Db::name('queue_monitor')->where('queue_job_id', intval($pushedId2))->find();
        assertQueueSubscribeSync(
            is_array($row2) && ($row2['status'] ?? '') === QueueMonitorModel::STATUS_SUCCEEDED,
            "{$modeLabel}时嵌套 sync 不应清空外层上下文，外层记录应更新为 succeeded"
        );
        assertQueueSubscribeSync(
            Db::name('queue_monitor')->count() === $initialMonitorCount + 2,
            "{$modeLabel}时仅两条 database 任务应写入 queue_monitor"
        );
    } else {
        assertQueueSubscribeSync(
            Db::name('queue_monitor')->count() === $initialMonitorCount,
            "{$modeLabel}时嵌套场景仍不应新增 queue_monitor 记录"
        );
    }
}

try {
    assertQueueSubscribeSync($app->runningInConsole(), '测试必须在 CLI 环境运行以激活 QueueSubscribe');

    Config::set([
        'default' => 'queue_sync_test',
        'auto_timestamp' => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections' => [
            'queue_sync_test' => [
                'type' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Db::execute('CREATE TABLE queue_jobs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        queue VARCHAR(255) NOT NULL,
        payload TEXT NOT NULL,
        attempts INTEGER NOT NULL,
        reserve_time INTEGER DEFAULT NULL,
        available_time INTEGER NOT NULL,
        create_time INTEGER NOT NULL
    )');

    Db::execute('CREATE TABLE queue_monitor (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        monitor_uuid VARCHAR(36) NOT NULL DEFAULT "",
        queue_job_id INTEGER NOT NULL DEFAULT 0,
        connection VARCHAR(64) NOT NULL DEFAULT "",
        queue VARCHAR(128) NOT NULL DEFAULT "",
        job_name VARCHAR(255) NOT NULL DEFAULT "",
        attempt INTEGER NOT NULL DEFAULT 0,
        status VARCHAR(16) NOT NULL DEFAULT "",
        pushed_at INTEGER NOT NULL DEFAULT 0,
        started_at INTEGER NOT NULL DEFAULT 0,
        finished_at INTEGER NOT NULL DEFAULT 0,
        wait_ms INTEGER NOT NULL DEFAULT 0,
        duration_ms INTEGER NOT NULL DEFAULT 0,
        memory_peak INTEGER NOT NULL DEFAULT 0,
        hostname VARCHAR(128) NOT NULL DEFAULT "",
        pid INTEGER NOT NULL DEFAULT 0,
        exception_class VARCHAR(255) NOT NULL DEFAULT "",
        exception_message TEXT,
        payload TEXT,
        create_time INTEGER NOT NULL DEFAULT 0
    )');

    runSyncAndDatabaseSuite($app, true);
    runSyncAndDatabaseSuite($app, false);

    echo "queue_subscribe_sync_connection_test passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    exit(1);
} finally {
    restore_error_handler();
}
