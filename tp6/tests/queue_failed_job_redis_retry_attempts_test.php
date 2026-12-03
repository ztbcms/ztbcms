<?php

namespace tests\queue_failed_job_redis_retry_attempts_test;

use ErrorException;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;
use app\common\libs\queue\connector\MonitorDatabase;
use app\common\service\queue\QueueFailedJobService;
use think\App;
use think\exception\Handle;
use think\facade\Config;
use think\facade\Db;
use think\facade\Queue;
use think\queue\Job;
use think\queue\Worker;
use think\queue\connector\Redis as RedisConnector;
use think\queue\event\JobFailed;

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
function assertRedisRetryAttempts(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

class InMemoryRedisClient
{
    /** @var array<string, array<int, string>> */
    public array $lists = [];

    /** @var array<string, array<string, float>> */
    public array $zsets = [];

    public function rPush(string $key, ...$values): int
    {
        if (!isset($this->lists[$key])) {
            $this->lists[$key] = [];
        }
        foreach ($values as $value) {
            $this->lists[$key][] = (string)$value;
        }
        return count($this->lists[$key]);
    }

    public function lpop(string $key)
    {
        if (empty($this->lists[$key])) {
            return false;
        }
        return array_shift($this->lists[$key]);
    }

    public function lLen(string $key): int
    {
        return count($this->lists[$key] ?? []);
    }

    public function zAdd(string $key, $score, string $member): int
    {
        if (!isset($this->zsets[$key])) {
            $this->zsets[$key] = [];
        }
        $isNew = !array_key_exists($member, $this->zsets[$key]);
        $this->zsets[$key][$member] = (float)$score;
        return $isNew ? 1 : 0;
    }

    public function zRem(string $key, string $member): int
    {
        if (!isset($this->zsets[$key]) || !array_key_exists($member, $this->zsets[$key])) {
            return 0;
        }
        unset($this->zsets[$key][$member]);
        return 1;
    }

    public function zCard(string $key): int
    {
        return count($this->zsets[$key] ?? []);
    }

    public function zRangeByScore(string $key, $min, $max): array
    {
        $items = $this->zsets[$key] ?? [];
        if (!$items) {
            return [];
        }
        asort($items, SORT_NUMERIC);
        $minVal = $min === '-inf' ? -INF : (float)$min;
        $maxVal = $max === '+inf' ? INF : (float)$max;
        $matched = [];
        foreach ($items as $member => $score) {
            if ($score >= $minVal && $score <= $maxVal) {
                $matched[] = (string)$member;
            }
        }
        return $matched;
    }

    public function zRemRangeByRank(string $key, int $start, int $stop): int
    {
        $items = $this->zsets[$key] ?? [];
        if (!$items) {
            return 0;
        }
        asort($items, SORT_NUMERIC);
        $members = array_keys($items);
        $count = count($members);
        if ($start < 0) {
            $start = max(0, $count + $start);
        }
        if ($stop < 0) {
            $stop = $count + $stop;
        }
        $removed = 0;
        for ($i = $start; $i <= $stop && $i < $count; $i++) {
            unset($this->zsets[$key][$members[$i]]);
            $removed++;
        }
        return $removed;
    }

    public function watch(string $key): bool
    {
        return true;
    }

    public function unwatch(): bool
    {
        return true;
    }

    public function multi(): bool
    {
        return true;
    }

    public function exec(): array
    {
        return [true];
    }

    public function discard(): bool
    {
        return true;
    }
}

class InMemoryRedisConnector extends RedisConnector
{
    /** @var InMemoryRedisClient|null */
    public static ?InMemoryRedisClient $sharedClient = null;

    public static function __make($config)
    {
        $client = self::$sharedClient ?? new InMemoryRedisClient();
        self::$sharedClient = $client;

        return new static($client, $config['queue'] ?? 'default', $config['retry_after'] ?? 60, null);
    }

    public function getClient(): InMemoryRedisClient
    {
        return $this->redis;
    }
}

class AlwaysFailRedisTestJob
{
    /** @var int[] */
    public static array $observedAttempts = [];

    public function fire(Job $job, $data): void
    {
        self::$observedAttempts[] = $job->attempts();
        throw new RuntimeException('simulated redis job failure at attempt ' . $job->attempts());
    }
}

class DatabaseRegressionTestJob
{
    /** @var int[] */
    public static array $observedAttempts = [];

    public function fire(Job $job, $data): void
    {
        self::$observedAttempts[] = $job->attempts();
        $job->delete();
    }
}

/**
 * 消费当前 Redis 队列中的所有可用尝试直到进入失败表或队列为空
 *
 * @param Worker $worker 队列 Worker
 * @param string $connection 连接名
 * @param string $queue 队列名
 * @param int $maxTries 最大尝试次数
 * @return void
 */
function drainRedisJobUntilDone(Worker $worker, string $connection, string $queue, int $maxTries): void
{
    $guard = 0;
    while ($guard < 10) {
        $guard++;
        $job = Queue::connection($connection)->pop($queue);
        if ($job === null) {
            break;
        }
        try {
            $worker->process($connection, $job, $maxTries, 0);
        } catch (Throwable $ignored) {
            // 预期测试任务抛错
        }
    }
    assertRedisRetryAttempts($guard < 10, '任务在预期次数内未结束，可能存在死循环');
}

try {
    InMemoryRedisConnector::$sharedClient = new InMemoryRedisClient();

    Config::set([
        'default' => 'redis_retry_attempts_test',
        'auto_timestamp' => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections' => [
            'redis_retry_attempts_test' => [
                'type' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Config::set([
        'default' => 'database',
        'connections' => [
            'database' => [
                'type' => MonitorDatabase::class,
                'queue' => 'default',
                'table' => 'queue_jobs',
                'connection' => 'redis_retry_attempts_test',
                'retry_after' => 180,
            ],
            'redis' => [
                'type' => InMemoryRedisConnector::class,
                'queue' => 'default',
                'retry_after' => 60,
            ],
        ],
        'failed' => [
            'type' => 'database',
            'table' => 'queue_failed_jobs',
        ],
        'monitor' => [
            'enable' => false,
        ],
    ], 'queue');
    $app->delete('queue');
    $app->delete('queue.failer');

    $app->event->listen(JobFailed::class, function (JobFailed $event) use ($app): void {
        $app['queue.failer']->log(
            $event->connection,
            $event->job->getQueue(),
            $event->job->getRawBody(),
            $event->exception
        );
    });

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

    $worker = new Worker($app->make('queue'), $app->event, $app->make(Handle::class), $app->cache);
    $service = new QueueFailedJobService();

    // 场景 1：配置 maxTries=3，Redis 任务耗尽 3 次进入失败表 -> 后台人工重试 -> 首次领取 attempts()=1 且有完整 3 次重试机会
    AlwaysFailRedisTestJob::$observedAttempts = [];
    Queue::connection('redis')->push(AlwaysFailRedisTestJob::class, ['case' => 'max_tries_3'], 'default');
    drainRedisJobUntilDone($worker, 'redis', 'default', 3);

    assertRedisRetryAttempts(
        AlwaysFailRedisTestJob::$observedAttempts === [1, 2, 3],
        '首次入队耗尽 3 次尝试的 attempts 应为 [1, 2, 3]，实际: ' . json_encode(AlwaysFailRedisTestJob::$observedAttempts)
    );
    assertRedisRetryAttempts(Db::name('queue_failed_jobs')->count() === 1, '耗尽 3 次后应写入 1 条失败记录');

    $failedRow = Db::name('queue_failed_jobs')->order('id', 'desc')->find();
    $oldPayload = json_decode((string)$failedRow['payload'], true);
    assertRedisRetryAttempts(
        intval($oldPayload['attempts'] ?? -1) === 2,
        '失败表中保存的原 Redis payload attempts 应为 2，实际: ' . ($oldPayload['attempts'] ?? 'null')
    );

    $retryRes = $service->retry([intval($failedRow['id'])]);
    assertRedisRetryAttempts(($retryRes['status'] ?? false) === true, '后台人工重试应返回成功');
    assertRedisRetryAttempts(Db::name('queue_failed_jobs')->count() === 0, '重试后原失败记录应被删除');

    // 检查重新推入 Redis 队列的原始 payload
    $redisClient = InMemoryRedisConnector::$sharedClient;
    $queuedRaw = $redisClient->lists['{queues:default}'][0] ?? '';
    $retriedPayload = json_decode($queuedRaw, true);
    assertRedisRetryAttempts(
        is_array($retriedPayload) && array_key_exists('attempts', $retriedPayload) && $retriedPayload['attempts'] === 0,
        '重新入队的 Redis payload 中 attempts 必须被清零为 0'
    );
    assertRedisRetryAttempts(
        !empty($retriedPayload[MonitorDatabase::PAYLOAD_UUID])
        && intval($retriedPayload[QueueFailedJobService::PAYLOAD_RETRIED_FROM] ?? 0) === intval($failedRow['id']),
        '重新入队的 payload 应刷新 monitor_uuid 并记录来源失败 ID'
    );

    // 再次用 maxTries=3 消费重试任务，验证首次领取 attempts() === 1 且完整经历 [1, 2, 3]
    AlwaysFailRedisTestJob::$observedAttempts = [];
    drainRedisJobUntilDone($worker, 'redis', 'default', 3);
    assertRedisRetryAttempts(
        AlwaysFailRedisTestJob::$observedAttempts === [1, 2, 3],
        '后台人工重试后首次领取 attempts() 应为 1 且具备完整 3 次机会，实际: ' . json_encode(AlwaysFailRedisTestJob::$observedAttempts)
    );
    assertRedisRetryAttempts(Db::name('queue_failed_jobs')->count() === 1, '第 2 轮完整耗尽 3 次后应再次进入失败表');

    // 场景 2：边界条件 — payload 中 attempts=3（如曾 MaxAttemptsExceeded 失败）及缺少 attempts 键
    Db::name('queue_failed_jobs')->delete(true);
    InMemoryRedisConnector::$sharedClient = new InMemoryRedisClient();
    $app->delete('queue');
    $worker = new Worker($app->make('queue'), $app->event, $app->make(Handle::class), $app->cache);

    $overLimitId = Db::name('queue_failed_jobs')->insertGetId([
        'connection' => 'redis',
        'queue' => 'edge_q',
        'payload' => json_encode([
            'job' => AlwaysFailRedisTestJob::class,
            'maxTries' => null,
            'timeout' => null,
            'data' => ['edge' => 'attempts_3'],
            'id' => 'edge_id_1',
            'attempts' => 3,
        ]),
        'exception' => 'MaxAttemptsExceededException',
        'fail_time' => date('Y-m-d H:i:s'),
    ]);
    $missingAttemptsId = Db::name('queue_failed_jobs')->insertGetId([
        'connection' => 'redis',
        'queue' => 'edge_q',
        'payload' => json_encode([
            'job' => AlwaysFailRedisTestJob::class,
            'maxTries' => null,
            'timeout' => null,
            'data' => ['edge' => 'missing_attempts'],
            'id' => 'edge_id_2',
        ]),
        'exception' => 'LegacyException',
        'fail_time' => date('Y-m-d H:i:s'),
    ]);

    $edgeRetryRes = $service->retry([intval($overLimitId), intval($missingAttemptsId)]);
    assertRedisRetryAttempts(
        ($edgeRetryRes['status'] ?? false) === true && intval($edgeRetryRes['data']['success'] ?? 0) === 2,
        '两条边界失败记录重试应全部成功'
    );

    AlwaysFailRedisTestJob::$observedAttempts = [];
    $poppedEdge1 = Queue::connection('redis')->pop('edge_q');
    assertRedisRetryAttempts($poppedEdge1 !== null && $poppedEdge1->attempts() === 1, 'attempts=3 重试后首次领取 attempts() 应为 1');
    $poppedEdge2 = Queue::connection('redis')->pop('edge_q');
    assertRedisRetryAttempts($poppedEdge2 !== null && $poppedEdge2->attempts() === 1, '缺失 attempts 键重试后首次领取 attempts() 应为 1');

    // 场景 3：database 连接回归验证（不误添加 attempts 键，重试后正常领取且 attempts() === 1）
    Db::name('queue_failed_jobs')->delete(true);
    $dbFailedId = Db::name('queue_failed_jobs')->insertGetId([
        'connection' => 'database',
        'queue' => 'default',
        'payload' => json_encode([
            'job' => DatabaseRegressionTestJob::class,
            'maxTries' => null,
            'timeout' => null,
            'data' => ['db' => true],
            MonitorDatabase::PAYLOAD_UUID => 'old-db-uuid',
            MonitorDatabase::PAYLOAD_PUSHED_AT => 1700000000000,
        ]),
        'exception' => 'DbJobError',
        'fail_time' => date('Y-m-d H:i:s'),
    ]);
    $dbRetryRes = $service->retry([intval($dbFailedId)]);
    assertRedisRetryAttempts(($dbRetryRes['status'] ?? false) === true, 'database 失败记录人工重试应成功');
    $dbJobRow = Db::name('queue_jobs')->order('id', 'desc')->find();
    $dbPayload = json_decode((string)$dbJobRow['payload'], true);
    assertRedisRetryAttempts(
        !array_key_exists('attempts', $dbPayload),
        'database 连接重试 payload 不应多出多余的 attempts 键'
    );
    assertRedisRetryAttempts(
        ($dbPayload[MonitorDatabase::PAYLOAD_UUID] ?? '') !== 'old-db-uuid',
        'database 连接重试应刷新 monitor_uuid'
    );

    DatabaseRegressionTestJob::$observedAttempts = [];
    $poppedDb = Queue::connection('database')->pop('default');
    assertRedisRetryAttempts($poppedDb !== null && $poppedDb->attempts() === 1, 'database 连接重试后首次领取 attempts() 应为 1');
    $worker->process('database', $poppedDb, 3, 0);
    assertRedisRetryAttempts(DatabaseRegressionTestJob::$observedAttempts === [1], 'database 重试任务应正常执行一次并删除');

    echo "queue_failed_job_redis_retry_attempts_test passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    exit(1);
} finally {
    restore_error_handler();
}
