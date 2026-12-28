<?php

namespace tests\queue_failed_job_retry_safety_test;

use ErrorException;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;
use app\common\libs\queue\connector\MonitorDatabase;
use app\common\service\queue\QueueFailedJobService;
use think\App;
use think\facade\Config;
use think\facade\Db;
use think\facade\Log;
use think\queue\Connector;
use think\queue\connector\Redis as RedisConnector;
use think\queue\connector\Sync as SyncConnector;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = new App(dirname(__DIR__));
$app->initialize();
Config::set(['close' => true], 'log');
Db::setLog(new NullLogger());

error_reporting(E_ALL);
set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

/**
 * 断言条件成立
 *
 * @param bool   $condition 条件表达式
 * @param string $message   失败提示
 * @return void
 */
function assertRetrySafety(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

class SpyLogger extends AbstractLogger
{
    /** @var array<int, array{level: string, message: string}> */
    public array $records = [];

    public function log($level, $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message];
    }
}

class CustomSyncConnector extends SyncConnector
{
    public static function __make($config)
    {
        return new static();
    }
}

class StubExternalConnector extends Connector
{
    /** @var mixed */
    public static $nextReturn = 'job-ok-1';

    /** @var bool|null */
    public static ?bool $sawTransaction = null;

    /** @var array<int, array{payload: string, queue: string|null}> */
    public static array $pushed = [];

    /** @var callable|null */
    public static $onPushCallback = null;

    public static function __make($config)
    {
        return new static();
    }

    public function size($queue = null) { return 0; }
    public function push($job, $data = '', $queue = null) { return null; }
    public function later($delay, $job, $data = '', $queue = null) { return null; }
    public function pop($queue = null) { return null; }

    public function pushRaw($payload, $queue = null, array $options = [])
    {
        $pdo = Db::connect('retry_safety_test')->getPdo();
        self::$sawTransaction = $pdo instanceof \PDO ? $pdo->inTransaction() : null;
        self::$pushed[] = ['payload' => (string) $payload, 'queue' => $queue];
        if (self::$onPushCallback !== null) {
            (self::$onPushCallback)();
        }
        return self::$nextReturn;
    }
}

class FakeRedisNoIdClient
{
    /** @var string[] */
    public array $items = [];

    public function rPush(string $key, string $payload): int
    {
        $this->items[] = $payload;
        return count($this->items);
    }
}

class FakeRedisNoIdConnector extends RedisConnector
{
    /** @var FakeRedisNoIdClient|null */
    public static ?FakeRedisNoIdClient $client = null;

    public static function __make($config)
    {
        self::$client = self::$client ?? new FakeRedisNoIdClient();
        return new static(self::$client, $config['queue'] ?? 'default', 60, null);
    }
}

class ThrowingPushDatabaseConnector extends MonitorDatabase
{
    /** @var callable|null */
    public static $afterPush = null;

    public function pushRaw($payload, $queue = null, array $options = [])
    {
        $id = parent::pushRaw($payload, $queue, $options);
        if (self::$afterPush !== null) {
            (self::$afterPush)();
        }
        return $id;
    }

    public static function __make(\think\Db $db, $config)
    {
        $connection = $db->connect($config['connection'] ?? null);
        return new static($connection, $config['table'], $config['queue'], $config['retry_after'] ?? 60);
    }
}

$exitCode = 0;

try {
    Config::set([
        'default' => 'retry_safety_test',
        'auto_timestamp' => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections' => [
            'retry_safety_test' => [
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
    Db::execute('CREATE TABLE queue_failed_jobs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        connection TEXT NOT NULL,
        queue TEXT NOT NULL,
        payload TEXT NOT NULL,
        exception TEXT NOT NULL,
        fail_time TEXT NOT NULL DEFAULT ""
    )');

    Config::set([
        'default' => 'database',
        'connections' => [
            'sync' => ['type' => 'sync'],
            'custom_sync' => ['type' => CustomSyncConnector::class],
            'database' => [
                'type' => MonitorDatabase::class,
                'queue' => 'default',
                'table' => 'queue_jobs',
                'connection' => 'retry_safety_test',
                'retry_after' => 180,
            ],
            'ext_stub' => ['type' => StubExternalConnector::class, 'queue' => 'default'],
            'redis_noid' => ['type' => FakeRedisNoIdConnector::class, 'queue' => 'default'],
        ],
        'failed' => ['type' => 'database', 'table' => 'queue_failed_jobs'],
        'monitor' => ['enable' => false],
    ], 'queue');
    $app->delete('queue');

    $service = new QueueFailedJobService();
    $basePayload = json_encode(['job' => 'app\\job\\DemoJob', 'data' => ['a' => 1]]);

    // 1. 内置 sync 驱动必须拒绝重试并保留记录
    $syncId = (int) Db::name('queue_failed_jobs')->insertGetId([
        'connection' => 'sync',
        'queue' => 'default',
        'payload' => $basePayload,
        'exception' => 'SyncError',
        'fail_time' => date('Y-m-d H:i:s'),
    ]);
    $syncRes = $service->retry([$syncId]);
    assertRetrySafety(($syncRes['status'] ?? true) === false, 'sync 驱动重试必须返回失败');
    assertRetrySafety(strpos((string) ($syncRes['data']['errors'][0]['msg'] ?? ''), 'sync') !== false, 'sync 错误信息应明确提示驱动类型');
    assertRetrySafety((int) Db::name('queue_failed_jobs')->where('id', $syncId)->count() === 1, 'sync 失败记录不得被删除');

    // 2. 自定义 Sync 子类驱动必须拒绝重试并保留记录
    $customSyncId = (int) Db::name('queue_failed_jobs')->insertGetId([
        'connection' => 'custom_sync',
        'queue' => 'default',
        'payload' => $basePayload,
        'exception' => 'CustomSyncError',
        'fail_time' => date('Y-m-d H:i:s'),
    ]);
    $customSyncRes = $service->retry([$customSyncId]);
    assertRetrySafety(($customSyncRes['status'] ?? true) === false, '自定义 Sync 子类驱动重试必须返回失败');
    assertRetrySafety((int) Db::name('queue_failed_jobs')->where('id', $customSyncId)->count() === 1, '自定义 Sync 子类失败记录不得被删除');

    // 3. pushRaw() 返回 null / false / 0 / '' 均必须判定失败并保留失败记录
    $extId = (int) Db::name('queue_failed_jobs')->insertGetId([
        'connection' => 'ext_stub',
        'queue' => 'default',
        'payload' => $basePayload,
        'exception' => 'ExtError',
        'fail_time' => date('Y-m-d H:i:s'),
    ]);
    foreach ([null, false, 0, '0', ''] as $badReturn) {
        StubExternalConnector::$nextReturn = $badReturn;
        $badRes = $service->retry([$extId]);
        assertRetrySafety(($badRes['status'] ?? true) === false, 'pushRaw 返回无效值必须判定失败: ' . var_export($badReturn, true));
        assertRetrySafety((int) Db::name('queue_failed_jobs')->where('id', $extId)->count() === 1, 'pushRaw 失败不得删除记录');
    }

    // 4. 外部驱动 pushRaw() 必须在事务外执行
    StubExternalConnector::$nextReturn = 'ext-job-99';
    StubExternalConnector::$sawTransaction = null;
    $okExtRes = $service->retry([$extId]);
    assertRetrySafety(($okExtRes['status'] ?? false) === true, '外部驱动返回有效 ID 应重试成功');
    assertRetrySafety(StubExternalConnector::$sawTransaction === false, '外部驱动 pushRaw() 不得在本地 DB 事务内执行');
    assertRetrySafety((int) Db::name('queue_failed_jobs')->where('id', $extId)->count() === 0, '外部驱动重试成功后应删除失败记录');

    // 5. Redis 缺失 id 的历史 payload 自动补齐 id，避免 Redis::pushRaw() 返回 null 误判失败
    FakeRedisNoIdConnector::$client = new FakeRedisNoIdClient();
    $redisNoId = (int) Db::name('queue_failed_jobs')->insertGetId([
        'connection' => 'redis_noid',
        'queue' => 'default',
        'payload' => json_encode(['job' => 'app\\job\\DemoJob', 'data' => ['legacy' => true]]),
        'exception' => 'LegacyRedisError',
        'fail_time' => date('Y-m-d H:i:s'),
    ]);
    $redisRes = $service->retry([$redisNoId]);
    assertRetrySafety(($redisRes['status'] ?? false) === true, '缺少 id 的历史 Redis payload 重试应自动补齐 id 并成功: ' . json_encode($redisRes, JSON_UNESCAPED_UNICODE));
    $pushedRedis = json_decode((string) (FakeRedisNoIdConnector::$client->items[0] ?? ''), true);
    assertRetrySafety(is_array($pushedRedis) && !empty($pushedRedis['id']), 'Redis 重试入队 payload 必须包含非空 id');
    assertRetrySafety((int) Db::name('queue_failed_jobs')->where('id', $redisNoId)->count() === 0, 'Redis 重试成功后应删除失败记录');

    // 6. 外部驱动 pushRaw() 成功后删除记录发生异常时必须记录 error 补偿日志并提示核对
    $app->event->listen(\think\event\LogWrite::class, function ($event) use (&$capturedLogs): void {
        if (isset($event->log) && is_array($event->log)) {
            foreach ($event->log as $level => $messages) {
                foreach ((array) $messages as $message) {
                    $capturedLogs[] = ['level' => (string) $level, 'message' => (string) $message];
                }
            }
        }
    });
    $capturedLogs = [];
    $compId = (int) Db::name('queue_failed_jobs')->insertGetId([
        'connection' => 'ext_stub',
        'queue' => 'default',
        'payload' => $basePayload,
        'exception' => 'CompError',
        'fail_time' => date('Y-m-d H:i:s'),
    ]);
    StubExternalConnector::$nextReturn = 'ext-job-comp';
    // 在 pushRaw 内将失败表重命名，模拟删除阶段 DB 失败
    StubExternalConnector::$onPushCallback = function () {
        Db::execute('ALTER TABLE queue_failed_jobs RENAME TO queue_failed_jobs_hidden');
    };
    $compRes = $service->retry([$compId]);
    StubExternalConnector::$onPushCallback = null;
    Db::execute('ALTER TABLE queue_failed_jobs_hidden RENAME TO queue_failed_jobs');
    assertRetrySafety(($compRes['status'] ?? true) === false, '删除失败记录报错时 retry 应返回失败提示人工核对');
    assertRetrySafety(strpos((string) ($compRes['data']['errors'][0]['msg'] ?? ''), '补偿') !== false || strpos((string) ($compRes['data']['errors'][0]['msg'] ?? ''), '核对') !== false, '异常提示应指导人工核对避免重复重试');
    $hasCompLog = false;
    foreach (Log::getLog() as $level => $messages) {
        if ((string) $level === 'error') {
            foreach ((array) $messages as $msg) {
                if (strpos((string) $msg, 'ext-job-comp') !== false) {
                    $hasCompLog = true;
                    break 2;
                }
            }
        }
    }
    foreach ($capturedLogs as $rec) {
        if ($rec['level'] === 'error' && strpos($rec['message'], 'ext-job-comp') !== false) {
            $hasCompLog = true;
            break;
        }
    }
    assertRetrySafety($hasCompLog, '删除失败记录异常必须写入包含 push_result 的 error 补偿日志');

    // 7. 同库 database 连接在事务内原子执行：删除阶段异常时 queue_jobs 插入必须回滚
    $txId = (int) Db::name('queue_failed_jobs')->insertGetId([
        'connection' => 'database',
        'queue' => 'default',
        'payload' => $basePayload,
        'exception' => 'TxError',
        'fail_time' => date('Y-m-d H:i:s'),
    ]);
    Db::execute("CREATE TRIGGER fail_delete_failed_job BEFORE DELETE ON queue_failed_jobs WHEN OLD.id = {$txId} BEGIN SELECT RAISE(ABORT, 'simulated delete failure'); END;");
    $txRes = $service->retry([$txId]);
    Db::execute('DROP TRIGGER IF EXISTS fail_delete_failed_job');
    assertRetrySafety(($txRes['status'] ?? true) === false, '同库删失败记录报错时应返回失败');
    assertRetrySafety((int) Db::name('queue_jobs')->count() === 0, '同库事务回滚后 queue_jobs 不应残留新插入任务');
    assertRetrySafety((int) Db::name('queue_failed_jobs')->where('id', $txId)->count() === 1, '同库事务回滚后失败记录应完整保留');

    echo "queue_failed_job_retry_safety_test passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    StubExternalConnector::$onPushCallback = null;
    restore_error_handler();
}

exit($exitCode);
