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
use app\downloader\cronscript\DownloaderImplementScript;
use app\downloader\libs\DownloaderTool;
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

    // 场景 1：经由真实 DownloaderTool::downloaderFile() -> doDownloadFile() 抛出执行异常，验证第 1 次 release 记 exception，第 2 次入失败表记 failed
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

    $err1 = processNextDownloaderJob($worker, 2);
    assertDownloaderJobException($err1 instanceof RuntimeException, '场景 1 第 1 次应向上抛出真实工具异常');
    assertDownloaderJobException(
        Db::name('queue_jobs')->where('queue', 'downloader')->count() === 1,
        '场景 1 第 1 次异常后消息应重新 release 回队列而非删除'
    );
    assertDownloaderJobException(Db::name('queue_failed_jobs')->count() === 0, '第 1 次异常不应提前进入失败表');
    $mon1a = Db::name('queue_monitor')->order('id', 'desc')->find();
    assertDownloaderJobException(
        ($mon1a['status'] ?? '') === QueueMonitorModel::STATUS_EXCEPTION
        && strpos((string)$mon1a['exception_message'], 'simulated real tool runtime crash') !== false,
        '场景 1 第 1 次监控状态应为 exception 并记录异常原因'
    );
    assertDownloaderJobException(
        intval(Db::name('downloader')->where('downloader_id', $id1)->value('downloader_state')) === DownloaderModel::STATE_FAIL,
        '场景 1 第 1 次异常后下载记录应转为 STATE_FAIL'
    );

    $err2 = processNextDownloaderJob($worker, 2);
    assertDownloaderJobException($err2 instanceof RuntimeException, '场景 1 第 2 次应向上抛出异常');
    assertDownloaderJobException(
        Db::name('queue_jobs')->where('queue', 'downloader')->count() === 0,
        '场景 1 达到最大重试后队列消息应被删除'
    );
    assertDownloaderJobException(Db::name('queue_failed_jobs')->count() === 1, '场景 1 达到最大重试后应写入失败任务表');
    $failedRow1 = Db::name('queue_failed_jobs')->order('id', 'desc')->find();
    assertDownloaderJobException(
        strpos((string)$failedRow1['exception'], 'simulated real tool runtime crash') !== false,
        '失败任务表应保存具体异常原因'
    );
    $mon1b = Db::name('queue_monitor')->order('id', 'desc')->find();
    assertDownloaderJobException(
        ($mon1b['status'] ?? '') === QueueMonitorModel::STATUS_FAILED
        && strpos((string)$mon1b['exception_message'], 'simulated real tool runtime crash') !== false,
        '场景 1 第 2 次监控状态应为 failed 并记录异常原因'
    );

    // 场景 2（Round 1 P1）：首次写入 STATE_FAIL 短暂失败导致滞留 STATE_PROCESSING，后续重试不得误删消息并记 succeeded
    Db::name('queue_jobs')->delete(true);
    Db::name('queue_failed_jobs')->delete(true);
    Db::name('queue_monitor')->delete(true);

    $url2 = 'https://93.184.216.34/fail-write-interrupted.txt';
    DownloaderService::setFileDownloader(function () {
        throw new RuntimeException('first execution boom');
    });
    $create2 = DownloaderService::createDownloaderTask($url2);
    $id2 = intval($create2['data']['downloader_id']);

    Db::execute("CREATE TRIGGER block_state_fail_once BEFORE UPDATE ON downloader WHEN NEW.downloader_state = 40 BEGIN SELECT RAISE(ABORT, 'transient fail state write failure'); END");
    $errInterrupt1 = processNextDownloaderJob($worker, 2);
    Db::execute('DROP TRIGGER block_state_fail_once');
    assertDownloaderJobException($errInterrupt1 instanceof RuntimeException, '第 1 次执行即使写 STATE_FAIL 失败仍应向上抛异常');
    assertDownloaderJobException(
        intval(Db::name('downloader')->where('downloader_id', $id2)->value('downloader_state')) === DownloaderModel::STATE_PROCESSING,
        '写入 STATE_FAIL 被拦截后记录暂留 STATE_PROCESSING'
    );

    // 恢复写库并执行第 2 次重试（maxTries=2）：不得误删消息记为 succeeded，应进失败表并由 failed() 恢复记录为 STATE_FAIL
    DownloaderService::setFileDownloader(function (string $url): array {
        return buildSuccessDownloadResult($url);
    });
    $errInterrupt2 = processNextDownloaderJob($worker, 2);
    assertDownloaderJobException($errInterrupt2 !== null, '未超时滞留 STATE_PROCESSING 在队列重试时应抛错避免误删记 succeeded');
    assertDownloaderJobException(
        Db::name('queue_failed_jobs')->count() === 1,
        '滞留 STATE_PROCESSING 重试耗尽后应进入 queue_failed_jobs'
    );
    $monInterrupt = Db::name('queue_monitor')->order('id', 'desc')->find();
    assertDownloaderJobException(
        ($monInterrupt['status'] ?? '') === QueueMonitorModel::STATUS_FAILED,
        '滞留 STATE_PROCESSING 耗尽重试后监控状态应为 failed 而非 succeeded'
    );
    assertDownloaderJobException(
        intval(Db::name('downloader')->where('downloader_id', $id2)->value('downloader_state')) === DownloaderModel::STATE_FAIL,
        'ImplementDownloaderTaskJob::failed() 应将滞留 STATE_PROCESSING 兜底恢复为 STATE_FAIL'
    );

    // 从失败任务表人工重试后可正常完成下载并补全附件
    $failedRow2 = Db::name('queue_failed_jobs')->order('id', 'desc')->find();
    $manualRetry2 = (new QueueFailedJobService())->retry([intval($failedRow2['id'])]);
    assertDownloaderJobException(($manualRetry2['status'] ?? false) === true, '人工重试滞留恢复后的任务应成功');
    $manualErr2 = processNextDownloaderJob($worker, 2);
    assertDownloaderJobException($manualErr2 === null, '人工重试消费后应成功完成');
    assertDownloaderJobException(
        intval(Db::name('downloader')->where('downloader_id', $id2)->value('downloader_state')) === DownloaderModel::STATE_SUCCESS
        && Db::name('attachment')->where('hash', md5($url2))->count() === 1,
        '人工重试后应成功完成下载并写入 attachment'
    );

    // 场景 3：附件写入失败（BEFORE INSERT ON attachment）回滚不标 SUCCESS，自动重试补全附件
    Db::name('queue_jobs')->delete(true);
    Db::name('queue_failed_jobs')->delete(true);
    Db::name('queue_monitor')->delete(true);

    $url3 = 'https://93.184.216.34/attachment-transient-fail.txt';
    DownloaderService::setFileDownloader(function (string $url): array {
        return buildSuccessDownloadResult($url);
    });
    Db::execute("CREATE TRIGGER fail_attachment_insert BEFORE INSERT ON attachment BEGIN SELECT RAISE(ABORT, 'simulated attachment write error'); END");

    $create3 = DownloaderService::createDownloaderTask($url3);
    $id3 = intval($create3['data']['downloader_id']);
    $attErr = processNextDownloaderJob($worker, 3);
    assertDownloaderJobException($attErr !== null, '附件写入失败应向外抛异常');
    $row3AfterFirst = Db::name('downloader')->where('downloader_id', $id3)->find();
    assertDownloaderJobException(
        intval($row3AfterFirst['downloader_state']) === DownloaderModel::STATE_FAIL
        && strpos((string)$row3AfterFirst['downloader_result'], '同步附件失败') !== false,
        '附件写入失败回滚后记录不应是 STATE_SUCCESS'
    );
    assertDownloaderJobException(Db::name('attachment')->where('hash', md5($url3))->count() === 0, '第 1 次失败时 attachment 应为 0 条');

    Db::execute('DROP TRIGGER fail_attachment_insert');
    $attErr2 = processNextDownloaderJob($worker, 3);
    assertDownloaderJobException($attErr2 === null, '恢复附件写入后自动重试应成功');
    assertDownloaderJobException(
        intval(Db::name('downloader')->where('downloader_id', $id3)->value('downloader_state')) === DownloaderModel::STATE_SUCCESS
        && Db::name('attachment')->where('hash', md5($url3))->count() === 1,
        '自动重试后应变为 STATE_SUCCESS 并补全 1 条 attachment'
    );

    // 场景 4（Round 1 P2）：附件插入成功但更新 STATE_SUCCESS 失败时，已插入的附件应随事务完整回滚
    Db::name('queue_jobs')->delete(true);
    Db::name('queue_failed_jobs')->delete(true);
    Db::name('queue_monitor')->delete(true);

    $url4 = 'https://93.184.216.34/success-update-rollback-attachment.txt';
    Db::execute("CREATE TRIGGER fail_downloader_success_update BEFORE UPDATE ON downloader WHEN NEW.downloader_state = 30 BEGIN SELECT RAISE(ABORT, 'simulated success update error'); END");
    $create4 = DownloaderService::createDownloaderTask($url4);
    $id4 = intval($create4['data']['downloader_id']);

    $updErr = processNextDownloaderJob($worker, 3);
    assertDownloaderJobException($updErr !== null, '更新 STATE_SUCCESS 失败应抛异常');
    assertDownloaderJobException(
        Db::name('attachment')->where('hash', md5($url4))->count() === 0,
        'STATE_SUCCESS 更新失败时，同事务内已插入的 attachment 必须回滚为 0 条'
    );
    $row4AfterRollback = Db::name('downloader')->where('downloader_id', $id4)->find();
    assertDownloaderJobException(
        intval($row4AfterRollback['downloader_state']) === DownloaderModel::STATE_FAIL
        && strpos((string)$row4AfterRollback['downloader_result'], 'simulated success update error') !== false,
        'STATE_SUCCESS 更新失败回滚后记录应进入 STATE_FAIL 并保留原因'
    );
    $mon4a = Db::name('queue_monitor')->order('id', 'desc')->find();
    assertDownloaderJobException(($mon4a['status'] ?? '') === QueueMonitorModel::STATUS_EXCEPTION, '监控应记录为 exception');

    Db::execute('DROP TRIGGER fail_downloader_success_update');
    $updErr2 = processNextDownloaderJob($worker, 3);
    assertDownloaderJobException($updErr2 === null, '解除 STATE_SUCCESS 更新阻断后重试应成功');
    assertDownloaderJobException(
        intval(Db::name('downloader')->where('downloader_id', $id4)->value('downloader_state')) === DownloaderModel::STATE_SUCCESS
        && Db::name('attachment')->where('hash', md5($url4))->count() === 1,
        '重试后应原子提交 attachment 与 STATE_SUCCESS'
    );

    // 场景 5：同步入口（Panel / Log / DownloaderImplementScript）异常不中断响应或计划任务批次
    DownloaderService::setFileDownloader(function (string $url): array {
        if (strpos($url, 'typeerror') !== false) {
            throw new TypeError('simulated type error on batch');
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

    // Panel / Log 单条调用不抛异常而是返回标准失败响应
    $directSyncRes = DownloaderService::implementDownloaderTask($syncErrId);
    assertDownloaderJobException(
        ($directSyncRes['status'] ?? true) === false
        && strpos((string)$directSyncRes['msg'], 'simulated type error on batch') !== false,
        '同步入口遇到 Error/异常应返回标准失败响应而非向外抛出'
    );
    assertDownloaderJobException(
        intval(Db::name('downloader')->where('downloader_id', $syncErrId)->value('downloader_state')) === DownloaderModel::STATE_FAIL,
        '同步入口异常后记录应转为 STATE_FAIL'
    );

    // 重置第一条为 WAIT，验证 DownloaderImplementScript 批处理遇到 TypeError 不中断下一条任务
    Db::name('downloader')->where('downloader_id', $syncErrId)->update(['downloader_state' => DownloaderModel::STATE_WAIT]);
    $script = new DownloaderImplementScript();
    $scriptSummary = $script->run(0);
    assertDownloaderJobException(
        intval($scriptSummary['total'] ?? 0) === 2
        && intval($scriptSummary['success'] ?? 0) === 1
        && intval($scriptSummary['error'] ?? 0) === 1,
        'DownloaderImplementScript 遇到单条 TypeError 应继续处理后续任务并正确统计'
    );
    assertDownloaderJobException(
        intval(Db::name('downloader')->where('downloader_id', $syncErrId)->value('downloader_state')) === DownloaderModel::STATE_FAIL
        && intval(Db::name('downloader')->where('downloader_id', $syncOkId)->value('downloader_state')) === DownloaderModel::STATE_SUCCESS,
        '计划任务批处理完成后首条应为 STATE_FAIL、次条应完成为 STATE_SUCCESS'
    );

    // 场景 6：业务下载返回失败（如 HTTP Error: 404），记录置为 STATE_FAIL 且队列消息正常删除
    Db::name('queue_jobs')->delete(true);
    Db::name('queue_failed_jobs')->delete(true);
    Db::name('queue_monitor')->delete(true);

    $url6 = 'https://93.184.216.34/business-404.txt';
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
    $create6 = DownloaderService::createDownloaderTask($url6);
    $id6 = intval($create6['data']['downloader_id']);
    $bizErr = processNextDownloaderJob($worker, 3);
    assertDownloaderJobException($bizErr === null, '业务 404 返回失败不应抛异常阻塞队列');
    $row6 = Db::name('downloader')->where('downloader_id', $id6)->find();
    assertDownloaderJobException(
        intval($row6['downloader_state']) === DownloaderModel::STATE_FAIL
        && (string)$row6['downloader_result'] === 'HTTP Error: 404',
        '业务 404 应将记录置为 STATE_FAIL 并记录原因'
    );
    assertDownloaderJobException(
        Db::name('queue_jobs')->where('queue', 'downloader')->count() === 0
        && Db::name('queue_failed_jobs')->count() === 0,
        '业务 404 消息应正常删除且不进失败任务表'
    );

    echo "downloader_job_exception_and_attachment_test passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    exit(1);
} finally {
    DownloaderService::setFileDownloader(null);
    restore_error_handler();
}
