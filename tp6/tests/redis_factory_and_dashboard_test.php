<?php

use app\admin\controller\redis\Admin;
use app\common\libs\redis\RedisFactory;
use Predis\Client;
use Predis\Response\ServerException;
use think\App;
use think\facade\Config;
use think\Request;
use think\response\Json;

require dirname(__DIR__) . '/vendor/autoload.php';

error_reporting(E_ALL);

set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

/**
 * 断言条件成立
 *
 * @param bool   $condition 条件表达式
 * @param string $message   失败提示
 * @return void
 */
function assertRedisFactoryDashboard(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$exitCode = 0;
$app = new App(dirname(__DIR__));
$app->initialize();
Config::set(['close' => true], 'log');

$originalRedisConfig = Config::get('redis');
$instanceProp = new ReflectionProperty(RedisFactory::class, 'instance');
$instanceProp->setAccessible(true);
$originalInstances = $instanceProp->getValue(null);

try {
    // 1. RedisFactory::connection() 应默认读取 config('redis.default')
    $instanceProp->setValue(null, []);
    Config::set([
        'default' => 'cache_primary',
        'connections' => [
            'default' => ['scheme' => 'tcp', 'host' => '127.0.0.1', 'port' => 6379],
            'cache_primary' => ['scheme' => 'tcp', 'host' => '127.0.0.2', 'port' => 6380],
            'queue_secondary' => ['scheme' => 'tcp', 'host' => '127.0.0.3', 'port' => 6381],
        ],
    ], 'redis');

    $cDefault = RedisFactory::connection();
    $cNull = RedisFactory::connection(null);
    $cEmpty = RedisFactory::connection('');
    $cExplicit = RedisFactory::connection('queue_secondary');
    assertRedisFactoryDashboard($cDefault instanceof Client, '无参调用应返回 Client 实例');
    assertRedisFactoryDashboard($cDefault === $cNull && $cDefault === $cEmpty, '无参/null/"" 均应复用 redis.default 连接');
    assertRedisFactoryDashboard($cDefault->getConnection()->getParameters()->host === '127.0.0.2', '默认连接应命中 redis.default=cache_primary');
    assertRedisFactoryDashboard($cExplicit->getConnection()->getParameters()->host === '127.0.0.3', '显式连接名应覆盖默认连接');

    // 1.1 connections 非数组或缺失目标连接应抛出清晰异常
    Config::set(['default' => 'default', 'connections' => 'not-an-array'], 'redis');
    $instanceProp->setValue(null, []);
    $threw = false;
    try {
        RedisFactory::connection();
    } catch (\Exception $e) {
        $threw = strpos($e->getMessage(), 'redis connection not found') !== false;
    }
    assertRedisFactoryDashboard($threw, 'connections 非数组时应抛出 redis connection not found 异常');

    // 2. Admin::dashboard() 在 connections 为 null/非数组时不崩溃且返回空列表
    /** @var Admin $controller */
    $controller = (new ReflectionClass(Admin::class))->newInstanceWithoutConstructor();
    $request = new Request();
    $request->withServer(['REQUEST_METHOD' => 'GET'])->withGet(['_action' => 'getDashboard']);
    $app->instance('request', $request);

    Config::set(['default' => 'default', 'connections' => null], 'redis');
    $emptyRes = $controller->dashboard($request);
    assertRedisFactoryDashboard($emptyRes instanceof Json, 'connections=null 应返回 Json');
    $emptyData = $emptyRes->getData();
    assertRedisFactoryDashboard(($emptyData['status'] ?? false) === true && $emptyData['data'] === [], 'connections=null 应返回成功空数组');

    // 3. 多实例混合：ServerException（密码错误/禁用 INFO）、嵌套缺失字段（含 0 值保留）、扁平返回
    $stubThrow = new class {
        public function info()
        {
            throw new ServerException('ERR operation not permitted');
        }
    };
    $stubPartialZero = new class {
        public function info()
        {
            return [
                'Server' => ['redis_version' => '7.0.1', 'uptime_in_days' => 0],
                'Clients' => ['connected_clients' => '0'],
                // 故意缺失 Memory 与 Stats
            ];
        }
    };
    $stubFlat = new class {
        public function info()
        {
            return [
                'redis_version' => '6.2.14',
                'uptime_in_days' => 12,
                'used_memory_human' => '1.20M',
                'used_memory_peak_human' => '2.40M',
                'connected_clients' => 5,
                'total_connections_received' => 0,
            ];
        }
    };

    Config::set([
        'default' => 'partial',
        'connections' => [
            'auth_fail' => ['scheme' => 'tcp'],
            'partial' => ['scheme' => 'tcp'],
            'flat' => ['scheme' => 'tcp'],
        ],
    ], 'redis');
    $instanceProp->setValue(null, [
        'auth_fail' => $stubThrow,
        'partial' => $stubPartialZero,
        'flat' => $stubFlat,
    ]);

    $res = $controller->dashboard($request);
    $payload = $res->getData();
    assertRedisFactoryDashboard(($payload['status'] ?? false) === true && count($payload['data']) === 3, '多实例概览应完整返回 3 条记录而不中断');

    $byConn = [];
    foreach ($payload['data'] as $item) {
        $byConn[$item['connection']] = $item;
    }

    assertRedisFactoryDashboard(
        $byConn['auth_fail']['running'] === false
        && !array_key_exists('version', $byConn['auth_fail'])
        && count($byConn['auth_fail']['info']) === 6
        && $byConn['auth_fail']['info']['redis_version'] === '-',
        'ServerException 分支应被捕获并统一返回 running=false 与 6 个 "-" 占位字段'
    );
    assertRedisFactoryDashboard(
        $byConn['partial']['running'] === true
        && $byConn['partial']['info']['redis_version'] === '7.0.1'
        && $byConn['partial']['info']['uptime_in_days'] === '0'
        && $byConn['partial']['info']['connected_clients'] === '0'
        && $byConn['partial']['info']['used_memory_human'] === '-'
        && $byConn['partial']['info']['used_memory_peak_human'] === '-'
        && $byConn['partial']['info']['total_connections_received'] === '-',
        '嵌套缺失字段应回退 "-" 且 0/"0" 数值必须保留为 "0"'
    );
    assertRedisFactoryDashboard(
        $byConn['flat']['running'] === true
        && $byConn['flat']['info']['redis_version'] === '6.2.14'
        && $byConn['flat']['info']['total_connections_received'] === '0'
        && $byConn['flat']['info']['used_memory_peak_human'] === '2.40M',
        '扁平 info 数组应兼容读取且保留 0 值'
    );

    echo "redis_factory_and_dashboard_test passed\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    $instanceProp->setValue(null, $originalInstances);
    if (is_array($originalRedisConfig)) {
        Config::set($originalRedisConfig, 'redis');
    }
    restore_error_handler();
}

exit($exitCode);
