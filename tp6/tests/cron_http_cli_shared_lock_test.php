<?php

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * 断言条件成立
 *
 * @param bool   $condition 条件表达式
 * @param string $message   失败提示
 * @return void
 */
function assertSharedLock(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * 等待指定文件出现
 *
 * @param string $filePath 文件路径
 * @param int    $timeoutSeconds 超时秒数
 * @return bool
 */
function waitForFile(string $filePath, int $timeoutSeconds = 10): bool
{
    $deadline = microtime(true) + $timeoutSeconds;
    while (microtime(true) < $deadline) {
        clearstatcache(true, $filePath);
        if (is_file($filePath)) {
            return true;
        }
        usleep(50000);
    }
    return false;
}

/**
 * 分配可用本地 TCP 端口
 *
 * @return int
 */
function allocateFreeTcpPort(): int
{
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    assertSharedLock($server !== false, '无法分配本地测试端口: ' . $errstr);
    $name = stream_socket_get_name($server, false);
    fclose($server);
    assertSharedLock(is_string($name) && strpos($name, ':') !== false, '解析本地测试端口失败');
    return (int) substr($name, strrpos($name, ':') + 1);
}

/**
 * 等待 HTTP 测试服务就绪
 *
 * @param int $port 监听端口
 * @return void
 */
function waitForHttpServer(int $port): void
{
    $deadline = microtime(true) + 10;
    while (microtime(true) < $deadline) {
        $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if (is_resource($conn)) {
            fclose($conn);
            return;
        }
        usleep(50000);
    }
    throw new RuntimeException('HTTP 测试服务器启动超时，端口: ' . $port);
}

/**
 * 递归删除测试临时目录（安全移除软链接而不跟踪进入目标目录）
 *
 * @param string $dir 目录路径
 * @return void
 */
function removeTempDirSafely(string $dir): void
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
$tempRoot = sys_get_temp_dir() . '/ztbcms_cron_shared_lock_test_' . uniqid('', true);
$stateDir = $tempRoot . '/state';
$dbFile = $tempRoot . '/cron.sqlite';

$serverProc = null;
$serverPipes = [];
$asyncProc = null;
$asyncPipes = [];
$exitCode = 0;

try {
    mkdir($tempRoot . '/runtime', 0777, true);
    mkdir($tempRoot . '/public', 0777, true);
    mkdir($tempRoot . '/config', 0777, true);
    mkdir($stateDir, 0777, true);

    symlink($tp6Root . '/app', $tempRoot . '/app');
    symlink($tp6Root . '/vendor', $tempRoot . '/vendor');

    foreach (glob($tp6Root . '/config/*.php') ?: [] as $cfgFile) {
        $base = basename($cfgFile);
        if ($base === 'database.php' || $base === 'cache.php') {
            continue;
        }
        symlink($cfgFile, $tempRoot . '/config/' . $base);
    }

    // 写入空 .env 隔绝仓库根环境配置
    file_put_contents($tempRoot . '/.env', "APP_DEBUG = false\n");

    $dbConfigContent = "<?php\nreturn " . var_export([
        'default' => 'cron_shared_lock_sqlite',
        'auto_timestamp' => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections' => [
            'cron_shared_lock_sqlite' => [
                'type' => 'sqlite',
                'database' => $dbFile,
                'prefix' => '',
                'fields_strict' => true,
                'params' => [
                    \PDO::ATTR_TIMEOUT => 5,
                ],
            ],
        ],
    ], true) . ";\n";
    file_put_contents($tempRoot . '/config/database.php', $dbConfigContent);

    $cacheConfigContent = "<?php\nreturn " . var_export([
        'default' => 'file',
        'stores' => [
            'file' => [
                'type' => 'File',
                'path' => $tempRoot . '/runtime/cache',
                'prefix' => '',
                'expire' => 0,
                'tag_prefix' => 'tag:',
                'serialize' => [],
            ],
        ],
    ], true) . ";\n";
    file_put_contents($tempRoot . '/config/cache.php', $cacheConfigContent);

    // 创建共享测试任务脚本（通过 state 目录文件控制暂停与统计执行次数）
    $taskCode = <<<'PHP'
<?php

use app\common\cronscript\CronScript;

class CronHttpCliSharedLockTask extends CronScript
{
    public function run($cronId)
    {
        $stateDir = __DIR__ . '/state';
        file_put_contents($stateDir . '/exec_count.log', $cronId . "\n", FILE_APPEND | LOCK_EX);

        if (is_file($stateDir . '/pause.flag')) {
            file_put_contents($stateDir . '/started.flag', (string) getmypid());
            $deadline = microtime(true) + 15;
            while (microtime(true) < $deadline) {
                clearstatcache(true, $stateDir . '/release.flag');
                if (is_file($stateDir . '/release.flag')) {
                    break;
                }
                usleep(50000);
            }
        }

        return self::createReturn(true, ['cron_id' => $cronId], 'done');
    }
}
PHP;
    file_put_contents($tempRoot . '/SharedLockTask.php', $taskCode);

    // Web 入口必须命名为 router.php（满足 ThinkPHP MultiApp 白名单 ['index', 'router', 'think']）
    $routerCode = <<<'PHP'
<?php
namespace think;

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../SharedLockTask.php';

$http = (new App(dirname(__DIR__)))->http;
$response = $http->run();
$response->send();
$http->end($response);
PHP;
    file_put_contents($tempRoot . '/public/router.php', $routerCode);

    $thinkCode = <<<'PHP'
#!/usr/bin/env php
<?php
namespace think;

require __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/SharedLockTask.php';

(new App(__DIR__))->console->run();
PHP;
    file_put_contents($tempRoot . '/think', $thinkCode);

    // 初始化 SQLite 文件数据库
    $pdo = new PDO('sqlite:' . $dbFile);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('CREATE TABLE cron_config (
        key VARCHAR(32) NOT NULL DEFAULT "",
        value VARCHAR(256) NOT NULL DEFAULT "",
        title VARCHAR(32) NOT NULL DEFAULT "",
        descrption VARCHAR(32) NOT NULL DEFAULT ""
    )');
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
    $pdo->exec('CREATE TABLE cron_scheduling_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        start_time INTEGER NOT NULL,
        end_time INTEGER NOT NULL,
        use_time INTEGER NOT NULL,
        error_count INTEGER NOT NULL,
        cron_count INTEGER NOT NULL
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
    $pdo->exec("INSERT INTO cron_config (key, value, title, descrption) VALUES
        ('enable_cron', '1', '是否启用', ''),
        ('secret_key', 'shared_lock_secret', '私钥', '')");
    $stmt = $pdo->prepare('INSERT INTO cron (cron_id, type, subject, loop_type, loop_daytime, cron_file, isopen, created_time, modified_time, next_time, data) VALUES (?, 0, ?, ?, ?, ?, 1, ?, ?, ?, ?)');
    $stmt->execute([1, '跨入口互斥测试任务', 'now', '0-0-5', 'CronHttpCliSharedLockTask', $now - 100, $now - 100, $now - 60, '']);

    // 启动真实 PHP 内置 HTTP 服务器
    $port = allocateFreeTcpPort();
    $serverCmd = sprintf(
        '%s -S 127.0.0.1:%d -t %s %s',
        escapeshellarg(PHP_BINARY),
        $port,
        escapeshellarg($tempRoot . '/public'),
        escapeshellarg($tempRoot . '/public/router.php')
    );
    $serverProc = proc_open($serverCmd, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $serverPipes);
    assertSharedLock(is_resource($serverProc), '无法启动内置 HTTP 服务器');
    waitForHttpServer($port);

    $httpUrl = "http://127.0.0.1:{$port}/api/cron/run?cron_secret_key=shared_lock_secret";

    // =========================================================================
    // 方向 A：真实 HTTP 入口持锁 -> 独立 CLI 进程调用 cron:run 必须报告锁冲突
    // =========================================================================
    touch($stateDir . '/pause.flag');
    @unlink($stateDir . '/started.flag');
    @unlink($stateDir . '/release.flag');
    @unlink($stateDir . '/exec_count.log');

    $httpWorkerPhp = 'echo @file_get_contents($argv[1]);';
    $httpClientCmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($httpWorkerPhp) . ' ' . escapeshellarg($httpUrl);
    $asyncProc = proc_open($httpClientCmd, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $asyncPipes);
    assertSharedLock(is_resource($asyncProc), '无法启动异步 HTTP 请求子进程');

    assertSharedLock(waitForFile($stateDir . '/started.flag', 10), 'HTTP 调度未在超时时间内进入测试任务');
    assertSharedLock(is_file($tempRoot . '/runtime/cron.lock'), 'HTTP 持锁期间根 runtime/cron.lock 必须存在');
    assertSharedLock(!file_exists($tempRoot . '/runtime/common/cron.lock'), 'HTTP 调度不得在 runtime/common/ 下生成独立 cron.lock');
    assertSharedLock(!file_exists($tempRoot . '/runtime/api/cron.lock'), 'HTTP 调度不得在 runtime/api/ 下生成独立 cron.lock');

    // 先将同一任务重置为到期，确保争用方是因为共享锁被拦截而非无到期任务
    $resetStmt = $pdo->prepare('UPDATE cron SET next_time = ? WHERE cron_id = 1');
    $resetStmt->execute([time() - 60]);

    // 在独立 CLI 进程执行 cron:run
    $cliOutLines = [];
    $cliExitCode = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tempRoot . '/think') . ' cron:run 2>&1', $cliOutLines, $cliExitCode);
    $cliOutput = implode("\n", $cliOutLines);
    assertSharedLock(
        strpos($cliOutput, '已存在文件锁 cron.lock') !== false,
        'HTTP 持锁期间独立 CLI 调度应报告锁冲突，实际输出: ' . $cliOutput
    );
    $execLinesDuringA = file($stateDir . '/exec_count.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    assertSharedLock(count($execLinesDuringA) === 1, 'HTTP 持锁期间 CLI 不得重复执行任务');

    // 确认持锁方在显式释放前仍在运行
    $statusBeforeReleaseA = proc_get_status($asyncProc);
    assertSharedLock(($statusBeforeReleaseA['running'] ?? false) === true, '方向 A 持锁 HTTP 进程在释放信号前必须仍在运行');

    // 释放门闩并等待 HTTP 完成
    touch($stateDir . '/release.flag');
    $httpResponseBody = stream_get_contents($asyncPipes[1]);
    fclose($asyncPipes[0]);
    fclose($asyncPipes[1]);
    fclose($asyncPipes[2]);
    proc_close($asyncProc);
    $asyncProc = null;
    $asyncPipes = [];

    $httpJsonA = json_decode((string) $httpResponseBody, true);
    assertSharedLock(
        is_array($httpJsonA) && ($httpJsonA['msg'] ?? '') === 'Cron status: finish',
        '释放门闩后 HTTP 调度应正常完成，实际响应: ' . (string) $httpResponseBody
    );

    // =========================================================================
    // 方向 B：独立 CLI 进程持锁 -> 真实 HTTP 入口必须报告锁冲突
    // =========================================================================
    $resetStmt = $pdo->prepare('UPDATE cron SET next_time = ? WHERE cron_id = 1');
    $resetStmt->execute([time() - 60]);
    @unlink($stateDir . '/started.flag');
    @unlink($stateDir . '/release.flag');

    $cliHolderCmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tempRoot . '/think') . ' cron:run';
    $asyncProc = proc_open($cliHolderCmd, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $asyncPipes);
    assertSharedLock(is_resource($asyncProc), '无法启动异步 CLI 调度子进程');

    assertSharedLock(waitForFile($stateDir . '/started.flag', 10), 'CLI 调度未在超时时间内进入测试任务');
    assertSharedLock(is_file($tempRoot . '/runtime/cron.lock'), 'CLI 持锁期间根 runtime/cron.lock 必须存在');

    // 先将同一任务重置为到期，确保 HTTP 争用方是因为共享锁被拦截而非无到期任务
    $resetStmt->execute([time() - 60]);

    $httpConflictBody = @file_get_contents($httpUrl);
    $httpJsonB = json_decode((string) $httpConflictBody, true);
    assertSharedLock(
        is_array($httpJsonB) && ($httpJsonB['used_time'] ?? -1) === 0 && ($httpJsonB['msg'] ?? '') === 'Cron is Locked',
        'CLI 持锁期间真实 HTTP 入口应返回 Cron is Locked，实际响应: ' . (string) $httpConflictBody
    );
    $execLinesDuringB = file($stateDir . '/exec_count.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    assertSharedLock(count($execLinesDuringB) === 2, 'CLI 持锁期间 HTTP 不得重复执行任务');

    // 确认持锁方在显式释放前仍在运行
    $statusBeforeReleaseB = proc_get_status($asyncProc);
    assertSharedLock(($statusBeforeReleaseB['running'] ?? false) === true, '方向 B 持锁 CLI 进程在释放信号前必须仍在运行');

    // 释放门闩并等待 CLI 完成
    touch($stateDir . '/release.flag');
    $cliStdout = stream_get_contents($asyncPipes[1]);
    $cliStderr = stream_get_contents($asyncPipes[2]);
    fclose($asyncPipes[0]);
    fclose($asyncPipes[1]);
    fclose($asyncPipes[2]);
    $cliHolderExit = proc_close($asyncProc);
    $asyncProc = null;
    $asyncPipes = [];

    assertSharedLock(
        $cliHolderExit === 0 && strpos((string) $cliStdout, 'Cron status: finish') !== false,
        '释放门闩后 CLI 调度应正常完成，实际输出: ' . $cliStdout . ' stderr: ' . $cliStderr
    );
    assertSharedLock(
        !file_exists($tempRoot . '/runtime/common/cron.lock') && !file_exists($tempRoot . '/runtime/api/cron.lock'),
        '整个过程结束后 runtime/common/cron.lock 与 runtime/api/cron.lock 均不应存在'
    );

    echo "cron_http_cli_shared_lock_test passed\n";
} catch (\Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    if (is_dir($stateDir)) {
        @touch($stateDir . '/release.flag');
    }
    if (is_resource($asyncProc)) {
        foreach ($asyncPipes as $pipe) {
            if (is_resource($pipe)) {
                @fclose($pipe);
            }
        }
        @proc_terminate($asyncProc);
        @proc_close($asyncProc);
    }
    if (is_resource($serverProc)) {
        foreach ($serverPipes as $pipe) {
            if (is_resource($pipe)) {
                @fclose($pipe);
            }
        }
        @proc_terminate($serverProc);
        @proc_close($serverProc);
    }
    removeTempDirSafely($tempRoot);
}

if ($exitCode !== 0) {
    exit($exitCode);
}
