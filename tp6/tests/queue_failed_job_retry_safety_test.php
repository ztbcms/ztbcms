<?php

namespace tests\queue_failed_job_retry_safety_test;

use ErrorException;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;
use app\common\libs\queue\connector\MonitorDatabase;
use app\common\service\queue\QueueFailedJobService;
use think\App;
use think\event\LogWrite;
use think\facade\Config;
use think\facade\Db;
use think\facade\Log;
use think\queue\Connector;
use think\queue\connector\Redis as RedisConnector;
use think\queue\connector\Sync as SyncConnector;

require dirname(__DIR__) . '/vendor/autoload.php';

$tmpRuntime = sys_get_temp_dir() . '/ztbcms-queue-retry-safety-' . bin2hex(random_bytes(8));
mkdir($tmpRuntime . '/runtime/queue', 0700, true);
$secondDbFile = $tmpRuntime . '/second_queue.sqlite';

$app = new App(dirname(__DIR__));
$app->initialize();
$originalRuntimePath = $app->getRuntimePath();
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

/**
 * 清理临时目录
 *
 * @param string $dir 目录路径
 * @return void
 */
function removeRetrySafetyDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        if ($item->isLink() || !$item->isDir()) {
            @unlink($item->getPathname());
        } else {
            @rmdir($item->getPathname());
        }
    }
    @rmdir($dir);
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

    /** @var int */
    public static int $pushCount = 0;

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
        self::$pushCount++;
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

class SpyDatabaseConnector extends MonitorDatabase
{
    /** @var int */
    public static int $insertedCount = 0;

    public function pushRaw($payload, $queue = null, array $options = [])
    {
        $id = parent::pushRaw($payload, $queue, $options);
        self::$insertedCount = (int) $this->db->name($this->table)->count();
        return $id;
    }

    public static function __make(\think\Db $db, $config)
    {
        $connection = $db->connect($config['connection'] ?? null);
        return new static($connection, $config['table'], $config['queue'], $config['retry_after'] ?? 60);
    }
}

$exitCode = 0;
$capturedLogs = [];

try {
    $app->event->listen(LogWrite::class, function ($event) use (&$capturedLogs): void {
        if (isset($event->log) && is_array($event->log)) {
            foreach ($event->log as $level => $messages) {
                foreach ((array) $messages as $message) {
                    $capturedLogs[] = ['level' => (string) $level, 'message' => (string) $message];
                }
            }
        }
    });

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
            'second_queue_db' => [
                'type' => 'sqlite',
                'database' => $secondDbFile,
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
    Db::connect('second_queue_db')->execute('CREATE TABLE queue_jobs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        queue VARCHAR(255) NOT NULL,
        payload TEXT NOT NULL,
        attempts INTEGER NOT NULL,
        reserve_time INTEGER DEFAULT NULL,
        available_time INTEGER NOT NULL,
        create_time INTEGER NOT NULL
    )');

    Config::set([
        'default' => 'database',
        'connections' => [
            'sync' => ['type' => 'sync'],
            'custom_sync' => ['type' => CustomSyncConnector::class],
            'database' => [
                'type' => SpyDatabaseConnector::class,
                'queue' => 'default',
                'table' => 'queue_jobs',
                'connection' => 'retry_safety_test',
                'retry_after' => 180,
            ],
            'cross_db' => [
                'type' => MonitorDatabase::class,
                'queue' => 'default',
                'table' => 'queue_jobs',
                'connection' => 'second_queue_db',
                'retry_after' => 180,
            ],
            'ext_stub' => ['type' => StubExternalConnector::class, 'queue' => 'default'],
            'redis_noid' => ['type' => FakeRedisNoIdConnector::class, 'queue' => 'default'],
        ],
        // 故意设置与 default 不同的 failed.connection，验证 isSameDatabaseConnection() 不再被未生效配置误导
        'failed' => ['type' => 'database', 'table' => 'queue_failed_jobs', 'connection' => 'second_queue_db'],
        'monitor' => ['enable' => false],
    ], 'queue');
    $app->delete('queue');

    $service = new QueueFailedJobService();
    $basePayload = json_encode(['job' => 'app\\job\\DemoJob', 'data' => ['a' => 1]]);

    // 1. 内置 sync 与自定义 Sync 子类均拒绝重试，且顶层 msg 直接暴露 sync 原因
    $syncId = (int) Db::name('queue_failed_jobs')->insertGetId([
        'connection' => 'sync',
        'queue' => 'default',
        'payload' => $basePayload,
        'exception' => 'SyncError',
        'fail_time' => date('Y-m-d H:i:s'),
    ]);
    $syncRes = $service->retry([$syncId]);
    assertRetrySafety(($syncRes['status'] ?? true) === false, 'sync 驱动重试必须返回失败');
    assertRetrySafety(strpos((string) ($syncRes['msg'] ?? ''), 'sync') !== false, '单条重试失败顶层 msg 应直接包含 sync 原因: ' . ($syncRes['msg'] ?? ''));
    assertRetrySafety((int) Db::name('queue_failed_jobs')->where('id', $syncId)->count() === 1, 'sync 失败记录不得被删除');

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

    // 2. pushRaw() 返回 null / false / 0 / 0.0 / '0' / '' / [] 均必须判定失败并保留失败记录
    $extId = (int) Db::name('queue_failed_jobs')->insertGetId([
        'connection' => 'ext_stub',
        'queue' => 'default',
        'payload' => $basePayload,
        'exception' => 'ExtError',
        'fail_time' => date('Y-m-d H:i:s'),
    ]);
    foreach ([null, false, 0, 0.0, '0', '', []] as $badReturn) {
        StubExternalConnector::$nextReturn = $badReturn;
        $badRes = $service->retry([$extId]);
        assertRetrySafety(($badRes['status'] ?? true) === false, 'pushRaw 返回无效值必须判定失败: ' . var_export($badReturn, true));
        assertRetrySafety((int) Db::name('queue_failed_jobs')->where('id', $extId)->count() === 1, 'pushRaw 失败不得删除记录');
    }

    // 3. 外部驱动并发重入互斥：模拟请求 A 在 pushRaw 期间触发请求 B 重试同一 ID，仅允许 1 次入队
    StubExternalConnector::$nextReturn = 'ext-job-mutex';
    StubExternalConnector::$pushCount = 0;
    StubExternalConnector::$sawTransaction = null;
    $reentrantRes = null;
    StubExternalConnector::$onPushCallback = function () use ($service, $extId, &$reentrantRes): void {
        $reentrantRes = $service->retry([$extId]);
    };
    $okExtRes = $service->retry([$extId]);
    StubExternalConnector::$onPushCallback = null;
    assertRetrySafety(($okExtRes['status'] ?? false) === true, '首个外部驱动重试应成功');
    assertRetrySafety(StubExternalConnector::$sawTransaction === false, '外部驱动 pushRaw() 不得在本地 DB 事务内执行');
    assertRetrySafety(StubExternalConnector::$pushCount === 1, '并发重入同一 ID 时 pushRaw() 仅允许执行 1 次，实际: ' . StubExternalConnector::$pushCount);
    assertRetrySafety(is_array($reentrantRes) && ($reentrantRes['status'] ?? true) === false, '并发重入请求必须被互斥拒绝');
    assertRetrySafety(strpos((string) ($reentrantRes['msg'] ?? ''), '并发') !== false, '并发拒绝原因应体现在顶层 msg');
    assertRetrySafety((int) Db::name('queue_failed_jobs')->where('id', $extId)->count() === 0, '外部驱动重试成功后应删除失败记录');

    // 4. 外部驱动 pushRaw 期间原记录被删（影响 0 行）：必须写 warning 补偿日志并向调用方返回明确失败提示
    $zeroDelId = (int) Db::name('queue_failed_jobs')->insertGetId([
        'connection' => 'ext_stub',
        'queue' => 'default',
        'payload' => $basePayload,
        'exception' => 'ZeroDelError',
        'fail_time' => date('Y-m-d H:i:s'),
    ]);
    StubExternalConnector::$nextReturn = 'ext-job-zero-del';
    $capturedLogs = [];
    Log::clear();
    StubExternalConnector::$onPushCallback = function () use ($zeroDelId): void {
        Db::name('queue_failed_jobs')->where('id', $zeroDelId)->delete();
    };
    $zeroRes = $service->retry([$zeroDelId]);
    StubExternalConnector::$onPushCallback = null;
    assertRetrySafety(($zeroRes['status'] ?? true) === false, '删除影响 0 行时不得静默返回成功');
    assertRetrySafety(strpos((string) ($zeroRes['msg'] ?? ''), '核对') !== false, '删除影响 0 行顶层 msg 应提示人工核对: ' . ($zeroRes['msg'] ?? ''));
    $zeroWarningCount = 0;
    foreach (Log::getLog() as $level => $messages) {
        if ((string) $level === 'warning') {
            foreach ((array) $messages as $msg) {
                if (strpos((string) $msg, 'ext-job-zero-del') !== false) {
                    $zeroWarningCount++;
                }
            }
        }
    }
    foreach ($capturedLogs as $rec) {
        if ($rec['level'] === 'warning' && strpos($rec['message'], 'ext-job-zero-del') !== false) {
            $zeroWarningCount++;
        }
    }
    assertRetrySafety($zeroWarningCount === 1, '删除影响 0 行应记录恰好 1 条包含 push_result 的 warning 补偿日志，实际: ' . $zeroWarningCount);

    // 5. Redis 缺失 id 的历史 payload 自动补齐 id
    FakeRedisNoIdConnector::$client = new FakeRedisNoIdClient();
    $redisNoId = (int) Db::name('queue_failed_jobs')->insertGetId([
        'connection' => 'redis_noid',
        'queue' => 'default',
        'payload' => json_encode(['job' => 'app\\job\\DemoJob', 'data' => ['legacy' => true]]),
        'exception' => 'LegacyRedisError',
        'fail_time' => date('Y-m-d H:i:s'),
    ]);
    $redisRes = $service->retry([$redisNoId]);
    assertRetrySafety(($redisRes['status'] ?? false) === true, '缺少 id 的历史 Redis payload 重试应自动补齐 id 并成功');
    $pushedRedis = json_decode((string) (FakeRedisNoIdConnector::$client->items[0] ?? ''), true);
    assertRetrySafety(is_array($pushedRedis) && !empty($pushedRedis['id']), 'Redis 重试入队 payload 必须包含非空 id');

    // 6. 跨库 database 连接（故意设置 failed.connection = second_queue_db）删除异常时应走补偿分支而非误判同库
    $crossId = (int) Db::name('queue_failed_jobs')->insertGetId([
        'connection' => 'cross_db',
        'queue' => 'default',
        'payload' => $basePayload,
        'exception' => 'CrossDbError',
        'fail_time' => date('Y-m-d H:i:s'),
    ]);
    Log::clear();
    $capturedLogs = [];
    Db::execute("CREATE TRIGGER fail_cross_del BEFORE DELETE ON queue_failed_jobs WHEN OLD.id = {$crossId} BEGIN SELECT RAISE(ABORT, 'cross delete fail'); END;");
    $crossRes = $service->retry([$crossId]);
    Db::execute('DROP TRIGGER IF EXISTS fail_cross_del');
    assertRetrySafety(($crossRes['status'] ?? true) === false, '跨库删失败记录报错应返回失败');
    assertRetrySafety(strpos((string) ($crossRes['msg'] ?? ''), '核对') !== false, '跨库删除失败顶层 msg 应提示人工核对: ' . ($crossRes['msg'] ?? ''));
    assertRetrySafety((int) Db::connect('second_queue_db')->name('queue_jobs')->count() === 1, '跨库目标库应已收到任务（独立提交）');
    $hasCrossCompLog = false;
    foreach (Log::getLog() as $level => $messages) {
        if ((string) $level === 'error') {
            foreach ((array) $messages as $msg) {
                if (strpos((string) $msg, 'cross_db') !== false) {
                    $hasCrossCompLog = true;
                    break 2;
                }
            }
        }
    }
    foreach ($capturedLogs as $rec) {
        if ($rec['level'] === 'error' && strpos($rec['message'], 'cross_db') !== false) {
            $hasCrossCompLog = true;
            break;
        }
    }
    assertRetrySafety($hasCrossCompLog, '跨库删除异常必须记录包含 cross_db 的 error 补偿日志');

    // 7. 同库 database 连接在事务内原子执行：确认已真实插入 queue_jobs 后再由删除触发器回滚
    $txId = (int) Db::name('queue_failed_jobs')->insertGetId([
        'connection' => 'database',
        'queue' => 'default',
        'payload' => $basePayload,
        'exception' => 'TxError',
        'fail_time' => date('Y-m-d H:i:s'),
    ]);
    SpyDatabaseConnector::$insertedCount = 0;
    Db::execute("CREATE TRIGGER fail_delete_failed_job BEFORE DELETE ON queue_failed_jobs WHEN OLD.id = {$txId} BEGIN SELECT RAISE(ABORT, 'simulated delete failure'); END;");
    $txRes = $service->retry([$txId]);
    Db::execute('DROP TRIGGER IF EXISTS fail_delete_failed_job');
    assertRetrySafety(SpyDatabaseConnector::$insertedCount === 1, '同库回滚测试必须确认 pushRaw 已在事务内插入 1 条任务');
    assertRetrySafety(($txRes['status'] ?? true) === false, '同库删失败记录报错时应返回失败');
    assertRetrySafety(strpos((string) ($txRes['msg'] ?? ''), 'simulated delete failure') !== false, '同库删除失败顶层 msg 应包含具体异常');
    assertRetrySafety((int) Db::name('queue_jobs')->count() === 0, '同库事务回滚后 queue_jobs 不应残留新插入任务');
    assertRetrySafety((int) Db::name('queue_failed_jobs')->where('id', $txId)->count() === 1, '同库事务回滚后失败记录应完整保留');

    // 8. 批量重试包含失败项时，顶层 msg 应附带首个错误摘要
    $batchRes = $service->retry([$syncId, $customSyncId]);
    assertRetrySafety(($batchRes['status'] ?? true) === false, '批量均失败时 status 应为 false');
    assertRetrySafety(
        strpos((string) ($batchRes['msg'] ?? ''), 'sync') !== false
        && strpos((string) ($batchRes['msg'] ?? ''), '等') !== false,
        '批量含多项失败时顶层 msg 应包含首个原因并提示等: ' . ($batchRes['msg'] ?? '')
    );

    echo "queue_failed_job_retry_safety_test passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    StubExternalConnector::$onPushCallback = null;
    restore_error_handler();
    $app->setRuntimePath($originalRuntimePath);
    removeRetrySafetyDir($tmpRuntime);
}

exit($exitCode);
