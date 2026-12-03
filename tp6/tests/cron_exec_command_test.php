<?php

use app\common\model\cron\CronLogModel;
use think\App;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * 断言条件成立
 *
 * @param bool   $condition 条件表达式
 * @param string $message   失败提示
 * @return void
 */
function assertCronExecCmd(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * 以数组参数安全执行隔离 CLI 命令并获取真实退出码与输出（兼容 PHP 7.4–8.3，带超时强杀）
 *
 * @param array $cmdArgs 命令数组
 * @param int   $timeoutSeconds 超时秒数
 * @return array{exit_code:int,stdout:string,stderr:string}
 */
function runIsolatedCommand(array $cmdArgs, int $timeoutSeconds = 10): array
{
    $proc = proc_open($cmdArgs, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);
    assertCronExecCmd(is_resource($proc), '无法启动测试 CLI 子进程: ' . implode(' ', $cmdArgs));

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $stderr = '';
    $capturedExitCode = null;
    $deadline = microtime(true) + $timeoutSeconds;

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
            @proc_terminate($proc);
            @fclose($pipes[1]);
            @fclose($pipes[2]);
            @proc_close($proc);
            throw new RuntimeException('CLI 子进程执行超时: ' . implode(' ', $cmdArgs));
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

    return [
        'exit_code' => $capturedExitCode ?? ($closeCode >= 0 ? $closeCode : 1),
        'stdout' => $stdout,
        'stderr' => $stderr,
    ];
}

/**
 * 安全递归清理临时目录（不跟随 symlink）
 *
 * @param string $dir 目录路径
 * @return void
 */
function cleanupExecTestDir(string $dir): void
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

$tp6Root = dirname(__DIR__);
$tempRoot = sys_get_temp_dir() . '/ztbcms_cron_exec_test_' . uniqid('', true);
$tempProjectRoot = $tempRoot . '/project';
$dbFile = $tempRoot . '/cron_exec.sqlite';
$recordFile = $tempRoot . '/exec_records.json';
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
    // 1. 源码核查：按 ID 执行分支必须复用 $_cron->runAction() 而非直接调用 run(0)
    $execSource = file_get_contents($tp6Root . '/app/common/command/cron/Exec.php');
    assertCronExecCmd(
        is_string($execSource) && strpos($execSource, '->runAction()') !== false,
        'Exec.php 按 ID 执行分支必须复用模型 runAction() 方法'
    );

    // 2. 在 try 块内创建隔离项目目录、SQLite 文件库及测试任务定义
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

    file_put_contents(
        $tempProjectRoot . '/config/database.php',
        "<?php\nreturn " . var_export([
            'default' => 'cron_exec_sqlite',
            'auto_timestamp' => false,
            'datetime_format' => 'Y-m-d H:i:s',
            'connections' => [
                'cron_exec_sqlite' => [
                    'type' => 'sqlite',
                    'database' => $dbFile,
                    'prefix' => '',
                    'fields_strict' => true,
                    'params' => [\PDO::ATTR_TIMEOUT => 5],
                ],
            ],
        ], true) . ";\n"
    );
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

    $tasksPhp = sprintf(
        <<<'PHP'
<?php
use app\common\cronscript\CronScript;

class CronExecRecordHelper
{
    public static function record(string $tag, $cronId): void
    {
        $file = %s;
        $rows = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $rows[] = ['tag' => $tag, 'cron_id' => $cronId];
        file_put_contents($file, json_encode($rows));
    }
}

class CronExecSuccessTask extends CronScript
{
    public function run($cronId): array
    {
        CronExecRecordHelper::record('success', $cronId);
        return self::createReturn(true, ['received_cron_id' => $cronId], '执行成功');
    }
}

class CronExecStatsArrayTask extends CronScript
{
    public function run($cronId): array
    {
        CronExecRecordHelper::record('stats', $cronId);
        return ['total' => 2, 'success' => 2, 'error' => 0];
    }
}

class CronExecThrowTask extends CronScript
{
    public function run($cronId)
    {
        CronExecRecordHelper::record('throw', $cronId);
        throw new RuntimeException('exec_id_failed_exception');
    }
}

class CronExecExplicitFailTask extends CronScript
{
    public function run($cronId): array
    {
        CronExecRecordHelper::record('explicit_fail', $cronId);
        return self::createReturn(false, ['received_cron_id' => $cronId], 'explicit_fail_msg');
    }
}

class CronExecIllegalTarget
{
    public function __construct()
    {
        CronExecRecordHelper::record('illegal_ctor', -1);
    }

    public function run($cronId)
    {
        CronExecRecordHelper::record('illegal_run', $cronId);
        return true;
    }
}
PHP,
        var_export($recordFile, true)
    );
    file_put_contents($tempRoot . '/ExecTestTasks.php', $tasksPhp);

    $thinkPhp = sprintf(
        "<?php\nnamespace think;\nrequire %s;\nrequire_once %s;\nexit((new App(%s))->console->run());\n",
        var_export($tp6Root . '/vendor/autoload.php', true),
        var_export($tempRoot . '/ExecTestTasks.php', true),
        var_export($tempProjectRoot, true)
    );
    $thinkEntry = $tempProjectRoot . '/think';
    file_put_contents($thinkEntry, $thinkPhp);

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
    $pdo->exec('CREATE TABLE cron_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        cron_id INTEGER NOT NULL DEFAULT 0,
        start_time INTEGER NOT NULL DEFAULT 0,
        end_time INTEGER NOT NULL DEFAULT 0,
        result INTEGER NOT NULL DEFAULT 0,
        use_time INTEGER NOT NULL DEFAULT 0,
        result_msg TEXT
    )');

    $now = time();
    $insertCron = $pdo->prepare('INSERT INTO cron (cron_id, type, subject, loop_type, loop_daytime, cron_file, isopen, created_time, modified_time, next_time, data) VALUES (?, 0, ?, ?, ?, ?, 1, ?, 0, ?, ?)');
    $insertCron->execute([42, '正常ID任务', 'hour', '0-0-10', 'CronExecSuccessTask', $now, $now + 3600, '']);
    $insertCron->execute([43, '异常ID任务', 'hour', '0-0-10', 'CronExecThrowTask', $now, $now + 3600, '']);
    $insertCron->execute([44, '非法类名ID任务', 'hour', '0-0-10', 'CronExecIllegalTarget', $now, $now + 3600, '']);

    // 3. 按 --id=42 执行成功任务：脚本收到真实 cron_id=42、写入对应成功日志、退出码 0
    @unlink($recordFile);
    $resIdOk = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--id', '42']);
    assertCronExecCmd(
        $resIdOk['exit_code'] === 0 && strpos($resIdOk['stdout'], '执行完成') !== false,
        'cron:exec --id 42 应返回退出码 0 并输出执行完成，实际: ' . json_encode($resIdOk, JSON_UNESCAPED_UNICODE)
    );
    $recordsOk = json_decode((string) file_get_contents($recordFile), true);
    assertCronExecCmd(
        is_array($recordsOk) && count($recordsOk) === 1
        && ($recordsOk[0]['tag'] ?? '') === 'success'
        && (int) ($recordsOk[0]['cron_id'] ?? 0) === 42,
        '按 ID 执行时脚本必须收到真实 cron_id=42，实际: ' . json_encode($recordsOk)
    );
    $logs42 = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 42')->fetchAll(PDO::FETCH_ASSOC);
    assertCronExecCmd(
        count($logs42) === 1
        && (int) $logs42[0]['result'] === CronLogModel::RESULT_SUCCESS
        && strpos((string) $logs42[0]['result_msg'], '"received_cron_id":42') !== false,
        '按 ID=42 执行应写入归属 cron_id=42 的成功日志，实际: ' . json_encode($logs42, JSON_UNESCAPED_UNICODE)
    );

    // 4. 按 --id=43 执行抛异常任务：脚本收到真实 cron_id=43、写入 FAIL 日志、退出码非零
    @unlink($recordFile);
    $resIdFail = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--id', '43']);
    assertCronExecCmd(
        $resIdFail['exit_code'] !== 0,
        'cron:exec --id 43 执行失败必须返回非零退出码，实际: ' . json_encode($resIdFail, JSON_UNESCAPED_UNICODE)
    );
    $recordsFail = json_decode((string) file_get_contents($recordFile), true);
    assertCronExecCmd(
        is_array($recordsFail) && count($recordsFail) === 1
        && (int) ($recordsFail[0]['cron_id'] ?? 0) === 43,
        '失败任务执行时也应收到真实 cron_id=43'
    );
    $logs43 = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 43')->fetchAll(PDO::FETCH_ASSOC);
    assertCronExecCmd(
        count($logs43) === 1
        && (int) $logs43[0]['result'] === CronLogModel::RESULT_FAIL
        && strpos((string) $logs43[0]['result_msg'], 'exec_id_failed_exception') !== false,
        '按 ID=43 失败应写入归属 cron_id=43 的 FAIL 日志'
    );

    // 5. 按 --id=44 执行库内非法类任务：不得实例化目标类、记录 FAIL 日志、退出码非零
    @unlink($recordFile);
    $resIdIllegal = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--id', '44']);
    assertCronExecCmd(
        $resIdIllegal['exit_code'] !== 0 && !is_file($recordFile),
        'cron:exec --id 44 为非法类时不得实例化目标类且必须返回非零退出码'
    );
    $logs44 = $pdo->query('SELECT * FROM cron_log WHERE cron_id = 44')->fetchAll(PDO::FETCH_ASSOC);
    assertCronExecCmd(
        count($logs44) === 1 && (int) $logs44[0]['result'] === CronLogModel::RESULT_FAIL,
        '按 ID=44 非法类应写入 FAIL 日志'
    );

    // 6. 非法参数、不存在 ID、--id 与 --class 同时指定均应返回非零退出码且不写日志
    $logCountBeforeInvalid = (int) $pdo->query('SELECT COUNT(*) FROM cron_log')->fetchColumn();
    $invalidInvocations = [
        [],
        ['--id', '0'],
        ['--id', '-1'],
        ['--id', '42abc'],
        ['--id', "42\n"],
        ['--id', '99999'],
        ['--id', '42', '--class', 'CronExecSuccessTask'],
    ];
    foreach ($invalidInvocations as $badArgs) {
        $badRes = runIsolatedCommand(array_merge([PHP_BINARY, $thinkEntry, 'cron:exec'], $badArgs));
        assertCronExecCmd(
            $badRes['exit_code'] !== 0,
            '非法参数调用 ' . json_encode($badArgs) . ' 必须返回非零退出码，实际: ' . json_encode($badRes, JSON_UNESCAPED_UNICODE)
        );
    }
    $logCountAfterInvalid = (int) $pdo->query('SELECT COUNT(*) FROM cron_log')->fetchColumn();
    assertCronExecCmd($logCountAfterInvalid === $logCountBeforeInvalid, '非法参数调用不得写入任何 cron_log');

    // 7. 保留按 --class 执行用法：成功与统计数组返回 0（不写 cron_log），失败/异常/非法类返回非零退出码
    @unlink($recordFile);
    $resClassOk = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--class', 'CronExecSuccessTask']);
    assertCronExecCmd(
        $resClassOk['exit_code'] === 0 && strpos($resClassOk['stdout'], '执行完成') !== false,
        '按 --class 执行成功应返回 0'
    );
    $recordsClassOk = json_decode((string) file_get_contents($recordFile), true);
    assertCronExecCmd(
        is_array($recordsClassOk) && count($recordsClassOk) === 1 && (int) ($recordsClassOk[0]['cron_id'] ?? -1) === 0,
        '按 --class 执行时应保留传入 cronId=0 的既有行为'
    );

    $resClassStats = runIsolatedCommand([PHP_BINARY, $thinkEntry, 'cron:exec', '--class', 'CronExecStatsArrayTask']);
    assertCronExecCmd($resClassStats['exit_code'] === 0, '按 --class 返回纯统计数组应保持成功退出码 0');

    foreach ([
        ['--class', 'CronExecExplicitFailTask'],
        ['--class', 'CronExecThrowTask'],
        ['--class', 'CronExecIllegalTarget'],
        ['--class', 'NonExistentCronScriptClass'],
    ] as $failClassArgs) {
        $failClassRes = runIsolatedCommand(array_merge([PHP_BINARY, $thinkEntry, 'cron:exec'], $failClassArgs));
        assertCronExecCmd(
            $failClassRes['exit_code'] !== 0,
            '按 --class 失败/异常/非法调用 ' . json_encode($failClassArgs) . ' 必须返回非零退出码'
        );
    }

    $logCountEnd = (int) $pdo->query('SELECT COUNT(*) FROM cron_log')->fetchColumn();
    assertCronExecCmd($logCountEnd === $logCountBeforeInvalid, '按 --class 执行不应写入任务归属日志');

    echo "cron_exec_command_test passed\n";
} catch (\Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    restore_error_handler();
    cleanupExecTestDir($tempRoot);
}

if ($exitCode !== 0) {
    exit($exitCode);
}
