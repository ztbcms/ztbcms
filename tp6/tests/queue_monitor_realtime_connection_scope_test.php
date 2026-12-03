<?php

namespace tests\queue_monitor_realtime_connection_scope_test;

use ErrorException;
use Phinx\Db\Adapter\SQLiteAdapter;
use Phinx\Db\Adapter\TablePrefixAdapter;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;
use app\common\libs\queue\connector\MonitorDatabase;
use app\common\service\queue\QueueMonitorStatService;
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
function assertRealtimeScope(bool $condition, string $message): void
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
        return [];
    }

    public function zRemRangeByRank(string $key, int $start, int $stop): int
    {
        return 0;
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
}

class FailingRealtimeTestJob
{
    public function fire(Job $job, $data): void
    {
        throw new RuntimeException('intentional realtime scope test failure');
    }
}

class SucceedingRealtimeTestJob
{
    public function fire(Job $job, $data): void
    {
        $job->delete();
    }
}

/**
 * 将 getRealtime() 返回的 queues 数组转为以队列名为键的映射
 *
 * @param array $res getRealtime() 返回值
 * @return array<string, array>
 */
function indexRealtimeQueues(array $res): array
{
    assertRealtimeScope(($res['status'] ?? false) === true, 'getRealtime 应返回 status=true: ' . ($res['msg'] ?? ''));
    $map = [];
    foreach ($res['data']['queues'] ?? [] as $row) {
        $map[$row['queue']] = $row;
    }
    return $map;
}

try {
    InMemoryRedisConnector::$sharedClient = new InMemoryRedisClient();

    Config::set([
        'default' => 'realtime_scope_test',
        'auto_timestamp' => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections' => [
            'realtime_scope_test' => [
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
                'connection' => 'realtime_scope_test',
                'retry_after' => 180,
            ],
            'redis' => [
                'type' => InMemoryRedisConnector::class,
                'queue' => 'default',
                'retry_after' => 60,
            ],
            'db_alpha' => [
                'type' => MonitorDatabase::class,
                'queue' => 'default',
                'table' => 'queue_jobs_alpha',
                'connection' => 'realtime_scope_test',
                'retry_after' => 180,
            ],
            'db_beta' => [
                'type' => MonitorDatabase::class,
                'queue' => 'default',
                'table' => 'queue_jobs_beta',
                'connection' => 'realtime_scope_test',
                'retry_after' => 180,
            ],
            'DB_ALPHA' => [
                'type' => MonitorDatabase::class,
                'queue' => 'default',
                'table' => 'queue_jobs_upper_alpha',
                'connection' => 'realtime_scope_test',
                'retry_after' => 180,
            ],
            str_repeat('a', 64) => [
                'type' => MonitorDatabase::class,
                'queue' => 'default',
                'table' => 'queue_jobs_prefix64',
                'connection' => 'realtime_scope_test',
                'retry_after' => 180,
            ],
            str_repeat('a', 64) . 'X' => [
                'type' => MonitorDatabase::class,
                'queue' => 'default',
                'table' => 'queue_jobs_long65',
                'connection' => 'realtime_scope_test',
                'retry_after' => 180,
            ],
            str_repeat('a', 64) . '_' . str_repeat('z', 235) => [
                'type' => MonitorDatabase::class,
                'queue' => 'default',
                'table' => 'queue_jobs_long300',
                'connection' => 'realtime_scope_test',
                'retry_after' => 180,
            ],
        ],
        'failed' => [
            'type' => 'database',
            'table' => 'queue_failed_jobs',
        ],
        'monitor' => [
            'enable' => true,
            'table' => 'queue_monitor',
            'keep_days' => 7,
            'exception_max_length' => 8000,
            'payload_max_length' => 16000,
            'lost_after_seconds' => 3600,
            'worker_active_seconds' => 300,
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

    foreach (['queue_jobs', 'queue_jobs_alpha', 'queue_jobs_beta', 'queue_jobs_upper_alpha', 'queue_jobs_prefix64', 'queue_jobs_long65', 'queue_jobs_long300'] as $jobTable) {
        Db::execute("CREATE TABLE {$jobTable} (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            queue VARCHAR(255) NOT NULL,
            payload TEXT NOT NULL,
            attempts INTEGER NOT NULL,
            reserve_time INTEGER DEFAULT NULL,
            available_time INTEGER NOT NULL,
            create_time INTEGER NOT NULL
        )");
    }

    Db::execute('CREATE TABLE queue_failed_jobs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        connection TEXT COLLATE NOCASE NOT NULL,
        queue TEXT NOT NULL,
        payload TEXT NOT NULL,
        exception TEXT NOT NULL,
        fail_time TEXT NOT NULL DEFAULT ""
    )');

    Db::execute('CREATE TABLE queue_monitor (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        monitor_uuid VARCHAR(36) NOT NULL DEFAULT "",
        queue_job_id INTEGER NOT NULL DEFAULT 0,
        connection TEXT COLLATE NOCASE NOT NULL DEFAULT "",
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

    $worker = new Worker($app->make('queue'), $app->event, $app->make(Handle::class), $app->cache);
    $statService = new QueueMonitorStatService();

    // 场景 1：Redis 与 database 共用 default 队列，仅在 Redis 制造失败记录，database 看板对应队列失败数必须为 0
    Queue::connection('database')->push(SucceedingRealtimeTestJob::class, ['from' => 'db'], 'default');
    Queue::connection('redis')->push(FailingRealtimeTestJob::class, ['from' => 'redis'], 'default');
    Queue::connection('redis')->push(FailingRealtimeTestJob::class, ['from' => 'redis_only'], 'redis_only');

    foreach (['default', 'redis_only'] as $redisQueue) {
        $redisJob = Queue::connection('redis')->pop($redisQueue);
        assertRealtimeScope($redisJob !== null, "应弹出 Redis {$redisQueue} 测试任务");
        try {
            $worker->process('redis', $redisJob, 1, 0);
        } catch (Throwable $ignored) {
        }
    }
    assertRealtimeScope(Db::name('queue_failed_jobs')->count() === 2, 'Redis 应产生 2 条失败记录');

    // 默认连接为 database 时检查
    $realtimeDb = $statService->getRealtime();
    $dbQueues = indexRealtimeQueues($realtimeDb);
    assertRealtimeScope(($realtimeDb['data']['connection'] ?? '') === 'database', '当前连接应为 database');
    assertRealtimeScope(isset($dbQueues['default']), 'database 看板应包含 default 队列');
    assertRealtimeScope($dbQueues['default']['pending'] === 1, 'database default 队列 pending 应为 1');
    assertRealtimeScope($dbQueues['default']['failed'] === 0, 'Redis 失败任务不应计入 database default 队列 failed 数');
    assertRealtimeScope(!isset($dbQueues['redis_only']), 'database 看板不应展示仅 Redis 存在失败记录的 redis_only 队列');

    // 默认连接切换为 redis（resolveDatabaseConnection 回退选中 database）时同样按 database 过滤
    Config::set(['default' => 'redis'], 'queue');
    $realtimeFallback = $statService->getRealtime();
    $fallbackQueues = indexRealtimeQueues($realtimeFallback);
    assertRealtimeScope(
        ($realtimeFallback['data']['connection'] ?? '') === 'database'
        && ($realtimeFallback['data']['is_default'] ?? true) === false,
        '默认驱动为 redis 时应回退选择 database 连接'
    );
    assertRealtimeScope(($fallbackQueues['default']['failed'] ?? -1) === 0, '回退选中 database 时 default failed 仍应为 0');
    assertRealtimeScope(!isset($fallbackQueues['redis_only']), '回退选中 database 时不应展示 redis_only 队列');

    // 追加 1 条 database 自身的失败记录后，仅统计 database 的 1 条
    Db::name('queue_failed_jobs')->insert([
        'connection' => 'database',
        'queue' => 'default',
        'payload' => '{}',
        'exception' => 'db error',
        'fail_time' => date('Y-m-d H:i:s'),
    ]);
    $dbQueuesAfter = indexRealtimeQueues($statService->getRealtime());
    assertRealtimeScope(($dbQueuesAfter['default']['failed'] ?? -1) === 1, '新增 database 失败记录后 default failed 应恰好为 1');

    // 场景 2：两个 database 连接（db_alpha / db_beta），各自独立展示最近执行的队列与失败计数
    // 通过真实 Worker + QueueSubscribe 在两个连接上分别执行任务写入 queue_monitor
    Queue::connection('db_alpha')->push(SucceedingRealtimeTestJob::class, [], 'alpha_recent');
    Queue::connection('db_alpha')->push(SucceedingRealtimeTestJob::class, [], 'shared');
    Queue::connection('db_beta')->push(SucceedingRealtimeTestJob::class, [], 'beta_recent');
    Queue::connection('db_beta')->push(SucceedingRealtimeTestJob::class, [], 'shared');

    foreach ([['db_alpha', 'alpha_recent'], ['db_alpha', 'shared'], ['db_beta', 'beta_recent'], ['db_beta', 'shared']] as [$c, $q]) {
        $job = Queue::connection($c)->pop($q);
        assertRealtimeScope($job !== null, "应弹出 {$c}/{$q} 任务");
        $worker->process($c, $job, 3, 0);
    }

    // 额外插入一条超过 24 小时的 alpha_old 记录（不应展示）
    Db::name('queue_monitor')->insert([
        'monitor_uuid' => 'old-alpha-uuid',
        'queue_job_id' => 999,
        'connection' => 'db_alpha',
        'queue' => 'alpha_old',
        'job_name' => 'OldJob',
        'attempt' => 1,
        'status' => 'succeeded',
        'pushed_at' => (time() - 90000) * 1000,
        'started_at' => (time() - 90000) * 1000,
        'finished_at' => (time() - 90000) * 1000,
        'create_time' => time() - 90000,
    ]);

    // 分别写入两连接的待处理任务与失败任务
    Queue::connection('db_alpha')->push(SucceedingRealtimeTestJob::class, [], 'alpha_pending');
    Queue::connection('db_beta')->push(SucceedingRealtimeTestJob::class, [], 'beta_pending');

    for ($i = 0; $i < 2; $i++) {
        Db::name('queue_failed_jobs')->insert([
            'connection' => 'db_alpha',
            'queue' => 'shared',
            'payload' => '{}',
            'exception' => 'alpha err',
            'fail_time' => date('Y-m-d H:i:s'),
        ]);
    }
    Db::name('queue_failed_jobs')->insert([
        'connection' => 'db_alpha',
        'queue' => 'alpha_failed',
        'payload' => '{}',
        'exception' => 'alpha only err',
        'fail_time' => date('Y-m-d H:i:s'),
    ]);
    for ($i = 0; $i < 5; $i++) {
        Db::name('queue_failed_jobs')->insert([
            'connection' => 'db_beta',
            'queue' => 'shared',
            'payload' => '{}',
            'exception' => 'beta err',
            'fail_time' => date('Y-m-d H:i:s'),
        ]);
    }
    Db::name('queue_failed_jobs')->insert([
        'connection' => 'db_beta',
        'queue' => 'beta_failed',
        'payload' => '{}',
        'exception' => 'beta only err',
        'fail_time' => date('Y-m-d H:i:s'),
    ]);

    // 切换至 db_alpha
    Config::set(['default' => 'db_alpha'], 'queue');
    $alphaRes = $statService->getRealtime();
    $alphaQueues = indexRealtimeQueues($alphaRes);
    $alphaKeys = array_keys($alphaQueues);
    sort($alphaKeys);
    assertRealtimeScope(($alphaRes['data']['connection'] ?? '') === 'db_alpha', '当前连接应为 db_alpha');
    assertRealtimeScope(
        $alphaKeys === ['alpha_failed', 'alpha_pending', 'alpha_recent', 'shared'],
        'db_alpha 展示队列应严格限定为自身队列，实际: ' . json_encode($alphaKeys)
    );
    assertRealtimeScope(($alphaQueues['shared']['failed'] ?? -1) === 2, 'db_alpha shared failed 应为 2');
    assertRealtimeScope(($alphaQueues['alpha_failed']['failed'] ?? -1) === 1, 'db_alpha alpha_failed 应为 1');
    assertRealtimeScope(($alphaQueues['alpha_pending']['pending'] ?? -1) === 1, 'db_alpha alpha_pending 应为 1');

    // 切换至 db_beta
    Config::set(['default' => 'db_beta'], 'queue');
    $betaRes = $statService->getRealtime();
    $betaQueues = indexRealtimeQueues($betaRes);
    $betaKeys = array_keys($betaQueues);
    sort($betaKeys);
    assertRealtimeScope(($betaRes['data']['connection'] ?? '') === 'db_beta', '当前连接应为 db_beta');
    assertRealtimeScope(
        $betaKeys === ['beta_failed', 'beta_pending', 'beta_recent', 'shared'],
        'db_beta 展示队列应严格限定为自身队列，实际: ' . json_encode($betaKeys)
    );
    assertRealtimeScope(($betaQueues['shared']['failed'] ?? -1) === 5, 'db_beta shared failed 应为 5');
    assertRealtimeScope(($betaQueues['beta_failed']['failed'] ?? -1) === 1, 'db_beta beta_failed 应为 1');
    assertRealtimeScope(($betaQueues['beta_pending']['pending'] ?? -1) === 1, 'db_beta beta_pending 应为 1');

    // 场景 3（Round 1 P1）：仅大小写不同的连接名（db_alpha vs DB_ALPHA）在 COLLATE NOCASE 下仍严格隔离
    Queue::connection('DB_ALPHA')->push(SucceedingRealtimeTestJob::class, [], 'upper_alpha_recent');
    $upperJob = Queue::connection('DB_ALPHA')->pop('upper_alpha_recent');
    assertRealtimeScope($upperJob !== null, '应弹出 DB_ALPHA/upper_alpha_recent 任务');
    $worker->process('DB_ALPHA', $upperJob, 3, 0);

    for ($i = 0; $i < 4; $i++) {
        Db::name('queue_failed_jobs')->insert([
            'connection' => 'DB_ALPHA',
            'queue' => 'shared',
            'payload' => '{}',
            'exception' => 'upper alpha err',
            'fail_time' => date('Y-m-d H:i:s'),
        ]);
    }
    Db::name('queue_failed_jobs')->insert([
        'connection' => 'DB_ALPHA',
        'queue' => 'upper_alpha_failed',
        'payload' => '{}',
        'exception' => 'upper alpha only err',
        'fail_time' => date('Y-m-d H:i:s'),
    ]);

    Config::set(['default' => 'db_alpha'], 'queue');
    $caseAlphaRes = $statService->getRealtime();
    $caseAlphaQueues = indexRealtimeQueues($caseAlphaRes);
    $caseAlphaKeys = array_keys($caseAlphaQueues);
    sort($caseAlphaKeys);
    assertRealtimeScope(
        $caseAlphaKeys === ['alpha_failed', 'alpha_pending', 'alpha_recent', 'shared'],
        'COLLATE NOCASE 下 db_alpha 不得混入 DB_ALPHA 的最近执行或失败队列，实际: ' . json_encode($caseAlphaKeys)
    );
    assertRealtimeScope(
        ($caseAlphaQueues['shared']['failed'] ?? -1) === 2,
        'COLLATE NOCASE 下 db_alpha shared failed 仍应为 2，实际: ' . ($caseAlphaQueues['shared']['failed'] ?? -1)
    );

    Config::set(['default' => 'DB_ALPHA'], 'queue');
    $caseUpperRes = $statService->getRealtime();
    $caseUpperQueues = indexRealtimeQueues($caseUpperRes);
    $caseUpperKeys = array_keys($caseUpperQueues);
    sort($caseUpperKeys);
    assertRealtimeScope(
        $caseUpperKeys === ['shared', 'upper_alpha_failed', 'upper_alpha_recent'],
        'COLLATE NOCASE 下 DB_ALPHA 应仅展示自身队列，实际: ' . json_encode($caseUpperKeys)
    );
    assertRealtimeScope(
        ($caseUpperQueues['shared']['failed'] ?? -1) === 4,
        'COLLATE NOCASE 下 DB_ALPHA shared failed 应为 4，实际: ' . ($caseUpperQueues['shared']['failed'] ?? -1)
    );

    // 场景 4（Round 2 P1）：超长连接名（65/300 字节）与恰好 64 字节前缀连接并存，完整保存且互不丢失或串查
    $prefix64 = str_repeat('a', 64);
    $long65 = $prefix64 . 'X';
    $long300 = $prefix64 . '_' . str_repeat('z', 235);

    foreach ([
        [$prefix64, 'prefix64_recent'],
        [$long65, 'long65_recent'],
        [$long300, 'long300_recent'],
    ] as [$connName, $queueName]) {
        Queue::connection($connName)->push(SucceedingRealtimeTestJob::class, [], $queueName);
        $job = Queue::connection($connName)->pop($queueName);
        assertRealtimeScope($job !== null, "应弹出 {$connName}/{$queueName} 任务");
        $worker->process($connName, $job, 3, 0);
    }

    assertRealtimeScope(
        Db::name('queue_monitor')->whereRaw('CAST(connection AS BLOB) = CAST(? AS BLOB)', [$long65])->count() === 1,
        '65 字节连接名在 queue_monitor 中应完整保存而非截断为 64 字节'
    );
    assertRealtimeScope(
        Db::name('queue_monitor')->whereRaw('CAST(connection AS BLOB) = CAST(? AS BLOB)', [$long300])->count() === 1,
        '300 字节连接名在 queue_monitor 中应完整保存'
    );

    Db::name('queue_failed_jobs')->insert([
        'connection' => $prefix64,
        'queue' => 'shared_long',
        'payload' => '{}',
        'exception' => 'prefix64 fail',
        'fail_time' => date('Y-m-d H:i:s'),
    ]);
    for ($i = 0; $i < 3; $i++) {
        Db::name('queue_failed_jobs')->insert([
            'connection' => $long65,
            'queue' => 'shared_long',
            'payload' => '{}',
            'exception' => 'long65 fail',
            'fail_time' => date('Y-m-d H:i:s'),
        ]);
    }

    Config::set(['default' => $prefix64], 'queue');
    $prefix64Queues = indexRealtimeQueues($statService->getRealtime());
    $prefix64Keys = array_keys($prefix64Queues);
    sort($prefix64Keys);
    assertRealtimeScope(
        $prefix64Keys === ['prefix64_recent', 'shared_long'] && ($prefix64Queues['shared_long']['failed'] ?? -1) === 1,
        '64 字节前缀连接不得混入 65/300 字节长连接名的数据，实际: ' . json_encode($prefix64Queues)
    );

    Config::set(['default' => $long65], 'queue');
    $long65Queues = indexRealtimeQueues($statService->getRealtime());
    $long65Keys = array_keys($long65Queues);
    sort($long65Keys);
    assertRealtimeScope(
        $long65Keys === ['long65_recent', 'shared_long'] && ($long65Queues['shared_long']['failed'] ?? -1) === 3,
        '65 字节长连接应保留自身近期队列与 3 条失败计数，实际: ' . json_encode($long65Queues)
    );

    Config::set(['default' => $long300], 'queue');
    $long300Queues = indexRealtimeQueues($statService->getRealtime());
    assertRealtimeScope(
        array_keys($long300Queues) === ['long300_recent'],
        '300 字节长连接应仅展示自身近期队列，实际: ' . json_encode(array_keys($long300Queues))
    );

    // 静态检查 Common.sql 与迁移文件已将 queue_monitor.connection 扩展为 text NOT NULL
    $commonSql = file_get_contents(dirname(__DIR__) . '/app/common/install/Common.sql');
    assertRealtimeScope(
        is_string($commonSql) && strpos($commonSql, "`connection` text NOT NULL COMMENT '队列连接名'") !== false,
        'Common.sql 中 cms_queue_monitor.connection 应已更新为 text NOT NULL'
    );
    $migrationFile = dirname(__DIR__) . '/database/migrations/20261203010000_widen_queue_monitor_connection_to_text.php';
    assertRealtimeScope(is_file($migrationFile), '扩展 queue_monitor.connection 的迁移文件应存在');

    // 7. 迁移 down() 超长连接名回滚守卫测试（带表前缀 cms_queue_monitor）
    require_once $migrationFile;
    $sqliteMigrationAdapter = new TablePrefixAdapter(new SQLiteAdapter([
        'adapter' => 'sqlite',
        'memory' => true,
        'table_prefix' => 'cms_',
    ]));
    $sqliteMigrationAdapter->connect();
    $sqliteMigrationAdapter->execute(
        'CREATE TABLE cms_queue_monitor (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            connection TEXT NOT NULL DEFAULT ""
        )'
    );
    $migration = new \WidenQueueMonitorConnectionToText('test', 20261203010000);
    $migration->setAdapter($sqliteMigrationAdapter);

    // 7a. 表中仅包含 <= 64 字符的连接名时，down() 允许回滚
    $sqliteMigrationAdapter->execute("INSERT INTO cms_queue_monitor (connection) VALUES ('" . str_repeat('s', 64) . "')");
    $migration->down();
    $colAfterDown = null;
    foreach ($sqliteMigrationAdapter->getColumns('queue_monitor') as $col) {
        if ($col->getName() === 'connection') {
            $colAfterDown = $col;
            break;
        }
    }
    assertRealtimeScope(
        $colAfterDown !== null && $colAfterDown->getType() === 'string',
        '全部连接名长度 <= 64 时 down() 应成功将 connection 回滚为 string 类型'
    );

    // 7b. 正向 up() 并写入 65 字符长连接名后，down() 必须拒绝有损回滚且保留原值不被截断
    $migration->up();
    $overLongConn = str_repeat('x', 65);
    $sqliteMigrationAdapter->execute("INSERT INTO cms_queue_monitor (connection) VALUES ('{$overLongConn}')");
    $downBlocked = false;
    try {
        $migration->down();
    } catch (RuntimeException $e) {
        $downBlocked = strpos($e->getMessage(), '拒绝有损回滚') !== false;
    }
    assertRealtimeScope($downBlocked, '存在长度 > 64 字符的 connection 记录时 down() 必须抛出 RuntimeException 拒绝有损回滚');
    $keptRow = $sqliteMigrationAdapter->fetchRow("SELECT connection FROM cms_queue_monitor WHERE LENGTH(connection) > 64 LIMIT 1");
    assertRealtimeScope(
        is_array($keptRow) && (string)($keptRow['connection'] ?? '') === $overLongConn,
        '被拒绝回滚后超长连接名记录应完整保留不被截断'
    );

    echo "queue_monitor_realtime_connection_scope_test passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    exit(1);
} finally {
    restore_error_handler();
}
