<?php

use app\api\middleware\ApiRateLimit;
use Predis\Command\Processor\KeyPrefixProcessor;
use Predis\Command\Redis\EVAL_;
use think\App;
use think\cache\driver\Redis as RedisDriver;
use think\facade\Config;
use think\Request;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

$app = new App(dirname(__DIR__));
$app->initialize();

error_reporting(E_ALL);

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

/**
 * 断言条件成立
 *
 * @param bool   $condition 条件
 * @param string $message   失败消息
 * @return void
 */
function assertRateLimitTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * 断言严格相等
 *
 * @param mixed  $expected 期望值
 * @param mixed  $actual   实际值
 * @param string $message  失败消息
 * @return void
 */
function assertRateLimitSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            $message . ' | expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true)
        );
    }
}

/**
 * 构造隔离的 RedisDriver（不建立真实 TCP 连接，仅注入 mock handler 与 options）
 *
 * @param object $handler 模拟 Redis 客户端
 * @param string $prefix  缓存前缀
 * @return RedisDriver
 */
function createMockRedisDriver(object $handler, string $prefix = 'ztb:'): RedisDriver
{
    $ref = new ReflectionClass(RedisDriver::class);
    /** @var RedisDriver $store */
    $store = $ref->newInstanceWithoutConstructor();
    $handlerProp = $ref->getProperty('handler');
    $handlerProp->setAccessible(true);
    $handlerProp->setValue($store, $handler);
    $optionsProp = $ref->getProperty('options');
    $optionsProp->setAccessible(true);
    $optionsProp->setValue($store, ['prefix' => $prefix]);
    return $store;
}

/**
 * 构造测试请求
 *
 * @param string $action     方法名
 * @param string $remoteAddr 直连来源 IP
 * @param array  $headers    额外 $_SERVER HTTP 头
 * @param array  $rateConfig 限流配置
 * @return Request
 */
function buildRateLimitRequest(string $action, string $remoteAddr, array $headers, array $rateConfig): Request
{
    $server = array_merge(['REMOTE_ADDR' => $remoteAddr], $headers);
    $req = new Request();
    $req->setController('Demo');
    $req->setAction($action);
    $req->withServer($server);
    $req->apiRateLimit = $rateConfig;
    return $req;
}

$cacheDir = sys_get_temp_dir() . '/ztbcms_rate_limit_cache_' . getmypid() . '_' . uniqid('', true) . '/';
$originalAdminConfig = Config::get('admin');
$exitCode = 0;

try {
    mkdir($cacheDir, 0777, true);
    configureIsolatedTestFileCache($cacheDir);

    $middleware = new ApiRateLimit();
    $passNext = static function () {
        return json(['status' => true, 'code' => 200, 'msg' => 'ok']);
    };

    // 1. 受信反向代理下不同真实客户端 IP 拥有独立限流桶
    Config::set(array_merge(is_array($originalAdminConfig) ? $originalAdminConfig : [], [
        'proxy_server_ips' => ['10.0.0.1'],
        'proxy_client_ip_headers' => ['X-Forwarded-For'],
    ]), 'admin');

    $rateCfg = [
        'enabled' => true,
        'actions' => ['*'],
        'except' => [],
        'max_requests' => 1,
        'decay_seconds' => 30,
        'rules' => [],
    ];

    $reqA1 = buildRateLimitRequest('sendCode', '10.0.0.1', ['HTTP_X_FORWARDED_FOR' => '203.0.113.10'], $rateCfg);
    assertRateLimitSame(200, $middleware->handle($reqA1, $passNext)->getCode(), '客户端 A 第 1 次请求应放行');

    $reqA2 = buildRateLimitRequest('sendCode', '10.0.0.1', ['HTTP_X_FORWARDED_FOR' => '203.0.113.10'], $rateCfg);
    $respA2 = $middleware->handle($reqA2, $passNext);
    assertRateLimitSame(429, $respA2->getCode(), '客户端 A 第 2 次请求应返回 HTTP 429');
    assertRateLimitSame(429, (int) ($respA2->getData()['code'] ?? 0), '业务 code 应为 429');
    $retryAfter = $respA2->getHeader('Retry-After');
    assertRateLimitTrue(is_string($retryAfter) && ctype_digit($retryAfter) && (int) $retryAfter > 0 && (int) $retryAfter <= 30, '超限响应应包含合法 Retry-After 头');

    $reqB1 = buildRateLimitRequest('sendCode', '10.0.0.1', ['HTTP_X_FORWARDED_FOR' => '203.0.113.20'], $rateCfg);
    assertRateLimitSame(200, $middleware->handle($reqB1, $passNext)->getCode(), '客户端 B 应使用独立限流桶正常放行');

    // 2. 未配置受信代理时必须忽略伪造 X-Forwarded-For（防绕过）
    Config::set(array_merge(is_array($originalAdminConfig) ? $originalAdminConfig : [], [
        'proxy_server_ips' => [],
        'proxy_client_ip_headers' => ['X-Forwarded-For'],
    ]), 'admin');

    $reqSpoof1 = buildRateLimitRequest('login', '198.51.100.5', ['HTTP_X_FORWARDED_FOR' => '1.1.1.1'], $rateCfg);
    assertRateLimitSame(200, $middleware->handle($reqSpoof1, $passNext)->getCode(), '直连来源第 1 次请求应放行');

    $reqSpoof2 = buildRateLimitRequest('login', '198.51.100.5', ['HTTP_X_FORWARDED_FOR' => '2.2.2.2'], $rateCfg);
    $respSpoof2 = $middleware->handle($reqSpoof2, $passNext);
    assertRateLimitSame(429, $respSpoof2->getCode(), '未配置受信代理时伪造 XFF 不得绕过限流');

    // 3. http_status 兼容开关（控制器级 / 规则级 / 非法值回退 429）
    $compatCfg = array_merge($rateCfg, ['http_status' => 200]);
    $reqCompat1 = buildRateLimitRequest('legacy', '198.51.100.9', [], $compatCfg);
    $reqCompat2 = buildRateLimitRequest('legacy', '198.51.100.9', [], $compatCfg);
    $middleware->handle($reqCompat1, $passNext);
    $respCompat2 = $middleware->handle($reqCompat2, $passNext);
    assertRateLimitSame(200, $respCompat2->getCode(), '配置 http_status=200 时应返回 HTTP 200');
    assertRateLimitSame(429, (int) ($respCompat2->getData()['code'] ?? 0), '兼容模式下业务 code 仍应为 429');
    assertRateLimitTrue((int) $respCompat2->getHeader('Retry-After') > 0, '兼容模式下仍应携带 Retry-After 头');

    $ruleOverrideCfg = array_merge($rateCfg, [
        'http_status' => 200,
        'rules' => [
            'strictAct' => ['max_requests' => 1, 'decay_seconds' => 20, 'http_status' => 429],
            'badStatusAct' => ['max_requests' => 1, 'decay_seconds' => 20, 'http_status' => 999],
        ],
    ]);
    $middleware->handle(buildRateLimitRequest('strictAct', '198.51.100.10', [], $ruleOverrideCfg), $passNext);
    assertRateLimitSame(429, $middleware->handle(buildRateLimitRequest('strictAct', '198.51.100.10', [], $ruleOverrideCfg), $passNext)->getCode(), 'rule 级 http_status 应覆盖控制器级');
    $middleware->handle(buildRateLimitRequest('badStatusAct', '198.51.100.11', [], $ruleOverrideCfg), $passNext);
    assertRateLimitSame(429, $middleware->handle(buildRateLimitRequest('badStatusAct', '198.51.100.11', [], $ruleOverrideCfg), $passNext)->getCode(), '非法 http_status 应回退 429');

    // 4. checkActionMatch 非字符串元素容错
    $matchRef = new ReflectionMethod(ApiRateLimit::class, 'checkActionMatch');
    $matchRef->setAccessible(true);
    assertRateLimitSame(true, $matchRef->invoke($middleware, 'Ping', [123, null, ['x'], 'ping']), 'checkActionMatch 应安全忽略非字符串元素');

    // 5. phpredis 模式 Lua 原子限流 + 单前缀 + TTL=-1 遗留键自愈
    $redisMethod = new ReflectionMethod(ApiRateLimit::class, 'hitRateLimitByRedis');
    $redisMethod->setAccessible(true);

    $phpredisHandler = new class {
        /** @var array<string, int> */
        public array $counts = [];
        /** @var array<string, int> */
        public array $ttls = [];
        /** @var array */
        public array $lastEvalArgs = [];

        public function eval(string $script, array $args = [], int $numKeys = 0): array
        {
            $this->lastEvalArgs = ['script' => $script, 'args' => $args, 'numKeys' => $numKeys];
            $key = $args[0];
            $decay = (int) $args[1];
            $this->counts[$key] = ($this->counts[$key] ?? 0) + 1;
            if (!array_key_exists($key, $this->ttls)) {
                $this->ttls[$key] = -1;
            }
            if ($this->counts[$key] === 1 || $this->ttls[$key] < 0) {
                $this->ttls[$key] = $decay;
            }
            return [$this->counts[$key], $this->ttls[$key]];
        }
    };
    $phpredisStore = createMockRedisDriver($phpredisHandler, 'ztb:');
    $r1 = $redisMethod->invoke($middleware, $phpredisStore, 'api_rate_limit:api|demo|send|1.2.3.4', 45);
    assertRateLimitSame(1, $r1['count'], 'phpredis 首次计数应为 1');
    assertRateLimitSame(45, $r1['retry_after'], 'phpredis 首次 TTL 应为 45');
    assertRateLimitSame(1, $phpredisHandler->lastEvalArgs['numKeys'], 'phpredis eval numKeys 应为 1');
    assertRateLimitSame('ztb:api_rate_limit:api|demo|send|1.2.3.4', $phpredisHandler->lastEvalArgs['args'][0], 'phpredis key 应恰好含 1 份前缀');

    // 模拟历史 TTL=-1 遗留键被自愈补设过期时间
    $phpredisHandler->counts['ztb:api_rate_limit:api|demo|send|1.2.3.4'] = 5;
    $phpredisHandler->ttls['ztb:api_rate_limit:api|demo|send|1.2.3.4'] = -1;
    $rHeal = $redisMethod->invoke($middleware, $phpredisStore, 'api_rate_limit:api|demo|send|1.2.3.4', 45);
    assertRateLimitSame(6, $rHeal['count'], '遗留键自愈计数应递增为 6');
    assertRateLimitSame(45, $rHeal['retry_after'], '遗留键 TTL=-1 应被 Lua 原子补设过期时间');

    // 6. Predis 模式防双重前缀与 eval($lua, 1, $key, $decay) 签名校验
    $predisStub = new class implements \Predis\ClientInterface {
        /** @var array */
        public array $capturedEval = [];
        /** @var string */
        public string $processedFinalKey = '';

        public function __call($commandID, $arguments)
        {
            if (strtolower((string) $commandID) === 'eval') {
                $this->capturedEval = $arguments;
                $cmd = new EVAL_();
                $cmd->setRawArguments($arguments);
                (new KeyPrefixProcessor('ztb:'))->process($cmd);
                $processed = $cmd->getArguments();
                $this->processedFinalKey = (string) ($processed[2] ?? '');
                return [2, 28];
            }
            return null;
        }
        public function getProfile() { return null; }
        public function getCommandFactory() { return null; }
        public function getOptions() { return null; }
        public function connect() {}
        public function disconnect() {}
        public function getConnection() { return null; }
        public function createCommand($commandID, $arguments = []) { return null; }
        public function executeCommand(\Predis\Command\CommandInterface $command) { return null; }
        public function executeRaw(array $arguments, &$error = null) { return null; }
    };
    $predisStore = createMockRedisDriver($predisStub, '');
    $predisRes = $redisMethod->invoke($middleware, $predisStore, 'api_rate_limit:api|demo|send|5.6.7.8', 60);
    assertRateLimitSame(2, $predisRes['count'], 'Predis 计数解析正确');
    assertRateLimitSame(28, $predisRes['retry_after'], 'Predis TTL 解析正确');
    assertRateLimitSame(1, $predisStub->capturedEval[1] ?? null, 'Predis eval 第 2 参数 numKeys 应为 1');
    assertRateLimitSame('api_rate_limit:api|demo|send|5.6.7.8', $predisStub->capturedEval[2] ?? null, 'Predis 传入业务键不得手动拼接前缀');
    assertRateLimitSame('ztb:api_rate_limit:api|demo|send|5.6.7.8', $predisStub->processedFinalKey, '经 Predis KeyPrefixProcessor 处理后最终键应恰好只有 1 份 ztb: 前缀');

    // 7. Lua eval 不可用时降级 incrby + ttl + expire 兜底（消除永久封禁）
    $fallbackHandler = new class {
        public int $count = 3;
        public int $ttlValue = -1;
        public int $expireCalledWith = 0;

        public function eval(string $script, array $args = [], int $numKeys = 0)
        {
            throw new \RuntimeException('ERR unknown command EVAL');
        }
        public function incrby(string $key, int $step): int
        {
            $this->count += $step;
            return $this->count;
        }
        public function ttl(string $key): int
        {
            return $this->ttlValue;
        }
        public function expire(string $key, int $seconds): bool
        {
            $this->expireCalledWith = $seconds;
            $this->ttlValue = $seconds;
            return true;
        }
    };
    $fallbackStore = createMockRedisDriver($fallbackHandler, 'ztb:');
    $fallbackRes = $redisMethod->invoke($middleware, $fallbackStore, 'api_rate_limit:api|demo|send|9.9.9.9', 55);
    assertRateLimitSame(4, $fallbackRes['count'], '降级路径计数应正确递增为 4');
    assertRateLimitSame(55, $fallbackHandler->expireCalledWith, '降级路径检测到 TTL=-1 时即使 count>1 也必须补设过期时间');
    assertRateLimitSame(55, $fallbackRes['retry_after'], '降级路径 retry_after 应为补设后的 TTL');

    // 8. Predis (__call 动态分发，method_exists('ttl') === false) 降级路径验证
    $predisFallbackStub = new class implements \Predis\ClientInterface {
        public int $count = 5;
        public int $ttlValue = -1;
        /** @var string[] */
        public array $calledCommands = [];
        public int $expireCalledWith = 0;

        public function __call($commandID, $arguments)
        {
            $cmd = strtolower((string) $commandID);
            $this->calledCommands[] = $cmd;
            if ($cmd === 'eval') {
                throw new \RuntimeException('ERR unknown command EVAL');
            }
            if ($cmd === 'incrby') {
                $this->count += (int) $arguments[1];
                return $this->count;
            }
            if ($cmd === 'ttl') {
                return $this->ttlValue;
            }
            if ($cmd === 'expire') {
                $this->expireCalledWith = (int) $arguments[1];
                $this->ttlValue = (int) $arguments[1];
                return 1;
            }
            return null;
        }
        public function getProfile() { return null; }
        public function getCommandFactory() { return null; }
        public function getOptions() { return null; }
        public function connect() {}
        public function disconnect() {}
        public function getConnection() { return null; }
        public function createCommand($commandID, $arguments = []) { return null; }
        public function executeCommand(\Predis\Command\CommandInterface $command) { return null; }
        public function executeRaw(array $arguments, &$error = null) { return null; }
    };
    assertRateLimitSame(false, method_exists($predisFallbackStub, 'ttl'), '前置断言：模拟 Predis 不显式声明 ttl() 方法');
    $predisFallbackStore = createMockRedisDriver($predisFallbackStub, '');
    $predisHealRes = $redisMethod->invoke($middleware, $predisFallbackStore, 'api_rate_limit:api|demo|send|8.8.8.8', 60);
    assertRateLimitSame(6, $predisHealRes['count'], 'Predis 降级路径计数应从 5 递增到 6');
    assertRateLimitSame(['eval', 'incrby', 'ttl', 'expire'], $predisFallbackStub->calledCommands, 'Predis 降级路径必须通过 __call 实际调用 ttl 与 expire');
    assertRateLimitSame(60, $predisFallbackStub->expireCalledWith, 'Predis 降级检测到 TTL=-1 应补设过期时间');
    assertRateLimitSame(60, $predisHealRes['retry_after'], 'Predis 降级自愈后 retry_after 应为 60');

    // 已有正常 TTL=15 时不应重设过期时间
    $predisFallbackStub->calledCommands = [];
    $predisFallbackStub->expireCalledWith = 0;
    $predisFallbackStub->ttlValue = 15;
    $predisKeepRes = $redisMethod->invoke($middleware, $predisFallbackStore, 'api_rate_limit:api|demo|send|8.8.8.8', 60);
    assertRateLimitSame(7, $predisKeepRes['count'], 'Predis 降级保留窗口时计数应为 7');
    assertRateLimitSame(['eval', 'incrby', 'ttl'], $predisFallbackStub->calledCommands, 'TTL 正常时不得重复调用 expire');
    assertRateLimitSame(0, $predisFallbackStub->expireCalledWith, 'TTL 正常时 expire 不应被调用');
    assertRateLimitSame(15, $predisKeepRes['retry_after'], 'TTL 正常时 retry_after 应返回剩余 15 秒');
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    $exitCode = 1;
} finally {
    Config::set($originalAdminConfig ?? [], 'admin');
    restore_error_handler();
    if (is_dir($cacheDir)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($cacheDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($cacheDir);
    }
}

if ($exitCode === 0) {
    echo "api_rate_limit_middleware_test passed\n";
}
exit($exitCode);
