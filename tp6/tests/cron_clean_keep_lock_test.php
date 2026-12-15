<?php

use app\api\controller\Cron as ApiCron;
use app\common\command\cron\Clean;
use app\common\command\cron\Run;
use app\common\cronscript\CronScript;
use app\common\model\cron\CronConfigModel;
use app\common\model\cron\CronModel;
use app\common\model\cron\CronSchedulingLogModel;
use app\common\service\cron\CronService;
use think\App;
use think\console\Input;
use think\console\Output;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;
use think\Request;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

/**
 * cron:clean 保留锁文件测试任务脚本
 */
class CronCleanKeepLockTestTask extends CronScript
{
    /**
     * @var int 任务执行次数
     */
    public static int $executedCount = 0;

    /**
     * 执行测试任务
     *
     * @param mixed $cronId 任务 ID
     * @return array
     */
    public function run($cronId): array
    {
        self::$executedCount++;
        return self::createReturn(true, ['cron_id' => $cronId]);
    }
}

/**
 * 断言条件成立
 *
 * @param bool   $condition 条件表达式
 * @param string $message   失败提示
 * @return void
 */
function assertCronCleanKeepLock(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$tp6Root = dirname(__DIR__);
$tempRoot = sys_get_temp_dir() . '/ztbcms_cron_clean_test_' . uniqid('', true);
$tempProjectRoot = $tempRoot . '/project';
$tempRuntimeDir = $tempProjectRoot . '/runtime';
$tempCacheDir = $tempRoot . '/cache';

$app = null;
$originalDbConfig = null;
$originalCacheConfig = null;
$holderProcess = null;
$holderPipes = [];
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
    // 1. 源码核查：Clean.php 不得包含删除锁文件逻辑
    $cleanSource = file_get_contents($tp6Root . '/app/common/command/cron/Clean.php');
    assertCronCleanKeepLock(
        is_string($cleanSource) && strpos($cleanSource, 'unlink(') === false,
        'Clean.php 不得调用 unlink() 删除锁文件'
    );

    // 2. 在 try 块内创建隔离的临时项目目录（含独立 runtime 与 CLI 入口），避免初始化失败返回 0
    if (!mkdir($tempRuntimeDir, 0777, true) && !is_dir($tempRuntimeDir)) {
        throw new RuntimeException('无法创建临时 runtime 目录: ' . $tempRuntimeDir);
    }
    if (!mkdir($tempCacheDir, 0777, true) && !is_dir($tempCacheDir)) {
        throw new RuntimeException('无法创建临时缓存目录: ' . $tempCacheDir);
    }
    symlink($tp6Root . '/app', $tempProjectRoot . '/app');
    symlink($tp6Root . '/config', $tempProjectRoot . '/config');
    symlink($tp6Root . '/vendor', $tempProjectRoot . '/vendor');
    file_put_contents($tempProjectRoot . '/.env', "APP_DEBUG = false\n");

    $isolatedThinkCode = sprintf(
        "<?php\nnamespace think;\nrequire %s;\n(new App(%s))->console->run();\n",
        var_export($tp6Root . '/vendor/autoload.php', true),
        var_export($tempProjectRoot, true)
    );
    file_put_contents($tempProjectRoot . '/think', $isolatedThinkCode);

    $app = new App($tempProjectRoot);
    $app->initialize();
    $originalDbConfig = Config::get('database');
    $originalCacheConfig = Config::get('cache');

    Config::set([
        'default' => 'cron_clean_test',
        'auto_timestamp' => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections' => [
            'cron_clean_test' => [
                'type' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    configureIsolatedTestFileCache($tempCacheDir);
    Cache::clear();

    Db::execute('CREATE TABLE cron_config (
        key VARCHAR(32) NOT NULL DEFAULT "",
        value VARCHAR(256) NOT NULL DEFAULT "",
        title VARCHAR(32) NOT NULL DEFAULT "",
        descrption VARCHAR(32) NOT NULL DEFAULT ""
    )');
    Db::execute('CREATE TABLE cron (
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
    Db::execute('CREATE TABLE cron_scheduling_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        start_time INTEGER NOT NULL,
        end_time INTEGER NOT NULL,
        use_time INTEGER NOT NULL,
        error_count INTEGER NOT NULL,
        cron_count INTEGER NOT NULL
    )');
    Db::execute('CREATE TABLE cron_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        cron_id INTEGER NOT NULL DEFAULT 0,
        start_time INTEGER NOT NULL DEFAULT 0,
        end_time INTEGER NOT NULL DEFAULT 0,
        result INTEGER NOT NULL DEFAULT 0,
        use_time INTEGER NOT NULL DEFAULT 0,
        result_msg TEXT
    )');

    $now = time();
    Db::name('cron_config')->insertAll([
        ['key' => CronConfigModel::KEY_ENABLE_CRON, 'value' => (string) CronConfigModel::ENABLE_YES, 'title' => '是否启用', 'descrption' => ''],
        ['key' => CronConfigModel::KEY_ENABLE_SECRET_KEY, 'value' => 'clean_test_secret', 'title' => '私钥', 'descrption' => ''],
    ]);
    Db::name('cron')->insert([
        'cron_id' => 1,
        'type' => 0,
        'subject' => '清理锁兼容性测试任务',
        'loop_type' => 'now',
        'loop_daytime' => '0-0-5',
        'cron_file' => CronCleanKeepLockTestTask::class,
        'isopen' => CronModel::OPEN_STATUS_ON,
        'created_time' => $now - 100,
        'modified_time' => $now - 100,
        'next_time' => $now - 60,
        'data' => '',
    ]);

    $lockfile = runtime_path() . 'cron.lock';
    assertCronCleanKeepLock(
        $lockfile === $tempRuntimeDir . DIRECTORY_SEPARATOR . 'cron.lock',
        '测试 runtime 应隔离在临时目录下，实际: ' . $lockfile
    );

    // 3. 启动独立子进程在临时 runtime 中对 cron.lock 持排他锁（收到退出信号后不手动解锁直接退出，验证内核自动释放锁）
    $workerPhp = sprintf(
        '$h = fopen(%s, "c+"); if (!$h || !flock($h, LOCK_EX | LOCK_NB)) { echo "FAIL\n"; exit(2); } echo "LOCKED\n"; fflush(STDOUT); fgets(STDIN); exit(0);',
        var_export($lockfile, true)
    );
    $cmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($workerPhp);
    $holderProcess = proc_open($cmd, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $holderPipes);
    assertCronCleanKeepLock(is_resource($holderProcess), '未能启动持锁测试子进程');

    $readyLine = fgets($holderPipes[1]);
    assertCronCleanKeepLock(
        is_string($readyLine) && trim($readyLine) === 'LOCKED',
        '持锁子进程未能获取锁: ' . var_export($readyLine, true)
    );
    clearstatcache(true, $lockfile);
    assertCronCleanKeepLock(is_file($lockfile), '持锁期间 cron.lock 必须存在');
    $inodeBeforeClean = fileinode($lockfile);
    assertCronCleanKeepLock(is_int($inodeBeforeClean), '应能获取 cron.lock 的 inode');

    // 4. 持锁期间通过带超时保护的隔离 CLI 子进程先执行 cron:clean（防止阻塞挂死），再校验进程内调用
    $cliCleanProc = proc_open(
        escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tempProjectRoot . '/think') . ' cron:clean',
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $cliCleanPipes
    );
    assertCronCleanKeepLock(is_resource($cliCleanProc), '未能启动 cron:clean 子进程');
    fclose($cliCleanPipes[0]);
    $cliCleanDeadline = microtime(true) + 5.0;
    $cliCleanRunning = true;
    while (microtime(true) < $cliCleanDeadline) {
        $procStatus = proc_get_status($cliCleanProc);
        if (!($procStatus['running'] ?? false)) {
            $cliCleanRunning = false;
            break;
        }
        usleep(50000);
    }
    if ($cliCleanRunning) {
        @proc_terminate($cliCleanProc);
        @fclose($cliCleanPipes[1]);
        @fclose($cliCleanPipes[2]);
        @proc_close($cliCleanProc);
        throw new RuntimeException('持锁期间 cron:clean 在 5 秒内未退出，疑似阻塞等锁');
    }
    $cliCleanOut = stream_get_contents($cliCleanPipes[1]);
    $cliCleanErr = stream_get_contents($cliCleanPipes[2]);
    fclose($cliCleanPipes[1]);
    fclose($cliCleanPipes[2]);
    $cliCleanExit = proc_close($cliCleanProc);
    assertCronCleanKeepLock(
        $cliCleanExit === 0 && strpos((string) $cliCleanOut, '已清理完成') !== false,
        '持锁期间隔离 CLI 调用 cron:clean 应快速退出并输出兼容信息，exit=' . $cliCleanExit . ' out=' . $cliCleanOut . ' err=' . $cliCleanErr
    );

    $cleanCmd = new Clean();
    $cleanCmd->setApp($app);
    $cleanOutput = new Output('buffer');
    $cleanExitCode = $cleanCmd->run(new Input([]), $cleanOutput);
    $cleanOutText = $cleanOutput->fetch();
    assertCronCleanKeepLock($cleanExitCode === 0, 'cron:clean 应返回退出码 0，实际: ' . $cleanExitCode);
    assertCronCleanKeepLock(strpos($cleanOutText, '已清理完成') !== false, 'cron:clean 应保持兼容输出提示');

    clearstatcache(true, $lockfile);
    assertCronCleanKeepLock(is_file($lockfile), '执行 cron:clean 后 cron.lock 必须仍然存在');
    assertCronCleanKeepLock(
        fileinode($lockfile) === $inodeBeforeClean,
        '执行 cron:clean 后 cron.lock 的 inode 不得发生变化'
    );

    // 5. 持锁期间执行调度（Service、Run 命令与 Web 入口）均应仍报告锁冲突，任务不得执行
    CronCleanKeepLockTestTask::$executedCount = 0;

    $serviceLocked = CronService::runScheduler(['check_secret' => false]);
    assertCronCleanKeepLock(
        ($serviceLocked['status'] ?? true) === false && (($serviceLocked['data']['reason'] ?? '') === CronService::STATUS_LOCKED),
        'cron:clean 后持锁期间 CronService 仍应互斥返回 locked'
    );

    $runCmd = new Run();
    $runCmd->setApp($app);
    $runLockedOut = new Output('buffer');
    $runCmd->run(new Input([]), $runLockedOut);
    $runLockedText = $runLockedOut->fetch();
    assertCronCleanKeepLock(
        strpos($runLockedText, '已存在文件锁 cron.lock') !== false,
        'cron:clean 后持锁期间 cron:run 仍应输出锁冲突，实际: ' . $runLockedText
    );

    $controller = new ApiCron($app);
    $webReq = new Request();
    $webReq->withServer(['REQUEST_METHOD' => 'GET'])->withGet(['cron_secret_key' => 'clean_test_secret']);
    $webLockedData = $controller->run($webReq)->getData();
    assertCronCleanKeepLock(
        ($webLockedData['msg'] ?? '') === 'Cron is Locked',
        'cron:clean 后持锁期间 Web 调度仍应返回 Cron is Locked'
    );
    assertCronCleanKeepLock(CronCleanKeepLockTestTask::$executedCount === 0, '持锁期间任务不得被并发执行');
    assertCronCleanKeepLock(CronSchedulingLogModel::count() === 0, '持锁拦截期间不得产生调度日志');

    // 6. 让持锁子进程直接退出（不手动调用 LOCK_UN/fclose），验证内核释放锁后保留原 inode 且恢复正常调度
    fwrite($holderPipes[0], "exit\n");
    fclose($holderPipes[0]);
    fclose($holderPipes[1]);
    fclose($holderPipes[2]);
    $holderExit = proc_close($holderProcess);
    $holderProcess = null;
    $holderPipes = [];
    assertCronCleanKeepLock($holderExit === 0, '持锁子进程应正常退出');

    clearstatcache(true, $lockfile);
    assertCronCleanKeepLock(
        is_file($lockfile) && fileinode($lockfile) === $inodeBeforeClean,
        '持锁进程退出后 cron.lock 应仍保留原文件与原 inode'
    );

    $runAfterOut = new Output('buffer');
    $runCmd->run(new Input([]), $runAfterOut);
    $runAfterText = $runAfterOut->fetch();
    assertCronCleanKeepLock(
        strpos($runAfterText, 'Cron status: finish') !== false,
        '持锁进程退出后 cron:run 应恢复正常调度，实际: ' . $runAfterText
    );
    assertCronCleanKeepLock(CronCleanKeepLockTestTask::$executedCount === 1, '持锁进程退出后应正常执行 1 次到期任务');
    assertCronCleanKeepLock(CronSchedulingLogModel::count() === 1, '恢复调度后应写入 1 条调度日志');

    echo "cron_clean_keep_lock_test passed\n";
} catch (\Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    if (is_resource($holderProcess)) {
        foreach ($holderPipes as $pipe) {
            if (is_resource($pipe)) {
                @fclose($pipe);
            }
        }
        @proc_terminate($holderProcess);
        @proc_close($holderProcess);
    }
    if (is_array($originalDbConfig)) {
        Config::set($originalDbConfig, 'database');
    }
    if (is_array($originalCacheConfig)) {
        Config::set($originalCacheConfig, 'cache');
    }
    restore_error_handler();
    if (is_dir($tempRoot)) {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tempRoot, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isLink() || !$item->isDir()) {
                @unlink($item->getPathname());
            } else {
                @rmdir($item->getPathname());
            }
        }
        @rmdir($tempRoot);
    }
}

if ($exitCode !== 0) {
    exit($exitCode);
}
