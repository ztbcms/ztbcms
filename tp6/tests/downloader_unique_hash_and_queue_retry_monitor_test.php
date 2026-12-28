<?php

namespace tests\downloader_unique_hash_and_queue_retry_monitor_test;

use ErrorException;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;

use think\App;
use think\cache\Driver as CacheDriver;
use think\exception\Handle;
use think\facade\Config;
use think\facade\Db;
use think\facade\Queue;
use think\queue\event\JobFailed;
use think\queue\Job;
use think\queue\Worker;

use app\common\libs\queue\connector\MonitorDatabase;
use app\common\model\queue\QueueMonitorModel;
use app\common\model\upload\AttachmentModel;
use app\downloader\job\ImplementDownloaderTaskJob;
use app\downloader\libs\DownloaderTool;
use app\downloader\model\DownloaderModel;
use app\downloader\service\DownloaderService;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/database/migrations/20261229010000_add_unique_index_on_downloader_url_hash.php';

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
 * @param string $message   失败说明
 * @return void
 */
function assertIssue222True(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

/**
 * 断言两值严格相等
 *
 * @param mixed  $expected 预期值
 * @param mixed  $actual   实际值
 * @param string $message  失败说明
 * @return void
 */
function assertIssue222Same($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            '断言失败: ' . $message . ' | 预期: ' . var_export($expected, true) . ' | 实际: ' . var_export($actual, true)
        );
    }
}

/**
 * 内存缓存驱动（避免污染工作区 runtime）
 */
class MemoryCache extends CacheDriver
{
    /** @var array */
    protected array $store = [];

    public function has($name): bool
    {
        return array_key_exists($name, $this->store);
    }

    public function get($name, $default = null)
    {
        return $this->store[$name] ?? $default;
    }

    public function set($name, $value, $expire = null): bool
    {
        $this->store[$name] = $value;
        return true;
    }

    public function inc($name, int $step = 1)
    {
        $this->store[$name] = intval($this->store[$name] ?? 0) + $step;
        return $this->store[$name];
    }

    public function dec($name, int $step = 1)
    {
        $this->store[$name] = intval($this->store[$name] ?? 0) - $step;
        return $this->store[$name];
    }

    public function delete($name): bool
    {
        unset($this->store[$name]);
        return true;
    }

    public function clear(): bool
    {
        $this->store = [];
        return true;
    }

    public function setTagItem(string $name, array $keys = [], $expire = null): void
    {
    }

    public function getTagItems(string $tag): array
    {
        return [];
    }

    public function clearTag(array $keys): void
    {
    }
}

/**
 * 模拟 Redis 队列 Job（payload 不含 maxTries，即 maxTries() 返回 null）
 */
class FakeRedisJob extends Job
{
    /** @var string */
    protected string $rawBody;

    /** @var int */
    protected int $attemptCount;

    /** @var string */
    protected string $jobId;

    /** @var array */
    public array $releasedDelays = [];

    /**
     * 构造模拟 Redis Job
     *
     * @param App    $app          应用实例
     * @param array  $payload      原始 payload（不含 maxTries）
     * @param int    $attemptCount 当前尝试次数
     * @param string $jobId        任务 ID
     */
    public function __construct(App $app, array $payload, int $attemptCount, string $jobId = 'redis-job-1')
    {
        $this->app = $app;
        $this->connection = 'redis';
        $this->queue = 'downloader';
        $this->rawBody = (string) json_encode($payload, JSON_UNESCAPED_UNICODE);
        $this->attemptCount = $attemptCount;
        $this->jobId = $jobId;
    }

    public function getJobId()
    {
        return $this->jobId;
    }

    public function attempts()
    {
        return $this->attemptCount;
    }

    public function getRawBody()
    {
        return $this->rawBody;
    }

    public function release($delay = 0)
    {
        parent::release($delay);
        $this->releasedDelays[] = (int) $delay;
    }
}

/**
 * 消费一条 database 队列任务
 *
 * @param Worker $worker   Worker 实例
 * @param int    $maxTries Worker --tries 参数
 * @param int    $delay    Worker --delay 参数
 * @return Throwable|null
 */
function runOneDbJob(Worker $worker, int $maxTries = 0, int $delay = 0): ?Throwable
{
    Db::name('queue_jobs')->where('queue', 'downloader')->update(['available_time' => time() - 1]);
    $job = Queue::connection('database')->pop('downloader');
    assertIssue222True($job !== null, '队列中应存在待消费任务');
    try {
        $worker->process('database', $job, $maxTries, $delay);
        return null;
    } catch (Throwable $e) {
        return $e;
    }
}

/**
 * 重置队列表
 *
 * @return void
 */
function clearQueues(): void
{
    Db::name('queue_jobs')->delete(true);
    Db::name('queue_failed_jobs')->delete(true);
    Db::name('queue_monitor')->delete(true);
}

$exitCode = 0;

try {
    $app = new App(dirname(__DIR__));
    $app->initialize();
    Config::set(['close' => true], 'log');
    Db::setLog(new NullLogger());

    Config::set([
        'default'         => 'issue222_test',
        'auto_timestamp'  => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'issue222_test' => [
                'type'          => 'sqlite',
                'database'      => ':memory:',
                'prefix'        => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Config::set([
        'default' => 'memory',
        'stores'  => [
            'memory' => [
                'type' => MemoryCache::class,
            ],
        ],
    ], 'cache');
    $app->delete('cache');

    Config::set([
        'default'     => 'database',
        'connections' => [
            'database' => [
                'type'        => MonitorDatabase::class,
                'queue'       => 'default',
                'table'       => 'queue_jobs',
                'connection'  => 'issue222_test',
                'retry_after' => 180,
            ],
        ],
        'failed'      => [
            'type'  => 'database',
            'table' => 'queue_failed_jobs',
        ],
        'monitor'     => [
            'enable'                => true,
            'table'                 => 'queue_monitor',
            'keep_days'             => 7,
            'exception_max_length'  => 8000,
            'payload_max_length'    => 16000,
            'lost_after_seconds'    => 3600,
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

    // 先不建 UNIQUE 索引，用于验证存量去重逻辑，随后建立 UNIQUE INDEX 验证并发冲突
    Db::execute('CREATE TABLE downloader (
        downloader_id INTEGER PRIMARY KEY AUTOINCREMENT,
        downloader_url TEXT NOT NULL,
        downloader_url_hash VARCHAR(255) DEFAULT NULL,
        downloader_state INTEGER NOT NULL DEFAULT 0,
        downloader_result VARCHAR(255) NOT NULL DEFAULT "",
        downloader_duration INTEGER NOT NULL DEFAULT 0,
        process_start_time INTEGER NOT NULL DEFAULT 0,
        process_end_time INTEGER NOT NULL DEFAULT 0,
        file_name VARCHAR(255) NOT NULL DEFAULT "",
        file_path VARCHAR(255) NOT NULL DEFAULT "",
        file_url VARCHAR(255) NOT NULL DEFAULT "",
        file_thumb VARCHAR(256) NOT NULL DEFAULT "",
        file_hash VARCHAR(255) NOT NULL DEFAULT "",
        file_size INTEGER NOT NULL DEFAULT 0,
        file_ext VARCHAR(32) NOT NULL DEFAULT "",
        downloader_implement_num INTEGER NOT NULL DEFAULT 0,
        downloader_next_implement_time INTEGER NOT NULL DEFAULT 0,
        create_time INTEGER DEFAULT 0,
        update_time INTEGER DEFAULT 0,
        delete_time INTEGER DEFAULT 0
    )');

    Db::execute('CREATE TABLE attachment (
        aid INTEGER PRIMARY KEY AUTOINCREMENT,
        driver VARCHAR(32) DEFAULT "Local",
        group_id INTEGER DEFAULT 0,
        module VARCHAR(64) NOT NULL DEFAULT "",
        filename VARCHAR(256) NOT NULL DEFAULT "",
        filepath VARCHAR(256) NOT NULL DEFAULT "",
        fileurl VARCHAR(256) DEFAULT "",
        filethumb VARCHAR(256) DEFAULT "",
        filesize INTEGER NOT NULL DEFAULT 0,
        fileext VARCHAR(16) NOT NULL DEFAULT "",
        is_private INTEGER DEFAULT 0,
        upload_ip VARCHAR(16) NOT NULL DEFAULT "",
        create_time INTEGER NOT NULL DEFAULT 0,
        update_time INTEGER DEFAULT 0,
        delete_time INTEGER DEFAULT 0,
        user_type VARCHAR(32) DEFAULT NULL,
        user_id VARCHAR(16) DEFAULT NULL,
        hash VARCHAR(64) DEFAULT ""
    )');

    Db::execute('CREATE TABLE config (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        varname VARCHAR(64) NOT NULL,
        value TEXT NOT NULL
    )');
    Db::name('config')->insert(['varname' => 'downloader_timeout', 'value' => '300']);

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

    // -------------------------------------------------------------------------
    // 1. 验证 Installer SQL 含 UNIQUE KEY 及迁移去重优先级正确
    // -------------------------------------------------------------------------
    $installSql = (string) file_get_contents(dirname(__DIR__) . '/app/downloader/install/Downloader.sql');
    assertIssue222True(
        strpos($installSql, 'UNIQUE KEY `downloader_url_hash` (`downloader_url_hash`)') !== false,
        'Downloader.sql 必须声明 UNIQUE KEY downloader_url_hash'
    );

    $dupHash = md5('https://93.184.216.34/dup-history.txt');
    $dupIdFail = (int) Db::name('downloader')->insertGetId([
        'downloader_url'      => 'https://93.184.216.34/dup-history.txt',
        'downloader_url_hash' => $dupHash,
        'downloader_state'    => DownloaderModel::STATE_FAIL,
    ]);
    $dupIdSuccessOld = (int) Db::name('downloader')->insertGetId([
        'downloader_url'      => 'https://93.184.216.34/dup-history.txt',
        'downloader_url_hash' => $dupHash,
        'downloader_state'    => DownloaderModel::STATE_SUCCESS,
    ]);
    $dupIdSuccessNew = (int) Db::name('downloader')->insertGetId([
        'downloader_url'      => 'https://93.184.216.34/dup-history.txt',
        'downloader_url_hash' => $dupHash,
        'downloader_state'    => DownloaderModel::STATE_SUCCESS,
    ]);
    $dupIdWait = (int) Db::name('downloader')->insertGetId([
        'downloader_url'      => 'https://93.184.216.34/dup-history.txt',
        'downloader_url_hash' => $dupHash,
        'downloader_state'    => DownloaderModel::STATE_WAIT,
    ]);

    $migration = new \AddUniqueIndexOnDownloaderUrlHash('sqlite', '20261229010000');
    $removed = $migration->deduplicateUrlHashes();
    assertIssue222Same(3, $removed, '去重应删除 3 条多余重复记录');
    $keptRows = Db::name('downloader')->where('downloader_url_hash', $dupHash)->select()->toArray();
    assertIssue222Same(1, count($keptRows), '去重后应仅保留 1 条记录');
    assertIssue222Same($dupIdSuccessNew, (int) $keptRows[0]['downloader_id'], '去重应优先保留状态最高且 ID 最新的 SUCCESS 记录');

    // 建立 UNIQUE INDEX 以测试并发冲突处理
    Db::execute('CREATE UNIQUE INDEX downloader_url_hash ON downloader (downloader_url_hash)');
    Db::name('downloader')->delete(true);

    // -------------------------------------------------------------------------
    // 2. 规范化 URL 计算 hash 与等效 URL 复用
    // -------------------------------------------------------------------------
    $rawVariant1 = 'HTTPS://93.184.216.34:443/sub/../canonical.txt';
    $canonicalUrl = 'https://93.184.216.34/canonical.txt';
    $createRes1 = DownloaderService::createDownloaderTask($rawVariant1);
    assertIssue222Same(true, $createRes1['status'], '首次提交非规范化 URL 应成功');
    $firstId = (int) $createRes1['data']['downloader_id'];
    $row1 = Db::name('downloader')->where('downloader_id', $firstId)->find();
    assertIssue222Same($canonicalUrl, (string) $row1['downloader_url'], '入库 downloader_url 应为规范化 URL');
    assertIssue222Same(md5($canonicalUrl), (string) $row1['downloader_url_hash'], 'downloader_url_hash 应基于规范化 URL 计算');

    $createRes2 = DownloaderService::createDownloaderTask($canonicalUrl);
    assertIssue222Same(true, $createRes2['status'], '提交等效规范化 URL 应命中复用分支');
    assertIssue222Same($firstId, (int) $createRes2['data']['downloader_id'], '等效 URL 应复用已有 downloader_id');
    assertIssue222Same(1, (int) Db::name('downloader')->count(), '等效 URL 不得重复入库');

    // -------------------------------------------------------------------------
    // 3. 并发建单 UNIQUE 冲突捕获并回落复用分支
    // -------------------------------------------------------------------------
    $raceUrl = 'https://93.184.216.34/concurrent-unique-race.txt';
    $raceHash = md5($raceUrl);
    $concurrentWinnerId = 0;
    $raceInjected = false;
    // 在首次 SELECT 查无记录后、INSERT 执行前，通过 Db::listen 注入并发胜出记录，真实触发数据库 UNIQUE 约束冲突
    Db::listen(function (string $sql) use ($raceUrl, $raceHash, &$concurrentWinnerId, &$raceInjected): void {
        if (!$raceInjected && stripos($sql, 'SELECT') === 0 && strpos($sql, $raceHash) !== false) {
            $raceInjected = true;
            $now = time();
            $concurrentWinnerId = (int) Db::name('downloader')->insertGetId([
                'downloader_url'      => $raceUrl,
                'downloader_url_hash' => $raceHash,
                'downloader_state'    => DownloaderModel::STATE_WAIT,
                'create_time'         => $now,
                'update_time'         => $now,
            ]);
        }
    });
    $raceCreateRes = DownloaderService::createDownloaderTask($raceUrl);
    assertIssue222Same(true, $raceInjected, '必须触发 SELECT 与 INSERT 之间的并发写入注入');
    assertIssue222Same(true, $raceCreateRes['status'], '并发 UNIQUE 冲突应被捕获并平稳回落复用分支: ' . ($raceCreateRes['msg'] ?? ''));
    assertIssue222Same($concurrentWinnerId, (int) $raceCreateRes['data']['downloader_id'], '并发冲突后应复用并发胜出者的 downloader_id');
    assertIssue222Same(1, (int) Db::name('downloader')->where('downloader_url_hash', $raceHash)->count(), '并发建单后同 hash 仅存 1 条记录');

    // -------------------------------------------------------------------------
    // 4. Redis 队列（maxTries() === null）+ Worker --tries=0 下按 MAX_TRIES=3 限次并终态失败
    // -------------------------------------------------------------------------
    clearQueues();
    $redisUrl = 'https://93.184.216.34/redis-max-tries.txt';
    $redisTaskId = (int) Db::name('downloader')->insertGetId([
        'downloader_url'      => $redisUrl,
        'downloader_url_hash' => md5($redisUrl),
        'downloader_state'    => DownloaderModel::STATE_WAIT,
        'create_time'         => time(),
        'update_time'         => time(),
    ]);

    DownloaderService::setFileDownloader(function (): array {
        return createReturn(false, [], 'CURL Error: Connection timed out');
    });

    $worker = new Worker($app->make('queue'), $app->event, $app->make(Handle::class), $app->cache);
    $redisPayload = [
        'job'  => ImplementDownloaderTaskJob::class,
        'data' => ['downloader_id' => $redisTaskId],
    ];

    // 第 1、2 次尝试（attempts=1,2 < MAX_TRIES=3）：应 release(5) 重试，不写入 failed 表
    for ($attempt = 1; $attempt <= 2; $attempt++) {
        $fakeJob = new FakeRedisJob($app, $redisPayload, $attempt, 'redis-job-1');
        assertIssue222Same(null, $fakeJob->maxTries(), '模拟 Redis Job 的 maxTries() 应为 null');
        $caught = null;
        try {
            $worker->process('redis', $fakeJob, 0, 0);
        } catch (Throwable $e) {
            $caught = $e;
        }
        assertIssue222True($caught instanceof RuntimeException, "Redis 第 {$attempt} 次可重试失败应抛异常");
        assertIssue222Same(true, $fakeJob->isReleased(), "Redis 第 {$attempt} 次应 release 重试");
        assertIssue222Same([ImplementDownloaderTaskJob::RETRY_DELAY], $fakeJob->releasedDelays, "Redis 第 {$attempt} 次应按 RETRY_DELAY=5 延迟重投");
        assertIssue222Same(false, $fakeJob->hasFailed(), "Redis 第 {$attempt} 次不应提前标 failed");
        assertIssue222Same(0, (int) Db::name('queue_failed_jobs')->count(), "Redis 第 {$attempt} 次不应写入 failed 表");
    }

    // 第 3 次尝试（attempts=3 >= MAX_TRIES=3）：即使用 --tries=0 也必须终止重试、删除任务、写入 queue_failed_jobs
    $fakeJob3 = new FakeRedisJob($app, $redisPayload, 3, 'redis-job-1');
    $caught3 = null;
    try {
        $worker->process('redis', $fakeJob3, 0, 0);
    } catch (Throwable $e) {
        $caught3 = $e;
    }
    assertIssue222True($caught3 instanceof RuntimeException, 'Redis 第 3 次应向上抛出异常');
    assertIssue222Same(true, $fakeJob3->hasFailed(), 'Redis 第 3 次超限必须 markAsFailed');
    assertIssue222Same(true, $fakeJob3->isDeleted(), 'Redis 第 3 次超限必须 delete 删除任务');
    assertIssue222Same(false, $fakeJob3->isReleased(), 'Redis 第 3 次超限绝不得再 release（防止无限重试）');
    assertIssue222Same(1, (int) Db::name('queue_failed_jobs')->count(), 'Redis 第 3 次超限应触发 JobFailed 并写入失败表 1 条（不重复写入）');

    // -------------------------------------------------------------------------
    // 5. 可重试业务下载失败（HTTP 503）：触发队列级重试，监控记 exception -> 恢复后记 succeeded
    // -------------------------------------------------------------------------
    clearQueues();
    $retryUrl = 'https://93.184.216.34/transient-503.txt';
    $attemptCounter = 0;
    DownloaderService::setFileDownloader(function (string $url) use (&$attemptCounter): array {
        $attemptCounter++;
        if ($attemptCounter === 1) {
            return DownloaderTool::downloaderFile($url, '', null, function (): array {
                return createReturn(true, ['http_code' => 503, 'location' => '', 'body' => '']);
            });
        }
        $hash = md5($url);
        return createReturn(true, [
            'module'     => AttachmentModel::MODULE_FILE,
            'file_name'  => $hash . '.txt',
            'file_path'  => '/downloader/mock/' . $hash . '.txt',
            'file_url'   => 'https://93.184.216.34/downloader/mock/' . $hash . '.txt',
            'file_thumb' => 'https://93.184.216.34/statics/admin/upload/file.png',
            'file_size'  => 128,
            'file_ext'   => 'txt',
            'file_hash'  => $hash,
        ], 'ok');
    });

    $c503 = DownloaderService::createDownloaderTask($retryUrl);
    $id503 = (int) $c503['data']['downloader_id'];

    $err503First = runOneDbJob($worker, 0, 0);
    assertIssue222True($err503First instanceof RuntimeException, 'HTTP 503 可重试下载失败应抛出异常触发队列重试');
    assertIssue222Same(1, (int) Db::name('queue_jobs')->where('queue', 'downloader')->count(), 'HTTP 503 首次失败后应重新入队等待重试');
    $mon503First = Db::name('queue_monitor')->order('id', 'desc')->find();
    assertIssue222Same(QueueMonitorModel::STATUS_EXCEPTION, (string) $mon503First['status'], 'HTTP 503 首次失败监控状态应为 exception 而非 succeeded');

    // 第 2 次上游恢复 -> 成功
    $err503Second = runOneDbJob($worker, 0, 0);
    assertIssue222Same(null, $err503Second, '上游恢复后第 2 次重试应成功');
    assertIssue222Same(0, (int) Db::name('queue_jobs')->where('queue', 'downloader')->count(), '成功后应删除队列任务');
    assertIssue222Same(DownloaderModel::STATE_SUCCESS, (int) Db::name('downloader')->where('downloader_id', $id503)->value('downloader_state'), '重试成功后业务状态应为 STATE_SUCCESS');
    $mon503Second = Db::name('queue_monitor')->order('id', 'desc')->find();
    assertIssue222Same(QueueMonitorModel::STATUS_SUCCEEDED, (string) $mon503Second['status'], '重试成功后监控状态应为 succeeded');

    // -------------------------------------------------------------------------
    // 6. 不可重试业务下载失败（HTTP 404 / MIME 不匹配 / 超限）：立即 failed，不重试、不误判 succeeded
    // -------------------------------------------------------------------------
    $nonRetryCases = [
        ['url' => 'https://93.184.216.34/nonretry-404.txt', 'msg' => 'HTTP Error: 404'],
        ['url' => 'https://93.184.216.34/nonretry-mime.png', 'msg' => '文件内容类型不匹配（检测到 text/html，不允许保存为 .png）'],
        ['url' => 'https://93.184.216.34/nonretry-limit.mp4', 'msg' => '文件大小超过限制（最大 104857600 字节）'],
    ];

    foreach ($nonRetryCases as $case) {
        clearQueues();
        DownloaderService::setFileDownloader(function () use ($case): array {
            return createReturn(false, [], $case['msg']);
        });
        $created = DownloaderService::createDownloaderTask($case['url']);
        $taskId = (int) $created['data']['downloader_id'];

        $err = runOneDbJob($worker, 0, 0);
        assertIssue222Same(null, $err, '不可重试失败在 Job 内标记终态失败不应无限抛错重试');
        assertIssue222Same(0, (int) Db::name('queue_jobs')->where('queue', 'downloader')->count(), '不可重试失败应立即删除队列消息不重试: ' . $case['msg']);
        assertIssue222Same(1, (int) Db::name('queue_failed_jobs')->count(), '不可重试失败应写入 queue_failed_jobs: ' . $case['msg']);
        $mon = Db::name('queue_monitor')->order('id', 'desc')->find();
        assertIssue222Same(QueueMonitorModel::STATUS_FAILED, (string) $mon['status'], '不可重试下载失败在 queue_monitor 中必须为 failed（禁止误判 succeeded）: ' . $case['msg']);
        assertIssue222True(strpos((string) $mon['exception_message'], $case['msg']) !== false, 'queue_monitor 应保留真实下载失败原因: ' . $case['msg']);
        assertIssue222Same(DownloaderModel::STATE_FAIL, (int) Db::name('downloader')->where('downloader_id', $taskId)->value('downloader_state'), '业务表状态应为 STATE_FAIL');
    }

    // -------------------------------------------------------------------------
    // 7. 分类器边界单元测试
    // -------------------------------------------------------------------------
    assertIssue222Same(true, DownloaderService::isRetryableDownloadFailure('CURL Error: Resolving timed out'), 'CURL 超时应可重试');
    assertIssue222Same(true, DownloaderService::isRetryableDownloadFailure('HTTP Error: 502'), 'HTTP 502 应可重试');
    assertIssue222Same(true, DownloaderService::isRetryableDownloadFailure('HTTP Error: 429'), 'HTTP 429 应可重试');
    assertIssue222Same(true, DownloaderService::isRetryableDownloadFailure('HTTP Error: 408'), 'HTTP 408 应可重试');
    assertIssue222Same(false, DownloaderService::isRetryableDownloadFailure('HTTP Error: 404'), 'HTTP 404 不应重试');
    assertIssue222Same(false, DownloaderService::isRetryableDownloadFailure('HTTP Error: 403'), 'HTTP 403 不应重试');
    assertIssue222Same(false, DownloaderService::isRetryableDownloadFailure('禁止访问内网或保留 IP 地址'), 'SSRF 拦截不应重试');
    assertIssue222Same(false, DownloaderService::isRetryableDownloadFailure('文件类型暂不支持'), '类型不支持不应重试');

    echo "ALL TESTS PASSED: downloader_unique_hash_and_queue_retry_monitor_test\n";
} catch (Throwable $e) {
    fwrite(STDERR, '测试失败: ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    DownloaderService::setFileDownloader(null);
    restore_error_handler();
}

exit($exitCode);
