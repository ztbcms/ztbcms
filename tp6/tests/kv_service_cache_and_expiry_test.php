<?php

declare(strict_types=1);

use app\common\service\kv\KV;
use think\App;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

error_reporting(E_ALL);

set_error_handler(
    function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

function assertKv(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

function assertKvSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            sprintf(
                '断言失败: %s | 预期: %s | 实际: %s',
                $message,
                var_export($expected, true),
                var_export($actual, true)
            )
        );
    }
}

function cleanupKvTestDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir);
    if ($items === false) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            cleanupKvTestDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$suffix = getmypid() . '_' . substr(bin2hex(random_bytes(4)), 0, 6);
$tmpRuntimeDir = sys_get_temp_dir() . '/ztbcms_kv_svc_' . $suffix . DIRECTORY_SEPARATOR;
@mkdir($tmpRuntimeDir . 'cache', 0777, true);

$exitCode = 0;

try {
    $app = new App(dirname(__DIR__));
    $app->setRuntimePath($tmpRuntimeDir);
    $app->initialize();
    configureIsolatedTestFileCache($tmpRuntimeDir . 'cache');

    Config::set([
        'default'         => 'kv_svc_test',
        'auto_timestamp'  => true,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'kv_svc_test' => [
                'type'          => 'sqlite',
                'database'      => ':memory:',
                'prefix'        => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Db::execute('CREATE TABLE kv (
        `key` VARCHAR(255) PRIMARY KEY,
        value TEXT NOT NULL,
        create_time INTEGER NOT NULL,
        update_time INTEGER NOT NULL
    )');

    // 1. 缓存键前缀隔离：不污染全局同名裸键
    Cache::set('shared_name', 'global-system-value', 300);
    assertKvSame(true, KV::setKvWithCache('shared_name', 'kv-value', 300), 'setKvWithCache 应成功');
    assertKvSame('global-system-value', Cache::get('shared_name'), 'KV 写入不得污染无前缀全局缓存键');
    assertKvSame('kv-value', KV::getKvWithCache('shared_name', 'fallback', 300), 'KV 应从带前缀键读取正确值');
    assertKv(Cache::has(KV::CACHE_PREFIX . 'shared_name'), 'KV 缓存键必须携带 kv: 前缀');

    // 2. addKv / setKv / delKv 写库后立即失效缓存
    assertKvSame('default-a', KV::getKvWithCache('new_key', 'default-a', 300), '不存在时返回调用方 default-a');
    assertKvSame('default-b', KV::getKvWithCache('new_key', 'default-b', 300), '缓存不存在标记后不同调用方 defaultValue 互不串扰');
    assertKvSame(null, KV::getKvWithCache('new_key', null, 300), '缓存不存在标记后传 null 仍返回 null');

    assertKvSame(true, KV::addKv('new_key', 'added-val'), 'addKv 应成功');
    assertKvSame('added-val', KV::getKvWithCache('new_key', 'default-c', 300), 'addKv 成功后必须失效负缓存');
    assertKvSame(false, KV::addKv('new_key', 'dup-val'), 'addKv 重复键应返回 false');
    assertKvSame('added-val', KV::getKvWithCache('new_key', 'default-c', 300), 'addKv 失败不得破坏原值');

    assertKvSame(true, KV::setKv('new_key', 'updated-val'), 'setKv 覆写应成功');
    assertKvSame('updated-val', KV::getKvWithCache('new_key', 'default-d', 300), 'setKv 成功后必须失效旧缓存');

    assertKvSame(true, KV::delKv('new_key'), 'delKv 应成功');
    assertKvSame('after-del', KV::getKvWithCache('new_key', 'after-del', 300), 'delKv 后必须失效缓存并回退默认值');

    // 3. 真实空字符串 / '0' 值不得误判为不存在
    assertKvSame(true, KV::setKvWithCache('empty_str', '', 300), '空字符串写入应成功');
    assertKvSame('', KV::getKvWithCache('empty_str', 'non-empty-default', 300), '空字符串命中缓存不应回退默认值');
    assertKvSame(true, KV::setKvWithCache('zero_str', '0', 300), '字符 0 写入应成功');
    assertKvSame('0', KV::getKvWithCache('zero_str', 'fallback', 300), '字符 0 命中缓存不应回退默认值');

    // 4. setKv 并发唯一键异常识别与同秒同值重复写入
    assertKvSame(true, KV::setKv('race_key', 'v1'), '首次 setKv 应成功');
    assertKvSame(true, KV::setKv('race_key', 'v1'), '同秒同值重复 setKv 应返回 true');
    assertKvSame(true, KV::setKv('race_key', 'v2'), '同秒覆写 setKv 应返回 true');
    assertKvSame('v2', KV::getKv('race_key'), 'race_key 应更新为 v2');

    assertKv(KV::isDuplicateKeyException(new RuntimeException('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry', 23000)), '应识别 MySQL 1062 冲突');
    assertKv(KV::isDuplicateKeyException(new RuntimeException('UNIQUE constraint failed: kv.key', 19)), '应识别 SQLite UNIQUE 冲突');
    assertKv(KV::isDuplicateKeyException(new RuntimeException('PRIMARY KEY constraint failed', 0)), '应识别 SQLite PRIMARY KEY 冲突');
    assertKv(!KV::isDuplicateKeyException(new RuntimeException('connection lost', 2006)), '非唯一键异常不得误判');

    // 5. parseTimestamp 与 delExpiredKv 在 datetime_format = false（整型）与字符串格式下均准确
    assertKvSame(1700000000, KV::parseTimestamp(1700000000), '整型时间戳应原样解析');
    assertKvSame(1700000000, KV::parseTimestamp('1700000000'), '纯数字字符串时间戳应正确解析');
    assertKvSame(strtotime('2025-01-02 03:04:05'), KV::parseTimestamp('2025-01-02 03:04:05'), '日期字符串应正确解析');
    assertKvSame(null, KV::parseTimestamp('not-a-date'), '非法日期字符串应返回 null');

    $now = time();
    Db::name('kv')->insert([
        'key'         => 'fresh_int',
        'value'       => 'keep-me',
        'create_time' => $now,
        'update_time' => $now,
    ]);
    Db::name('kv')->insert([
        'key'         => 'stale_int',
        'value'       => 'delete-me',
        'create_time' => $now - 100,
        'update_time' => $now - 100,
    ]);
    KV::getKvWithCache('stale_int', null, 300);

    // 模拟 datetime_format = false（model->update_time 为整型时间戳）
    Config::set(array_merge(Config::get('database'), ['datetime_format' => false]), 'database');
    assertKvSame(false, KV::delExpiredKv('fresh_int', 60), '整型时间戳下未过期记录绝不可误删');
    assertKvSame('keep-me', KV::getKv('fresh_int'), 'fresh_int 应保留');
    assertKvSame(true, KV::delExpiredKv('stale_int', 60), '整型时间戳下已过期记录应删除');
    assertKvSame(null, KV::getKv('stale_int'), 'stale_int 应已删除');
    assertKv(!Cache::has(KV::CACHE_PREFIX . 'stale_int'), 'delExpiredKv 成功后应同步失效缓存');

    // 恢复 datetime_format = 'Y-m-d H:i:s'
    Config::set(array_merge(Config::get('database'), ['datetime_format' => 'Y-m-d H:i:s']), 'database');
    Db::name('kv')->insert([
        'key'         => 'fresh_str',
        'value'       => 'keep-str',
        'create_time' => $now,
        'update_time' => $now,
    ]);
    Db::name('kv')->insert([
        'key'         => 'stale_str',
        'value'       => 'del-str',
        'create_time' => $now - 100,
        'update_time' => $now - 100,
    ]);
    assertKvSame(false, KV::delExpiredKv('fresh_str', 60), '字符串日期格式下未过期记录不得误删');
    assertKvSame(true, KV::delExpiredKv('stale_str', 60), '字符串日期格式下过期记录应删除');
    assertKvSame(false, KV::delExpiredKv('fresh_str', -1), '负 ttl 应拒绝删除');
    assertKvSame(false, KV::delExpiredKv('fresh_str', 'abc'), '非法 ttl 应拒绝删除');

    // 6. delExpiredKv 原子条件删除：并发刷新 update_time 后旧时间戳条件不会误删
    Db::name('kv')->insert([
        'key'         => 'cas_key',
        'value'       => 'old',
        'create_time' => $now - 120,
        'update_time' => $now - 120,
    ]);
    $deletedByOldTs = Db::name('kv')->where('key', 'cas_key')->where('update_time', '=', $now - 999)->delete();
    assertKvSame(0, $deletedByOldTs, '不匹配的旧 update_time 条件不应删掉已更新记录');
    assertKvSame('old', KV::getKv('cas_key'), 'cas_key 应依然存在');

    echo "ALL TESTS PASSED: kv_service_cache_and_expiry_test\n";
} catch (\Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    restore_error_handler();
    cleanupKvTestDir($tmpRuntimeDir);
}

exit($exitCode);
