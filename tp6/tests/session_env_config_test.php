<?php

use think\App;
use think\Env;
use think\Session;
use think\facade\Cache;
use think\facade\Config;
use think\session\driver\File as SessionFileDriver;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = new App(dirname(__DIR__));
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
function assertSessionEnv(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * 隔离宿主进程 getenv('PHP_*') 回退的测试 Env 实现
 */
class IsolatedTestEnv extends Env
{
    protected function getEnv(string $name, $default = null)
    {
        return $default;
    }
}

/**
 * 在隔离 Env 数据下重新加载 tp6/config/session.php
 *
 * @param App $app 应用实例
 * @param array $envData 环境变量键值对（ThinkPHP 大写下划线键名）
 * @return array
 */
function loadSessionConfigWithEnv(App $app, array $envData): array
{
    $env = new IsolatedTestEnv();
    $ref = new ReflectionProperty(Env::class, 'data');
    $ref->setAccessible(true);
    $ref->setValue($env, $envData);
    $app->instance('env', $env);

    return require dirname(__DIR__) . '/config/session.php';
}

/**
 * 递归删除临时目录
 *
 * @param string $dir 目录路径
 * @return void
 */
function removeTempDirRecursive(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($dir);
}

$tmpBase = sys_get_temp_dir() . '/ztbcms_session_env_test_' . getmypid() . '_' . uniqid('', true);
$defaultCacheDir = $tmpBase . '/default_cache/';
$dedicatedStoreDir = $tmpBase . '/dedicated_store/';
$sessionFileDir = $tmpBase . '/session_files/';
$originalEnv = $app->make('env');
$exitCode = 0;

try {
    // 1. 无 SESSION_* 环境变量时保持 100% 向后兼容默认值
    $defaultConfig = loadSessionConfigWithEnv($app, []);
    assertSessionEnv($defaultConfig['name'] === 'SID', '默认 session.name 应为 SID');
    assertSessionEnv($defaultConfig['var_session_id'] === '', '默认 var_session_id 应为空字符串');
    assertSessionEnv($defaultConfig['type'] === 'cache', '默认 session.type 应为 cache');
    assertSessionEnv($defaultConfig['store'] === null, '默认 session.store 应为 null');
    assertSessionEnv($defaultConfig['expire'] === 604800, '默认 session.expire 应为 604800');
    assertSessionEnv($defaultConfig['prefix'] === 'SID_', '默认 session.prefix 应为 SID_');
    assertSessionEnv($defaultConfig['path'] === '', '默认 session.path 应为空字符串');

    // 2. 加载 tp6/.env.example（含 store= 空值）应保持向后兼容默认值
    $exampleEnv = new IsolatedTestEnv();
    $exampleRef = new ReflectionProperty(Env::class, 'data');
    $exampleRef->setAccessible(true);
    $exampleRef->setValue($exampleEnv, []);
    $exampleEnv->load(dirname(__DIR__) . '/.env.example');
    $app->instance('env', $exampleEnv);
    $exampleConfig = require dirname(__DIR__) . '/config/session.php';
    assertSessionEnv($exampleConfig['name'] === 'SID', '.env.example 默认 name 应为 SID');
    assertSessionEnv($exampleConfig['var_session_id'] === '', '.env.example 默认 var_session_id 应为空字符串');
    assertSessionEnv($exampleConfig['type'] === 'cache', '.env.example 默认 type 应为 cache');
    assertSessionEnv($exampleConfig['store'] === null, '.env.example 中空 store= 应解析为 null');
    assertSessionEnv($exampleConfig['expire'] === 604800, '.env.example 默认 expire 应为 604800');
    assertSessionEnv($exampleConfig['prefix'] === 'SID_', '.env.example 默认 prefix 应为 SID_');
    assertSessionEnv($exampleConfig['path'] === '', '.env.example 默认 path 应为空字符串');

    // 3. 支持通过环境变量独立指定 Redis store、TTL、前缀与会话名
    $redisConfig = loadSessionConfigWithEnv($app, [
        'CACHE_DRIVER' => 'file',
        'SESSION_TYPE' => 'cache',
        'SESSION_STORE' => 'redis',
        'SESSION_EXPIRE' => '3600',
        'SESSION_PREFIX' => 'cluster:sid:',
        'SESSION_NAME' => 'CLUSTER_SID',
    ]);
    assertSessionEnv($redisConfig['type'] === 'cache', '显式配置 type=cache 应生效');
    assertSessionEnv($redisConfig['store'] === 'redis', '显式配置 store=redis 应独立于 cache.driver=file 生效');
    assertSessionEnv($redisConfig['expire'] === 3600, '显式配置 expire=3600 应转为整数 3600');
    assertSessionEnv($redisConfig['prefix'] === 'cluster:sid:', 'cache 模式下应保留带冒号的前缀 cluster:sid:');
    assertSessionEnv($redisConfig['name'] === 'CLUSTER_SID', '显式配置 session.name 应生效');

    // 4. 边界防御：空值、字符串 "null"、布尔值、非法 expire、溢出 expire 与 file 模式路径穿越 prefix
    $edgeCases = [
        ['SESSION_STORE' => ''],
        ['SESSION_STORE' => '   '],
        ['SESSION_STORE' => 'null'],
        ['SESSION_STORE' => ' NULL '],
        ['SESSION_STORE' => 'false'],
    ];
    foreach ($edgeCases as $idx => $envInput) {
        $cfg = loadSessionConfigWithEnv($app, $envInput);
        assertSessionEnv($cfg['store'] === null, "边界用例 #{$idx} 的 session.store 应回退为 null");
    }

    $invalidExpires = [
        '',
        '0',
        '-60',
        'abc',
        'true',
        'false',
        '31536001',
        '1000000000000',
        (string) PHP_INT_MAX,
        '99999999999999999999999',
    ];
    foreach ($invalidExpires as $idx => $badExpire) {
        $cfg = loadSessionConfigWithEnv($app, ['SESSION_EXPIRE' => $badExpire]);
        assertSessionEnv($cfg['expire'] === 604800, "非法或超限 expire #{$idx} ({$badExpire}) 应回退为 604800");
    }

    $maxAllowedExpireCfg = loadSessionConfigWithEnv($app, ['SESSION_EXPIRE' => '31536000']);
    assertSessionEnv($maxAllowedExpireCfg['expire'] === 31536000, '允许上限 expire=31536000 应正常生效');
    $minAllowedExpireCfg = loadSessionConfigWithEnv($app, ['SESSION_EXPIRE' => '1']);
    assertSessionEnv($minAllowedExpireCfg['expire'] === 1, '允许下限 expire=1 应正常生效');

    $boolGuardCfg = loadSessionConfigWithEnv($app, [
        'SESSION_NAME' => 'true',
        'SESSION_TYPE' => 'false',
        'SESSION_PREFIX' => 'off',
    ]);
    assertSessionEnv($boolGuardCfg['name'] === 'SID', '布尔转换后的 session.name 应回退为 SID');
    assertSessionEnv($boolGuardCfg['type'] === 'cache', '布尔转换后的 session.type 应回退为 cache');
    assertSessionEnv($boolGuardCfg['prefix'] === 'SID_', '布尔转换后的 session.prefix 应回退为 SID_');

    // session.type 白名单收敛：等价类名、null、未知驱动统一回退 cache，消除 file prefix 绕过与非法驱动崩溃
    $invalidTypes = ['null', 'think\\session\\driver\\File', '\\think\\session\\driver\\File', 'redis', 'custom_driver'];
    foreach ($invalidTypes as $idx => $badType) {
        $cfg = loadSessionConfigWithEnv($app, [
            'SESSION_TYPE' => $badType,
            'SESSION_PREFIX' => '../escape',
        ]);
        assertSessionEnv($cfg['type'] === 'cache', "非法或非白名单 session.type #{$idx} ({$badType}) 应回退为 cache");
    }

    $uppercaseFileCfg = loadSessionConfigWithEnv($app, [
        'SESSION_TYPE' => 'FILE',
        'SESSION_PREFIX' => '..\\escape',
        'SESSION_PATH' => $sessionFileDir,
    ]);
    assertSessionEnv($uppercaseFileCfg['type'] === 'file', '大写 SESSION_TYPE=FILE 应归一化为 file');
    assertSessionEnv($uppercaseFileCfg['prefix'] === 'SID_', 'file 模式下含反斜杠路径穿越的 prefix 应回退为 SID_');
    assertSessionEnv($uppercaseFileCfg['path'] === $sessionFileDir, 'file 模式下 SESSION_PATH 应生效');

    $traversalPrefixCfg = loadSessionConfigWithEnv($app, [
        'SESSION_TYPE' => 'file',
        'SESSION_PREFIX' => '../escape',
        'SESSION_PATH' => $sessionFileDir,
    ]);
    assertSessionEnv($traversalPrefixCfg['type'] === 'file', 'SESSION_TYPE=file 应生效');
    assertSessionEnv($traversalPrefixCfg['prefix'] === 'SID_', 'file 模式下含正斜杠路径穿越的 prefix 应回退为 SID_');
    assertSessionEnv($traversalPrefixCfg['path'] === $sessionFileDir, 'file 模式下 SESSION_PATH 应生效');

    // 5. 运行时验证：session.store 独立路由到指定 cache store，且支持多实例共享登录态与退出删除
    Config::set([
        'default' => 'default_biz_cache',
        'stores' => [
            'default_biz_cache' => [
                'type' => 'File',
                'path' => $defaultCacheDir,
                'prefix' => '',
                'expire' => 0,
                'tag_prefix' => 'tag:',
                'serialize' => [],
            ],
            'shared_session_store' => [
                'type' => 'File',
                'path' => $dedicatedStoreDir,
                'prefix' => '',
                'expire' => 0,
                'tag_prefix' => 'tag:',
                'serialize' => [],
            ],
        ],
    ], 'cache');

    $dedicatedSessionCfg = loadSessionConfigWithEnv($app, [
        'SESSION_TYPE' => 'cache',
        'SESSION_STORE' => 'shared_session_store',
        'SESSION_EXPIRE' => '1800',
        'SESSION_PREFIX' => 'SHARED_SID_',
    ]);
    Config::set($dedicatedSessionCfg, 'session');

    $sid = md5('multi-node-session-id');
    // 节点 A 写入登录态
    $nodeASession = new Session($app);
    $nodeASession->setId($sid);
    $nodeASession->init();
    $nodeASession->set('admin_uid', 1001);
    $nodeASession->save();

    // 断言仅写入独立 store，未污染默认业务缓存 store
    assertSessionEnv(
        Cache::store('default_biz_cache')->get('SHARED_SID_' . $sid) === null,
        '独立 session.store 不应写入默认业务缓存 store'
    );
    assertSessionEnv(
        Cache::store('shared_session_store')->get('SHARED_SID_' . $sid) !== null,
        '独立 session.store 应实际存储会话数据'
    );

    // 节点 B 读取共享登录态并退出销毁
    $nodeBSession = new Session($app);
    $nodeBSession->setId($sid);
    $nodeBSession->init();
    assertSessionEnv(
        $nodeBSession->get('admin_uid') === 1001,
        '多节点共享同一 session.store 时节点 B 应读到节点 A 写入的登录态'
    );
    $nodeBSession->destroy();

    // 节点 A 重新加载确认已退出
    $nodeAAfterLogout = new Session($app);
    $nodeAAfterLogout->setId($sid);
    $nodeAAfterLogout->init();
    assertSessionEnv(
        $nodeAAfterLogout->get('admin_uid') === null,
        '节点 B 退出销毁会话后节点 A 不应再读到登录态'
    );

    // 6. store=null 时跟随 cache.default
    $followDefaultCfg = loadSessionConfigWithEnv($app, []);
    Config::set($followDefaultCfg, 'session');
    $followSid = md5('follow-default-cache-sid');
    $followSession = new Session($app);
    $followSession->setId($followSid);
    $followSession->init();
    $followSession->set('k', 'v');
    $followSession->save();
    assertSessionEnv(
        Cache::store('default_biz_cache')->get('SID_' . $followSid) !== null,
        'session.store=null 时应跟随 cache.default'
    );

    // 7. 单节点 file 模式独立目录与过期 GC：清理过期会话、保留有效会话与永久业务缓存
    Cache::store('default_biz_cache')->set('biz_permanent_key', 'keep-me', 0);

    $fileModeCfg = loadSessionConfigWithEnv($app, [
        'SESSION_TYPE' => 'file',
        'SESSION_EXPIRE' => '60',
        'SESSION_PREFIX' => 'SID_',
        'SESSION_PATH' => $sessionFileDir,
    ]);
    $fileDriver = new SessionFileDriver($app, array_merge($fileModeCfg, [
        'gc_probability' => 0,
        'gc_divisor' => 100,
    ]));

    $expiredSid = md5('expired-file-session');
    $activeSid = md5('active-file-session');
    assertSessionEnv($fileDriver->write($expiredSid, serialize(['user' => 'old'])), '写入过期测试会话失败');
    assertSessionEnv($fileDriver->write($activeSid, serialize(['user' => 'active'])), '写入有效测试会话失败');

    $expiredFile = rtrim($sessionFileDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'SID_' . DIRECTORY_SEPARATOR . 'sess_' . $expiredSid;
    $activeFile = rtrim($sessionFileDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'SID_' . DIRECTORY_SEPARATOR . 'sess_' . $activeSid;
    assertSessionEnv(is_file($expiredFile) && is_file($activeFile), 'file 模式应将会话写入独立目录与前缀子目录');
    assertSessionEnv(touch($expiredFile, time() - 120), '调整过期会话文件 mtime 失败');

    $fileDriver->gc();
    clearstatcache();

    assertSessionEnv(!is_file($expiredFile), 'file 模式 GC 应删除已过期会话文件');
    assertSessionEnv(is_file($activeFile), 'file 模式 GC 不应删除未过期有效会话文件');
    assertSessionEnv(
        $fileDriver->read($activeSid) === serialize(['user' => 'active']),
        'file 模式 GC 后有效会话数据应完整可读'
    );
    assertSessionEnv(
        Cache::store('default_biz_cache')->get('biz_permanent_key') === 'keep-me',
        'file 模式 GC 不得影响独立业务缓存目录中的永久业务缓存'
    );
} catch (Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, 'TEST FAILED: ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    $app->instance('env', $originalEnv);
    restore_error_handler();
    removeTempDirRecursive($tmpBase);
}

if ($exitCode !== 0) {
    exit($exitCode);
}

echo "session_env_config_test passed\n";
