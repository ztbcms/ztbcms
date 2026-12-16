<?php

use app\api\controller\Cron as ApiCron;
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
use think\response\Json;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

/**
 * 计划任务调度测试脚本类
 */
class CronServiceTestDummyTask extends CronScript
{
    /**
     * @var array 已执行的任务 ID 顺序
     */
    public static array $executedCronIds = [];

    /**
     * 执行测试任务
     *
     * @param int $cronId 任务 ID
     * @return array
     */
    public function run($cronId): array
    {
        self::$executedCronIds[] = (int) $cronId;
        return ['status' => true, 'cron_id' => $cronId];
    }
}

$tp6Root = dirname(__DIR__);
$tempRoot = sys_get_temp_dir() . '/ztbcms_cron_flock_test_' . uniqid('', true);
$tempProjectRoot = $tempRoot . '/project';
$tempRuntimeDir = $tempProjectRoot . '/runtime';
$tempCacheDir = $tempRoot . '/cache';
mkdir($tempRuntimeDir, 0777, true);
mkdir($tempCacheDir, 0777, true);
symlink($tp6Root . '/app', $tempProjectRoot . '/app');
symlink($tp6Root . '/config', $tempProjectRoot . '/config');
symlink($tp6Root . '/vendor', $tempProjectRoot . '/vendor');

$app = new App($tempProjectRoot);
$app->initialize();

error_reporting(E_ALL);

set_error_handler(
    /**
     * 将 PHP 警告与提示转换为异常
     *
     * @param int $severity 错误级别
     * @param string $message 错误信息
     * @param string $file 错误文件
     * @param int $line 错误行号
     * @return bool
     */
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
function assertCronFlockLock(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$originalDbConfig = Config::get('database');
$originalCacheConfig = Config::get('cache');

$holderProcess = null;
$holderPipes = [];
$exitCode = 0;

try {
    // 1. 隔离临时项目根（root_path('runtime')）、缓存目录与内存 SQLite 数据库

    Config::set([
        'default' => 'cron_flock_test',
        'auto_timestamp' => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections' => [
            'cron_flock_test' => [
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

    Db::name('cron_config')->insertAll([
        ['key' => CronConfigModel::KEY_ENABLE_CRON, 'value' => (string) CronConfigModel::ENABLE_YES, 'title' => '是否启用', 'descrption' => ''],
        ['key' => CronConfigModel::KEY_ENABLE_SECRET_KEY, 'value' => 'test_secret', 'title' => '私钥', 'descrption' => ''],
    ]);

    // 2. 源码检查：确保调度与 flock 锁机制统一收口在 CronService，且 ApiCron/Run 委托给 CronService
    $serviceSource = file_get_contents(dirname(__DIR__) . '/app/common/service/cron/CronService.php');
    $apiCronSource = file_get_contents(dirname(__DIR__) . '/app/api/controller/Cron.php');
    $runSource = file_get_contents(dirname(__DIR__) . '/app/common/command/cron/Run.php');

    assertCronFlockLock(
        is_string($serviceSource) && strpos($serviceSource, 'flock($lockHandle, LOCK_EX | LOCK_NB, $wouldBlock)') !== false,
        'CronService.php 必须使用 flock($lockHandle, LOCK_EX | LOCK_NB, $wouldBlock) 区分竞争与系统错误'
    );
    assertCronFlockLock(
        strpos($serviceSource, 'flock($lockHandle, LOCK_UN)') !== false,
        'CronService.php 必须在 finally 中调用 flock($lockHandle, LOCK_UN)'
    );
    assertCronFlockLock(
        strpos($serviceSource, 'unlink($lockfile)') === false,
        'CronService.php 不应 unlink 锁文件以免造成 inode 竞态'
    );
    assertCronFlockLock(
        strpos($serviceSource, "root_path('runtime') . 'cron.lock'") !== false
        && strpos($serviceSource, "runtime_path() . 'cron.lock'") === false,
        'CronService.php 必须使用 root_path(\'runtime\') 共享锁路径而非受 MultiApp 影响的 runtime_path()'
    );
    foreach (['Cron.php' => $apiCronSource, 'Run.php' => $runSource] as $filename => $source) {
        assertCronFlockLock(
            is_string($source) && strpos($source, 'CronService::runScheduler(') !== false,
            "{$filename} 必须复用 CronService::runScheduler"
        );
        assertCronFlockLock(
            strpos($source, 'flock(') === false && strpos($source, 'CronSchedulingLogModel') === false,
            "{$filename} 不应保留重复的锁处理或调度日志写入逻辑"
        );
    }

    $lockfile = CronService::getLockFilePath();
    assertCronFlockLock(
        $lockfile === $tempRuntimeDir . DIRECTORY_SEPARATOR . 'cron.lock',
        'CronService::getLockFilePath() 应指向根 runtime 目录下的 cron.lock，实际: ' . $lockfile
    );

    // 3. 模拟进程被 kill 后残留 cron.lock 文件（文件存在但未持 flock 锁），不应阻塞调度
    file_put_contents($lockfile, 'stale-lock-from-killed-process');
    assertCronFlockLock(file_exists($lockfile), '前置测试条件：残留锁文件应存在');

    $controller = new ApiCron($app);
    $callWebCron = static function ($secretKey) use ($controller): Json {
        $req = new Request();
        $req->withServer(['REQUEST_METHOD' => 'GET'])->withGet(['cron_secret_key' => $secretKey]);
        return $controller->run($req);
    };
    $resp1 = $callWebCron('test_secret');
    assertCronFlockLock($resp1 instanceof Json, 'Web 调度入口应返回 Json');
    $data1 = $resp1->getData();
    assertCronFlockLock(
        ($data1['msg'] ?? '') === 'Cron status: finish',
        '残留未加锁的 cron.lock 不应阻塞 Web 调度，实际返回: ' . ($data1['msg'] ?? '')
    );

    $command = new Run();
    $command->setApp($app);
    $output1 = new Output('buffer');
    $command->run(new Input([]), $output1);
    $cmdOut1 = $output1->fetch();
    assertCronFlockLock(
        strpos($cmdOut1, 'Cron status: finish') !== false,
        '残留未加锁的 cron.lock 不应阻塞 cron:run 命令，实际输出: ' . $cmdOut1
    );
    assertCronFlockLock(CronSchedulingLogModel::count() === 2, '两次调度应各写入 1 条调度日志');

    // 4. 启动独立子进程对 cron.lock 持有排他锁，验证真实跨进程并发互斥
    $workerPhp = sprintf(
        '$h = fopen(%s, "c+"); if (!$h || !flock($h, LOCK_EX | LOCK_NB)) { echo "FAIL\n"; exit(2); } echo "LOCKED\n"; fflush(STDOUT); fgets(STDIN); flock($h, LOCK_UN); fclose($h);',
        var_export($lockfile, true)
    );
    $cmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($workerPhp);
    $descriptorSpec = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $holderProcess = proc_open($cmd, $descriptorSpec, $holderPipes);
    assertCronFlockLock(is_resource($holderProcess), '未能启动持锁测试子进程');

    $readyLine = fgets($holderPipes[1]);
    assertCronFlockLock(
        is_string($readyLine) && trim($readyLine) === 'LOCKED',
        '持锁子进程未能成功获取 flock 排他锁: ' . var_export($readyLine, true)
    );

    $respLocked = $callWebCron('test_secret');
    $dataLocked = $respLocked->getData();
    assertCronFlockLock(
        ($dataLocked['used_time'] ?? -1) === 0 && ($dataLocked['msg'] ?? '') === 'Cron is Locked',
        '并发持锁期间 Web 调度应返回 Cron is Locked，实际: ' . json_encode($dataLocked, JSON_UNESCAPED_UNICODE)
    );

    $outputLocked = new Output('buffer');
    $command->run(new Input([]), $outputLocked);
    $cmdOutLocked = $outputLocked->fetch();
    assertCronFlockLock(
        strpos($cmdOutLocked, '已存在文件锁 cron.lock') !== false,
        '并发持锁期间 cron:run 应输出锁冲突提示，实际: ' . $cmdOutLocked
    );
    assertCronFlockLock(CronSchedulingLogModel::count() === 2, '被锁拦截的调度不应新增日志记录');

    // 5. 通知子进程释放锁并退出后，两个入口均恢复正常执行
    fwrite($holderPipes[0], "release\n");
    fclose($holderPipes[0]);
    fclose($holderPipes[1]);
    fclose($holderPipes[2]);
    $exitCode = proc_close($holderProcess);
    $holderProcess = null;
    $holderPipes = [];
    assertCronFlockLock($exitCode === 0, '持锁子进程应正常退出，退出码: ' . $exitCode);

    $respAfter = $callWebCron('test_secret');
    $dataAfter = $respAfter->getData();
    assertCronFlockLock(
        ($dataAfter['msg'] ?? '') === 'Cron status: finish',
        '锁释放后 Web 调度应恢复正常，实际: ' . ($dataAfter['msg'] ?? '')
    );

    $outputAfter = new Output('buffer');
    $command->run(new Input([]), $outputAfter);
    $cmdOutAfter = $outputAfter->fetch();
    assertCronFlockLock(
        strpos($cmdOutAfter, 'Cron status: finish') !== false,
        '锁释放后 cron:run 应恢复正常，实际: ' . $cmdOutAfter
    );
    assertCronFlockLock(CronSchedulingLogModel::count() === 4, '锁释放后两次调度应累计写入 4 条调度日志');

    // 6. 验证 Web 私钥拦截与计划任务停用状态
    $respBadSecret = $callWebCron('wrong_secret');
    $badSecretData = $respBadSecret->getData();
    assertCronFlockLock(
        ($badSecretData['used_time'] ?? -1) === 0 && ($badSecretData['msg'] ?? '') === 'Secret key invalidated',
        'Web 私钥错误应返回 Secret key invalidated，实际: ' . json_encode($badSecretData, JSON_UNESCAPED_UNICODE)
    );

    Db::name('cron_config')
        ->where('key', CronConfigModel::KEY_ENABLE_CRON)
        ->update(['value' => '0']);

    $respDisabled = $callWebCron('test_secret');
    $disabledData = $respDisabled->getData();
    assertCronFlockLock(
        ($disabledData['msg'] ?? '') === 'Cron status: stop',
        '停用后 Web 调度应返回 Cron status: stop，实际: ' . ($disabledData['msg'] ?? '')
    );

    $outputDisabled = new Output('buffer');
    $command->run(new Input([]), $outputDisabled);
    $cmdOutDisabled = $outputDisabled->fetch();
    assertCronFlockLock(
        strpos($cmdOutDisabled, '计划任务功能已关闭') !== false,
        '停用后 cron:run 应提示功能已关闭，实际: ' . $cmdOutDisabled
    );

    // 7. 恢复启用并验证到期任务实际调度、进度输出与不遗漏小 ID 任务
    Db::name('cron_config')
        ->where('key', CronConfigModel::KEY_ENABLE_CRON)
        ->update(['value' => (string) CronConfigModel::ENABLE_YES]);

    $now = time();
    Db::name('cron')->insertAll([
        [
            'cron_id' => 1,
            'type' => 0,
            'subject' => '小ID晚到期任务',
            'loop_type' => 'now',
            'loop_daytime' => '0-0-5',
            'cron_file' => CronServiceTestDummyTask::class,
            'isopen' => CronModel::OPEN_STATUS_ON,
            'created_time' => $now - 100,
            'modified_time' => $now - 100,
            'next_time' => $now - 10,
            'data' => '',
        ],
        [
            'cron_id' => 2,
            'type' => 0,
            'subject' => '大ID早到期任务',
            'loop_type' => 'now',
            'loop_daytime' => '0-0-5',
            'cron_file' => CronServiceTestDummyTask::class,
            'isopen' => CronModel::OPEN_STATUS_ON,
            'created_time' => $now - 100,
            'modified_time' => $now - 100,
            'next_time' => $now - 60,
            'data' => '',
        ],
    ]);

    CronServiceTestDummyTask::$executedCronIds = [];
    $outputProgress = new Output('buffer');
    $command->run(new Input(['-p', '1']), $outputProgress);
    $cmdOutProgress = $outputProgress->fetch();

    assertCronFlockLock(
        CronServiceTestDummyTask::$executedCronIds === [2, 1],
        '调度应按 next_time ASC 顺序执行全部到期任务且不遗漏小 ID 任务，实际顺序: ' . json_encode(CronServiceTestDummyTask::$executedCronIds)
    );
    assertCronFlockLock(
        strpos($cmdOutProgress, 'Processing:' . CronServiceTestDummyTask::class) !== false
        && strpos($cmdOutProgress, 'Processed :' . CronServiceTestDummyTask::class) !== false,
        '传 -p 1 时 cron:run 应输出进度信息，实际: ' . $cmdOutProgress
    );
    assertCronFlockLock(
        strpos($cmdOutProgress, '"total_amount":2') !== false && strpos($cmdOutProgress, '"error_amount":0') !== false,
        'cron:run 输出 JSON 应统计 total_amount=2 与 error_amount=0，实际: ' . $cmdOutProgress
    );
    assertCronFlockLock(
        (int) Db::name('cron')->where('cron_id', 1)->value('next_time') > $now
        && (int) Db::name('cron')->where('cron_id', 2)->value('next_time') > $now,
        '两个到期任务执行后 next_time 应被推进至未来时间'
    );
    assertCronFlockLock(
        (int) Db::name('cron_log')->count() === 2,
        '两个到期任务应写入 2 条 cron_log 执行日志'
    );

    // 8. 跨账号只读锁文件（0444）兼容性：持锁期间冲突，释放后回退只读句柄可加锁执行
    chmod($lockfile, 0444);
    clearstatcache(true, $lockfile);
    if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
        $probeWrite = @fopen($lockfile, 'c+');
        assertCronFlockLock($probeWrite === false, '非 root 账号下 0444 锁文件应无法以 c+ 打开，确保命中只读回退分支');
    }
    $roHolderPhp = sprintf(
        '$h = fopen(%s, "rb"); if (!$h || !flock($h, LOCK_EX | LOCK_NB)) { echo "FAIL\n"; exit(2); } echo "LOCKED\n"; fflush(STDOUT); fgets(STDIN); flock($h, LOCK_UN); fclose($h);',
        var_export($lockfile, true)
    );
    $holderProcess = proc_open(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($roHolderPhp), $descriptorSpec, $holderPipes);
    assertCronFlockLock(is_resource($holderProcess), '未能启动只读锁测试子进程');
    $roReady = fgets($holderPipes[1]);
    assertCronFlockLock(is_string($roReady) && trim($roReady) === 'LOCKED', '只读锁测试子进程获取锁失败');

    $roWebLocked = $callWebCron('test_secret')->getData();
    assertCronFlockLock(
        ($roWebLocked['msg'] ?? '') === 'Cron is Locked',
        '只读锁文件持锁期间 Web 应返回 Cron is Locked，实际: ' . json_encode($roWebLocked, JSON_UNESCAPED_UNICODE)
    );
    $roCliOut = new Output('buffer');
    $command->run(new Input([]), $roCliOut);
    assertCronFlockLock(
        strpos($roCliOut->fetch(), '已存在文件锁 cron.lock') !== false,
        '只读锁文件持锁期间 CLI 应报告锁冲突'
    );

    fwrite($holderPipes[0], "release\n");
    fclose($holderPipes[0]);
    fclose($holderPipes[1]);
    fclose($holderPipes[2]);
    $roExit = proc_close($holderProcess);
    $holderProcess = null;
    $holderPipes = [];
    assertCronFlockLock($roExit === 0, '只读锁子进程应正常退出');

    $roWebAfter = $callWebCron('test_secret')->getData();
    assertCronFlockLock(($roWebAfter['msg'] ?? '') === 'Cron status: finish', '只读锁释放后 Web 应正常调度');
    $roCliAfter = new Output('buffer');
    $command->run(new Input([]), $roCliAfter);
    assertCronFlockLock(strpos($roCliAfter->fetch(), 'Cron status: finish') !== false, '只读锁释放后 CLI 应正常调度');
    @chmod($lockfile, 0644);

    // 9. 使用同名目录模拟锁文件不可打开（不依赖系统账号权限），验证返回 STATUS_LOCK_ERROR（HTTP 500 / CLI 退出码 1）
    @unlink($lockfile);
    mkdir($lockfile, 0755);
    try {
        $errRes = CronService::runScheduler(['check_secret' => false]);
        assertCronFlockLock(
            ($errRes['status'] ?? true) === false && (($errRes['data']['reason'] ?? '') === CronService::STATUS_LOCK_ERROR),
            '锁文件不可打开时应返回 STATUS_LOCK_ERROR，实际: ' . json_encode($errRes, JSON_UNESCAPED_UNICODE)
        );
        $errResp = $callWebCron('test_secret');
        assertCronFlockLock(
            $errResp->getCode() === 500 && (($errResp->getData()['msg'] ?? '') === 'Cron lock file unavailable'),
            '锁文件不可打开时 Web 应返回 500 与 Cron lock file unavailable'
        );
        $errCliOut = new Output('buffer');
        $errCliCode = $command->run(new Input([]), $errCliOut);
        $errCliText = $errCliOut->fetch();
        assertCronFlockLock(
            $errCliCode === 1 && strpos($errCliText, '无法打开调度锁文件 cron.lock') !== false,
            '锁文件不可打开时 CLI 应返回退出码 1 并提示错误，实际 code=' . $errCliCode . ' out=' . $errCliText
        );
    } finally {
        @rmdir($lockfile);
    }

    // 10. 验证文件已打开但 flock() 返回系统错误（would_block=0）时返回 STATUS_LOCK_ERROR 而非误报锁冲突
    $flockFailScript = <<<'PHP'
namespace app\common\service\cron {
    function flock($handle, int $operation, &$wouldBlock = null): bool
    {
        if ($operation === (LOCK_EX | LOCK_NB)) {
            $wouldBlock = 0;
            return false;
        }
        return \flock($handle, $operation, $wouldBlock);
    }
}
namespace {
    require %s;
    $app = new \think\App(%s);
    $app->initialize();
    \think\facade\Config::set([
        'default' => 'flock_err',
        'auto_timestamp' => false,
        'connections' => ['flock_err' => ['type' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'fields_strict' => true]],
    ], 'database');
    \think\facade\Db::execute('CREATE TABLE cron_config (key VARCHAR(32) NOT NULL DEFAULT "", value VARCHAR(256) NOT NULL DEFAULT "", title VARCHAR(32) NOT NULL DEFAULT "", descrption VARCHAR(32) NOT NULL DEFAULT "")');
    \think\facade\Db::name('cron_config')->insertAll([
        ['key' => 'enable_cron', 'value' => '1', 'title' => '', 'descrption' => ''],
        ['key' => 'secret_key', 'value' => 'test_secret', 'title' => '', 'descrption' => ''],
    ]);
    $res = \app\common\service\cron\CronService::runScheduler(['check_secret' => false]);
    if (($res['status'] ?? true) !== false || (($res['data']['reason'] ?? '') !== \app\common\service\cron\CronService::STATUS_LOCK_ERROR)) {
        fwrite(STDERR, 'runScheduler mismatch: ' . json_encode($res));
        exit(2);
    }
    $webReq = new \think\Request();
    $webReq->withServer(['REQUEST_METHOD' => 'GET'])->withGet(['cron_secret_key' => 'test_secret']);
    $webResp = (new \app\api\controller\Cron($app))->run($webReq);
    if ($webResp->getCode() !== 500 || (($webResp->getData()['msg'] ?? '') !== 'Cron lock file unavailable')) {
        fwrite(STDERR, 'web mismatch: ' . $webResp->getCode() . ' ' . json_encode($webResp->getData()));
        exit(3);
    }
    $cmd = new \app\common\command\cron\Run();
    $cmd->setApp($app);
    $out = new \think\console\Output('buffer');
    $code = $cmd->run(new \think\console\Input([]), $out);
    if ($code !== 1 || strpos($out->fetch(), '无法打开调度锁文件 cron.lock') === false) {
        fwrite(STDERR, 'cli mismatch: ' . $code . ' ' . $out->fetch());
        exit(4);
    }
    echo "FLOCK_ERR_OK\n";
}
PHP;
    $flockFailCode = sprintf($flockFailScript, var_export($tp6Root . '/vendor/autoload.php', true), var_export($tempProjectRoot, true));
    $flockFailFile = $tempRoot . '/flock_fail_probe.php';
    file_put_contents($flockFailFile, "<?php\n" . $flockFailCode);
    $probeOutLines = [];
    $probeExit = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($flockFailFile) . ' 2>&1', $probeOutLines, $probeExit);
    $probeOut = implode("\n", $probeOutLines);
    assertCronFlockLock(
        $probeExit === 0 && strpos($probeOut, 'FLOCK_ERR_OK') !== false,
        'flock would_block=0 系统错误应被识别为 STATUS_LOCK_ERROR，实际 exit=' . $probeExit . ' out=' . $probeOut
    );

    echo "cron_flock_lock_test passed\n";
} catch (\Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    if (is_resource($holderProcess)) {
        foreach ($holderPipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        proc_terminate($holderProcess);
        proc_close($holderProcess);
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
                unlink($item->getPathname());
            } else {
                rmdir($item->getPathname());
            }
        }
        rmdir($tempRoot);
    }
}

if ($exitCode !== 0) {
    exit($exitCode);
}
