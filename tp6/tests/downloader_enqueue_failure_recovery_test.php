<?php

namespace tests\downloader_enqueue_failure_recovery_test;

use Closure;
use ErrorException;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;
use app\common\libs\queue\connector\MonitorDatabase;
use app\common\model\upload\AttachmentModel;
use app\downloader\model\DownloaderModel;
use app\downloader\service\DownloaderService;
use think\App;
use think\Db as ThinkDb;
use think\exception\Handle;
use think\facade\Config;
use think\facade\Db;
use think\facade\Queue;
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
function assertEnqueueRecovery(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

class ControllableDatabaseConnector extends MonitorDatabase
{
    /** @var string normal|throw|null|false */
    public static string $mode = 'normal';

    /** @var string */
    public static string $exceptionMessage = 'simulated queue push error';

    /** @var Closure|null */
    public static ?Closure $onPush = null;

    public static function __make(ThinkDb $db, $config)
    {
        $connection = $db->connect($config['connection'] ?? null);

        return new static($connection, $config['table'], $config['queue'], $config['retry_after'] ?? 60);
    }

    public function push($job, $data = '', $queue = null)
    {
        if (self::$onPush !== null) {
            $callback = self::$onPush;
            self::$onPush = null;
            return $callback($job, $data, $queue, fn () => parent::push($job, $data, $queue));
        }
        if (self::$mode === 'throw') {
            throw new RuntimeException(self::$exceptionMessage);
        }
        if (self::$mode === 'null') {
            return null;
        }
        if (self::$mode === 'false') {
            return false;
        }

        return parent::push($job, $data, $queue);
    }
}

/**
 * 模拟完成下载队列消费
 *
 * @param Worker $worker 队列 worker
 * @return void
 */
function consumeNextDownloaderJob(Worker $worker): void
{
    $job = Queue::connection('database')->pop('downloader');
    assertEnqueueRecovery($job !== null, '队列中应存在待消费的 downloader 任务');
    $worker->process('database', $job, 3, 0);
}

/**
 * 构建成功下载桩返回
 *
 * @param string $url 下载URL
 * @param string $fileName 文件名
 * @return array
 */
function mockSuccessDownloadResult(string $url, string $fileName = ''): array
{
    $name = $fileName !== '' ? $fileName : (md5($url) . '.txt');
    $hash = md5($url);

    return createReturn(true, [
        'module' => AttachmentModel::MODULE_FILE,
        'file_name' => $name,
        'file_path' => '/downloader/mock/' . $name,
        'file_url' => 'https://93.184.216.34/downloader/mock/' . $name,
        'file_thumb' => 'https://93.184.216.34/statics/admin/upload/file.png',
        'file_size' => 128,
        'file_ext' => 'txt',
        'file_hash' => $hash,
    ], 'ok');
}

try {
    Config::set([
        'default' => 'downloader_enqueue_recovery_test',
        'auto_timestamp' => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections' => [
            'downloader_enqueue_recovery_test' => [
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
            'sync' => [
                'type' => 'sync',
            ],
            'database' => [
                'type' => ControllableDatabaseConnector::class,
                'queue' => 'default',
                'table' => 'queue_jobs',
                'connection' => 'downloader_enqueue_recovery_test',
                'retry_after' => 180,
            ],
        ],
        'monitor' => [
            'enable' => false,
        ],
    ], 'queue');
    $app->delete('queue');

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

    DownloaderService::setFileDownloader(function (string $url, string $fileName): array {
        return mockSuccessDownloadResult($url, $fileName);
    });

    $worker = new Worker($app->make('queue'), $app->event, $app->make(Handle::class), $app->cache);

    // 1. 参数化覆盖：3 个入口 x 3 种失败信号（throw / null / false）
    $entries = ['create_new', 'resubmit_fail', 'retry_api'];
    $failureModes = ['throw', 'null', 'false'];

    foreach ($entries as $entry) {
        foreach ($failureModes as $modeIndex => $failureMode) {
            Db::name('queue_jobs')->delete(true);
            $url = "https://93.184.216.34/{$entry}_{$failureMode}_{$modeIndex}.txt";
            $downloaderId = 0;

            if ($entry !== 'create_new') {
                $downloaderId = intval(Db::name('downloader')->insertGetId([
                    'downloader_url' => $url,
                    'downloader_url_hash' => md5($url),
                    'downloader_state' => DownloaderModel::STATE_FAIL,
                    'downloader_result' => 'prior failure',
                    'downloader_duration' => 12,
                    'process_start_time' => 1700000200,
                    'process_end_time' => 1700000212,
                    'downloader_implement_num' => 1,
                    'downloader_next_implement_time' => 1700000300,
                    'create_time' => 1700000000,
                    'update_time' => 1700000212,
                ]));
            }

            ControllableDatabaseConnector::$mode = $failureMode;
            ControllableDatabaseConnector::$exceptionMessage = str_repeat('E', 320);

            $failRes = $entry === 'retry_api'
                ? DownloaderService::retryDownloaderTask($downloaderId)
                : DownloaderService::createDownloaderTask($url);

            assertEnqueueRecovery(
                ($failRes['status'] ?? true) === false,
                "[{$entry}/{$failureMode}] 入队失败应返回 status=false"
            );
            if ($entry === 'create_new') {
                $downloaderId = intval($failRes['data']['downloader_id'] ?? 0);
                assertEnqueueRecovery($downloaderId > 0, "[{$entry}/{$failureMode}] 首次创建失败应返回 downloader_id");
            }

            $failRow = Db::name('downloader')->where('downloader_id', $downloaderId)->find();
            assertEnqueueRecovery(
                intval($failRow['downloader_state']) === DownloaderModel::STATE_FAIL,
                "[{$entry}/{$failureMode}] 入队失败后应回滚为 STATE_FAIL"
            );
            assertEnqueueRecovery(
                mb_strlen((string)$failRow['downloader_result'], 'UTF-8') <= 255
                && strpos((string)$failRow['downloader_result'], '任务入队失败：') === 0,
                "[{$entry}/{$failureMode}] 应记录且安全截断入队失败原因"
            );
            if ($entry !== 'create_new') {
                assertEnqueueRecovery(
                    intval($failRow['process_start_time']) === 1700000200
                    && intval($failRow['process_end_time']) === 1700000212,
                    "[{$entry}/{$failureMode}] 应回滚原起止时间戳"
                );
            }
            if ($entry === 'retry_api') {
                assertEnqueueRecovery(
                    intval($failRow['downloader_implement_num']) === 1
                    && intval($failRow['downloader_next_implement_time']) === 1700000300
                    && intval($failRow['downloader_duration']) === 12,
                    "[{$entry}/{$failureMode}] 应完整回滚重试次数与统计字段"
                );
            }
            assertEnqueueRecovery(
                Db::name('queue_jobs')->count() === 0,
                "[{$entry}/{$failureMode}] 入队失败时队列不应有残留消息"
            );

            // 队列恢复后再次提交/重启
            ControllableDatabaseConnector::$mode = 'normal';
            $recoverRes = $entry === 'retry_api'
                ? DownloaderService::retryDownloaderTask($downloaderId)
                : DownloaderService::createDownloaderTask($url);

            assertEnqueueRecovery(
                ($recoverRes['status'] ?? false) === true,
                "[{$entry}/{$failureMode}] 恢复后再次提交/重启应成功"
            );
            $waitRow = Db::name('downloader')->where('downloader_id', $downloaderId)->find();
            assertEnqueueRecovery(
                intval($waitRow['downloader_state']) === DownloaderModel::STATE_WAIT
                && (string)$waitRow['downloader_result'] === '',
                "[{$entry}/{$failureMode}] 入队成功后应处于 STATE_WAIT 且清理临时入队令牌"
            );
            if ($entry === 'retry_api') {
                assertEnqueueRecovery(
                    intval($waitRow['downloader_implement_num']) === 2,
                    "[{$entry}/{$failureMode}] 恢复后 retryDownloaderTask 仅应递增 1 次重试次数"
                );
            }
            assertEnqueueRecovery(
                Db::name('queue_jobs')->where('queue', 'downloader')->count() === 1,
                "[{$entry}/{$failureMode}] 恢复后队列应恰好有 1 条消息"
            );

            consumeNextDownloaderJob($worker);
            $doneRow = Db::name('downloader')->where('downloader_id', $downloaderId)->find();
            assertEnqueueRecovery(
                intval($doneRow['downloader_state']) === DownloaderModel::STATE_SUCCESS,
                "[{$entry}/{$failureMode}] 消费后应完成下载并进入 STATE_SUCCESS"
            );
            assertEnqueueRecovery(
                Db::name('attachment')->where('hash', md5($url))->count() === 1,
                "[{$entry}/{$failureMode}] 消费后应写入 attachment"
            );
        }
    }

    // 2. 并发交错回归：旧投递尚未返回时被执行器消费失败，随后新一轮重试成功入队，最后旧投递抛错触发回滚
    Db::name('queue_jobs')->delete(true);
    $raceUrl = 'https://93.184.216.34/race-interleaving.txt';
    $raceId = intval(Db::name('downloader')->insertGetId([
        'downloader_url' => $raceUrl,
        'downloader_url_hash' => md5($raceUrl),
        'downloader_state' => DownloaderModel::STATE_FAIL,
        'downloader_result' => 'initial fail',
        'downloader_implement_num' => 0,
        'create_time' => time(),
        'update_time' => time(),
    ]));

    $interleavingExecuted = false;
    ControllableDatabaseConnector::$mode = 'normal';
    ControllableDatabaseConnector::$onPush = function () use ($raceId, &$interleavingExecuted) {
        $interleavingExecuted = true;
        // 模拟外部任务执行者领取旧 WAIT 记录并下载失败（使 implement_num=1, state=FAIL）
        DownloaderService::setFileDownloader(function (): array {
            return createReturn(false, [], 'external download failed');
        });
        $execRes = DownloaderService::implementDownloaderTask($raceId);
        assertEnqueueRecovery(($execRes['status'] ?? false) === true, '交错执行器应先执行并标记失败');
        Db::name('downloader')->where('downloader_id', $raceId)->update(['downloader_implement_num' => 2]);

        // 模拟恢复后正常下载处理器，并由第二轮重试成功入队（state=WAIT, implement_num=3）
        DownloaderService::setFileDownloader(function (string $url, string $fileName): array {
            return mockSuccessDownloadResult($url, $fileName);
        });
        ControllableDatabaseConnector::$mode = 'normal';
        $secondRetryRes = DownloaderService::retryDownloaderTask($raceId);
        assertEnqueueRecovery(($secondRetryRes['status'] ?? false) === true, '交错第二轮重试应入队成功');

        // 此时第一轮旧 push 才抛错返回，触发旧回滚逻辑
        throw new RuntimeException('delayed first push failure');
    };

    $firstRetryRes = DownloaderService::retryDownloaderTask($raceId);
    assertEnqueueRecovery($interleavingExecuted, '必须触发并发交错钩子');
    assertEnqueueRecovery(($firstRetryRes['status'] ?? true) === false, '第一轮延后抛错应向第一轮调用方返回失败');

    $afterRaceRow = Db::name('downloader')->where('downloader_id', $raceId)->find();
    assertEnqueueRecovery(
        intval($afterRaceRow['downloader_state']) === DownloaderModel::STATE_WAIT,
        '旧回滚不得覆盖第二轮刚写入的 STATE_WAIT，实际 state=' . $afterRaceRow['downloader_state']
    );
    assertEnqueueRecovery(
        intval($afterRaceRow['downloader_implement_num']) === 3,
        '旧回滚不得覆盖第二轮写入的 downloader_implement_num=3，实际=' . $afterRaceRow['downloader_implement_num']
    );
    assertEnqueueRecovery(
        (string)$afterRaceRow['downloader_result'] === '',
        '第二轮成功后 downloader_result 应保持为空而非被旧失败覆盖'
    );
    assertEnqueueRecovery(
        Db::name('queue_jobs')->where('queue', 'downloader')->count() === 1,
        '队列中应保留第二轮成功投递的 1 条消息'
    );

    consumeNextDownloaderJob($worker);
    $raceDoneRow = Db::name('downloader')->where('downloader_id', $raceId)->find();
    assertEnqueueRecovery(
        intval($raceDoneRow['downloader_state']) === DownloaderModel::STATE_SUCCESS,
        '消费第二轮消息后应成功完成下载至 STATE_SUCCESS'
    );
    assertEnqueueRecovery(
        Db::name('attachment')->where('hash', md5($raceUrl))->count() === 1,
        '并发交错场景完成后应写入 attachment'
    );

    // 3. 首次创建并发交错：首次 createDownloaderTask push 期间被外部执行失败并由 createDownloaderTask 二次入队成功，旧回滚不得覆盖
    Db::name('queue_jobs')->delete(true);
    $raceCreateUrl = 'https://93.184.216.34/race-create-interleaving.txt';
    $createInterleaved = false;
    ControllableDatabaseConnector::$onPush = function () use ($raceCreateUrl, &$createInterleaved) {
        $createInterleaved = true;
        $recordId = intval(Db::name('downloader')->where('downloader_url_hash', md5($raceCreateUrl))->value('downloader_id'));
        assertEnqueueRecovery($recordId > 0, '首次创建应先插入记录');

        DownloaderService::setFileDownloader(function (): array {
            return createReturn(false, [], 'external download failed on create');
        });
        DownloaderService::implementDownloaderTask($recordId);

        DownloaderService::setFileDownloader(function (string $url, string $fileName): array {
            return mockSuccessDownloadResult($url, $fileName);
        });
        ControllableDatabaseConnector::$mode = 'normal';
        $resubmitRes = DownloaderService::createDownloaderTask($raceCreateUrl);
        assertEnqueueRecovery(($resubmitRes['status'] ?? false) === true, '交错二次提交应成功入队');

        throw new RuntimeException('delayed create push failure');
    };

    $firstCreateRes = DownloaderService::createDownloaderTask($raceCreateUrl);
    assertEnqueueRecovery($createInterleaved, '必须触发首次创建并发交错钩子');
    assertEnqueueRecovery(($firstCreateRes['status'] ?? true) === false, '首次创建延后抛错应返回 false');
    $raceCreateId = intval($firstCreateRes['data']['downloader_id'] ?? 0);
    $afterCreateRaceRow = Db::name('downloader')->where('downloader_id', $raceCreateId)->find();
    assertEnqueueRecovery(
        intval($afterCreateRaceRow['downloader_state']) === DownloaderModel::STATE_WAIT
        && (string)$afterCreateRaceRow['downloader_result'] === '',
        '首次创建旧回滚不得覆盖二次提交的 STATE_WAIT'
    );
    consumeNextDownloaderJob($worker);
    assertEnqueueRecovery(
        intval(Db::name('downloader')->where('downloader_id', $raceCreateId)->value('downloader_state')) === DownloaderModel::STATE_SUCCESS,
        '首次创建交错场景消费后应进入 STATE_SUCCESS'
    );

    // 4. sync 驱动返回 0，验证不误判为入队失败且直接执行成功
    $syncUrl = 'https://93.184.216.34/sync-zero-return.txt';
    Config::set([
        'default' => 'sync',
        'connections' => [
            'sync' => ['type' => 'sync'],
            'database' => [
                'type' => ControllableDatabaseConnector::class,
                'queue' => 'default',
                'table' => 'queue_jobs',
                'connection' => 'downloader_enqueue_recovery_test',
                'retry_after' => 180,
            ],
        ],
        'monitor' => ['enable' => false],
    ], 'queue');
    $app->delete('queue');
    $resSync = DownloaderService::createDownloaderTask($syncUrl);
    assertEnqueueRecovery(($resSync['status'] ?? false) === true, 'sync 驱动返回 0 不应误判为入队失败');
    $syncId = intval($resSync['data']['downloader_id'] ?? 0);
    assertEnqueueRecovery(
        intval(Db::name('downloader')->where('downloader_id', $syncId)->value('downloader_state')) === DownloaderModel::STATE_SUCCESS,
        'sync 驱动下任务应执行完成且不被误回滚为 STATE_FAIL'
    );

    echo "downloader_enqueue_failure_recovery_test passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    exit(1);
} finally {
    ControllableDatabaseConnector::$onPush = null;
    ControllableDatabaseConnector::$mode = 'normal';
    DownloaderService::setFileDownloader(null);
    restore_error_handler();
}
