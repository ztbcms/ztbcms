<?php

namespace tests\downloader_enqueue_failure_recovery_test;

use ErrorException;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;
use app\common\libs\queue\connector\MonitorDatabase;
use app\common\model\upload\AttachmentModel;
use app\downloader\job\ImplementDownloaderTaskJob;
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

    public static function __make(ThinkDb $db, $config)
    {
        $connection = $db->connect($config['connection'] ?? null);

        return new static($connection, $config['table'], $config['queue'], $config['retry_after'] ?? 60);
    }

    public function push($job, $data = '', $queue = null)
    {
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
    });

    $worker = new Worker($app->make('queue'), $app->event, $app->make(Handle::class), $app->cache);

    // 场景 1：首次创建时入队抛错，回滚为 STATE_FAIL；队列恢复后再次提交同一 URL 能成功投递并完成下载
    $url1 = 'https://93.184.216.34/first-create-recover.txt';
    ControllableDatabaseConnector::$mode = 'throw';
    ControllableDatabaseConnector::$exceptionMessage = 'redis connection refused';
    $res1Fail = DownloaderService::createDownloaderTask($url1);
    assertEnqueueRecovery(($res1Fail['status'] ?? true) === false, '首次创建入队抛错时应返回 status=false');
    $id1 = intval($res1Fail['data']['downloader_id'] ?? 0);
    assertEnqueueRecovery($id1 > 0, '首次创建入队抛错后应返回已插入的 downloader_id');
    $row1Fail = Db::name('downloader')->where('downloader_id', $id1)->find();
    assertEnqueueRecovery(
        intval($row1Fail['downloader_state']) === DownloaderModel::STATE_FAIL,
        '首次创建入队抛错后记录状态应回滚为 STATE_FAIL，实际: ' . $row1Fail['downloader_state']
    );
    assertEnqueueRecovery(
        strpos((string)$row1Fail['downloader_result'], 'redis connection refused') !== false,
        '首次创建入队抛错后应记录入队失败原因'
    );
    assertEnqueueRecovery(Db::name('queue_jobs')->count() === 0, '首次创建入队抛错时队列不应有消息');

    ControllableDatabaseConnector::$mode = 'normal';
    $res1Ok = DownloaderService::createDownloaderTask($url1);
    assertEnqueueRecovery(($res1Ok['status'] ?? false) === true, '队列恢复后再次提交同一 URL 应创建成功');
    assertEnqueueRecovery(
        intval($res1Ok['data']['downloader_id'] ?? 0) === $id1,
        '再次提交同一 URL 应复用原记录 ID'
    );
    assertEnqueueRecovery(Db::name('queue_jobs')->where('queue', 'downloader')->count() === 1, '队列应有 1 条待消费消息');
    consumeNextDownloaderJob($worker);
    $row1Done = Db::name('downloader')->where('downloader_id', $id1)->find();
    assertEnqueueRecovery(
        intval($row1Done['downloader_state']) === DownloaderModel::STATE_SUCCESS,
        '消费队列后场景 1 应完成下载并进入 STATE_SUCCESS'
    );
    assertEnqueueRecovery(
        Db::name('attachment')->where('hash', md5($url1))->count() === 1,
        '场景 1 完成后应同步写入 attachment'
    );

    // 场景 2：已有 STATE_FAIL 记录经 createDownloaderTask() 重试时入队抛错，回滚为 STATE_FAIL 与旧时间字段，恢复后再次提交完成下载
    $url2 = 'https://93.184.216.34/resubmit-fail-recover.txt';
    $id2 = Db::name('downloader')->insertGetId([
        'downloader_url' => $url2,
        'downloader_url_hash' => md5($url2),
        'downloader_state' => DownloaderModel::STATE_FAIL,
        'downloader_result' => 'previous error',
        'process_start_time' => 1700000100,
        'process_end_time' => 1700000120,
        'create_time' => 1700000000,
        'update_time' => 1700000120,
    ]);
    ControllableDatabaseConnector::$mode = 'throw';
    ControllableDatabaseConnector::$exceptionMessage = 'queue timeout';
    $res2Fail = DownloaderService::createDownloaderTask($url2);
    assertEnqueueRecovery(($res2Fail['status'] ?? true) === false, '失败记录再次提交入队抛错应返回 status=false');
    $row2Fail = Db::name('downloader')->where('downloader_id', $id2)->find();
    assertEnqueueRecovery(
        intval($row2Fail['downloader_state']) === DownloaderModel::STATE_FAIL,
        '失败记录再次提交入队抛错后状态应恢复为 STATE_FAIL'
    );
    assertEnqueueRecovery(
        intval($row2Fail['process_start_time']) === 1700000100 && intval($row2Fail['process_end_time']) === 1700000120,
        '失败记录再次提交入队抛错后应恢复原起止时间戳'
    );
    assertEnqueueRecovery(Db::name('queue_jobs')->count() === 0, '场景 2 入队失败时队列不应有消息');

    ControllableDatabaseConnector::$mode = 'normal';
    $res2Ok = DownloaderService::createDownloaderTask($url2);
    assertEnqueueRecovery(($res2Ok['status'] ?? false) === true, '队列恢复后再次提交失败记录应成功');
    consumeNextDownloaderJob($worker);
    $row2Done = Db::name('downloader')->where('downloader_id', $id2)->find();
    assertEnqueueRecovery(
        intval($row2Done['downloader_state']) === DownloaderModel::STATE_SUCCESS,
        '消费队列后场景 2 应进入 STATE_SUCCESS'
    );

    // 场景 3：已有 STATE_FAIL 记录经 retryDownloaderTask() 重试时入队抛错，回滚全部重试计数与状态，恢复后重启并完成下载
    $url3 = 'https://93.184.216.34/retry-api-recover.txt';
    $id3 = Db::name('downloader')->insertGetId([
        'downloader_url' => $url3,
        'downloader_url_hash' => md5($url3),
        'downloader_state' => DownloaderModel::STATE_FAIL,
        'downloader_result' => 'network reset',
        'downloader_duration' => 12,
        'process_start_time' => 1700000200,
        'process_end_time' => 1700000212,
        'downloader_implement_num' => 1,
        'downloader_next_implement_time' => 1700000300,
        'create_time' => 1700000000,
        'update_time' => 1700000212,
    ]);
    ControllableDatabaseConnector::$mode = 'throw';
    ControllableDatabaseConnector::$exceptionMessage = str_repeat('E', 320); // 同时验证超长错误截断至 255 字符内
    $res3Fail = DownloaderService::retryDownloaderTask($id3);
    assertEnqueueRecovery(($res3Fail['status'] ?? true) === false, 'retryDownloaderTask 入队抛错应返回 status=false');
    $row3Fail = Db::name('downloader')->where('downloader_id', $id3)->find();
    assertEnqueueRecovery(
        intval($row3Fail['downloader_state']) === DownloaderModel::STATE_FAIL,
        'retryDownloaderTask 入队抛错后状态应恢复为 STATE_FAIL'
    );
    assertEnqueueRecovery(
        intval($row3Fail['downloader_implement_num']) === 1,
        'retryDownloaderTask 入队抛错后不应消耗 downloader_implement_num'
    );
    assertEnqueueRecovery(
        intval($row3Fail['downloader_next_implement_time']) === 1700000300
        && intval($row3Fail['downloader_duration']) === 12
        && intval($row3Fail['process_start_time']) === 1700000200
        && intval($row3Fail['process_end_time']) === 1700000212,
        'retryDownloaderTask 入队抛错后应完整回滚原字段快照'
    );
    assertEnqueueRecovery(
        mb_strlen((string)$row3Fail['downloader_result'], 'UTF-8') <= 255,
        '入队失败原因写入 downloader_result 应安全截断在 255 字符以内'
    );

    ControllableDatabaseConnector::$mode = 'normal';
    $res3Ok = DownloaderService::retryDownloaderTask($id3);
    assertEnqueueRecovery(($res3Ok['status'] ?? false) === true, '队列恢复后 retryDownloaderTask 应成功');
    $row3Wait = Db::name('downloader')->where('downloader_id', $id3)->find();
    assertEnqueueRecovery(
        intval($row3Wait['downloader_implement_num']) === 2 && intval($row3Wait['downloader_state']) === DownloaderModel::STATE_WAIT,
        '队列恢复重试后 downloader_implement_num 应只递增 1 次并处于 STATE_WAIT'
    );
    consumeNextDownloaderJob($worker);
    $row3Done = Db::name('downloader')->where('downloader_id', $id3)->find();
    assertEnqueueRecovery(
        intval($row3Done['downloader_state']) === DownloaderModel::STATE_SUCCESS,
        '消费队列后场景 3 应进入 STATE_SUCCESS'
    );

    // 场景 4：Queue::push() 返回 null / false 时同样视为失败并回滚；sync 驱动返回 0 时不误判为失败
    $url4 = 'https://93.184.216.34/null-false-push.txt';
    ControllableDatabaseConnector::$mode = 'null';
    $res4Null = DownloaderService::createDownloaderTask($url4);
    assertEnqueueRecovery(($res4Null['status'] ?? true) === false, 'push 返回 null 时应回滚并返回失败');
    $id4 = intval($res4Null['data']['downloader_id'] ?? 0);
    assertEnqueueRecovery(
        intval(Db::name('downloader')->where('downloader_id', $id4)->value('downloader_state')) === DownloaderModel::STATE_FAIL,
        'push 返回 null 后记录应回滚为 STATE_FAIL'
    );

    ControllableDatabaseConnector::$mode = 'false';
    $res4False = DownloaderService::retryDownloaderTask($id4);
    assertEnqueueRecovery(($res4False['status'] ?? true) === false, 'push 返回 false 时应回滚并返回失败');
    assertEnqueueRecovery(
        intval(Db::name('downloader')->where('downloader_id', $id4)->value('downloader_state')) === DownloaderModel::STATE_FAIL,
        'push 返回 false 后记录应回滚为 STATE_FAIL'
    );

    // sync 驱动返回 0，验证不误判为入队失败且直接执行成功
    ControllableDatabaseConnector::$mode = 'normal';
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
    $res4Sync = DownloaderService::createDownloaderTask($url4);
    assertEnqueueRecovery(($res4Sync['status'] ?? false) === true, 'sync 驱动返回 0 不应误判为入队失败');
    $row4Done = Db::name('downloader')->where('downloader_id', $id4)->find();
    assertEnqueueRecovery(
        intval($row4Done['downloader_state']) === DownloaderModel::STATE_SUCCESS,
        'sync 驱动下任务应执行完成且不被误回滚为 STATE_FAIL'
    );

    echo "downloader_enqueue_failure_recovery_test passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    exit(1);
} finally {
    DownloaderService::setFileDownloader(null);
    restore_error_handler();
}
