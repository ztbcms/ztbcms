<?php

use app\common\service\InstallState;
use think\App;
use think\exception\HttpException;

require dirname(__DIR__) . '/vendor/autoload.php';

$root = sys_get_temp_dir() . '/ztbcms-install-' . bin2hex(random_bytes(8));
mkdir($root . '/app/install', 0700, true);

try {
    new App($root);
    require_once dirname(__DIR__) . '/vendor/topthink/framework/src/helper.php';
    require_once dirname(__DIR__) . '/app/common.php';
    $middleware = (require dirname(__DIR__) . '/app/install/middleware.php')[0];
    $envFile = $root . '/.env';
    $lockFile = install_lock_path();

    foreach ([[false, false], [true, false], [false, true], [true, true], [false, false]] as [$lock, $marker]) {
        if ($lock) {
            touch($lockFile);
        } elseif (is_file($lockFile)) {
            unlink($lockFile);
        }
        file_put_contents($envFile, $marker ? InstallState::ENV_INSTALL_MARKER : 'APP_DEBUG=false');
        $handled = false;
        try {
            $middleware(null, function () use (&$handled) {
                $handled = true;
            });
        } catch (HttpException $e) {
            if ($e->getStatusCode() !== 404) {
                throw $e;
            }
        }
        if ($handled !== (!$lock && !$marker)) {
            throw new RuntimeException('安装标记变化后，向导分发状态不符合预期');
        }
    }
    echo "install_web_lifecycle_test passed\n";
} finally {
    if (is_file($root . '/.env')) {
        unlink($root . '/.env');
    }
    if (is_file($root . '/app/install/install.lock')) {
        unlink($root . '/app/install/install.lock');
    }
    rmdir($root . '/app/install');
    rmdir($root . '/app');
    rmdir($root);
}
