<?php

use app\common\contract\ModuleLifecycle;
use app\common\service\InstallState;
use app\home\controller\Index;
use think\App;
use think\exception\HttpException;

require dirname(__DIR__) . '/vendor/autoload.php';

$root = sys_get_temp_dir() . '/ztbcms-install-' . bin2hex(random_bytes(8));
mkdir($root . '/app/install', 0700, true);

try {
    copy(dirname(__DIR__) . '/app/provider.php', $root . '/app/provider.php');
    $app = new App($root);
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
    if (!(app(ModuleLifecycle::class) instanceof ModuleLifecycle)) {
        throw new RuntimeException('模块生命周期服务未绑定');
    }

    $home = new Index($app);
    if ($home->index()->getVars('enable_install') !== true) {
        throw new RuntimeException('未安装时应展示安装入口');
    }
    rmdir($root . '/app/install');
    if ($home->index()->getVars('enable_install') !== false) {
        throw new RuntimeException('移除安装器后应隐藏安装入口');
    }
    $app->env->set('home_welcome_enabled', false);
    try {
        $home->index();
        throw new RuntimeException('关闭欢迎页时应返回 404');
    } catch (HttpException $e) {
        if ($e->getStatusCode() !== 404) {
            throw $e;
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
    if (is_dir($root . '/app/install')) {
        rmdir($root . '/app/install');
    }
    unlink($root . '/app/provider.php');
    rmdir($root . '/app');
    rmdir($root);
}
