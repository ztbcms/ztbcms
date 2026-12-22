<?php

use app\admin\controller\Cache as CacheController;
use app\admin\libs\module\ModuleInstaller;
use app\common\libs\helper\FileHelper;
use app\common\service\ConfigService;
use think\App;
use think\facade\Cache;
use think\Request;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

$app = new App(dirname(__DIR__));
$app->initialize();

error_reporting(E_ALL);

set_error_handler(
    /**
     * 将 PHP 警告与提示转换为异常，确保修复路径零 Warning
     *
     * @param int    $severity 错误级别
     * @param string $message  错误信息
     * @param string $file     错误文件
     * @param int    $line     错误行号
     * @return bool
     * @throws ErrorException
     */
    function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

/**
 * 断言条件为真
 *
 * @param bool   $condition 条件
 * @param string $message   说明
 * @return void
 */
function assertDeldirTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

/**
 * 断言两个值严格相等
 *
 * @param mixed  $expected 期望值
 * @param mixed  $actual   实际值
 * @param string $message  说明
 * @return void
 */
function assertDeldirSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            '断言失败: ' . $message . ' | 期望: ' . var_export($expected, true) . ' | 实际: ' . var_export($actual, true)
        );
    }
}

/**
 * 绑定模拟 HTTP 请求
 *
 * @param App    $app        应用实例
 * @param string $method     请求方法
 * @param array  $post       POST 参数
 * @param string $controller 控制器名
 * @param string $action     动作名
 * @return Request
 */
function bindDeldirTestRequest(
    App $app,
    string $method,
    array $post = [],
    string $controller = 'Cache',
    string $action = 'clear'
): Request {
    $request = new Request();
    $request->withServer([
        'REQUEST_METHOD' => strtoupper($method),
        'REMOTE_ADDR'    => '127.0.0.1',
        'HTTP_HOST'      => 'localhost',
        'REQUEST_URI'    => '/admin/' . $controller . '/' . $action,
    ]);
    $request->withGet([]);
    $request->withPost($post);
    $request->setController($controller);
    $request->setAction($action);
    $app->instance('request', $request);
    return $request;
}

/**
 * 安全递归清理测试临时目录（不穿透符号链接）
 *
 * @param string $dir 目录路径
 * @return void
 */
function cleanupTestTempDir(string $dir): void
{
    if ($dir === '' || is_link($dir)) {
        if ($dir !== '' && is_link($dir)) {
            @unlink($dir);
        }
        return;
    }
    if (!is_dir($dir)) {
        return;
    }
    $entries = @scandir($dir);
    if ($entries === false) {
        return;
    }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $fullPath = $dir . DIRECTORY_SEPARATOR . $entry;
        if (is_link($fullPath)) {
            @unlink($fullPath);
        } elseif (is_dir($fullPath)) {
            cleanupTestTempDir($fullPath);
        } else {
            @unlink($fullPath);
        }
    }
    @rmdir($dir);
}

/**
 * 构造隔离运行时根目录的 Cache 控制器测试替身
 *
 * @param App    $app          应用实例
 * @param string $isolatedRoot 隔离运行时根目录
 * @return CacheController
 */
function makeIsolatedCacheController(App $app, string $isolatedRoot): CacheController
{
    // 预热隔离配置缓存，避免 AdminController 构造时访问外部数据库
    Cache::tag(ConfigService::CacheTagName)->set('AdminConfig_', []);

    return new class($app, $isolatedRoot) extends CacheController {
        /** @var string */
        private $isolatedRoot;

        /**
         * @param App    $app          应用实例
         * @param string $isolatedRoot 隔离运行时根目录
         */
        public function __construct(App $app, string $isolatedRoot)
        {
            parent::__construct($app);
            $this->isolatedRoot = $isolatedRoot;
        }

        /**
         * 返回隔离运行时根目录
         *
         * @return string
         */
        protected function getRuntimeRootPath(): string
        {
            return $this->isolatedRoot;
        }
    };
}

$tmpBase = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ztbcms_deldir_sec_' . uniqid('', true);
$chmodDirs = [];
$exitCode = 0;

try {
    assertDeldirTrue(mkdir($tmpBase, 0755, true), '应成功创建测试临时根目录');

    // 隔离文件缓存存储，防止 Cache::clear() 清理配置缓存时污染真实 tp6/runtime/cache
    $isolatedCacheStoreDir = $tmpBase . DIRECTORY_SEPARATOR . 'tp_cache_store';
    mkdir($isolatedCacheStoreDir, 0755, true);
    configureIsolatedTestFileCache($isolatedCacheStoreDir);

    $fileHelper = new FileHelper();
    $installer = new ModuleInstaller('demo');
    $isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;

    // 外部目标目录与哨兵文件（任何符号链接穿透防护测试后都必须完好无损）
    $outsideDir = $tmpBase . DIRECTORY_SEPARATOR . 'outside_target';
    $outsideSubDir = $outsideDir . DIRECTORY_SEPARATOR . 'nested';
    mkdir($outsideSubDir, 0755, true);
    $outsideSentinel = $outsideDir . DIRECTORY_SEPARATOR . 'sentinel.txt';
    $outsideNestedSentinel = $outsideSubDir . DIRECTORY_SEPARATOR . 'keep.txt';
    file_put_contents($outsideSentinel, 'KEEP_ME');
    file_put_contents($outsideNestedSentinel, 'KEEP_NESTED');

    $outsideFile = $tmpBase . DIRECTORY_SEPARATOR . 'outside_file.txt';
    file_put_contents($outsideFile, 'KEEP_FILE');

    // ==================== 1. FileHelper::deldir() 路径规范化与非法入参 ====================
    foreach (['no_slash' => '', 'single_slash' => '/', 'multi_slash' => '///'] as $label => $suffix) {
        $dir = $tmpBase . DIRECTORY_SEPARATOR . 'norm_' . $label;
        mkdir($dir . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'b', 0755, true);
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'root.txt', '1');
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'mid.txt', '2');
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'b' . DIRECTORY_SEPARATOR . 'leaf.txt', '3');

        $res = $fileHelper->deldir($dir . $suffix);
        assertDeldirSame(true, $res, "FileHelper::deldir ({$label}) 应返回 true");
        assertDeldirTrue(is_dir($dir), "FileHelper::deldir ({$label}) 应保留顶层目录自身");
        assertDeldirSame(['.', '..'], scandir($dir), "FileHelper::deldir ({$label}) 应清空目录内容");
    }

    $notExistPath = $tmpBase . DIRECTORY_SEPARATOR . 'does_not_exist';
    $regularFile = $tmpBase . DIRECTORY_SEPARATOR . 'plain_file.txt';
    file_put_contents($regularFile, 'data');
    foreach ([$notExistPath, $regularFile, '', '/', '///', $tmpBase . "\0bad", null, 123, []] as $idx => $badInput) {
        assertDeldirSame(
            false,
            $fileHelper->deldir($badInput),
            "FileHelper::deldir 对非法入参 #{$idx} 应返回 false 且无异常"
        );
    }
    assertDeldirTrue(is_file($regularFile), 'FileHelper::deldir 传入普通文件路径不应删除该文件');

    // ==================== 2. FileHelper::deldir() 符号链接穿透防护 ====================
    // 2.1 顶层符号链接（无尾斜杠 & 带尾斜杠）
    $topLink = $tmpBase . DIRECTORY_SEPARATOR . 'fh_top_link';
    assertDeldirTrue(symlink($outsideDir, $topLink), '应创建 FileHelper 顶层符号链接');
    assertDeldirSame(false, $fileHelper->deldir($topLink), 'FileHelper::deldir 应拒绝无尾斜杠顶层符号链接');
    assertDeldirSame(false, $fileHelper->deldir($topLink . '/'), 'FileHelper::deldir 应拒绝带尾斜杠顶层符号链接');
    assertDeldirSame(false, $fileHelper->deldir($topLink . '///'), 'FileHelper::deldir 应拒绝多尾斜杠顶层符号链接');
    assertDeldirTrue(is_link($topLink), '顶层符号链接自身应保持存在');
    assertDeldirTrue(is_file($outsideSentinel) && is_file($outsideNestedSentinel), '顶层符号链接指向的外部文件必须完好');

    // 2.2 子目录符号链接、深层嵌套目录符号链接、文件符号链接与悬空断链
    $mixedDir = $tmpBase . DIRECTORY_SEPARATOR . 'fh_mixed';
    $realSub = $mixedDir . DIRECTORY_SEPARATOR . 'real_sub';
    mkdir($realSub, 0755, true);
    file_put_contents($mixedDir . DIRECTORY_SEPARATOR . 'normal.txt', 'ok');
    file_put_contents($realSub . DIRECTORY_SEPARATOR . 'sub.txt', 'ok');
    assertDeldirTrue(symlink($outsideDir, $mixedDir . DIRECTORY_SEPARATOR . 'dir_link'), '应创建子目录符号链接');
    assertDeldirTrue(symlink($outsideDir, $realSub . DIRECTORY_SEPARATOR . 'deep_dir_link'), '应创建深层目录符号链接');
    assertDeldirTrue(symlink($outsideFile, $mixedDir . DIRECTORY_SEPARATOR . 'file_link'), '应创建文件符号链接');
    assertDeldirTrue(
        symlink($tmpBase . DIRECTORY_SEPARATOR . 'missing_broken_target', $mixedDir . DIRECTORY_SEPARATOR . 'broken_link'),
        '应创建悬空符号链接'
    );

    $mixedRes = $fileHelper->deldir($mixedDir);
    assertDeldirSame(true, $mixedRes, 'FileHelper::deldir 清理含各类符号链接的目录应返回 true');
    assertDeldirTrue(is_dir($mixedDir), '顶层混合目录应保留');
    assertDeldirSame(['.', '..'], scandir($mixedDir), '混合目录内容（含符号链接自身与断链）应全部清空');
    assertDeldirTrue(is_file($outsideSentinel) && is_file($outsideNestedSentinel), '外部目标目录及嵌套哨兵文件必须完好');
    assertDeldirTrue(is_file($outsideFile), '文件符号链接指向的外部文件必须完好');

    // ==================== 3. FileHelper::deldir() scandir() 失败容错 ====================
    if (!$isRoot) {
        $unreadableTop = $tmpBase . DIRECTORY_SEPARATOR . 'fh_unreadable_top';
        mkdir($unreadableTop, 0755, true);
        chmod($unreadableTop, 0000);
        $chmodDirs[] = $unreadableTop;
        assertDeldirSame(false, $fileHelper->deldir($unreadableTop), 'FileHelper::deldir 遇顶层不可读目录应返回 false 且无 Warning');

        $parentWithUnreadable = $tmpBase . DIRECTORY_SEPARATOR . 'fh_parent_unreadable';
        $unreadableChild = $parentWithUnreadable . DIRECTORY_SEPARATOR . 'locked_child';
        mkdir($unreadableChild, 0755, true);
        $siblingFile = $parentWithUnreadable . DIRECTORY_SEPARATOR . 'sibling.txt';
        file_put_contents($siblingFile, 'delete_me');
        chmod($unreadableChild, 0000);
        $chmodDirs[] = $unreadableChild;

        assertDeldirSame(false, $fileHelper->deldir($parentWithUnreadable), 'FileHelper::deldir 含不可读子目录时应返回 false');
        assertDeldirTrue(!file_exists($siblingFile), '可读兄弟文件仍应被正常清理');
        assertDeldirTrue(is_dir($unreadableChild), '不可读子目录应保留');
    } else {
        echo "SKIP chmod 0000 scandir tests (running as root)\n";
    }

    // ==================== 4. ModuleInstaller::_delDir() 尾斜杠符号链接与错误处理 ====================
    // 4.1 顶层符号链接（无尾斜杠 & 带尾斜杠）
    $modTopLink = $tmpBase . DIRECTORY_SEPARATOR . 'mod_top_link';
    assertDeldirTrue(symlink($outsideDir, $modTopLink), '应创建 ModuleInstaller 顶层符号链接');
    assertDeldirSame(false, $installer->_delDir($modTopLink)['status'] ?? true, '_delDir 应拒绝无尾斜杠顶层符号链接');
    assertDeldirSame(false, $installer->_delDir($modTopLink . '/')['status'] ?? true, '_delDir 应拒绝带尾斜杠顶层符号链接');
    assertDeldirSame(false, $installer->_delDir($modTopLink . '///')['status'] ?? true, '_delDir 应拒绝多尾斜杠顶层符号链接');
    assertDeldirTrue(is_link($modTopLink), 'ModuleInstaller 顶层符号链接自身应保持存在');
    assertDeldirTrue(is_file($outsideSentinel) && is_file($outsideNestedSentinel), '_delDir 不得穿透顶层符号链接删除外部文件');

    // 4.2 带尾斜杠的真实目录（无边界模式，含子目录与子符号链接）
    $modRealSlash = $tmpBase . DIRECTORY_SEPARATOR . 'mod_real_slash';
    mkdir($modRealSlash . DIRECTORY_SEPARATOR . 'sub', 0755, true);
    file_put_contents($modRealSlash . DIRECTORY_SEPARATOR . 'sub' . DIRECTORY_SEPARATOR . 'a.txt', '1');
    assertDeldirTrue(symlink($outsideDir, $modRealSlash . DIRECTORY_SEPARATOR . 'out_link'), '应创建子符号链接');
    assertDeldirSame(true, $installer->_delDir($modRealSlash . '/')['status'] ?? false, '_delDir 删除带尾斜杠真实目录应成功');
    assertDeldirTrue(!file_exists($modRealSlash), '_delDir 应移除真实目录本身');
    assertDeldirTrue(is_file($outsideSentinel) && is_file($outsideNestedSentinel), '_delDir 不得穿透子符号链接删除外部文件');

    // 4.3 带 $boundaryRoot（含尾斜杠边界）
    $modBoundary = $tmpBase . DIRECTORY_SEPARATOR . 'mod_boundary';
    $modBoundOk = $modBoundary . DIRECTORY_SEPARATOR . 'ok_dir';
    mkdir($modBoundOk . DIRECTORY_SEPARATOR . 'inner', 0755, true);
    file_put_contents($modBoundOk . DIRECTORY_SEPARATOR . 'inner' . DIRECTORY_SEPARATOR . 'f.txt', 'ok');
    assertDeldirSame(
        true,
        $installer->_delDir($modBoundOk . '/', $modBoundary . '/')['status'] ?? false,
        '_delDir 带尾斜杠边界删除合法目录应成功'
    );
    assertDeldirTrue(!file_exists($modBoundOk), '合法边界目录应被删除');

    $modBoundSym = $modBoundary . DIRECTORY_SEPARATOR . 'sym_dir';
    mkdir($modBoundSym, 0755, true);
    assertDeldirTrue(symlink($outsideDir, $modBoundSym . DIRECTORY_SEPARATOR . 'bad_link'), '应创建边界内非法符号链接');
    assertDeldirSame(
        false,
        $installer->_delDir($modBoundSym . '/', $modBoundary . '/')['status'] ?? true,
        '_delDir 边界模式下遇子符号链接应拒绝删除'
    );
    assertDeldirTrue(is_file($outsideSentinel), '边界模式拒绝时外部哨兵文件必须完好');

    // 4.4 非法入参
    foreach (['', '/', '///', $tmpBase . "\0bad", null, 123, []] as $idx => $badModDir) {
        assertDeldirSame(
            false,
            $installer->_delDir($badModDir)['status'] ?? true,
            "_delDir 对非法入参 #{$idx} 应返回 status=false"
        );
    }

    // 4.5 不可读目录（非 root）
    if (!$isRoot) {
        $modUnreadable = $tmpBase . DIRECTORY_SEPARATOR . 'mod_unreadable';
        mkdir($modUnreadable, 0755, true);
        chmod($modUnreadable, 0000);
        $chmodDirs[] = $modUnreadable;
        assertDeldirSame(
            false,
            $installer->_delDir($modUnreadable)['status'] ?? true,
            '_delDir 遇不可读目录应返回 status=false 且无 Warning'
        );
    }

    // 4.6 顺带验证 _copyDir 拒绝带尾斜杠符号链接源/目标
    $copyDst = $tmpBase . DIRECTORY_SEPARATOR . 'copy_dst';
    assertDeldirSame(
        false,
        $installer->_copyDir($modTopLink . '/', $copyDst)['status'] ?? true,
        '_copyDir 应拒绝带尾斜杠符号链接源目录'
    );
    mkdir($tmpBase . DIRECTORY_SEPARATOR . 'copy_src_ok', 0755, true);
    assertDeldirSame(
        false,
        $installer->_copyDir($tmpBase . DIRECTORY_SEPARATOR . 'copy_src_ok', $modTopLink . '/')['status'] ?? true,
        '_copyDir 应拒绝带尾斜杠符号链接目标目录'
    );

    // ==================== 5. Cache 控制器端到端符号链接边界防护 ====================
    $cacheRuntimeRoot = $tmpBase . DIRECTORY_SEPARATOR . 'runtime';
    $evilAppOutside = $tmpBase . DIRECTORY_SEPARATOR . 'evil_app_outside';
    mkdir($cacheRuntimeRoot . DIRECTORY_SEPARATOR . 'cache', 0755, true);
    mkdir($cacheRuntimeRoot . DIRECTORY_SEPARATOR . 'admin' . DIRECTORY_SEPARATOR . 'temp', 0755, true);
    mkdir($cacheRuntimeRoot . DIRECTORY_SEPARATOR . 'admin' . DIRECTORY_SEPARATOR . 'log', 0755, true);
    mkdir($evilAppOutside . DIRECTORY_SEPARATOR . 'temp', 0755, true);
    mkdir($evilAppOutside . DIRECTORY_SEPARATOR . 'log', 0755, true);

    file_put_contents($cacheRuntimeRoot . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'normal.cache', 'ok');
    assertDeldirTrue(
        symlink($outsideDir, $cacheRuntimeRoot . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'ext_link'),
        '应在 runtime/cache 内创建外部目录符号链接'
    );
    assertDeldirTrue(
        symlink($outsideDir, $cacheRuntimeRoot . DIRECTORY_SEPARATOR . 'log'),
        '应将 runtime/log 设为外部目录符号链接'
    );
    assertDeldirTrue(
        symlink($evilAppOutside, $cacheRuntimeRoot . DIRECTORY_SEPARATOR . 'evil_app'),
        '应将 runtime/evil_app 设为外部目录符号链接'
    );

    file_put_contents($cacheRuntimeRoot . DIRECTORY_SEPARATOR . 'admin' . DIRECTORY_SEPARATOR . 'temp' . DIRECTORY_SEPARATOR . 'a.php', 'tmp');
    file_put_contents($cacheRuntimeRoot . DIRECTORY_SEPARATOR . 'admin' . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR . 'b.log', 'log');
    file_put_contents($evilAppOutside . DIRECTORY_SEPARATOR . 'temp' . DIRECTORY_SEPARATOR . 'keep.php', 'KEEP');
    file_put_contents($evilAppOutside . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR . 'keep.log', 'KEEP');

    $cacheCtrl = makeIsolatedCacheController($app, $cacheRuntimeRoot . DIRECTORY_SEPARATOR);

    bindDeldirTestRequest($app, 'POST', ['type' => 'site']);
    $siteResp = $cacheCtrl->clear()->getData();
    assertDeldirSame(true, $siteResp['status'] ?? false, 'POST Cache::clear type=site 应返回成功');
    assertDeldirTrue(!file_exists($cacheRuntimeRoot . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'normal.cache'), 'runtime/cache 普通文件应被清理');
    assertDeldirTrue(!is_link($cacheRuntimeRoot . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'ext_link'), 'runtime/cache 内部符号链接本身应被解除');
    assertDeldirTrue(is_file($outsideSentinel) && is_file($outsideNestedSentinel), 'runtime/cache 内部符号链接指向的外部文件必须完好');

    bindDeldirTestRequest($app, 'POST', ['type' => 'template']);
    $tplResp = $cacheCtrl->clear()->getData();
    assertDeldirSame(true, $tplResp['status'] ?? false, 'POST Cache::clear type=template 应返回成功');
    assertDeldirTrue(!file_exists($cacheRuntimeRoot . DIRECTORY_SEPARATOR . 'admin' . DIRECTORY_SEPARATOR . 'temp' . DIRECTORY_SEPARATOR . 'a.php'), '真实 runtime/admin/temp 文件应被清理');
    assertDeldirTrue(is_file($evilAppOutside . DIRECTORY_SEPARATOR . 'temp' . DIRECTORY_SEPARATOR . 'keep.php'), '符号链接应用目录 runtime/evil_app/temp 不得被越界清理');

    bindDeldirTestRequest($app, 'POST', ['type' => 'logs']);
    $logResp = $cacheCtrl->clear()->getData();
    assertDeldirSame(true, $logResp['status'] ?? false, 'POST Cache::clear type=logs 应返回成功');
    assertDeldirTrue(is_link($cacheRuntimeRoot . DIRECTORY_SEPARATOR . 'log'), '符号链接 runtime/log 自身应被跳过保留');
    assertDeldirTrue(!file_exists($cacheRuntimeRoot . DIRECTORY_SEPARATOR . 'admin' . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR . 'b.log'), '真实 runtime/admin/log 文件应被清理');
    assertDeldirTrue(is_file($evilAppOutside . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR . 'keep.log'), '符号链接应用目录 runtime/evil_app/log 不得被越界清理');
    assertDeldirTrue(is_file($outsideSentinel) && is_file($outsideNestedSentinel), 'runtime/log 指向的外部目录哨兵文件必须完好');

    // 5.2 允许 runtime 根目录本身为软链（如持久化卷部署），但其内部越界链接仍须被阻断
    $realVolRuntime = $tmpBase . DIRECTORY_SEPARATOR . 'volume_runtime';
    $linkedRuntimeRoot = $tmpBase . DIRECTORY_SEPARATOR . 'linked_runtime';
    mkdir($realVolRuntime . DIRECTORY_SEPARATOR . 'cache', 0755, true);
    file_put_contents($realVolRuntime . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'vol.cache', 'ok');
    assertDeldirTrue(
        symlink($outsideDir, $realVolRuntime . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'vol_ext_link'),
        '应在软链 runtime 卷的 cache 内创建外部链接'
    );
    assertDeldirTrue(symlink($realVolRuntime, $linkedRuntimeRoot), '应创建 runtime 根目录软链');

    $linkedCacheCtrl = makeIsolatedCacheController($app, $linkedRuntimeRoot . DIRECTORY_SEPARATOR);
    bindDeldirTestRequest($app, 'POST', ['type' => 'site']);
    $volResp = $linkedCacheCtrl->clear()->getData();
    assertDeldirSame(true, $volResp['status'] ?? false, 'runtime 根目录软链部署下 POST type=site 应正常执行');
    assertDeldirTrue(!file_exists($realVolRuntime . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'vol.cache'), '软链 runtime 内正常 cache 文件应被清理');
    assertDeldirTrue(!is_link($realVolRuntime . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'vol_ext_link'), '软链 runtime 内子符号链接自身应被解除');
    assertDeldirTrue(is_file($outsideSentinel) && is_file($outsideNestedSentinel), '软链 runtime 内越界符号链接指向的外部文件必须完好');

    // ==================== 6. R1 回归：等价路径 (/.、..、盘符根) 与 POSIX 反斜杠目录名 ====================
    // 6.1 normalizeDirectoryPath 路径规范化与等价根路径拒绝
    foreach (['/.', '/..', '/./', '///.' , 'C:', 'C:/', 'C:\\', $topLink . '/.', $topLink . '/.///', $tmpBase . '/a/../b'] as $badNormPath) {
        assertDeldirSame(null, FileHelper::normalizeDirectoryPath($badNormPath), "normalizeDirectoryPath 应拒绝危险路径: {$badNormPath}");
        assertDeldirSame(false, $fileHelper->deldir($badNormPath), "FileHelper::deldir 应拒绝危险路径: {$badNormPath}");
        $badModRes = $installer->_delDir($badNormPath);
        assertDeldirSame(false, $badModRes['status'] ?? true, "_delDir 应拒绝危险路径: {$badNormPath}");
        foreach (['status', 'code', 'data', 'msg'] as $requiredKey) {
            assertDeldirTrue(array_key_exists($requiredKey, $badModRes), "_delDir 返回结构应包含 {$requiredKey}");
        }
    }
    assertDeldirTrue(is_link($topLink), '等价路径 /. 测试后顶层符号链接应保留');
    assertDeldirTrue(is_file($outsideSentinel) && is_file($outsideNestedSentinel), '等价路径 /. 测试后外部哨兵文件必须完好');

    // 6.2 assertNoSymlinkInside 与 _copyDir 拒绝尾斜杠及 /. 等价软链
    $probeInstaller = new class('demo') extends ModuleInstaller {
        public function checkNoSymlink(string $dir, string $boundary): bool
        {
            return $this->assertNoSymlinkInside($dir, $boundary);
        }
    };
    assertDeldirSame(false, $probeInstaller->checkNoSymlink($modTopLink . '/', $outsideDir), 'assertNoSymlinkInside 应拒绝带尾斜杠符号链接');
    assertDeldirSame(false, $probeInstaller->checkNoSymlink($modTopLink . '/.', $outsideDir), 'assertNoSymlinkInside 应拒绝 /. 等价符号链接');
    assertDeldirSame(false, $installer->_copyDir($modTopLink . '/.', $copyDst)['status'] ?? true, '_copyDir 应拒绝 /. 源符号链接');
    assertDeldirSame(false, $installer->_copyDir($tmpBase . DIRECTORY_SEPARATOR . 'copy_src_ok', $modTopLink . '/.')['status'] ?? true, '_copyDir 应拒绝 /. 目标符号链接');

    // 6.3 POSIX 下以反斜杠结尾的合法目录名隔离（data vs data\ 与 ..\ 防父目录逃逸）
    if (DIRECTORY_SEPARATOR === '/') {
        $posixBase = $tmpBase . DIRECTORY_SEPARATOR . 'posix_bs';
        $dataPlain = $posixBase . DIRECTORY_SEPARATOR . 'data';
        $dataBackslash = $posixBase . DIRECTORY_SEPARATOR . 'data\\';
        mkdir($dataPlain, 0755, true);
        mkdir($dataBackslash, 0755, true);
        file_put_contents($dataPlain . DIRECTORY_SEPARATOR . 'keep_plain.txt', 'KEEP');
        file_put_contents($dataBackslash . DIRECTORY_SEPARATOR . 'del_bs.txt', 'DEL');

        assertDeldirSame(true, $fileHelper->deldir($dataBackslash), 'FileHelper::deldir 清理 POSIX 目录 data\\ 应成功');
        assertDeldirTrue(is_file($dataPlain . DIRECTORY_SEPARATOR . 'keep_plain.txt'), '清理 data\\ 绝不得误删同级 data 目录文件');
        assertDeldirTrue(!file_exists($dataBackslash . DIRECTORY_SEPARATOR . 'del_bs.txt'), 'data\\ 内部文件应被清理');

        file_put_contents($dataBackslash . DIRECTORY_SEPARATOR . 'del_bs2.txt', 'DEL');
        assertDeldirSame(true, $installer->_delDir($dataBackslash)['status'] ?? false, '_delDir 删除 POSIX 目录 data\\ 应成功');
        assertDeldirTrue(is_file($dataPlain . DIRECTORY_SEPARATOR . 'keep_plain.txt'), '_delDir 删除 data\\ 绝不得误删同级 data 目录文件');
        assertDeldirTrue(!file_exists($dataBackslash), 'data\\ 自身应被删除');

        // 子目录名为 ".." + "\\" 时，绝不可因去除反斜杠变为 ".." 而逃逸删除父目录
        $escapeParent = $posixBase . DIRECTORY_SEPARATOR . 'escape_parent';
        $escapeSub = $escapeParent . DIRECTORY_SEPARATOR . 'sub';
        $dotDotBackslash = $escapeSub . DIRECTORY_SEPARATOR . '..\\';
        mkdir($dotDotBackslash, 0755, true);
        file_put_contents($escapeParent . DIRECTORY_SEPARATOR . 'parent_keep.txt', 'KEEP_PARENT');
        file_put_contents($dotDotBackslash . DIRECTORY_SEPARATOR . 'inside.txt', 'INSIDE');

        assertDeldirSame(true, $fileHelper->deldir($escapeSub), 'FileHelper::deldir 清理含子目录 ..\\ 的目录应成功');
        assertDeldirTrue(is_file($escapeParent . DIRECTORY_SEPARATOR . 'parent_keep.txt'), '清理含 ..\\ 子目录绝不可逃逸删除父目录文件');
        assertDeldirSame(['.', '..'], scandir($escapeSub), 'sub 内 ..\\ 子目录应被正常清空');

        mkdir($dotDotBackslash, 0755, true);
        file_put_contents($dotDotBackslash . DIRECTORY_SEPARATOR . 'inside.txt', 'INSIDE');
        assertDeldirSame(true, $installer->_delDir($escapeSub)['status'] ?? false, '_delDir 删除含子目录 ..\\ 的目录应成功');
        assertDeldirTrue(is_file($escapeParent . DIRECTORY_SEPARATOR . 'parent_keep.txt'), '_delDir 清理含 ..\\ 子目录绝不可逃逸删除父目录文件');
        assertDeldirTrue(!file_exists($escapeSub), 'escape_parent/sub 应被删除');
    }

    echo "file_helper_and_module_deldir_security_test passed\n";
} catch (\Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    foreach ($chmodDirs as $lockedDir) {
        if (is_dir($lockedDir)) {
            @chmod($lockedDir, 0755);
        }
    }
    cleanupTestTempDir($tmpBase);
}

exit($exitCode);
