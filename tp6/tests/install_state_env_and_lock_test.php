<?php

use app\common\service\InstallState;
use app\install\service\InstallService;
use think\App;

require dirname(__DIR__) . '/vendor/autoload.php';

error_reporting(E_ALL);

/**
 * 断言条件成立
 *
 * @param bool   $condition 条件结果
 * @param string $message   失败提示
 * @return void
 */
function assertInstallStateLock(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * 临时设置环境变量并保存原值以便恢复
 *
 * @param array<string, string|null> $vars 环境变量映射（null 表示清除）
 * @return array{env: array, server: array, getenv: array}
 */
function saveAndSetEnvVars(array $vars): array
{
    $backup = ['env' => [], 'server' => [], 'getenv' => []];
    foreach ($vars as $key => $val) {
        $backup['getenv'][$key] = getenv($key);
        $backup['env'][$key] = array_key_exists($key, $_ENV) ? $_ENV[$key] : null;
        $backup['server'][$key] = array_key_exists($key, $_SERVER) ? $_SERVER[$key] : null;
        if ($val === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        } else {
            putenv($key . '=' . $val);
            $_ENV[$key] = $val;
            $_SERVER[$key] = $val;
        }
    }
    return $backup;
}

/**
 * 恢复先前备份的环境变量
 *
 * @param array{env: array, server: array, getenv: array} $backup
 * @return void
 */
function restoreEnvVars(array $backup): void
{
    foreach ($backup['getenv'] as $key => $val) {
        if ($val === false) {
            putenv($key);
        } else {
            putenv($key . '=' . $val);
        }
    }
    foreach ($backup['env'] as $key => $val) {
        if ($val === null) {
            unset($_ENV[$key]);
        } else {
            $_ENV[$key] = $val;
        }
    }
    foreach ($backup['server'] as $key => $val) {
        if ($val === null) {
            unset($_SERVER[$key]);
        } else {
            $_SERVER[$key] = $val;
        }
    }
}

/**
 * 递归清理临时目录
 *
 * @param string $dir
 * @return void
 */
function removeInstallTempDir(string $dir): void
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

$exitCode = 0;
$tmpRoot = sys_get_temp_dir() . '/ztbcms-install-state-lock-' . bin2hex(random_bytes(8));
$envBackup = saveAndSetEnvVars([
    'ZTBCMS_INSTALLED' => null,
    'ZTBCMS_ALLOW_INSTALL' => null,
    'DATABASE_DATABASE' => null,
]);
$lockProc = null;
$lockPipes = [];

try {
    mkdir($tmpRoot . '/app/install', 0700, true);
    mkdir($tmpRoot . '/runtime/install', 0700, true);
    copy(dirname(__DIR__) . '/app/provider.php', $tmpRoot . '/app/provider.php');

    $app = new App($tmpRoot);
    require_once dirname(__DIR__) . '/vendor/topthink/framework/src/helper.php';
    require_once dirname(__DIR__) . '/app/common.php';

    $envFile = $tmpRoot . '/.env';
    $lockFile = install_lock_path();

    // 1. 基础空环境：应判定未安装
    assertInstallStateLock(InstallState::isInstalled() === false, '空环境下应判定为未安装');

    // 2. ZTBCMS_INSTALLED=true 应判定已安装
    putenv('ZTBCMS_INSTALLED=true');
    assertInstallStateLock(InstallState::isInstalled() === true, 'ZTBCMS_INSTALLED=true 时应判定已安装');
    putenv('ZTBCMS_INSTALLED');

    // 3. 容器环境变量注入 DATABASE_DATABASE 时默认视为已安装
    putenv('DATABASE_DATABASE=prod_ztbcms');
    assertInstallStateLock(InstallState::isInstalled() === true, '存在非空 DATABASE_DATABASE 环境变量时应默认视为已安装');

    // 4. 显式开关 ZTBCMS_ALLOW_INSTALL=true 或 ZTBCMS_INSTALLED=false 可覆盖纯环境变量判定
    putenv('ZTBCMS_ALLOW_INSTALL=true');
    assertInstallStateLock(InstallState::isInstalled() === false, '无锁文件且 ZTBCMS_ALLOW_INSTALL=true 时应允许安装');
    putenv('ZTBCMS_ALLOW_INSTALL');

    putenv('ZTBCMS_INSTALLED=false');
    assertInstallStateLock(InstallState::isInstalled() === false, '无锁文件且 ZTBCMS_INSTALLED=false 时应允许安装');

    // 5. 但物理 install.lock 或 .env 标记始终最高优先级，不可被开关覆盖
    putenv('ZTBCMS_ALLOW_INSTALL=true');
    touch($lockFile);
    assertInstallStateLock(InstallState::isInstalled() === true, '存在 install.lock 时即使开启 ZTBCMS_ALLOW_INSTALL 也必须视为已安装');
    unlink($lockFile);

    file_put_contents($envFile, InstallState::ENV_INSTALL_MARKER . "\n" . InstallState::ENV_INSTALL_END_MARKER . "\n");
    assertInstallStateLock(InstallState::isInstalled() === true, '存在 .env 安装区块标记时即使开启 ZTBCMS_ALLOW_INSTALL 也必须视为已安装');
    unlink($envFile);
    putenv('ZTBCMS_ALLOW_INSTALL');
    putenv('ZTBCMS_INSTALLED');
    putenv('DATABASE_DATABASE');

    // 6. putenv 置空或清除后不应误读 $_ENV/$_SERVER 中的旧残留（含 ZTBCMS_ALLOW_INSTALL 清除场景）
    $_ENV['DATABASE_DATABASE'] = 'stale_db';
    $_SERVER['DATABASE_DATABASE'] = 'stale_db';
    putenv('DATABASE_DATABASE=');
    assertInstallStateLock(InstallState::isInstalled() === false, 'putenv 置空后不应误读 $_ENV/$_SERVER 中的旧 DATABASE_DATABASE');
    putenv('DATABASE_DATABASE');
    assertInstallStateLock(InstallState::isInstalled() === false, 'putenv 清除后不应误读 $_ENV/$_SERVER 中的旧 DATABASE_DATABASE');
    unset($_ENV['DATABASE_DATABASE'], $_SERVER['DATABASE_DATABASE']);

    putenv('DATABASE_DATABASE=prod');
    $_SERVER['ZTBCMS_ALLOW_INSTALL'] = 'true';
    $_ENV['ZTBCMS_ALLOW_INSTALL'] = 'true';
    putenv('ZTBCMS_ALLOW_INSTALL=true');
    putenv('ZTBCMS_ALLOW_INSTALL');
    assertInstallStateLock(InstallState::isInstalled() === true, 'putenv 清除 ZTBCMS_ALLOW_INSTALL 后不应受 $_SERVER/$_ENV 残留影响而重开向导');
    unset($_SERVER['ZTBCMS_ALLOW_INSTALL'], $_ENV['ZTBCMS_ALLOW_INSTALL']);
    putenv('DATABASE_DATABASE');

    // 6.1 加载 .env.example（含 DATABASE = test）时，若无进程环境变量与锁文件，仍应视为未安装
    $app->env->load(dirname(__DIR__) . '/.env.example');
    assertInstallStateLock(InstallState::isInstalled() === false, '仅加载 .env.example 不应关闭全新安装向导');

    // 7. 验证互斥锁路径固定锚定 root_path()/runtime/install/install.lock.flock，不受多应用 runtime_path 偏移影响
    $service = new InstallService();
    $mutexPath = new ReflectionMethod(InstallService::class, 'getInstallMutexLockPath');
    $mutexPath->setAccessible(true);
    $expectedFlockPath = $tmpRoot . '/runtime/install/install.lock.flock';
    $originalRuntimePath = $app->getRuntimePath();
    $app->setRuntimePath($tmpRoot . '/runtime/install/');
    $webFlockFile = $mutexPath->invoke($service);
    $app->setRuntimePath($originalRuntimePath);
    $cliFlockFile = $mutexPath->invoke($service);
    assertInstallStateLock(
        $webFlockFile === $expectedFlockPath && $cliFlockFile === $expectedFlockPath,
        sprintf('Web 与 CLI 必须共享同一绝对锁路径 %s，实际 web=%s cli=%s', $expectedFlockPath, $webFlockFile, $cliFlockFile)
    );

    // 7.1 跨进程互斥锁测试：子进程持有 install.lock.flock 时，主进程 executeInstallStep 必须立即被非阻塞拒绝
    $flockFile = $cliFlockFile;
    $holderScript = sprintf(
        '$fp = fopen(%s, "c+"); if (!flock($fp, LOCK_EX | LOCK_NB)) { exit(2); } echo "LOCKED\n"; flush(); fgets(STDIN); flock($fp, LOCK_UN); fclose($fp);',
        var_export($flockFile, true)
    );
    $lockProc = proc_open(
        [PHP_BINARY, '-r', $holderScript],
        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
        $lockPipes
    );
    assertInstallStateLock(is_resource($lockProc), '启动持锁子进程失败');
    $readyLine = trim((string) fgets($lockPipes[1]));
    assertInstallStateLock($readyLine === 'LOCKED', '持锁子进程未能取得排他锁: ' . $readyLine);

    $concurrentRes = $service->executeInstallStep([], 0, false);
    assertInstallStateLock(
        ($concurrentRes['status'] ?? true) === false
        && strpos((string) ($concurrentRes['msg'] ?? ''), '并发') !== false,
        '并发调用 executeInstallStep 必须被互斥锁拒绝，实际: ' . json_encode($concurrentRes, JSON_UNESCAPED_UNICODE)
    );

    fwrite($lockPipes[0], "release\n");
    fclose($lockPipes[0]);
    fclose($lockPipes[1]);
    fclose($lockPipes[2]);
    $exitStatus = proc_close($lockProc);
    $lockProc = null;
    assertInstallStateLock($exitStatus === 0, '持锁子进程未正常退出');

    // 8. 验证 .env 原子落盘权限为 0600 且无残留临时文件
    $writeMethod = new ReflectionMethod(InstallService::class, 'writeEnvFileAtomically');
    $writeMethod->setAccessible(true);
    $writeMethod->invoke($service, $envFile, "APP_DEBUG = false\n");
    assertInstallStateLock(is_file($envFile), '原子写入后 .env 应存在');
    $perms = fileperms($envFile) & 0777;
    assertInstallStateLock($perms === 0600, sprintf('.env 权限应为 0600，实际为 %04o', $perms));
    $leftoverTmp = glob($tmpRoot . '/.env.tmp.*');
    assertInstallStateLock(empty($leftoverTmp), '原子写入后不应残留 .env.tmp.* 临时文件');

    // 9. 验证 mergeInstallEnvContent / stripInstallEnvBlock 对合法替换与异常标记的处理
    $mergeMethod = new ReflectionMethod(InstallService::class, 'mergeInstallEnvContent');
    $mergeMethod->setAccessible(true);
    $stripMethod = new ReflectionMethod(InstallService::class, 'stripInstallEnvBlock');
    $stripMethod->setAccessible(true);

    $block = InstallState::ENV_INSTALL_MARKER . "\nDB=new\n" . InstallState::ENV_INSTALL_END_MARKER;
    $existing = "FOO=bar\n\n" . InstallState::ENV_INSTALL_MARKER . "\nDB=old\n" . InstallState::ENV_INSTALL_END_MARKER . "\nBAZ=1\n";
    $merged = $mergeMethod->invoke($service, $existing, $block);
    assertInstallStateLock(
        strpos($merged, 'DB=new') !== false
        && strpos($merged, 'DB=old') === false
        && substr_count($merged, InstallState::ENV_INSTALL_MARKER) === 1
        && strpos($merged, 'FOO=bar') !== false
        && strpos($merged, 'BAZ=1') !== false,
        '合法安装区块应被原地替换而不丢失其余配置'
    );

    $stripped = $stripMethod->invoke($service, $merged);
    assertInstallStateLock(
        strpos($stripped, InstallState::ENV_INSTALL_MARKER) === false
        && strpos($stripped, 'FOO=bar') !== false
        && strpos($stripped, 'BAZ=1') !== false,
        '移除安装区块后应保留其余配置'
    );

    $invalidCases = [
        'missing_end' => "FOO=1\n" . InstallState::ENV_INSTALL_MARKER . "\nDB=1\n",
        'missing_start' => "FOO=1\nDB=1\n" . InstallState::ENV_INSTALL_END_MARKER . "\n",
        'reversed' => InstallState::ENV_INSTALL_END_MARKER . "\n" . InstallState::ENV_INSTALL_MARKER,
        'duplicated' => $block . "\n" . $block,
    ];
    foreach ($invalidCases as $caseName => $content) {
        $threw = false;
        try {
            $mergeMethod->invoke($service, $content, $block);
        } catch (RuntimeException $e) {
            $threw = true;
        }
        assertInstallStateLock($threw, '异常 .env 标记场景必须抛出 RuntimeException: ' . $caseName);
    }

    echo "install_state_env_and_lock_test passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    if (is_resource($lockProc)) {
        foreach ($lockPipes as $pipe) {
            if (is_resource($pipe)) {
                @fclose($pipe);
            }
        }
        @proc_terminate($lockProc);
        @proc_close($lockProc);
    }
    restoreEnvVars($envBackup);
    removeInstallTempDir($tmpRoot);
}

exit($exitCode);
