<?php

namespace tests\downloader_job_exception_and_attachment_test;

use ErrorException;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;
use TypeError;
use app\common\libs\queue\connector\MonitorDatabase;
use app\common\model\queue\QueueMonitorModel;
use app\common\model\upload\AttachmentModel;
use app\common\service\queue\QueueFailedJobService;
use app\downloader\controller\Log as DownloaderLogController;
use app\downloader\controller\Panel as DownloaderPanelController;
use app\downloader\cronscript\DownloaderImplementScript;
use app\downloader\cronscript\DownloaderProcessTimeoutScript;
use app\downloader\job\ImplementDownloaderTaskJob;
use app\downloader\libs\DownloaderTool;
use app\downloader\model\DownloaderModel;
use app\downloader\service\DownloaderService;
use think\App;
use think\Request;
use think\cache\Driver as CacheDriver;
use think\exception\Handle;
use think\facade\Config;
use think\facade\Db;
use think\facade\Queue;
use think\queue\Worker;
use think\queue\event\JobFailed;
use think\response\Json;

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

class InMemoryCacheDriver extends CacheDriver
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
 * 断言条件成立
 *
 * @param bool $condition 条件结果
 * @param string $message 失败提示
 * @return void
 */
function assertDownloaderJobException(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * 模拟 Worker::runNextJob() 消费单条到期（或推进延迟后到期）的消息
 *
 * @param Worker $worker 队列 Worker
 * @param int $maxTries Worker --tries 参数
 * @param int $delay Worker --delay 参数
 * @param bool $advanceDelayed 是否推进延迟任务到当前可执行时间
 * @return Throwable|null 捕获到的执行异常
 */
function processNextDownloaderJob(
    Worker $worker,
    int $maxTries = 0,
    int $delay = 0,
    bool $advanceDelayed = true
): ?Throwable {
    if ($advanceDelayed) {
        Db::name('queue_jobs')->where('queue', 'downloader')->update(['available_time' => time() - 1]);
    }
    $job = Queue::connection('database')->pop('downloader');
    assertDownloaderJobException($job !== null, '队列中应存在待处理的 downloader 任务');
    try {
        $worker->process('database', $job, $maxTries, $delay);
        return null;
    } catch (Throwable $e) {
        return $e;
    }
}

/**
 * 构造成功下载元数据
 *
 * @param string $url 下载链接
 * @return array
 */
function buildSuccessDownloadResult(string $url): array
{
    $hash = md5($url);
    $name = $hash . '.txt';

    return createReturn(true, [
        'module' => AttachmentModel::MODULE_FILE,
        'file_name' => $name,
        'file_path' => '/downloader/mock/' . $name,
        'file_url' => 'https://93.184.216.34/downloader/mock/' . $name,
        'file_thumb' => 'https://93.184.216.34/statics/admin/upload/file.png',
        'file_size' => 256,
        'file_ext' => 'txt',
        'file_hash' => $hash,
    ], 'ok');
}

/**
 * 清空测试中的队列表、失败表与监控表
 *
 * @return void
 */
function resetQueueTables(): void
{
    Db::name('queue_jobs')->delete(true);
    Db::name('queue_failed_jobs')->delete(true);
    Db::name('queue_monitor')->delete(true);
}

try {
    Config::set([
        'default' => 'downloader_job_exception_test',
        'auto_timestamp' => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections' => [
            'downloader_job_exception_test' => [
                'type' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Config::set([
        'default' => 'memory',
        'stores' => [
            'memory' => [
                'type' => InMemoryCacheDriver::class,
            ],
        ],
    ], 'cache');
    $app->delete('cache');

    Config::set([
        'default' => 'database',
        'connections' => [
            'database' => [
                'type' => MonitorDatabase::class,
                'queue' => 'default',
                'table' => 'queue_jobs',
                'connection' => 'downloader_job_exception_test',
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

    $worker = new Worker($app->make('queue'), $app->event, $app->make(Handle::class), $app->cache);

    // 场景 1：经由真实 DownloaderTool::downloaderFile() -> doDownloadFile() 抛出执行异常，验证默认 worker 参数 (--tries=0 --delay=0) 仍按 MAX_TRIES=3 与 RETRY_DELAY=5 重试并最终入失败表
    $url1 = 'https://93.184.216.34/real-tool-exec-exception.txt';
    DownloaderService::setFileDownloader(function (string $url, string $fileName): array {
        return DownloaderTool::downloaderFile(
            $url,
            $fileName,
            null,
            function (): array {
                throw new RuntimeException('simulated real tool runtime crash');
            }
        );
    });
    $create1 = DownloaderService::createDownloaderTask($url1);
    assertDownloaderJobException(($create1['status'] ?? false) === true, '场景 1 创建任务应成功');
    $id1 = intval($create1['data']['downloader_id']);

    // 第 1 次 & 第 2 次尝试（默认参数 maxTries=0, delay=0）：应带至少 5 秒延迟重新入队并记录 exception
    for ($attempt = 1; $attempt <= 2; $attempt++) {
        $beforePush = time();
        $err = processNextDownloaderJob($worker, 0, 0, true);
        assertDownloaderJobException($err instanceof RuntimeException, "场景 1 第 {$attempt} 次应向上抛出真实工具异常");
        $releasedRow = Db::name('queue_jobs')->where('queue', 'downloader')->find();
        assertDownloaderJobException(
            is_array($releasedRow) && intval($releasedRow['available_time']) >= $beforePush + ImplementDownloaderTaskJob::RETRY_DELAY,
            "场景 1 第 {$attempt} 次异常后应按非零延迟重新入队（available_time >= now + 5）"
        );
        assertDownloaderJobException(Db::name('queue_failed_jobs')->count() === 0, "第 {$attempt} 次不应提前进入失败表");
        $mon = Db::name('queue_monitor')->order('id', 'desc')->find();
        assertDownloaderJobException(
            ($mon['status'] ?? '') === QueueMonitorModel::STATUS_EXCEPTION
            && strpos((string)$mon['exception_message'], 'simulated real tool runtime crash') !== false,
            "场景 1 第 {$attempt} 次监控应记为 exception 且保留异常原因"
        );
        assertDownloaderJobException(
            intval(Db::name('downloader')->where('downloader_id', $id1)->value('downloader_state')) === DownloaderModel::STATE_FAIL,
            "场景 1 第 {$attempt} 次异常后下载记录应转为 STATE_FAIL"
        );
    }

    // 第 3 次达到 MAX_TRIES=3：即使用默认 --tries=0 启动也应终止重试并写入失败表
    $err3 = processNextDownloaderJob($worker, 0, 0, true);
    assertDownloaderJobException($err3 instanceof RuntimeException, '场景 1 第 3 次应向上抛出异常');
    assertDownloaderJobException(Db::name('queue_jobs')->where('queue', 'downloader')->count() === 0, '第 3 次耗尽后队列消息应删除');
    assertDownloaderJobException(Db::name('queue_failed_jobs')->count() === 1, '第 3 次耗尽后应写入失败任务表');
    $failedRow1 = Db::name('queue_failed_jobs')->order('id', 'desc')->find();
    assertDownloaderJobException(
        strpos((string)$failedRow1['exception'], 'simulated real tool runtime crash') !== false,
        '失败任务表应保存具体异常原因'
    );
    $mon1Final = Db::name('queue_monitor')->order('id', 'desc')->find();
    assertDownloaderJobException(
        ($mon1Final['status'] ?? '') === QueueMonitorModel::STATUS_FAILED,
        '场景 1 第 3 次监控状态应为 failed'
    );

    // 场景 2（Round 2 P1-1）：普通下载失败（HTTP 404）后写入 STATE_FAIL 被阻断，队列模式下不得误确认消息并记 succeeded，且恢复后同消息重试可自愈
    resetQueueTables();
    $url2 = 'https://93.184.216.34/http-404-write-fail.txt';
    DownloaderService::setFileDownloader(function (string $url, string $fileName): array {
        return DownloaderTool::downloaderFile(
            $url,
            $fileName,
            null,
            function (): array {
                return createReturn(true, ['http_code' => 404, 'location' => '', 'body' => '']);
            }
        );
    });
    $create2 = DownloaderService::createDownloaderTask($url2);
    $id2 = intval($create2['data']['downloader_id']);

    Db::execute("CREATE TRIGGER block_state_fail_404 BEFORE UPDATE ON downloader WHEN NEW.downloader_state = 40 BEGIN SELECT RAISE(ABORT, 'transient fail state write failure on 404'); END");
    $err404 = processNextDownloaderJob($worker, 0, 0, true);
    Db::execute('DROP TRIGGER block_state_fail_404');

    assertDownloaderJobException($err404 !== null, '普通下载失败后写库异常在队列模式下应向上抛出');
    assertDownloaderJobException(
        Db::name('queue_jobs')->where('queue', 'downloader')->count() === 1,
        '写库失败后队列消息不得被删除，应等待重试'
    );
    assertDownloaderJobException(
        intval(Db::name('downloader')->where('downloader_id', $id2)->value('downloader_state')) === DownloaderModel::STATE_PROCESSING,
        '首次写 STATE_FAIL 失败时记录暂留 STATE_PROCESSING'
    );
    $mon404a = Db::name('queue_monitor')->order('id', 'desc')->find();
    assertDownloaderJobException(
        ($mon404a['status'] ?? '') === QueueMonitorModel::STATUS_EXCEPTION,
        '普通下载失败写库异常时监控必须记录为 exception 而非 succeeded'
    );

    // 恢复写库后，同一消息第 2 次重试应按链路前缀自愈接管、写入 STATE_FAIL、标记队列任务 failed 并删除消息
    $err404b = processNextDownloaderJob($worker, 0, 0, true);
    assertDownloaderJobException($err404b === null, '写库恢复后同消息重试应正常写回 STATE_FAIL 并终止不可重试任务');
    $row2Done = Db::name('downloader')->where('downloader_id', $id2)->find();
    assertDownloaderJobException(
        intval($row2Done['downloader_state']) === DownloaderModel::STATE_FAIL
        && (string)$row2Done['downloader_result'] === 'HTTP Error: 404',
        '同消息自愈重试后应正确更新为 STATE_FAIL 并记录 HTTP Error: 404'
    );
    assertDownloaderJobException(Db::name('queue_jobs')->where('queue', 'downloader')->count() === 0, '自愈完成后应删除队列消息');
    $mon404b = Db::name('queue_monitor')->order('id', 'desc')->find();
    assertDownloaderJobException(
        ($mon404b['status'] ?? '') === QueueMonitorModel::STATUS_FAILED
        && strpos((string)$mon404b['exception_message'], 'HTTP Error: 404') !== false,
        '不可重试 404 下载失败在队列监控中必须记为 failed 而非 succeeded'
    );

    // 场景 3（Round 2 P1-2）：重试耗尽的队列消息不得中断另一条正在执行的同步下载
    resetQueueTables();
    $url3 = 'https://93.184.216.34/concurrent-active-sync.txt';
    $create3 = DownloaderService::createDownloaderTask($url3);
    $id3 = intval($create3['data']['downloader_id']);
    $concurrentAssertRan = false;

    DownloaderService::setFileDownloader(function (string $url) use ($worker, $id3, &$concurrentAssertRan): array {
        $concurrentAssertRan = true;
        // 同步执行已抢占为 STATE_PROCESSING；此时同一 ID 的队列消息重试 3 次耗尽触发 failed()
        for ($i = 1; $i <= 3; $i++) {
            $queueConflictErr = processNextDownloaderJob($worker, 0, 0, true);
            assertDownloaderJobException($queueConflictErr !== null, "并发第 {$i} 次队列尝试应因存在活跃执行者而抛冲突异常");
        }
        assertDownloaderJobException(
            intval(Db::name('downloader')->where('downloader_id', $id3)->value('downloader_state')) === DownloaderModel::STATE_PROCESSING,
            '耗尽重试的队列消息 failed() 绝不能把另一活跃执行者的 STATE_PROCESSING 改成 STATE_FAIL'
        );
        return buildSuccessDownloadResult($url);
    });

    $syncWinRes = DownloaderService::implementDownloaderTask($id3);
    assertDownloaderJobException($concurrentAssertRan, '必须执行并发冲突断言钩子');
    assertDownloaderJobException(($syncWinRes['status'] ?? false) === true, '原活跃同步执行者应顺利完成下载');
    assertDownloaderJobException(
        intval(Db::name('downloader')->where('downloader_id', $id3)->value('downloader_state')) === DownloaderModel::STATE_SUCCESS
        && Db::name('attachment')->where('hash', md5($url3))->count() === 1,
        '原活跃同步执行者应原子提交 STATE_SUCCESS 与 attachment'
    );

    // 场景 4（Round 2 P1-3 & P2）：默认启动配置 (--tries=0 --delay=0) 下附件写入持续失败 -> 3 次耗尽入失败表 -> 恢复写入 -> 人工重投补全附件
    resetQueueTables();
    $url4 = 'https://93.184.216.34/attachment-exhaust-then-manual-retry.txt';
    DownloaderService::setFileDownloader(function (string $url): array {
        return buildSuccessDownloadResult($url);
    });
    Db::execute("CREATE TRIGGER fail_attachment_insert BEFORE INSERT ON attachment BEGIN SELECT RAISE(ABORT, 'persistent attachment write error'); END");

    $create4 = DownloaderService::createDownloaderTask($url4);
    $id4 = intval($create4['data']['downloader_id']);

    for ($i = 1; $i <= 3; $i++) {
        $err = processNextDownloaderJob($worker, 0, 0, true);
        assertDownloaderJobException($err !== null, "持续附件失败第 {$i} 次应抛错");
    }
    assertDownloaderJobException(Db::name('queue_jobs')->where('queue', 'downloader')->count() === 0, '3 次耗尽后队列消息应删除');
    assertDownloaderJobException(Db::name('queue_failed_jobs')->count() === 1, '3 次耗尽后应写入失败任务表');
    $failedRow4 = Db::name('queue_failed_jobs')->order('id', 'desc')->find();
    $row4Fail = Db::name('downloader')->where('downloader_id', $id4)->find();
    assertDownloaderJobException(
        intval($row4Fail['downloader_state']) === DownloaderModel::STATE_FAIL
        && strpos((string)$row4Fail['downloader_result'], 'persistent attachment write error') !== false,
        '耗尽重试后下载记录应处于明确的 STATE_FAIL 且包含附件失败原因'
    );
    assertDownloaderJobException(Db::name('attachment')->where('hash', md5($url4))->count() === 0, '失败期间 attachment 应为 0 条');
    $mon4Fail = Db::name('queue_monitor')->order('id', 'desc')->find();
    assertDownloaderJobException(($mon4Fail['status'] ?? '') === QueueMonitorModel::STATUS_FAILED, '第 3 次监控应为 failed');

    Db::execute('DROP TRIGGER fail_attachment_insert');
    $manualRetry4 = (new QueueFailedJobService())->retry([intval($failedRow4['id'])]);
    assertDownloaderJobException(($manualRetry4['status'] ?? false) === true, '人工重投失败任务应成功');
    $manualErr4 = processNextDownloaderJob($worker, 0, 0, true);
    assertDownloaderJobException($manualErr4 === null, '人工重投恢复后消费应成功');
    assertDownloaderJobException(
        intval(Db::name('downloader')->where('downloader_id', $id4)->value('downloader_state')) === DownloaderModel::STATE_SUCCESS
        && Db::name('attachment')->where('hash', md5($url4))->count() === 1,
        '人工重投消费后应变为 STATE_SUCCESS 并补全 attachment'
    );

    // 场景 5（Round 1 P2）：附件插入成功但更新 STATE_SUCCESS 失败时，已插入的附件应随事务完整回滚
    resetQueueTables();
    $url5 = 'https://93.184.216.34/success-update-rollback-attachment.txt';
    Db::execute("CREATE TRIGGER fail_downloader_success_update BEFORE UPDATE ON downloader WHEN NEW.downloader_state = 30 BEGIN SELECT RAISE(ABORT, 'simulated success update error'); END");
    $create5 = DownloaderService::createDownloaderTask($url5);
    $id5 = intval($create5['data']['downloader_id']);

    $updErr = processNextDownloaderJob($worker, 0, 0, true);
    assertDownloaderJobException($updErr !== null, '更新 STATE_SUCCESS 失败应抛异常');
    assertDownloaderJobException(
        Db::name('attachment')->where('hash', md5($url5))->count() === 0,
        'STATE_SUCCESS 更新失败时，同事务内已插入的 attachment 必须回滚为 0 条'
    );
    $mon5a = Db::name('queue_monitor')->order('id', 'desc')->find();
    assertDownloaderJobException(($mon5a['status'] ?? '') === QueueMonitorModel::STATUS_EXCEPTION, '监控应记录为 exception');

    Db::execute('DROP TRIGGER fail_downloader_success_update');
    $updErr2 = processNextDownloaderJob($worker, 0, 0, true);
    assertDownloaderJobException($updErr2 === null, '解除 STATE_SUCCESS 更新阻断后重试应成功');
    assertDownloaderJobException(
        intval(Db::name('downloader')->where('downloader_id', $id5)->value('downloader_state')) === DownloaderModel::STATE_SUCCESS
        && Db::name('attachment')->where('hash', md5($url5))->count() === 1,
        '重试后应原子提交 attachment 与 STATE_SUCCESS'
    );

    // 场景 6（Round 2 P2）：Panel / Log 控制器 POST _action=implement 与 DownloaderImplementScript 同步异常不中断
    DownloaderService::setFileDownloader(function (string $url): array {
        if (strpos($url, 'typeerror') !== false) {
            throw new TypeError('simulated type error on sync controller');
        }
        return buildSuccessDownloadResult($url);
    });
    $syncErrId = intval(Db::name('downloader')->insertGetId([
        'downloader_url' => 'https://93.184.216.34/sync-typeerror.txt',
        'downloader_url_hash' => md5('https://93.184.216.34/sync-typeerror.txt'),
        'downloader_state' => DownloaderModel::STATE_WAIT,
        'create_time' => time(),
        'update_time' => time(),
    ]));
    $syncOkUrl = 'https://93.184.216.34/sync-next-ok.txt';
    $syncOkId = intval(Db::name('downloader')->insertGetId([
        'downloader_url' => $syncOkUrl,
        'downloader_url_hash' => md5($syncOkUrl),
        'downloader_state' => DownloaderModel::STATE_WAIT,
        'create_time' => time(),
        'update_time' => time(),
    ]));

    $prevRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $postRequest = new Request();
    $postRequest->setMethod('POST');
    $postRequest->withServer(['REQUEST_METHOD' => 'POST']);
    $postRequest->withPost(['_action' => 'implement', 'downloader_id' => (string)$syncErrId]);
    $app->instance('request', $postRequest);

    $panelController = new DownloaderPanelController($app);
    $panelResponse = $panelController->implement($postRequest);
    assertDownloaderJobException($panelResponse instanceof Json, 'Panel POST implement 应返回 JSON 响应');
    $panelPayload = $panelResponse->getData();
    assertDownloaderJobException(
        ($panelPayload['status'] ?? true) === false
        && strpos((string)($panelPayload['msg'] ?? ''), 'simulated type error on sync controller') !== false,
        'Panel POST implement 遇异常应返回标准失败 JSON'
    );

    Db::name('downloader')->where('downloader_id', $syncErrId)->update(['downloader_state' => DownloaderModel::STATE_WAIT]);
    $logController = new DownloaderLogController($app);
    $logResponse = $logController->implement($postRequest);
    assertDownloaderJobException($logResponse instanceof Json, 'Log POST implement 应返回 JSON 响应');
    $logPayload = $logResponse->getData();
    assertDownloaderJobException(
        ($logPayload['status'] ?? true) === false
        && strpos((string)($logPayload['msg'] ?? ''), 'simulated type error on sync controller') !== false,
        'Log POST implement 遇异常应返回标准失败 JSON'
    );

    Db::name('downloader')->where('downloader_id', $syncErrId)->update(['downloader_state' => DownloaderModel::STATE_WAIT]);
    $script = new DownloaderImplementScript();
    $scriptSummary = $script->run(0);
    assertDownloaderJobException(
        intval($scriptSummary['total'] ?? 0) === 2
        && intval($scriptSummary['success'] ?? 0) === 1
        && intval($scriptSummary['error'] ?? 0) === 1,
        'DownloaderImplementScript 遇到单条 TypeError 应继续处理后续任务'
    );
    assertDownloaderJobException(
        intval(Db::name('downloader')->where('downloader_id', $syncErrId)->value('downloader_state')) === DownloaderModel::STATE_FAIL
        && intval(Db::name('downloader')->where('downloader_id', $syncOkId)->value('downloader_state')) === DownloaderModel::STATE_SUCCESS,
        '计划任务批处理完成后首条应为 STATE_FAIL、次条应为 STATE_SUCCESS'
    );

    // 5. 超时清理脚本（DownloaderProcessTimeoutScript）与超时接管竞态防护回归（P1 #2）
    DownloaderService::setFileDownloader(function (string $url): array {
        return buildSuccessDownloadResult($url);
    });
    $normalTimeoutUrl = 'https://93.184.216.34/timeout-normal.txt';
    $normalTimeoutStart = time() - 600;
    $normalTimeoutId = intval(Db::name('downloader')->insertGetId([
        'downloader_url' => $normalTimeoutUrl,
        'downloader_url_hash' => md5($normalTimeoutUrl),
        'downloader_state' => DownloaderModel::STATE_PROCESSING,
        'downloader_result' => '__processing:s:timeoutnormal01',
        'process_start_time' => $normalTimeoutStart,
        'create_time' => $normalTimeoutStart,
        'update_time' => $normalTimeoutStart,
    ]));

    $timeoutScript = new DownloaderProcessTimeoutScript();
    $normalTimeoutSummary = $timeoutScript->run(0);
    assertDownloaderJobException(
        intval($normalTimeoutSummary['total'] ?? 0) === 1
        && intval($normalTimeoutSummary['success'] ?? 0) === 1
        && intval($normalTimeoutSummary['error'] ?? 0) === 0,
        '正常超时任务应由 DownloaderProcessTimeoutScript 成功标记失败'
    );
    $normalTimeoutRow = Db::name('downloader')->where('downloader_id', $normalTimeoutId)->find();
    assertDownloaderJobException(
        intval($normalTimeoutRow['downloader_state']) === DownloaderModel::STATE_FAIL
        && (string)$normalTimeoutRow['downloader_result'] === '执行超时',
        '正常超时任务应进入 STATE_FAIL 且记录执行超时原因'
    );

    // 5b. 竞态场景 A：超时脚本已选出超时任务快照，执行 faildDownloadTask 前被并发 Worker 接管并提交 STATE_SUCCESS
    $raceTakeoverUrl = 'https://93.184.216.34/timeout-race-takeover.txt';
    $raceOldStart = time() - 600;
    $raceOldToken = '__processing:q:timeout-race-old:11223344';
    $raceTakeoverId = intval(Db::name('downloader')->insertGetId([
        'downloader_url' => $raceTakeoverUrl,
        'downloader_url_hash' => md5($raceTakeoverUrl),
        'downloader_state' => DownloaderModel::STATE_PROCESSING,
        'downloader_result' => $raceOldToken,
        'process_start_time' => $raceOldStart,
        'create_time' => $raceOldStart,
        'update_time' => $raceOldStart,
    ]));

    $raceTimeoutScript = new class extends DownloaderProcessTimeoutScript {
        public bool $triggered = false;
        public int $targetId = 0;
        public ?string $takenOverToken = null;

        protected function getNextTimeoutTask(int $downloader_id, int $limit_time): ?array
        {
            $task = parent::getNextTimeoutTask($downloader_id, $limit_time);
            if ($task && intval($task['downloader_id']) === $this->targetId && !$this->triggered) {
                $this->triggered = true;
                // 在超时脚本拿到快照后、写回 FAIL 前，Worker 接管并下载完成提交 STATE_SUCCESS
                $takeoverRes = DownloaderService::implementDownloaderTask(
                    $this->targetId,
                    true,
                    true,
                    $this->takenOverToken,
                    'timeout-race-new'
                );
                assertDownloaderJobException(
                    ($takeoverRes['status'] ?? false) === true && is_string($this->takenOverToken),
                    '并发 Worker 应成功接管超时任务并完成下载'
                );
            }
            return $task;
        }
    };
    $raceTimeoutScript->targetId = $raceTakeoverId;

    $raceTimeoutSummary = $raceTimeoutScript->run(0);
    assertDownloaderJobException($raceTimeoutScript->triggered, '必须触发超时脚本扫描后的并发接管钩子');
    assertDownloaderJobException(
        intval($raceTimeoutSummary['total'] ?? 0) === 1
        && intval($raceTimeoutSummary['success'] ?? 0) === 0
        && intval($raceTimeoutSummary['error'] ?? 0) === 1,
        '超时快照已失效时 faildDownloadTask 应拒绝覆写并计入 error'
    );
    $raceAfterRow = Db::name('downloader')->where('downloader_id', $raceTakeoverId)->find();
    assertDownloaderJobException(
        intval($raceAfterRow['downloader_state']) === DownloaderModel::STATE_SUCCESS
        && (string)$raceAfterRow['downloader_result'] === 'ok'
        && Db::name('attachment')->where('hash', md5($raceTakeoverUrl))->count() === 1,
        '已被接管完成的下载记录及附件不得被超时脚本覆盖为 STATE_FAIL'
    );

    // 5c. 竞态场景 B：旧超时快照与新一轮仍在执行中的 STATE_PROCESSING 租约冲突时同样必须拒绝覆写
    $newerStart = time();
    $newerToken = '__processing:q:timeout-race-newer:55667788';
    Db::name('downloader')->where('downloader_id', $raceTakeoverId)->update([
        'downloader_state' => DownloaderModel::STATE_PROCESSING,
        'downloader_result' => $newerToken,
        'process_start_time' => $newerStart,
        'process_end_time' => 0,
        'update_time' => $newerStart,
    ]);
    $staleFailRes = DownloaderService::faildDownloadTask(
        $raceTakeoverId,
        '执行超时',
        $raceOldStart,
        $raceOldToken
    );
    assertDownloaderJobException(
        ($staleFailRes['status'] ?? true) === false,
        '携带旧超时快照调用 faildDownloadTask 不得覆盖新一轮 STATE_PROCESSING 任务'
    );
    $newerRow = Db::name('downloader')->where('downloader_id', $raceTakeoverId)->find();
    assertDownloaderJobException(
        intval($newerRow['downloader_state']) === DownloaderModel::STATE_PROCESSING
        && (string)$newerRow['downloader_result'] === $newerToken
        && intval($newerRow['process_start_time']) === $newerStart,
        '新一轮 STATE_PROCESSING 租约状态应保持原样不被破坏'
    );

    echo "downloader_job_exception_and_attachment_test passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    exit(1);
} finally {
    if (isset($prevRequestMethod) && $prevRequestMethod !== null) {
        $_SERVER['REQUEST_METHOD'] = $prevRequestMethod;
    } else {
        unset($_SERVER['REQUEST_METHOD']);
    }
    DownloaderService::setFileDownloader(null);
    restore_error_handler();
}
