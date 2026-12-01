<?php

use think\App;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;
use think\Request;
use app\admin\service\AdminConfigService;
use app\common\model\ConfigModel;
use app\common\service\ConfigService;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

/**
 * 断言配置缓存行为符合预期。
 *
 * @param bool $condition 断言条件
 * @param string $message 失败原因
 * @return void
 */
function assertAdminConfigCache(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$app = new class (dirname(__DIR__)) extends App {
    /**
     * 在 CLI 中模拟同一应用依次处理多个 HTTP 请求。
     *
     * @return bool
     */
    public function runningInConsole(): bool
    {
        return false;
    }
};
$app->initialize();
$app->instance('request', new Request());

$cachePath = sys_get_temp_dir() . '/ztbcms_admin_config_' . uniqid('', true);
configureIsolatedTestFileCache($cachePath);
$cache = Cache::store();

try {
    Config::set([
        'default' => 'config_cache_test',
        'connections' => [
            'config_cache_test' => [
                'type' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'trigger_sql' => true,
            ],
        ],
    ], 'database');

    Db::execute('CREATE TABLE config (varname TEXT COLLATE NOCASE PRIMARY KEY, value TEXT)');
    Db::execute("INSERT INTO config VALUES ('sitename', '旧名称'), ('admin_operation_switch', '0'), ('nullable', NULL), ('blank', '')");

    $selectCount = 0;
    Db::listen(static function (string $sql) use (&$selectCount): void {
        if (stripos(ltrim($sql), 'SELECT ') === 0) {
            $selectCount++;
        }
    });

    $admin = AdminConfigService::getInstance();
    $common = ConfigService::getInstance();
    Cache::tag(AdminConfigService::CacheTagName)->set('AdminConfig_admin_operation_switch', '1');

    assertAdminConfigCache($admin->getConfig()['data']['sitename'] === '旧名称', '冷缓存应加载全量配置');
    assertAdminConfigCache((new AdminConfigService())->getConfig('admin_operation_switch')['data'] === '0', '应读取全量缓存中的开关值');
    assertAdminConfigCache($selectCount === 1, '同一请求冷缓存应只有一次配置 SELECT');

    $app->instance('request', new Request());
    $reads = $cache->getReadTimes();
    assertAdminConfigCache($common->getConfig('sitename') === '旧名称', '公共服务应读取同一份配置');
    assertAdminConfigCache($admin->getConfig('admin_operation_switch')['data'] === '0', '字符串 0 应直接命中快照');
    assertAdminConfigCache($admin->getConfig('nullable')['data'] === null, '已存在的 null 值应原样返回');
    assertAdminConfigCache($common->getConfig('nullable', '默认') === '默认', '公共服务应保留 null 的默认值语义');
    assertAdminConfigCache($admin->getConfig('blank')['data'] === '', '空字符串应直接命中快照');
    assertAdminConfigCache($selectCount === 1 && $cache->getReadTimes() === $reads + 1, '热缓存应只读取一次驱动且不查库');
    assertAdminConfigCache($admin->getConfig('SITENAME')['data'] === '旧名称', '单项读取应尊重数据库列的大小写匹配规则');
    assertAdminConfigCache($admin->getConfig('absent')['data'] === '', '缺失键应返回空字符串');

    Db::name('config')->where('varname', 'sitename')->update(['value' => '直接写入']);
    assertAdminConfigCache($admin->getConfig(null, false)['data']['sitename'] === '直接写入', '强制全量读取应绕过两级缓存');
    assertAdminConfigCache($admin->getConfig('sitename', false)['data'] === '直接写入', '强制单项读取应绕过两级缓存');
    assertAdminConfigCache($common->getConfig('sitename') === '旧名称', '强制读库不应覆盖当前快照');

    $admin->updateConfig(['sitename' => '保存成功', 'admin_operation_switch' => '1', 'absent' => '不写入']);
    assertAdminConfigCache($common->getConfig('sitename') === '保存成功', '保存后同一请求内公共服务应读到新值');
    assertAdminConfigCache($admin->getConfig('admin_operation_switch')['data'] === '1', '保存后中间件应读到新的日志开关');
    assertAdminConfigCache($admin->getConfig('absent', false)['data'] === '', '后台写入应继续忽略不存在的键');
    assertAdminConfigCache(!$cache->has('AdminConfig_admin_operation_switch'), '保存应清掉旧单项缓存');

    Db::execute("CREATE TRIGGER reject_config_update BEFORE UPDATE ON config
        WHEN NEW.varname = 'admin_operation_switch' BEGIN SELECT RAISE(ABORT, 'reject'); END");
    try {
        $admin->updateConfig(['sitename' => '事务回滚', 'admin_operation_switch' => '0']);
        throw new RuntimeException('失败的配置写入应抛出数据库异常');
    } catch (\think\db\exception\PDOException $exception) {
        assertAdminConfigCache($admin->getConfig('sitename', false)['data'] === '保存成功', '批量更新失败应回滚前面的写入');
    }

    ConfigModel::editConfigs(['sitename' => '旧模型保存']);
    assertAdminConfigCache($admin->getConfig('sitename')['data'] === '旧模型保存', '旧模型保存应清理请求内快照');

    Cache::tag(AdminConfigService::CacheTagName)->set('AdminConfig_', ['sitename' => '另一请求刷新']);
    $app->instance('request', new Request());
    assertAdminConfigCache($common->getConfig('sitename') === '另一请求刷新', '新请求应从共享缓存加载自己的快照');
    $admin->clearConfigCache();
    assertAdminConfigCache($common->getConfig('sitename') === '旧模型保存', '手动清理应同时清理两级缓存');
} finally {
    $cache->clear();
}

echo "后台配置缓存测试通过\n";
