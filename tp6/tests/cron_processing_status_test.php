<?php

use app\common\controller\cron\Dashboard;
use app\common\model\cron\CronConfigModel;
use app\common\model\cron\CronLogModel;
use app\common\model\cron\CronModel;
use think\App;
use think\facade\Config;
use think\facade\Db;
use think\facade\Event;
use think\Request;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * 断言条件成立
 *
 * @param bool   $condition 条件表达式
 * @param string $message   失败提示
 * @return void
 */
function assertCronProcessing(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * 安全递归清理临时目录（不跟随 symlink）
 *
 * @param string $dir 目录路径
 * @return void
 */
function cleanupProcessingTestDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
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

/**
 * 启动执行指定 cron_id 的隔离 worker 子进程，等待其进入暂停状态
 *
 * @param string $workerEntry worker 启动脚本
 * @param int    $cronId      任务 ID
 * @param string $startedFile 已进入 run() 的信号文件
 * @param string $releaseFile 放行信号文件
 * @param array  $procRegistry 运行中进程登记表（用于 finally 兜底清理）
 * @param int    $timeoutSec  等待超时秒数
 * @return array{proc:resource,pipes:array<int,resource>,stdout:string,stderr:string}
 */
function startPausedCronWorker(
    string $workerEntry,
    int $cronId,
    string $startedFile,
    string $releaseFile,
    array &$procRegistry,
    int $timeoutSec = 10
): array {
    @unlink($startedFile);
    @unlink($releaseFile);

    $proc = proc_open([PHP_BINARY, $workerEntry, (string) $cronId, $startedFile, $releaseFile], [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);
    assertCronProcessing(is_resource($proc), '无法启动 worker 子进程 cron_id=' . $cronId);

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $handle = [
        'proc' => $proc,
        'pipes' => $pipes,
        'stdout' => '',
        'stderr' => '',
    ];
    $procRegistry[] = &$handle;

    $deadline = microtime(true) + $timeoutSec;
    while (!is_file($startedFile)) {
        $chunkOut = stream_get_contents($pipes[1]);
        if (is_string($chunkOut) && $chunkOut !== '') {
            $handle['stdout'] .= $chunkOut;
        }
        $chunkErr = stream_get_contents($pipes[2]);
        if (is_string($chunkErr) && $chunkErr !== '') {
            $handle['stderr'] .= $chunkErr;
        }

        $status = proc_get_status($proc);
        if (!($status['running'] ?? false)) {
            $exitCode = (int) ($status['exitcode'] ?? 1);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
            $handle['proc'] = null;
            throw new RuntimeException(sprintf(
                'worker 尚未进入暂停态即提前退出 (cron_id=%d, exit=%d): stdout=%s stderr=%s',
                $cronId,
                $exitCode,
                $handle['stdout'],
                $handle['stderr']
            ));
        }

        if (microtime(true) >= $deadline) {
            throw new RuntimeException('等待 worker 进入暂停态超时: cron_id=' . $cronId);
        }

        usleep(20000);
    }

    return $handle;
}

/**
 * 放行暂停中的 worker 并获取真实退出码与输出（兼容 PHP 7.4–8.3）
 *
 * @param array  $handle      worker 进程句柄结构
 * @param string $releaseFile 放行信号文件
 * @param int    $timeoutSec  等待退出超时秒数
 * @return array{exit_code:int,stdout:string,stderr:string}
 */
function releaseAndWaitCronWorker(array &$handle, string $releaseFile, int $timeoutSec = 10): array
{
    file_put_contents($releaseFile, 'go');

    $proc = $handle['proc'];
    $pipes = $handle['pipes'];
    $stdout = $handle['stdout'];
    $stderr = $handle['stderr'];
    $capturedExitCode = null;
    $deadline = microtime(true) + $timeoutSec;

    while (true) {
        $chunkOut = stream_get_contents($pipes[1]);
        if (is_string($chunkOut) && $chunkOut !== '') {
            $stdout .= $chunkOut;
        }
        $chunkErr = stream_get_contents($pipes[2]);
        if (is_string($chunkErr) && $chunkErr !== '') {
            $stderr .= $chunkErr;
        }

        $status = proc_get_status($proc);
        if (!($status['running'] ?? false)) {
            if ($capturedExitCode === null) {
                $capturedExitCode = (int) ($status['exitcode'] ?? 1);
            }
            break;
        }

        if (microtime(true) >= $deadline) {
            throw new RuntimeException('等待 worker 退出超时');
        }

        usleep(20000);
    }

    $remOut = stream_get_contents($pipes[1]);
    if (is_string($remOut)) {
        $stdout .= $remOut;
    }
    $remErr = stream_get_contents($pipes[2]);
    if (is_string($remErr)) {
        $stderr .= $remErr;
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    $closeCode = proc_close($proc);
    $handle['proc'] = null;

    return [
        'exit_code' => $capturedExitCode ?? ($closeCode >= 0 ? $closeCode : 1),
        'stdout' => $stdout,
        'stderr' => $stderr,
    ];
}

$tp6Root = dirname(__DIR__);
$tempRoot = sys_get_temp_dir() . '/ztbcms_cron_processing_test_' . uniqid('', true);
$tempProjectRoot = $tempRoot . '/project';
$dbFile = $tempRoot . '/cron_processing.sqlite';
$procRegistry = [];
$exitCode = 0;

error_reporting(E_ALL);

set_error_handler(
    function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

try {
    // 1. 准备工作目录、配置文件、SQLite WAL 数据库与可暂停测试任务脚本
    if (!mkdir($tempProjectRoot . '/runtime', 0777, true) && !is_dir($tempProjectRoot . '/runtime')) {
        throw new RuntimeException('创建临时 runtime 目录失败');
    }
    if (!mkdir($tempProjectRoot . '/config', 0777, true) && !is_dir($tempProjectRoot . '/config')) {
        throw new RuntimeException('创建临时 config 目录失败');
    }
    symlink($tp6Root . '/app', $tempProjectRoot . '/app');
    symlink($tp6Root . '/vendor', $tempProjectRoot . '/vendor');
    foreach (glob($tp6Root . '/config/*.php') ?: [] as $cfgFile) {
        $base = basename($cfgFile);
        if ($base === 'database.php' || $base === 'cache.php') {
            continue;
        }
        symlink($cfgFile, $tempProjectRoot . '/config/' . $base);
    }
    file_put_contents($tempProjectRoot . '/.env', "APP_DEBUG = false\n");

    $dbConfig = [
        'default' => 'cron_processing_sqlite',
        'auto_timestamp' => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections' => [
            'cron_processing_sqlite' => [
                'type' => 'sqlite',
                'database' => $dbFile,
                'prefix' => '',
                'fields_strict' => true,
                'params' => [PDO::ATTR_TIMEOUT => 5],
            ],
        ],
    ];
    file_put_contents($tempProjectRoot . '/config/database.php', "<?php\nreturn " . var_export($dbConfig, true) . ";\n");
    file_put_contents(
        $tempProjectRoot . '/config/cache.php',
        "<?php\nreturn " . var_export([
            'default' => 'file',
            'stores' => [
                'file' => [
                    'type' => 'File',
                    'path' => $tempProjectRoot . '/runtime/cache',
                    'prefix' => '',
                    'expire' => 0,
                    'tag_prefix' => 'tag:',
                    'serialize' => [],
                ],
            ],
        ], true) . ";\n"
    );

    $tasksPhp = <<<'PHP'
<?php
use app\common\cronscript\CronScript;
use think\facade\Db;

class PausableTestCoordinator
{
    public static string $startedFile = '';
    public static string $releaseFile = '';

    public static function pauseUntilReleased(): void
    {
        if (self::$startedFile !== '') {
            file_put_contents(self::$startedFile, (string) getmypid());
        }
        $deadline = microtime(true) + 10;
        while (self::$releaseFile !== '' && !is_file(self::$releaseFile)) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('PausableTestCoordinator wait timeout');
            }
            usleep(20000);
        }
    }
}

class PausableSuccessCronTask extends CronScript
{
    public function run($cronId): array
    {
        PausableTestCoordinator::pauseUntilReleased();
        usleep(50000);
        return self::createReturn(true, ['cron_id' => $cronId], 'pausable_success_done');
    }
}

class PausableExceptionCronTask extends CronScript
{
    public function run($cronId)
    {
        PausableTestCoordinator::pauseUntilReleased();
        usleep(50000);
        throw new RuntimeException('pausable_runtime_exception');
    }
}

class PausableErrorCronTask extends CronScript
{
    public function run($cronId)
    {
        PausableTestCoordinator::pauseUntilReleased();
        usleep(50000);
        throw new TypeError('pausable_php_type_error');
    }
}

class PausableEarlyExitCronTask extends CronScript
{
    public function run($cronId)
    {
        PausableTestCoordinator::pauseUntilReleased();
        exit(1);
    }
}

class PausableTxExitCronTask extends CronScript
{
    public function run($cronId)
    {
        PausableTestCoordinator::pauseUntilReleased();
        Db::startTrans();
        Db::table('cron_config')->insert([
            'key' => 'tx_exit_probe',
            'value' => 'uncommitted',
            'title' => 'tx',
            'descrption' => '',
        ]);
        exit(1);
    }
}

class PausableTxThrowCronTask extends CronScript
{
    public function run($cronId)
    {
        PausableTestCoordinator::pauseUntilReleased();
        Db::startTrans();
        Db::table('cron_config')->insert([
            'key' => 'tx_throw_probe',
            'value' => 'uncommitted',
            'title' => 'tx',
            'descrption' => '',
        ]);
        throw new RuntimeException('pausable_tx_uncommitted_exception');
    }
}

class PausableFatalChineseCronTask extends CronScript
{
    public function run($cronId)
    {
        PausableTestCoordinator::pauseUntilReleased();
        restore_error_handler();
        trigger_error(str_repeat('中文致命错误', 300), E_USER_ERROR);
    }
}

class PausableTxReturnCronTask extends CronScript
{
    public function run($cronId): array
    {
        PausableTestCoordinator::pauseUntilReleased();
        Db::startTrans();
        Db::table('cron_config')->insert([
            'key' => 'tx_return_probe',
            'value' => 'uncommitted',
            'title' => 'tx',
            'descrption' => '',
        ]);
        return self::createReturn(true, ['cron_id' => $cronId], 'tx_return_success');
    }
}

class PausableDeepTxExitCronTask extends CronScript
{
    public function run($cronId)
    {
        PausableTestCoordinator::pauseUntilReleased();
        for ($i = 0; $i < 65; $i++) {
            Db::startTrans();
        }
        try {
            $pdo = Db::connect()->getPdo();
            if ($pdo instanceof \PDO) {
                $pdo->exec('RELEASE SAVEPOINT trans65');
            }
        } catch (\Throwable $e) {
            // SQLite 不支持或不存在该保存点时忽略，继续验证深层事务回滚
        }
        exit(1);
    }
}

class PausableDeepTxReturnCronTask extends CronScript
{
    public function run($cronId): array
    {
        for ($i = 0; $i < 65; $i++) {
            Db::startTrans();
        }
        return self::createReturn(true, [], 'deep_tx_done');
    }
}

class PausableCountingTask extends CronScript
{
    public static int $runs = 0;

    public function run($cronId): array
    {
        self::$runs++;
        return self::createReturn(true, [], 'counted');
    }
}
PHP;
    file_put_contents($tempRoot . '/PausableTasks.php', $tasksPhp);

    $workerPhp = sprintf(
        <<<'PHP'
<?php
use app\common\model\cron\CronModel;
use think\App;

require %s;
require_once %s;

$cronId = (int) ($argv[1] ?? 0);
PausableTestCoordinator::$startedFile = (string) ($argv[2] ?? '');
PausableTestCoordinator::$releaseFile = (string) ($argv[3] ?? '');

$app = new App(%s);
$app->initialize();

$cron = CronModel::where('cron_id', $cronId)->find();
if (!($cron instanceof CronModel)) {
    fwrite(STDERR, "Cron not found: {$cronId}\n");
    exit(2);
}

$res = $cron->runAction();
echo json_encode($res, JSON_UNESCAPED_UNICODE);
exit(!empty($res['status']) ? 0 : 1);
PHP,
        var_export($tp6Root . '/vendor/autoload.php', true),
        var_export($tempRoot . '/PausableTasks.php', true),
        var_export($tempProjectRoot, true)
    );
    $workerEntry = $tempRoot . '/worker.php';
    file_put_contents($workerEntry, $workerPhp);

    $pdo = new PDO('sqlite:' . $dbFile);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('CREATE TABLE cron (
        cron_id INTEGER PRIMARY KEY AUTOINCREMENT,
        type INTEGER DEFAULT 0,
        subject VARCHAR(50) NOT NULL DEFAULT "",
        loop_type VARCHAR(10) NOT NULL DEFAULT "",
        loop_daytime VARCHAR(50) NOT NULL DEFAULT "",
        cron_file VARCHAR(512) NOT NULL DEFAULT "",
        isopen INTEGER NOT NULL DEFAULT 1,
        created_time INTEGER NOT NULL DEFAULT 0,
        modified_time INTEGER NOT NULL DEFAULT 0,
        next_time INTEGER NOT NULL DEFAULT 0,
        data TEXT
    )');
    // 与 Common.sql 保持一致：cron_id、start_time、end_time 均 NOT NULL 且无 DEFAULT
    $pdo->exec('CREATE TABLE cron_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        cron_id INTEGER NOT NULL,
        start_time INTEGER NOT NULL,
        end_time INTEGER NOT NULL,
        result INTEGER NOT NULL DEFAULT 1,
        use_time INTEGER NOT NULL DEFAULT 0,
        result_msg TEXT
    )');
    $pdo->exec('CREATE TABLE cron_config (
        `key` VARCHAR(32) PRIMARY KEY,
        `value` VARCHAR(256) NOT NULL DEFAULT "",
        `title` VARCHAR(32) NOT NULL DEFAULT "",
        `descrption` VARCHAR(32) NOT NULL DEFAULT ""
    )');

    $pdo->prepare('INSERT INTO cron_config (`key`, `value`, `title`, `descrption`) VALUES (?, ?, ?, ?)')
        ->execute(['enable_cron', '1', '是否启用', '']);
    $pdo->prepare('INSERT INTO cron_config (`key`, `value`, `title`, `descrption`) VALUES (?, ?, ?, ?)')
        ->execute(['secret_key', 'test_secret_key', '私钥', '']);

    $now = time();
    $insertCron = $pdo->prepare('INSERT INTO cron (cron_id, type, subject, loop_type, loop_daytime, cron_file, isopen, created_time, modified_time, next_time, data) VALUES (?, 0, ?, ?, ?, ?, 1, ?, 0, ?, ?)');
    $insertCron->execute([42, '可暂停成功任务', 'hour', '0-0-10', 'PausableSuccessCronTask', $now, $now + 3600, '']);
    $insertCron->execute([43, '可暂停异常任务', 'hour', '0-0-10', 'PausableExceptionCronTask', $now, $now + 3600, '']);
    $insertCron->execute([44, '可暂停Error任务', 'hour', '0-0-10', 'PausableErrorCronTask', $now, $now + 3600, '']);
    $insertCron->execute([45, '可暂停早退任务', 'hour', '0-0-10', 'PausableEarlyExitCronTask', $now, $now + 3600, '']);
    $insertCron->execute([46, '可暂停事务早退任务', 'hour', '0-0-10', 'PausableTxExitCronTask', $now, $now + 3600, '']);
    $insertCron->execute([47, '可暂停事务异常任务', 'hour', '0-0-10', 'PausableTxThrowCronTask', $now, $now + 3600, '']);
    $insertCron->execute([48, '可暂停长中文致命错误任务', 'hour', '0-0-10', 'PausableFatalChineseCronTask', $now, $now + 3600, '']);
    $insertCron->execute([49, '可暂停事务正常返回任务', 'hour', '0-0-10', 'PausableTxReturnCronTask', $now, $now + 3600, '']);
    $insertCron->execute([50, '可暂停65层事务早退任务', 'hour', '0-0-10', 'PausableDeepTxExitCronTask', $now, $now + 3600, '']);
    $insertCron->execute([51, '同步65层事务返回任务', 'hour', '0-0-10', 'PausableDeepTxReturnCronTask', $now, $now + 3600, '']);
    $insertCron->execute([52, '事件阻断计数任务', 'hour', '0-0-10', 'PausableCountingTask', $now, $now + 3600, '']);

    $app = new App($tempProjectRoot);
    $app->initialize();
    Config::set($dbConfig, 'database');

    $dashboardRef = new ReflectionClass(Dashboard::class);
    /** @var Dashboard $dashboard */
    $dashboard = $dashboardRef->newInstanceWithoutConstructor();
    $configModel = new CronConfigModel();

    $callDashboardStatus = static function () use ($app, $dashboard): array {
        $req = new Request();
        $req->withServer(['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1']);
        $req->setMethod('GET');
        $req->withGet(['_action' => 'getCronStatus']);
        $app->instance('request', $req);
        $res = $dashboard->index($req);
        return is_array($res) ? $res : [];
    };

    $callDashboardLogs = static function (int $cronId) use ($app, $dashboard): array {
        $req = new Request();
        $req->withServer(['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1']);
        $req->setMethod('GET');
        $req->withGet(['_action' => 'getList', 'page' => 1, 'limit' => 15, 'cron_id' => $cronId]);
        $app->instance('request', $req);
        $resp = $dashboard->cronLog($req);
        return method_exists($resp, 'getData') ? (array) $resp->getData() : [];
    };

    // 2. 场景一：可暂停成功任务（运行中状态页可见 -> 结束后同一条日志变为 RESULT_SUCCESS）
    $started42 = $tempRoot . '/s42';
    $release42 = $tempRoot . '/r42';
    $worker42 = startPausedCronWorker($workerEntry, 42, $started42, $release42, $procRegistry);

    $statusModel42 = $configModel->getCronStatus();
    assertCronProcessing(
        (int) ($statusModel42['cron_status']['current_exec_amount'] ?? -1) === 1
        && count($statusModel42['cron_status']['current_exec_cron'] ?? []) === 1
        && (int) ($statusModel42['cron_status']['current_exec_cron'][0]['cron_id'] ?? 0) === 42
        && ($statusModel42['cron_status']['current_exec_cron'][0]['subject'] ?? '') === '可暂停成功任务'
        && ($statusModel42['cron_status']['current_exec_cron'][0]['cron_file'] ?? '') === 'PausableSuccessCronTask',
        '场景一暂停期间 CronConfigModel::getCronStatus 应展示正在执行的 cron_id=42: ' . json_encode($statusModel42, JSON_UNESCAPED_UNICODE)
    );

    $statusCtrl42 = $callDashboardStatus();
    assertCronProcessing(
        !empty($statusCtrl42['status'])
        && (int) ($statusCtrl42['data']['cron_status']['current_exec_amount'] ?? -1) === 1
        && (int) ($statusCtrl42['data']['cron_status']['current_exec_cron'][0]['cron_id'] ?? 0) === 42,
        '场景一暂停期间 Dashboard::index 状态接口应展示 cron_id=42'
    );

    $logCtrl42 = $callDashboardLogs(42);
    $logItems42 = $logCtrl42['data']['items'] ?? [];
    assertCronProcessing(
        !empty($logCtrl42['status'])
        && count($logItems42) === 1
        && (int) ($logItems42[0]['result'] ?? -1) === CronLogModel::RESULT_PROCESSING
        && empty($logItems42[0]['end_time'])
        && (float) ($logItems42[0]['throughput'] ?? -1) === 0.0,
        '场景一暂停期间 Dashboard::cronLog 应展示 result=3 与 end_time=0: ' . json_encode($logCtrl42, JSON_UNESCAPED_UNICODE)
    );
    $processingLogId42 = (int) $logItems42[0]['id'];

    $res42 = releaseAndWaitCronWorker($worker42, $release42);
    assertCronProcessing($res42['exit_code'] === 0, '场景一 worker 放行后应退出码 0: ' . json_encode($res42));

    $afterStatus42 = $configModel->getCronStatus();
    assertCronProcessing(
        (int) ($afterStatus42['cron_status']['current_exec_amount'] ?? -1) === 0
        && ($afterStatus42['cron_status']['current_exec_cron'] ?? null) === [],
        '场景一完成后状态页正在执行任务应清零'
    );

    $dbLogs42 = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 42')->fetchAll(PDO::FETCH_ASSOC);
    assertCronProcessing(
        count($dbLogs42) === 1
        && (int) $dbLogs42[0]['id'] === $processingLogId42
        && (int) $dbLogs42[0]['result'] === CronLogModel::RESULT_SUCCESS
        && (int) $dbLogs42[0]['end_time'] >= (int) $dbLogs42[0]['start_time']
        && (int) $dbLogs42[0]['end_time'] > 0
        && (int) $dbLogs42[0]['use_time'] >= 1
        && strpos((string) $dbLogs42[0]['result_msg'], 'pausable_success_done') !== false,
        '场景一完成后必须将同一条日志更新为 RESULT_SUCCESS: ' . json_encode($dbLogs42, JSON_UNESCAPED_UNICODE)
    );

    // 3. 场景二 & 三：可暂停 Exception 与 \Error 任务（执行中可见 -> 结束后同一条日志更新为 RESULT_FAIL）
    foreach ([
        43 => ['class' => 'PausableExceptionCronTask', 'needle' => 'pausable_runtime_exception'],
        44 => ['class' => 'PausableErrorCronTask', 'needle' => 'pausable_php_type_error'],
    ] as $failCronId => $meta) {
        $started = $tempRoot . '/s' . $failCronId;
        $release = $tempRoot . '/r' . $failCronId;
        $worker = startPausedCronWorker($workerEntry, $failCronId, $started, $release, $procRegistry);

        $duringStatus = $configModel->getCronStatus();
        assertCronProcessing(
            (int) ($duringStatus['cron_status']['current_exec_amount'] ?? -1) === 1
            && (int) ($duringStatus['cron_status']['current_exec_cron'][0]['cron_id'] ?? 0) === $failCronId,
            '失败路径暂停期间状态页应可见 cron_id=' . $failCronId
        );
        $duringLogs = $pdo->query('SELECT * FROM cron_log WHERE cron_id = ' . $failCronId)->fetchAll(PDO::FETCH_ASSOC);
        assertCronProcessing(
            count($duringLogs) === 1 && (int) $duringLogs[0]['result'] === CronLogModel::RESULT_PROCESSING,
            '失败路径暂停期间应已写入 1 条 RESULT_PROCESSING 日志'
        );
        $processingLogId = (int) $duringLogs[0]['id'];

        $resFail = releaseAndWaitCronWorker($worker, $release);
        assertCronProcessing($resFail['exit_code'] !== 0, '异常/错误任务退出码应非零: cron_id=' . $failCronId);

        $afterStatus = $configModel->getCronStatus();
        assertCronProcessing(
            (int) ($afterStatus['cron_status']['current_exec_amount'] ?? -1) === 0
            && ($afterStatus['cron_status']['current_exec_cron'] ?? null) === [],
            '异常/错误结束后状态页应清零: cron_id=' . $failCronId
        );

        $afterLogs = $pdo->query('SELECT * FROM cron_log WHERE cron_id = ' . $failCronId)->fetchAll(PDO::FETCH_ASSOC);
        assertCronProcessing(
            count($afterLogs) === 1
            && (int) $afterLogs[0]['id'] === $processingLogId
            && (int) $afterLogs[0]['result'] === CronLogModel::RESULT_FAIL
            && (int) $afterLogs[0]['end_time'] > 0
            && (int) $afterLogs[0]['use_time'] >= 1
            && strpos((string) $afterLogs[0]['result_msg'], $meta['needle']) !== false,
            '异常/错误结束后应更新同一条日志为 RESULT_FAIL: ' . json_encode($afterLogs, JSON_UNESCAPED_UNICODE)
        );
    }

    // 4. 场景四：进程提前 exit(1) 中断兜底（跳过 catch/finally，shutdown handler 收敛同条日志为失败）
    $started45 = $tempRoot . '/s45';
    $release45 = $tempRoot . '/r45';
    $worker45 = startPausedCronWorker($workerEntry, 45, $started45, $release45, $procRegistry);
    $logs45Before = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 45')->fetchAll(PDO::FETCH_ASSOC);
    assertCronProcessing(
        count($logs45Before) === 1 && (int) $logs45Before[0]['result'] === CronLogModel::RESULT_PROCESSING,
        '早退任务暂停期间应存在 1 条执行中日志'
    );
    $exitLogId = (int) $logs45Before[0]['id'];

    $res45 = releaseAndWaitCronWorker($worker45, $release45);
    assertCronProcessing($res45['exit_code'] === 1, '早退任务应返回退出码 1');

    $afterStatus45 = $configModel->getCronStatus();
    assertCronProcessing(
        (int) ($afterStatus45['cron_status']['current_exec_amount'] ?? -1) === 0,
        '早退任务退出后不应残留僵尸执行中任务'
    );
    $logs45After = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 45')->fetchAll(PDO::FETCH_ASSOC);
    assertCronProcessing(
        count($logs45After) === 1
        && (int) $logs45After[0]['id'] === $exitLogId
        && (int) $logs45After[0]['result'] === CronLogModel::RESULT_FAIL
        && (int) $logs45After[0]['end_time'] > 0
        && (int) $logs45After[0]['use_time'] >= 1,
        '早退任务应由 shutdown handler 收敛同一条日志为 RESULT_FAIL: ' . json_encode($logs45After, JSON_UNESCAPED_UNICODE)
    );

    // 5. 场景五：任务内开启未提交事务后 exit(1) 与抛异常的事务隔离
    $started46 = $tempRoot . '/s46';
    $release46 = $tempRoot . '/r46';
    $worker46 = startPausedCronWorker($workerEntry, 46, $started46, $release46, $procRegistry);
    $logs46Before = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 46')->fetchAll(PDO::FETCH_ASSOC);
    assertCronProcessing(
        count($logs46Before) === 1 && (int) $logs46Before[0]['result'] === CronLogModel::RESULT_PROCESSING,
        '事务早退任务暂停期间应存在 1 条执行中日志'
    );
    $txExitLogId = (int) $logs46Before[0]['id'];
    $res46 = releaseAndWaitCronWorker($worker46, $release46);
    assertCronProcessing($res46['exit_code'] === 1, '事务早退任务应返回退出码 1');

    $afterStatus46 = $configModel->getCronStatus();
    assertCronProcessing(
        (int) ($afterStatus46['cron_status']['current_exec_amount'] ?? -1) === 0,
        '事务早退任务退出后状态页必须清零，不得因任务未提交事务导致回滚为执行中'
    );
    $logs46After = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 46')->fetchAll(PDO::FETCH_ASSOC);
    assertCronProcessing(
        count($logs46After) === 1
        && (int) $logs46After[0]['id'] === $txExitLogId
        && (int) $logs46After[0]['result'] === CronLogModel::RESULT_FAIL
        && (int) $logs46After[0]['end_time'] > 0,
        '事务早退任务同一条日志必须持久化为 RESULT_FAIL: ' . json_encode($logs46After, JSON_UNESCAPED_UNICODE)
    );
    $txExitProbeCount = (int) $pdo->query("SELECT COUNT(*) FROM cron_config WHERE key = 'tx_exit_probe'")->fetchColumn();
    assertCronProcessing($txExitProbeCount === 0, '事务早退任务未提交写入应已被回滚');

    $started47 = $tempRoot . '/s47';
    $release47 = $tempRoot . '/r47';
    $worker47 = startPausedCronWorker($workerEntry, 47, $started47, $release47, $procRegistry);
    $logs47Before = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 47')->fetchAll(PDO::FETCH_ASSOC);
    assertCronProcessing(
        count($logs47Before) === 1 && (int) $logs47Before[0]['result'] === CronLogModel::RESULT_PROCESSING,
        '事务异常任务暂停期间应存在 1 条执行中日志'
    );
    $txThrowLogId = (int) $logs47Before[0]['id'];
    $res47 = releaseAndWaitCronWorker($worker47, $release47);
    assertCronProcessing($res47['exit_code'] === 1, '事务异常任务应返回退出码 1');

    $logs47After = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 47')->fetchAll(PDO::FETCH_ASSOC);
    assertCronProcessing(
        count($logs47After) === 1
        && (int) $logs47After[0]['id'] === $txThrowLogId
        && (int) $logs47After[0]['result'] === CronLogModel::RESULT_FAIL
        && strpos((string) $logs47After[0]['result_msg'], 'pausable_tx_uncommitted_exception') !== false,
        '事务异常任务同一条日志必须持久化为 RESULT_FAIL 且保留异常消息: ' . json_encode($logs47After, JSON_UNESCAPED_UNICODE)
    );
    $txThrowProbeCount = (int) $pdo->query("SELECT COUNT(*) FROM cron_config WHERE key = 'tx_throw_probe'")->fetchColumn();
    assertCronProcessing($txThrowProbeCount === 0, '事务异常任务未提交写入应已被回滚');

    // 6. 场景六：真实致命错误（长中文 E_USER_ERROR）触发 shutdown 兜底及 UTF-8 安全截断
    $started48 = $tempRoot . '/s48';
    $release48 = $tempRoot . '/r48';
    $worker48 = startPausedCronWorker($workerEntry, 48, $started48, $release48, $procRegistry);
    $logs48Before = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 48')->fetchAll(PDO::FETCH_ASSOC);
    assertCronProcessing(
        count($logs48Before) === 1 && (int) $logs48Before[0]['result'] === CronLogModel::RESULT_PROCESSING,
        '长中文致命错误任务暂停期间应存在 1 条执行中日志'
    );
    $fatalLogId = (int) $logs48Before[0]['id'];
    $res48 = releaseAndWaitCronWorker($worker48, $release48);
    assertCronProcessing($res48['exit_code'] !== 0, '致命错误任务退出码应非零');

    $afterStatus48 = $configModel->getCronStatus();
    assertCronProcessing(
        (int) ($afterStatus48['cron_status']['current_exec_amount'] ?? -1) === 0,
        '致命错误退出后状态页应清零'
    );
    $logs48After = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 48')->fetchAll(PDO::FETCH_ASSOC);
    $fatalMsg = (string) ($logs48After[0]['result_msg'] ?? '');
    assertCronProcessing(
        count($logs48After) === 1
        && (int) $logs48After[0]['id'] === $fatalLogId
        && (int) $logs48After[0]['result'] === CronLogModel::RESULT_FAIL
        && (int) $logs48After[0]['end_time'] > 0
        && (int) $logs48After[0]['use_time'] >= 1
        && strpos($fatalMsg, '任务异常终止') !== false
        && strlen($fatalMsg) <= 1000
        && preg_match('//u', $fatalMsg) === 1,
        '长中文致命错误应安全截断为合法 UTF-8 并更新同一条日志为 RESULT_FAIL: ' . json_encode($logs48After, JSON_UNESCAPED_UNICODE)
    );

    // 7. 场景七：终态写入首次失败兜底重试、两次均失败保留登记并于恢复后收敛，以及同进程连续多任务静态状态清理
    require_once $tempRoot . '/PausableTasks.php';
    PausableTestCoordinator::$startedFile = '';
    PausableTestCoordinator::$releaseFile = '';

    $activeProp = new ReflectionProperty(CronModel::class, 'activeProcessingLogs');
    $activeProp->setAccessible(true);

    // 7a. 同进程连续执行 成功 -> 异常 -> \Error
    foreach ([
        42 => CronLogModel::RESULT_SUCCESS,
        43 => CronLogModel::RESULT_FAIL,
        44 => CronLogModel::RESULT_FAIL,
    ] as $syncCronId => $expectedResult) {
        $syncCron = CronModel::where('cron_id', $syncCronId)->find();
        assertCronProcessing($syncCron instanceof CronModel, '未找到同步测试任务 cron_id=' . $syncCronId);
        $syncRes = $syncCron->runAction();
        assertCronProcessing(
            (int) ($syncRes['data']->result ?? -1) === $expectedResult
            && $activeProp->getValue() === [],
            '同进程连续执行任务后应返回预期终态且 activeProcessingLogs 为空'
        );
    }

    // 7b. 首次终态写入失败（阻断 result = 1），兜底重写同一条记录为 RESULT_FAIL
    $pdo->exec("CREATE TRIGGER cron_log_block_success BEFORE UPDATE ON cron_log WHEN NEW.result = 1 BEGIN SELECT RAISE(ABORT, 'inject_utf8_failure_🧪'); END;");
    try {
        $cron42 = CronModel::where('cron_id', 42)->find();
        $retryRes = $cron42->runAction();
        $retryLogId = (int) ($retryRes['data']->id ?? 0);
        $retryRow = $pdo->query('SELECT * FROM cron_log WHERE id = ' . $retryLogId)->fetch(PDO::FETCH_ASSOC);
        assertCronProcessing(
            $retryRes['status'] === false
            && is_array($retryRow)
            && (int) $retryRow['result'] === CronLogModel::RESULT_FAIL
            && strpos((string) $retryRow['result_msg'], '执行日志保存失败') !== false
            && preg_match('//u', (string) $retryRow['result_msg']) === 1
            && $activeProp->getValue() === [],
            '首次终态写入失败时应兜底收敛同一条日志为 RESULT_FAIL 并移除登记: ' . json_encode($retryRow, JSON_UNESCAPED_UNICODE)
        );
    } finally {
        $pdo->exec('DROP TRIGGER IF EXISTS cron_log_block_success');
    }

    // 7c. 两次终态写入均失败时，不得过早移除 activeProcessingLogs 登记；恢复后调用 finalizeInterruptedLogs 仍可收敛
    $pdo->exec("CREATE TRIGGER cron_log_block_all_updates BEFORE UPDATE ON cron_log BEGIN SELECT RAISE(ABORT, 'inject_double_save_failure'); END;");
    $maxIdBeforeDoubleFail = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM cron_log')->fetchColumn();
    $threwDoubleSave = false;
    try {
        $cron42 = CronModel::where('cron_id', 42)->find();
        $cron42->runAction();
    } catch (\Throwable $doubleFailEx) {
        $threwDoubleSave = true;
    } finally {
        $pdo->exec('DROP TRIGGER IF EXISTS cron_log_block_all_updates');
    }
    assertCronProcessing($threwDoubleSave, '两次终态写入均被触发器阻断时应抛出异常');

    $stuckRow = $pdo->query('SELECT * FROM cron_log WHERE id > ' . $maxIdBeforeDoubleFail . ' ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    $stuckLogId = (int) ($stuckRow['id'] ?? 0);
    $pendingMap = $activeProp->getValue();
    assertCronProcessing(
        $stuckLogId > $maxIdBeforeDoubleFail
        && (int) $stuckRow['result'] === CronLogModel::RESULT_PROCESSING
        && is_array($pendingMap)
        && isset($pendingMap[$stuckLogId]),
        '两次终态保存失败后必须保留 activeProcessingLogs[$stuckLogId] 登记'
    );

    CronModel::finalizeInterruptedLogs();
    $recoveredRow = $pdo->query('SELECT * FROM cron_log WHERE id = ' . $stuckLogId)->fetch(PDO::FETCH_ASSOC);
    assertCronProcessing(
        (int) ($recoveredRow['result'] ?? -1) === CronLogModel::RESULT_FAIL
        && (int) ($recoveredRow['end_time'] ?? 0) > 0
        && (int) ($recoveredRow['use_time'] ?? 0) >= 1
        && $activeProp->getValue() === [],
        '恢复写入后调用 finalizeInterruptedLogs 应将该残留日志收敛为 RESULT_FAIL 并清空登记'
    );

    // 7d. 正常返回但打开事务未提交（cron_id=49）：worker 退出码 0、日志持久化为 RESULT_SUCCESS、未提交写入已回滚
    $started49 = $tempRoot . '/s49';
    $release49 = $tempRoot . '/r49';
    $worker49 = startPausedCronWorker($workerEntry, 49, $started49, $release49, $procRegistry);
    $logs49Before = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 49')->fetchAll(PDO::FETCH_ASSOC);
    assertCronProcessing(
        count($logs49Before) === 1 && (int) $logs49Before[0]['result'] === CronLogModel::RESULT_PROCESSING,
        '事务正常返回任务暂停期间应存在 1 条执行中日志'
    );
    $txRetLogId = (int) $logs49Before[0]['id'];
    $res49 = releaseAndWaitCronWorker($worker49, $release49);
    assertCronProcessing($res49['exit_code'] === 0, '事务正常返回任务退出码应为 0');
    $logs49After = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 49')->fetchAll(PDO::FETCH_ASSOC);
    assertCronProcessing(
        count($logs49After) === 1
        && (int) $logs49After[0]['id'] === $txRetLogId
        && (int) $logs49After[0]['result'] === CronLogModel::RESULT_SUCCESS
        && (int) $logs49After[0]['end_time'] > 0
        && (int) $pdo->query("SELECT COUNT(*) FROM cron_config WHERE key = 'tx_return_probe'")->fetchColumn() === 0,
        '事务正常返回任务必须持久化 RESULT_SUCCESS 且回滚悬空事务: ' . json_encode($logs49After, JSON_UNESCAPED_UNICODE)
    );

    // 7e. 65 层深层嵌套事务（含保存点释放）后 exit(1)，仍能收敛同一条日志为 RESULT_FAIL
    $started50 = $tempRoot . '/s50';
    $release50 = $tempRoot . '/r50';
    $worker50 = startPausedCronWorker($workerEntry, 50, $started50, $release50, $procRegistry);
    $logs50Before = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 50')->fetchAll(PDO::FETCH_ASSOC);
    assertCronProcessing(
        count($logs50Before) === 1 && (int) $logs50Before[0]['result'] === CronLogModel::RESULT_PROCESSING,
        '65 层事务早退任务暂停期间应存在 1 条执行中日志'
    );
    $deepExitLogId = (int) $logs50Before[0]['id'];
    $res50 = releaseAndWaitCronWorker($worker50, $release50);
    assertCronProcessing($res50['exit_code'] === 1, '65 层事务早退任务应返回退出码 1');
    $logs50After = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 50')->fetchAll(PDO::FETCH_ASSOC);
    assertCronProcessing(
        count($logs50After) === 1
        && (int) $logs50After[0]['id'] === $deepExitLogId
        && (int) $logs50After[0]['result'] === CronLogModel::RESULT_FAIL
        && (int) $logs50After[0]['end_time'] > 0,
        '65 层事务早退后应收敛同一条日志为 RESULT_FAIL'
    );

    // 7f. 同步执行 65 层嵌套事务任务后，连接事务状态与 transTimes 必须完全归零且后续 startTrans 可正常工作
    $cron51 = CronModel::where('cron_id', 51)->find();
    $deepSyncRes = $cron51->runAction();
    assertCronProcessing($deepSyncRes['status'] === true, '同步 65 层事务任务应执行成功');
    $conn = Db::connect();
    $mainPdo = $conn->getPdo();
    assertCronProcessing($mainPdo instanceof PDO && !$mainPdo->inTransaction(), '任务结束后 PDO 不得仍处于事务中');
    $connRef = new ReflectionObject($conn);
    $transTimesVal = null;
    while ($connRef !== false) {
        if ($connRef->hasProperty('transTimes')) {
            $tp = $connRef->getProperty('transTimes');
            $tp->setAccessible(true);
            $transTimesVal = $tp->getValue($conn);
            break;
        }
        $connRef = $connRef->getParentClass();
    }
    assertCronProcessing($transTimesVal === 0, '回滚悬空事务后 ThinkORM transTimes 必须同步归零，实际: ' . var_export($transTimesVal, true));
    Db::startTrans();
    assertCronProcessing($mainPdo->inTransaction() === true, 'transTimes 归零后下一次 Db::startTrans 必须开启真实 PDO 事务');
    Db::rollback();

    // 7g. CronLogModel BeforeInsert / BeforeUpdate 返回 false 的事件阻断场景
    $blockBeforeInsert = false;
    $blockBeforeUpdate = false;
    Event::listen('model.' . CronLogModel::class . '.BeforeInsert', static function () use (&$blockBeforeInsert): bool {
        return !$blockBeforeInsert;
    });
    Event::listen('model.' . CronLogModel::class . '.BeforeUpdate', static function () use (&$blockBeforeUpdate): bool {
        return !$blockBeforeUpdate;
    });

    try {
        // BeforeInsert = false：runAction 必须抛异常且不得执行目标脚本、不得新增日志或登记
        $blockBeforeInsert = true;
        PausableCountingTask::$runs = 0;
        $logsBeforeEventInsert = (int) $pdo->query('SELECT COUNT(*) FROM cron_log WHERE cron_id = 52')->fetchColumn();
        $insertBlocked = false;
        try {
            CronModel::where('cron_id', 52)->find()->runAction();
        } catch (\Throwable $ex) {
            $insertBlocked = true;
        }
        $blockBeforeInsert = false;
        assertCronProcessing(
            $insertBlocked
            && PausableCountingTask::$runs === 0
            && (int) $pdo->query('SELECT COUNT(*) FROM cron_log WHERE cron_id = 52')->fetchColumn() === $logsBeforeEventInsert
            && $activeProp->getValue() === [],
            'BeforeInsert 返回 false 时必须中止且不得启动任务或残留登记'
        );

        // BeforeUpdate = false：终态与兜底均返回 false 时必须抛异常、保留登记、库中仍为 3；调用 finalizeInterruptedLogs 可收敛
        $blockBeforeUpdate = true;
        $updateBlocked = false;
        try {
            CronModel::where('cron_id', 52)->find()->runAction();
        } catch (\Throwable $ex) {
            $updateBlocked = true;
        }
        $blockBeforeUpdate = false;
        assertCronProcessing($updateBlocked, 'BeforeUpdate 返回 false 时不得误报保存成功');

        $eventRow = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 52 ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $eventLogId = (int) ($eventRow['id'] ?? 0);
        $eventPending = $activeProp->getValue();
        assertCronProcessing(
            $eventLogId > 0
            && (int) $eventRow['result'] === CronLogModel::RESULT_PROCESSING
            && is_array($eventPending)
            && isset($eventPending[$eventLogId]),
            'BeforeUpdate 阻断后必须保留 activeProcessingLogs[$eventLogId] 登记'
        );

        CronModel::finalizeInterruptedLogs();
        $eventRecovered = $pdo->query('SELECT * FROM cron_log WHERE id = ' . $eventLogId)->fetch(PDO::FETCH_ASSOC);
        assertCronProcessing(
            (int) ($eventRecovered['result'] ?? -1) === CronLogModel::RESULT_FAIL
            && $activeProp->getValue() === [],
            'finalizeInterruptedLogs 应将 BeforeUpdate 阻断的记录收敛为 RESULT_FAIL 并清空登记'
        );
    } finally {
        $blockBeforeInsert = false;
        $blockBeforeUpdate = false;
    }

    // 8. 场景八：CronConfigModel 去重、多任务、孤儿日志、缺失 secret_key 边界
    $pdo->exec("INSERT INTO cron_log (cron_id, start_time, end_time, result, use_time, result_msg) VALUES
        (42, {$now}, 0, 3, 0, ''),
        (42, {$now}, 0, 3, 0, ''),
        (43, {$now}, 0, 3, 0, ''),
        (99999, {$now}, 0, 3, 0, '')
    ");
    $multiStatus = $configModel->getCronStatus();
    assertCronProcessing(
        (int) ($multiStatus['cron_status']['current_exec_amount'] ?? -1) === 2
        && count($multiStatus['cron_status']['current_exec_cron'] ?? []) === 2
        && (int) ($multiStatus['cron_status']['current_exec_cron'][0]['cron_id'] ?? 0) === 42
        && (int) ($multiStatus['cron_status']['current_exec_cron'][1]['cron_id'] ?? 0) === 43,
        '_getCronExecuteStatus 应对同 cron_id 去重、过滤孤儿日志并保持数量与列表一致: ' . json_encode($multiStatus, JSON_UNESCAPED_UNICODE)
    );

    $pdo->exec('DELETE FROM cron_config');
    $emptyCfgStatus = $configModel->getCronStatus();
    assertCronProcessing(
        is_array($emptyCfgStatus) && isset($emptyCfgStatus['cron_entry_url']),
        '缺失 secret_key 配置时 getCronStatus 不得抛出 warning 或错误'
    );

    // 9. 场景九：后台视图模板核查
    $cronLogView = (string) file_get_contents($tp6Root . '/app/common/view/cron/dashboard/cronLog.php');
    assertCronProcessing(
        strpos($cronLogView, 'prop="end_time"') !== false
        && strpos($cronLogView, 'props.row.end_time ? props.row.end_time') !== false
        && strpos($cronLogView, 'v-else-if="props.row.result == 3"') !== false
        && strpos($cronLogView, '执行中') !== false
        && strpos($cronLogView, 'v-else-if="props.row.result == 0"') !== false
        && strpos($cronLogView, '待执行') !== false,
        'cronLog.php 必须正确绑定 end_time 并区分执行中/待执行标签'
    );

    $indexView = (string) file_get_contents($tp6Root . '/app/common/view/cron/dashboard/index.php');
    assertCronProcessing(
        strpos($indexView, 'current_exec_amount') !== false
        && strpos($indexView, 'current_exec_cron') !== false
        && strpos($indexView, ':key="cron.cron_id"') !== false,
        'index.php 状态页必须展示正在执行数量与列表且带 :key="cron.cron_id"'
    );

    echo "cron_processing_status_test passed\n";
} catch (\Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    foreach ($procRegistry as &$handle) {
        if (!empty($handle['proc']) && is_resource($handle['proc'])) {
            @proc_terminate($handle['proc']);
            if (!empty($handle['pipes'][1]) && is_resource($handle['pipes'][1])) {
                @fclose($handle['pipes'][1]);
            }
            if (!empty($handle['pipes'][2]) && is_resource($handle['pipes'][2])) {
                @fclose($handle['pipes'][2]);
            }
            @proc_close($handle['proc']);
        }
    }
    unset($handle);
    restore_error_handler();
    cleanupProcessingTestDir($tempRoot);
}

if ($exitCode !== 0) {
    exit($exitCode);
}
