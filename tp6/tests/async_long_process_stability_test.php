<?php

namespace tests\async_long_process_stability_test;

use ErrorException;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;
use app\common\cronscript\CronScript;
use app\common\libs\helper\DbConnectionHelper;
use app\common\model\cron\CronConfigModel;
use app\common\model\cron\CronLogModel;
use app\common\model\cron\CronModel;
use app\common\model\cron\CronSchedulingLogModel;
use app\common\model\queue\QueueMonitorModel;
use app\common\service\cron\CronService;
use app\common\service\queue\QueueMonitorService;
use app\common\subscribe\queue\QueueSubscribe;
use think\App;
use think\facade\Config;
use think\facade\Db;
use think\queue\event\WorkerStopping;
use think\queue\job\Database as DatabaseJob;

require dirname(__DIR__) . '/vendor/autoload.php';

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
function assertAsyncStability(bool $condition, string $message): void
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
function removeAsyncTempDir(string $dir): void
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

class OkCronScript extends CronScript
{
    /** @var int */
    public static int $runs = 0;

    public function run($cronId)
    {
        self::$runs++;
        return self::createReturn(true, ['ok' => true], 'ok');
    }
}

class ThrowingSaveCronModel extends CronModel
{
    /** @var bool */
    public static bool $throwOnce = true;

    public function runAction(?int $now = null)
    {
        self::$throwOnce = false;
        throw new RuntimeException('simulated uncatched task explosion');
    }
}

$exitCode = 0;
$tmpRoot = sys_get_temp_dir() . '/ztbcms-async-stability-' . bin2hex(random_bytes(8));
mkdir($tmpRoot . '/runtime', 0700, true);
$app = new App(dirname(__DIR__));
$app->initialize();
$originalRuntimePath = $app->getRuntimePath();
$app->setRuntimePath($tmpRoot . '/runtime/');
Config::set(['close' => true], 'log');
Db::setLog(new NullLogger());

try {
    // 1. 验证 config/cron.php stale_processing_timeout 配置解析（含布尔拦截与下限约束）
    $cronCfgFile = dirname(__DIR__) . '/config/cron.php';
    foreach ([
        ['val' => '120', 'expected' => 120],
        ['val' => '10', 'expected' => 60],
        ['val' => true, 'expected' => 3600],
        ['val' => 'true', 'expected' => 3600],
        ['val' => 'bad', 'expected' => 3600],
    ] as $case) {
        $app->env->set('cron.stale_processing_timeout', $case['val']);
        $cfg = require $cronCfgFile;
        assertAsyncStability(
            ($cfg['stale_processing_timeout'] ?? null) === $case['expected'],
            sprintf('stale_processing_timeout=%s 预期=%d，实际=%s', var_export($case['val'], true), $case['expected'], var_export($cfg['stale_processing_timeout'] ?? null, true))
        );
    }
    $app->env->set('cron.stale_processing_timeout', 3600);

    // 2. 验证 DbConnectionHelper::isBreakException() 异常链识别与普通异常排除
    assertAsyncStability(
        DbConnectionHelper::isBreakException(new RuntimeException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away')),
        '应识别 2006 server has gone away'
    );
    assertAsyncStability(
        DbConnectionHelper::isBreakException(new RuntimeException('outer', 0, new RuntimeException('Lost connection to MySQL server'))),
        '应沿异常链识别内层断线异常'
    );
    assertAsyncStability(
        !DbConnectionHelper::isBreakException(new RuntimeException('Duplicate entry for key PRIMARY')),
        '普通业务/SQL 约束异常不得误判为断线'
    );
    assertAsyncStability(
        !DbConnectionHelper::isBreakException(new RuntimeException('Error while sending email')),
        '邮件发送错误文案不得误判为数据库断线'
    );
    assertAsyncStability(
        !DbConnectionHelper::isBreakException(new RuntimeException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'Lost connection' for key 'PRIMARY'")),
        '主键冲突消息中包含 Lost connection 文本时不得误判为数据库断线'
    );
    $pdoDupEx = new \PDOException("SQLSTATE[23000]: server has gone away");
    $pdoDupEx->errorInfo = ['23000', 1062, "Duplicate entry 'server has gone away'"];
    assertAsyncStability(
        !DbConnectionHelper::isBreakException($pdoDupEx),
        'PDOException SQLSTATE=23000/1062 不得误判为断线'
    );

    // 2.1 验证 rollbackDanglingTransactions 在 inTransaction()/rollBack() 抛异常时仍清零 transTimes 并关闭连接
    $brokenPdoConn = new class {
        public int $transTimes = 3;
        public bool $closed = false;

        public function getPdo(): object
        {
            throw new RuntimeException('broken pdo handle');
        }

        public function close(): void
        {
            $this->closed = true;
        }
    };
    DbConnectionHelper::rollbackDanglingTransactions($brokenPdoConn);
    assertAsyncStability($brokenPdoConn->transTimes === 0 && $brokenPdoConn->closed === true, '获取 PDO 异常时仍应清零 transTimes 并关闭损坏连接');

    // 3. 验证 executeWithReconnect() 断线后重连并重试一次
    $fakeConn = new class {
        public int $connectCount = 0;
        public int $closeCount = 0;
        public int $transTimes = 2;

        public function getPdo() { return null; }
        public function close(): void { $this->closeCount++; }
        public function connect(): void { $this->connectCount++; }
    };
    $attempts = 0;
    $reconnectedResult = DbConnectionHelper::executeWithReconnect($fakeConn, function () use (&$attempts) {
        $attempts++;
        if ($attempts === 1) {
            throw new RuntimeException('SQLSTATE[HY000]: 2006 MySQL server has gone away');
        }
        return 'saved-after-reconnect';
    });
    assertAsyncStability($reconnectedResult === 'saved-after-reconnect', '断线后应重连重试成功');
    assertAsyncStability($attempts === 2 && $fakeConn->closeCount === 1 && $fakeConn->connectCount === 1 && $fakeConn->transTimes === 0, '重连应清零 transTimes 并关闭重开连接');

    // 4. 初始化 SQLite 文件数据库（便于验证回滚与连接状态持久化）
    $sqliteFile = $tmpRoot . '/async_test.sqlite';
    Config::set([
        'default' => 'async_stability_test',
        'auto_timestamp' => false,
        'connections' => [
            'async_stability_test' => [
                'type' => 'sqlite',
                'database' => $sqliteFile,
                'prefix' => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Db::execute('CREATE TABLE cron_config (
        `key` VARCHAR(64) PRIMARY KEY,
        `value` VARCHAR(255) NOT NULL DEFAULT ""
    )');
    Db::execute('CREATE TABLE cron (
        cron_id INTEGER PRIMARY KEY AUTOINCREMENT,
        type INTEGER NOT NULL DEFAULT 0,
        subject VARCHAR(100) NOT NULL DEFAULT "",
        loop_type VARCHAR(20) NOT NULL DEFAULT "day",
        loop_daytime VARCHAR(50) NOT NULL DEFAULT "0-0-0",
        cron_file VARCHAR(255) NOT NULL DEFAULT "",
        isopen INTEGER NOT NULL DEFAULT 1,
        created_time INTEGER NOT NULL DEFAULT 0,
        modified_time INTEGER NOT NULL DEFAULT 0,
        next_time INTEGER NOT NULL DEFAULT 0,
        data TEXT
    )');
    Db::execute('CREATE TABLE cron_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        cron_id INTEGER NOT NULL,
        start_time INTEGER NOT NULL,
        end_time INTEGER NOT NULL,
        result INTEGER NOT NULL,
        use_time INTEGER NOT NULL,
        result_msg TEXT
    )');
    Db::execute('CREATE TABLE cron_scheduling_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        start_time INTEGER NOT NULL,
        end_time INTEGER NOT NULL,
        use_time INTEGER NOT NULL,
        error_count INTEGER NOT NULL,
        cron_count INTEGER NOT NULL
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
    Db::execute('CREATE TABLE biz_dirty_check (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        note VARCHAR(64) NOT NULL
    )');

    // 5. 验证 CronModel::runAction() 首次保存触发模拟断线后自动重连并保留原始成功结果（通过一次性 SQLite 触发器注入断线错误文案）
    $cronItem = CronModel::create([
        'subject' => 'ok-task',
        'loop_type' => 'hour',
        'loop_daytime' => '0-0-0',
        'cron_file' => OkCronScript::class,
        'isopen' => CronModel::OPEN_STATUS_ON,
        'next_time' => 1,
    ]);
    Db::execute('CREATE TABLE break_once_flag (fired INTEGER NOT NULL DEFAULT 0)');
    Db::execute('INSERT INTO break_once_flag (fired) VALUES (0)');
    // 使用独立脚本或模型触发：SQLite TRIGGER 中无法改写他表后 RAISE，因此通过监听 SQL 执行事件在首次 UPDATE cron_log 时抛断线异常
    $saveFailOnce = true;
    Db::listen(function (string $sql) use (&$saveFailOnce): void {
        if ($saveFailOnce && stripos($sql, 'UPDATE') === 0 && stripos($sql, 'cron_log') !== false) {
            $saveFailOnce = false;
            throw new RuntimeException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
        }
    });
    $actionRes = $cronItem->runAction(1700000000);
    assertAsyncStability(($actionRes['status'] ?? false) === true, 'runAction 遇单次断线应重连重试并保留原始成功结果: ' . ($actionRes['msg'] ?? ''));
    $savedLog = Db::table('cron_log')->where('id', (int) $actionRes['data']->id)->find();
    assertAsyncStability((int) ($savedLog['result'] ?? 0) === CronLogModel::RESULT_SUCCESS, '断线重连后日志终态应为 RESULT_SUCCESS');
    assertAsyncStability($saveFailOnce === false, '必须真实触发过一次模拟断线保存异常');

    // 5.1 验证外部已有事务时，即使异常导致事务失效，CronModel::runAction() 也直接传播断线异常而不重连或兜底重试
    Db::startTrans();
    $extFailCount = 0;
    Db::listen(function (string $sql) use (&$extFailCount): void {
        if ($extFailCount === 0 && stripos($sql, 'UPDATE') === 0 && stripos($sql, 'cron_log') !== false) {
            $extFailCount++;
            throw new RuntimeException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
        }
        if ($extFailCount > 0 && stripos($sql, 'UPDATE') === 0 && stripos($sql, 'cron_log') !== false) {
            $extFailCount++;
        }
    });
    $extTxThrew = false;
    try {
        $cronItem->runAction(1700000010);
    } catch (Throwable $extEx) {
        $extTxThrew = DbConnectionHelper::isBreakException($extEx);
    }
    $extPdo = Db::connect('async_stability_test')->getPdo();
    $extStillInTx = ($extPdo instanceof \PDO) && $extPdo->inTransaction();
    assertAsyncStability($extTxThrew === true, '外部已有事务遇断线异常时必须直接向上传播断线异常');
    assertAsyncStability($extFailCount === 1, '外部已有事务遇断线异常时不得重连或兜底二次写入，实际 UPDATE 次数: ' . $extFailCount);
    assertAsyncStability($extStillInTx === true, '外部已有事务下 CronModel::runAction() 不得重连或销毁外部事务');
    assertAsyncStability(empty(CronModel::getActiveProcessingLogIds()), '外部事务断线向上传播前必须清理 activeProcessingLogs');
    Db::rollback();

    // 5.2 验证外部事务在异常瞬间已失效时，依然直接传播断线异常而不重连或二次写入
    Db::startTrans();
    $lostTxUpdateCount = 0;
    Db::listen(function (string $sql) use (&$lostTxUpdateCount): void {
        if (stripos($sql, 'UPDATE') === 0 && stripos($sql, 'cron_log') !== false) {
            $lostTxUpdateCount++;
            if ($lostTxUpdateCount === 1) {
                $pdo = Db::connect('async_stability_test')->getPdo();
                if ($pdo instanceof \PDO && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw new RuntimeException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
            }
        }
    });
    $lostTxPropagated = false;
    try {
        $cronItem->runAction(1700000020);
    } catch (Throwable $lostEx) {
        $lostTxPropagated = DbConnectionHelper::isBreakException($lostEx);
    }
    assertAsyncStability($lostTxPropagated === true, '外部事务失效遇断线异常时必须直接向上传播');
    assertAsyncStability($lostTxUpdateCount === 1, '外部事务失效遇断线异常时不得重连或二次 UPDATE，实际: ' . $lostTxUpdateCount);
    assertAsyncStability(empty(CronModel::getActiveProcessingLogIds()), '外部事务失效断线传播后 activeProcessingLogs 应为空');
    DbConnectionHelper::rollbackDanglingTransactions(Db::connect('async_stability_test'));

    // 6. 验证 CronService::recoverStaleProcessingLogs() 回收滞留 RESULT_PROCESSING 且毫秒 use_time 准确（不被 timestamp 转换破坏）
    $nowTs = 1700010000;
    $staleId = (int) Db::table('cron_log')->insertGetId([
        'cron_id' => (int) $cronItem->cron_id,
        'start_time' => $nowTs - 7200, // 超过默认 3600 秒
        'end_time' => 0,
        'result' => CronLogModel::RESULT_PROCESSING,
        'use_time' => 0,
        'result_msg' => '',
    ]);
    $recentProcessingId = (int) Db::table('cron_log')->insertGetId([
        'cron_id' => (int) $cronItem->cron_id,
        'start_time' => $nowTs - 120, // 未超时
        'end_time' => 0,
        'result' => CronLogModel::RESULT_PROCESSING,
        'use_time' => 0,
        'result_msg' => '',
    ]);
    $recovered = CronService::recoverStaleProcessingLogs($nowTs, 3600);
    assertAsyncStability($recovered === 1, '应仅回收 1 条超时滞留日志，实际: ' . $recovered);
    $staleRow = Db::table('cron_log')->where('id', $staleId)->find();
    assertAsyncStability((int) $staleRow['result'] === CronLogModel::RESULT_FAIL, '滞留日志应收敛为 RESULT_FAIL');
    assertAsyncStability((int) $staleRow['use_time'] === 7200000, '滞留日志 use_time 应为精确毫秒 7200000，实际: ' . $staleRow['use_time']);
    assertAsyncStability((int) Db::table('cron_log')->where('id', $recentProcessingId)->value('result') === CronLogModel::RESULT_PROCESSING, '未超时执行中日志不应被回收');

    // 7. 验证 CronService::runScheduler() 自动触发滞留回收且单任务异常不中断整轮调度
    Db::name('cron_config')->insert(['key' => CronConfigModel::KEY_ENABLE_CRON, 'value' => (string) CronConfigModel::ENABLE_YES]);
    $badCron = CronModel::create([
        'subject' => 'bad-task',
        'loop_type' => 'hour',
        'loop_daytime' => '0-0-0',
        'cron_file' => 'app\\common\\cronscript\\NotExistingScriptClass',
        'isopen' => CronModel::OPEN_STATUS_ON,
        'next_time' => $nowTs - 100,
    ]);
    $goodCron = CronModel::create([
        'subject' => 'good-task',
        'loop_type' => 'hour',
        'loop_daytime' => '0-0-0',
        'cron_file' => OkCronScript::class,
        'isopen' => CronModel::OPEN_STATUS_ON,
        'next_time' => $nowTs - 50,
    ]);
    Db::name('cron')->where('cron_id', (int) $cronItem->cron_id)->update(['isopen' => CronModel::OPEN_STATUS_OFF]);
    $autoStaleId = (int) Db::table('cron_log')->insertGetId([
        'cron_id' => (int) $goodCron->cron_id,
        'start_time' => $nowTs - 5000,
        'end_time' => 0,
        'result' => CronLogModel::RESULT_PROCESSING,
        'use_time' => 0,
        'result_msg' => '',
    ]);
    OkCronScript::$runs = 0;
    Config::set(['stale_processing_timeout' => 3600], 'cron');
    // 通过 on_progress 抛异常模拟单任务链路中异常，并确认后续任务与汇总日志仍完整执行
    $progressCalls = 0;
    $schedRes = CronService::runScheduler([
        'now' => $nowTs,
        'on_progress' => function (string $msg) use (&$progressCalls): void {
            $progressCalls++;
            if ($progressCalls === 1) {
                throw new RuntimeException('simulated progress callback boom');
            }
        },
    ]);
    assertAsyncStability(($schedRes['status'] ?? false) === true, '单任务失败或进度回调异常不应中断调度器返回');
    assertAsyncStability(OkCronScript::$runs === 1, '第 1 个任务失败后第 2 个任务必须照常执行');
    assertAsyncStability((int) ($schedRes['data']['total_amount'] ?? 0) === 2 && (int) ($schedRes['data']['error_amount'] ?? 0) === 1, '调度统计应为 total=2 error=1，实际: ' . json_encode($schedRes['data'] ?? null));
    assertAsyncStability((int) Db::table('cron_log')->where('id', $autoStaleId)->value('result') === CronLogModel::RESULT_FAIL, 'runScheduler 启动时应自动回收超时滞留日志');
    assertAsyncStability((int) CronSchedulingLogModel::count() === 1, '应成功记录 1 条调度日志');

    // 8. 验证 QueueSubscribe::onWorkerStopping() / QueueMonitorService::markInterrupted() 回滚悬空事务并持久化 status=timeout
    $monitorId = (int) Db::name('queue_monitor')->insertGetId([
        'monitor_uuid' => 'uuid-timeout-test',
        'queue_job_id' => 1,
        'connection' => 'database',
        'queue' => 'default',
        'job_name' => 'app\\job\\HangingJob',
        'attempt' => 1,
        'status' => QueueMonitorModel::STATUS_RUNNING,
        'started_at' => QueueMonitorService::nowMs() - 500,
        'create_time' => time(),
    ]);
    $fakeJob = (new \ReflectionClass(DatabaseJob::class))->newInstanceWithoutConstructor();
    $subscribe = new QueueSubscribe();
    $currentProp = new \ReflectionProperty(QueueSubscribe::class, 'current');
    $currentProp->setAccessible(true);
    $currentProp->setValue($subscribe, [
        'id' => $monitorId,
        'job' => $fakeJob,
        'started_at' => QueueMonitorService::nowMs() - 500,
    ]);

    // 模拟任务开启事务并写入业务脏数据后未提交即触发 WorkerStopping(timeout=1)
    Db::startTrans();
    Db::name('biz_dirty_check')->insert(['note' => 'must-be-rolled-back']);
    $subscribe->onWorkerStopping(new WorkerStopping(QueueSubscribe::WORKER_STATUS_TIMEOUT));

    $pdo = Db::connect('async_stability_test')->getPdo();
    assertAsyncStability(!($pdo instanceof \PDO) || !$pdo->inTransaction(), 'WorkerStopping 收口后连接不应残留悬空事务');
    assertAsyncStability((int) Db::name('biz_dirty_check')->count() === 0, '未提交的业务脏数据必须被回滚');
    $monitorRow = Db::name('queue_monitor')->where('id', $monitorId)->find();
    assertAsyncStability(($monitorRow['status'] ?? '') === QueueMonitorModel::STATUS_TIMEOUT, 'timeout 状态必须成功持久化而不随事务回滚，实际: ' . ($monitorRow['status'] ?? 'null'));

    // 验证即使显式再次调用外部回滚或重开连接，timeout 状态仍存在（证明已独立提交）
    Db::connect('async_stability_test')->close();
    assertAsyncStability((string) Db::name('queue_monitor')->where('id', $monitorId)->value('status') === QueueMonitorModel::STATUS_TIMEOUT, '重新建立连接后 timeout 状态仍应持久化存在');

    echo "async_long_process_stability_test passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    restore_error_handler();
    $app->setRuntimePath($originalRuntimePath);
    removeAsyncTempDir($tmpRoot);
}

exit($exitCode);
