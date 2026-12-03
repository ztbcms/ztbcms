<?php

namespace tests\queue_subscribe_sync_connection_test;

use ErrorException;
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
    public string $tag;

    public function __construct(string $tag = '')
    {
        $this->tag = $tag;
    }

    public function handle(): void
    {
        self::$runs++;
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
            try {
                Queue::connection('sync')->push(SyncFailingTestJob::class, ['nested' => 'fail']);
            } catch (RuntimeException $ignored) {
                // 预期捕获子同步任务异常，验证外层上下文不受干扰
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

    // 场景 A：监控开启时
    applyQueueTestConfig($app, true);
    $worker = new Worker($app->make('queue'), $app->event, $app->make(Handle::class), $app->cache);

    SyncStringTestJob::$runs = 0;
    SyncStringTestJob::$receivedData = [];
    Queue::connection('sync')->push(SyncStringTestJob::class, ['case' => 'monitor_on_string']);
    assertQueueSubscribeSync(SyncStringTestJob::$runs === 1, '监控开启时 sync 类名任务应执行 1 次');
    assertQueueSubscribeSync(
        SyncStringTestJob::$receivedData === [['case' => 'monitor_on_string']],
        '监控开启时 sync 类名任务参数应透传'
    );
    assertQueueSubscribeSync(Db::name('queue_monitor')->count() === 0, 'sync 任务不应写入 queue_monitor');

    SyncObjectTestJob::$runs = 0;
    Queue::connection('sync')->push(new SyncObjectTestJob('obj_on'));
    assertQueueSubscribeSync(SyncObjectTestJob::$runs === 1, '监控开启时 sync 对象任务应执行 1 次');
    assertQueueSubscribeSync(Db::name('queue_monitor')->count() === 0, 'sync 对象任务不应写入 queue_monitor');

    SyncFailingTestJob::$runs = 0;
    $caughtMessage = '';
    try {
        Queue::connection('sync')->push(SyncFailingTestJob::class, ['case' => 'fail']);
    } catch (RuntimeException $e) {
        $caughtMessage = $e->getMessage();
    }
    assertQueueSubscribeSync(SyncFailingTestJob::$runs === 1, '监控开启时失败的 sync 任务也应实际执行 1 次');
    assertQueueSubscribeSync(
        $caughtMessage === 'sync_job_business_failure',
        'sync 任务抛错应保留原始异常而非被 QueueSubscribe TypeError 覆盖，实际: ' . $caughtMessage
    );

    // 正常 database 任务在监控开启时应正常记录
    DatabaseRecordedTestJob::$runs = 0;
    $pushedId1 = Queue::connection('database')->push(DatabaseRecordedTestJob::class, ['nested_sync' => false]);
    $popped1 = Queue::connection('database')->pop('default');
    assertQueueSubscribeSync($popped1 !== null, '应弹出第 1 条 database 任务');
    $worker->process('database', $popped1, 3, 0);
    assertQueueSubscribeSync(DatabaseRecordedTestJob::$runs === 1, '第 1 条 database 任务应执行 1 次');
    $row1 = Db::name('queue_monitor')->where('queue_job_id', intval($pushedId1))->find();
    assertQueueSubscribeSync(
        is_array($row1) && ($row1['status'] ?? '') === QueueMonitorModel::STATUS_SUCCEEDED,
        'database 任务应记录为 succeeded'
    );

    // 嵌套场景：database 任务执行期间内部调用 sync 推送，不应破坏外层监控上下文
    SyncStringTestJob::$runs = 0;
    SyncFailingTestJob::$runs = 0;
    DatabaseRecordedTestJob::$runs = 0;
    $pushedId2 = Queue::connection('database')->push(DatabaseRecordedTestJob::class, ['nested_sync' => true]);
    $popped2 = Queue::connection('database')->pop('default');
    assertQueueSubscribeSync($popped2 !== null, '应弹出第 2 条 database 任务');
    $worker->process('database', $popped2, 3, 0);
    assertQueueSubscribeSync(DatabaseRecordedTestJob::$runs === 1, '嵌套场景外层 database 任务应执行 1 次');
    assertQueueSubscribeSync(SyncStringTestJob::$runs === 1, '嵌套场景内层成功 sync 任务应执行 1 次');
    assertQueueSubscribeSync(SyncFailingTestJob::$runs === 1, '嵌套场景内层失败 sync 任务应执行 1 次');
    $row2 = Db::name('queue_monitor')->where('queue_job_id', intval($pushedId2))->find();
    assertQueueSubscribeSync(
        is_array($row2) && ($row2['status'] ?? '') === QueueMonitorModel::STATUS_SUCCEEDED,
        '嵌套 sync 不应清空外层 current 上下文，外层记录应更新为 succeeded'
    );

    // 场景 B：监控关闭时
    applyQueueTestConfig($app, false);
    $worker = new Worker($app->make('queue'), $app->event, $app->make(Handle::class), $app->cache);
    $beforeMonitorCount = Db::name('queue_monitor')->count();

    SyncStringTestJob::$runs = 0;
    Queue::connection('sync')->push(SyncStringTestJob::class, ['case' => 'monitor_off_string']);
    assertQueueSubscribeSync(SyncStringTestJob::$runs === 1, '监控关闭时 sync 类名任务应执行 1 次');

    SyncObjectTestJob::$runs = 0;
    Queue::connection('sync')->push(new SyncObjectTestJob('obj_off'));
    assertQueueSubscribeSync(SyncObjectTestJob::$runs === 1, '监控关闭时 sync 对象任务应执行 1 次');

    DatabaseRecordedTestJob::$runs = 0;
    Queue::connection('database')->push(DatabaseRecordedTestJob::class, ['nested_sync' => false]);
    $popped3 = Queue::connection('database')->pop('default');
    assertQueueSubscribeSync($popped3 !== null, '监控关闭时应弹出 database 任务');
    $worker->process('database', $popped3, 3, 0);
    assertQueueSubscribeSync(DatabaseRecordedTestJob::$runs === 1, '监控关闭时 database 任务仍应执行 1 次');
    assertQueueSubscribeSync(
        Db::name('queue_monitor')->count() === $beforeMonitorCount,
        '监控关闭时不应新增 queue_monitor 记录'
    );

    echo "queue_subscribe_sync_connection_test passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    exit(1);
} finally {
    restore_error_handler();
}
