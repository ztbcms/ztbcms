<?php

namespace tests\downloader_job_exception_and_attachment_test;

use ErrorException;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;
use app\common\libs\queue\connector\MonitorDatabase;
use app\common\model\queue\QueueMonitorModel;
use app\common\model\upload\AttachmentModel;
use app\common\service\queue\QueueFailedJobService;
use app\downloader\model\DownloaderModel;
use app\downloader\service\DownloaderService;
use think\App;
use think\exception\Handle;
use think\facade\Config;
use think\facade\Db;
use think\facade\Queue;
use think\queue\Worker;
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
function assertDownloaderJobException(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * 模拟 Worker::runNextJob() 消费单条消息（捕获异常交由队列重试/失败表处理）
 *
 * @param Worker $worker 队列 Worker
 * @param int $maxTries 最大重试次数
 * @return Throwable|null 捕获到的执行异常
 */
function processNextDownloaderJob(Worker $worker, int $maxTries): ?Throwable
{
    $job = Queue::connection('database')->pop('downloader');
    assertDownloaderJobException($job !== null, '队列中应存在待处理的 downloader 任务');
    try {
        $worker->process('database', $job, $maxTries, 0);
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

    // 注册与 queue:work 一致的失败任务落库监听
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

    // 场景 1：执行阶段抛出异常，验证第 1 次 release 重试且监控记录为 exception，第 2 次达到上限入失败表且监控记录为 failed
    $url1 = 'https://93.184.216.34/exec-exception.txt';
    DownloaderService::setFileDownloader(function () {
        throw new RuntimeException('simulated download runtime crash');
    });
    $create1 = DownloaderService::createDownloaderTask($url1);
    assertDownloaderJobException(($create1['status'] ?? false) === true, '场景 1 创建任务应成功');
    $id1 = intval($create1['data']['downloader_id']);

    // 第 1 次尝试（maxTries = 2）
    $err1 = processNextDownloaderJob($worker, 2);
    assertDownloaderJobException($err1 instanceof RuntimeException, '场景 1 第 1 次应向上抛出异常');
    assertDownloaderJobException(
        Db::name('queue_jobs')->where('queue', 'downloader')->count() === 1,
        '场景 1 第 1 次异常后消息应重新 release 回队列而非删除'
    );
    assertDownloaderJobException(Db::name('queue_failed_jobs')->count() === 0, '第 1 次异常不应提前进入失败表');
    $mon1a = Db::name('queue_monitor')->order('id', 'desc')->find();
    assertDownloaderJobException(
        ($mon1a['status'] ?? '') === QueueMonitorModel::STATUS_EXCEPTION
        && strpos((string)$mon1a['exception_message'], 'simulated download runtime crash') !== false,
        '场景 1 第 1 次监控状态应为 exception 并记录异常原因'
    );
    assertDownloaderJobException(
        intval(Db::name('downloader')->where('downloader_id', $id1)->value('downloader_state')) === DownloaderModel::STATE_FAIL,
        '场景 1 第 1 次异常后下载记录应转为 STATE_FAIL（不卡 PROCESSING）'
    );

    // 第 2 次尝试（达到 maxTries = 2）
    $err2 = processNextDownloaderJob($worker, 2);
    assertDownloaderJobException($err2 instanceof RuntimeException, '场景 1 第 2 次应向上抛出异常');
    assertDownloaderJobException(
        Db::name('queue_jobs')->where('queue', 'downloader')->count() === 0,
        '场景 1 达到最大重试后队列消息应被删除'
    );
    assertDownloaderJobException(Db::name('queue_failed_jobs')->count() === 1, '场景 1 达到最大重试后应写入失败任务表');
    $failedRow1 = Db::name('queue_failed_jobs')->order('id', 'desc')->find();
    assertDownloaderJobException(
        strpos((string)$failedRow1['exception'], 'simulated download runtime crash') !== false,
        '失败任务表应保存具体异常原因'
    );
    $mon1b = Db::name('queue_monitor')->order('id', 'desc')->find();
    assertDownloaderJobException(
        ($mon1b['status'] ?? '') === QueueMonitorModel::STATUS_FAILED
        && strpos((string)$mon1b['exception_message'], 'simulated download runtime crash') !== false,
        '场景 1 第 2 次监控状态应为 failed 并记录异常原因'
    );

    // 场景 2：附件写入失败（事务回滚不标 SUCCESS），随后恢复并由 Worker 重试补全附件
    Db::name('queue_jobs')->delete(true);
    Db::name('queue_failed_jobs')->delete(true);
    Db::name('queue_monitor')->delete(true);

    $url2 = 'https://93.184.216.34/attachment-transient-fail.txt';
    DownloaderService::setFileDownloader(function (string $url): array {
        return buildSuccessDownloadResult($url);
    });
    Db::execute("CREATE TRIGGER fail_attachment_insert BEFORE INSERT ON attachment BEGIN SELECT RAISE(ABORT, 'simulated attachment write error'); END");

    $create2 = DownloaderService::createDownloaderTask($url2);
    assertDownloaderJobException(($create2['status'] ?? false) === true, '场景 2 创建任务应成功');
    $id2 = intval($create2['data']['downloader_id']);

    // 第 1 次执行：下载成功但附件写入抛错 -> 事务回滚，不能标为 STATE_SUCCESS
    $attErr = processNextDownloaderJob($worker, 3);
    assertDownloaderJobException($attErr !== null, '场景 2 第 1 次附件写入失败应向外抛异常');
    $row2AfterFirst = Db::name('downloader')->where('downloader_id', $id2)->find();
    assertDownloaderJobException(
        intval($row2AfterFirst['downloader_state']) === DownloaderModel::STATE_FAIL
        && strpos((string)$row2AfterFirst['downloader_result'], '同步附件失败') !== false,
        '附件写入失败回滚后记录不应是 STATE_SUCCESS，而应为含失败原因的 STATE_FAIL'
    );
    assertDownloaderJobException(
        Db::name('attachment')->where('hash', md5($url2))->count() === 0,
        '第 1 次失败时 attachment 表应为 0 条'
    );
    assertDownloaderJobException(
        Db::name('queue_jobs')->where('queue', 'downloader')->count() === 1,
        '第 1 次附件失败后队列任务应 release 等待重试'
    );
    $mon2a = Db::name('queue_monitor')->order('id', 'desc')->find();
    assertDownloaderJobException(
        ($mon2a['status'] ?? '') === QueueMonitorModel::STATUS_EXCEPTION,
        '第 1 次附件失败监控应记为 exception'
    );

    // 恢复附件表写入，Worker 重试第 2 次应成功补全附件与下载状态
    Db::execute('DROP TRIGGER fail_attachment_insert');
    $attErr2 = processNextDownloaderJob($worker, 3);
    assertDownloaderJobException($attErr2 === null, '场景 2 恢复后重试应成功完成不抛错');
    $row2Done = Db::name('downloader')->where('downloader_id', $id2)->find();
    assertDownloaderJobException(
        intval($row2Done['downloader_state']) === DownloaderModel::STATE_SUCCESS,
        '场景 2 重试成功后记录应为 STATE_SUCCESS'
    );
    assertDownloaderJobException(
        Db::name('attachment')->where('hash', md5($url2))->count() === 1,
        '场景 2 重试成功后应补全 1 条 attachment 记录'
    );
    assertDownloaderJobException(
        Db::name('queue_jobs')->where('queue', 'downloader')->count() === 0,
        '场景 2 重试成功后应删除队列消息'
    );
    $mon2b = Db::name('queue_monitor')->order('id', 'desc')->find();
    assertDownloaderJobException(
        ($mon2b['status'] ?? '') === QueueMonitorModel::STATUS_SUCCEEDED,
        '场景 2 重试成功监控应记录为 succeeded'
    );

    // 场景 3：附件持续失败直到耗尽重试进入失败表，之后人工恢复附件写入并从后台失败任务表重试补全
    Db::name('queue_jobs')->delete(true);
    Db::name('queue_failed_jobs')->delete(true);
    Db::name('queue_monitor')->delete(true);

    $url3 = 'https://93.184.216.34/attachment-exhaust-then-manual-retry.txt';
    Db::execute("CREATE TRIGGER fail_attachment_insert_2 BEFORE INSERT ON attachment BEGIN SELECT RAISE(ABORT, 'persistent attachment failure'); END");
    $create3 = DownloaderService::createDownloaderTask($url3);
    $id3 = intval($create3['data']['downloader_id']);

    processNextDownloaderJob($worker, 2);
    processNextDownloaderJob($worker, 2);

    assertDownloaderJobException(Db::name('queue_failed_jobs')->count() === 1, '场景 3 耗尽重试后应进入失败任务表');
    $failedRow3 = Db::name('queue_failed_jobs')->order('id', 'desc')->find();
    $row3Failed = Db::name('downloader')->where('downloader_id', $id3)->find();
    assertDownloaderJobException(
        intval($row3Failed['downloader_state']) === DownloaderModel::STATE_FAIL
        && strpos((string)$row3Failed['downloader_result'], 'persistent attachment failure') !== false,
        '场景 3 耗尽重试后下载记录应处于明确可处理的 STATE_FAIL 且保存异常原因'
    );
    assertDownloaderJobException(
        Db::name('attachment')->where('hash', md5($url3))->count() === 0,
        '场景 3 失败期间 attachment 表应为 0 条'
    );
    $mon3Fail = Db::name('queue_monitor')->order('id', 'desc')->find();
    assertDownloaderJobException(
        ($mon3Fail['status'] ?? '') === QueueMonitorModel::STATUS_FAILED,
        '场景 3 耗尽重试后监控状态应为 failed'
    );

    // 后台人工修复问题后通过 QueueFailedJobService 重试并补全附件
    Db::execute('DROP TRIGGER fail_attachment_insert_2');
    $manualRetryRes = (new QueueFailedJobService())->retry([intval($failedRow3['id'])]);
    assertDownloaderJobException(($manualRetryRes['status'] ?? false) === true, '人工重试失败任务应成功重新入队');
    $manualErr = processNextDownloaderJob($worker, 2);
    assertDownloaderJobException($manualErr === null, '人工重试消费后应成功完成');
    assertDownloaderJobException(
        intval(Db::name('downloader')->where('downloader_id', $id3)->value('downloader_state')) === DownloaderModel::STATE_SUCCESS,
        '人工重试消费后下载记录应变为 STATE_SUCCESS'
    );
    assertDownloaderJobException(
        Db::name('attachment')->where('hash', md5($url3))->count() === 1,
        '人工重试消费后应补全 attachment 记录'
    );

    // 场景 4：业务下载返回失败（非异常），记录置为 STATE_FAIL 且队列消息正常删除（不无限死循环重试）
    Db::name('queue_jobs')->delete(true);
    Db::name('queue_failed_jobs')->delete(true);
    Db::name('queue_monitor')->delete(true);

    $url4 = 'https://93.184.216.34/business-404.txt';
    DownloaderService::setFileDownloader(function (): array {
        return createReturn(false, [], 'HTTP Error: 404');
    });
    $create4 = DownloaderService::createDownloaderTask($url4);
    $id4 = intval($create4['data']['downloader_id']);
    $bizErr = processNextDownloaderJob($worker, 3);
    assertDownloaderJobException($bizErr === null, '业务返回失败不应抛异常阻塞队列');
    $row4 = Db::name('downloader')->where('downloader_id', $id4)->find();
    assertDownloaderJobException(
        intval($row4['downloader_state']) === DownloaderModel::STATE_FAIL
        && (string)$row4['downloader_result'] === 'HTTP Error: 404',
        '业务返回失败应将记录置为 STATE_FAIL 并记录原因'
    );
    assertDownloaderJobException(
        Db::name('queue_jobs')->where('queue', 'downloader')->count() === 0,
        '业务返回失败后消息应删除，不重复入队'
    );
    assertDownloaderJobException(Db::name('queue_failed_jobs')->count() === 0, '业务返回失败不应进 queue_failed_jobs');

    echo "downloader_job_exception_and_attachment_test passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    exit(1);
} finally {
    DownloaderService::setFileDownloader(null);
    restore_error_handler();
}
