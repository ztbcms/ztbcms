<?php
/**
 * Author: Jayin Taung <tonjayin@gmail.com>
 */

namespace app\api\middleware;

use think\facade\Cache;
use think\response\Json;
use think\cache\driver\Redis as RedisDriver;

use app\common\libs\helper\ClientIpHelper;

class ApiRateLimit
{
    /**
     * 原子递增并保证过期时间存在的 Redis Lua 脚本（返回值：{current, ttl}）
     */
    private const REDIS_RATE_LIMIT_LUA = <<<'LUA'
local current = redis.call('INCR', KEYS[1])
local ttl = redis.call('TTL', KEYS[1])
if current == 1 or ttl < 0 then
    redis.call('EXPIRE', KEYS[1], tonumber(ARGV[1]))
    ttl = tonumber(ARGV[1])
end
return {current, ttl}
LUA;

    /**
     * 进入请求
     *
     * @param $request
     * @param \Closure $next
     *
     * @return mixed
     */
    public function handle($request, \Closure $next)
    {
        $action = (string) $request->action();
        $rateLimitResult = $this->checkApiRateLimit($request, $action);
        if ($rateLimitResult !== true) {
            return $rateLimitResult;
        }

        return $next($request);
    }

    /**
     * 检测控制器的方法是否匹配
     *
     * @param mixed $action 控制器方法名
     * @param array $arr    待匹配列表
     *
     * @return bool
     */
    private function checkActionMatch($action, array $arr): bool
    {
        if (empty($arr)) {
            return false;
        }

        $normalized = [];
        foreach ($arr as $item) {
            if (is_string($item)) {
                $normalized[] = strtolower($item);
            }
        }
        if (empty($normalized)) {
            return false;
        }

        $normalizedAction = strtolower((string) $action);
        return in_array($normalizedAction, $normalized, true) || in_array('*', $normalized, true);
    }

    /**
     * 检测 API 速率限制
     *
     * @param $request
     * @param string $action
     *
     * @return true|Json
     */
    private function checkApiRateLimit($request, string $action)
    {
        $config = $this->resolveRateLimitConfig($request);
        if (empty($config['enabled'])) {
            return true;
        }

        $exceptActions = $config['except'] ?? [];
        if (is_array($exceptActions) && !empty($exceptActions) && $this->checkActionMatch($action, $exceptActions)) {
            return true;
        }

        $limitActions = $config['actions'] ?? ['*'];
        if (!is_array($limitActions) || !$this->checkActionMatch($action, $limitActions)) {
            return true;
        }

        $rule = $this->resolveRateLimitRule($action, $config);
        $maxRequests = intval($rule['max_requests'] ?? 0);
        $decaySeconds = intval($rule['decay_seconds'] ?? 0);
        if ($maxRequests <= 0 || $decaySeconds <= 0) {
            return true;
        }

        $hitResult = $this->hitRateLimit($request, $action, $decaySeconds);
        $count = intval($hitResult['count'] ?? 0);
        if ($count > $maxRequests) {
            $retryAfter = max(1, intval($hitResult['retry_after'] ?? $decaySeconds));
            $httpStatus = $this->resolveRateLimitHttpStatus($rule, $config);
            return json(createReturn(false, null, '请求过于频繁，请稍后再试', 429), $httpStatus)
                ->header(['Retry-After' => (string) $retryAfter]);
        }
        return true;
    }

    /**
     * 解析速率限制配置
     *
     * @param $request
     *
     * @return array
     */
    private function resolveRateLimitConfig($request): array
    {
        $config = $request->apiRateLimit ?? null;
        if (!is_array($config) || empty($config)) {
            // 未通过 BaseApi 注入配置，默认不启用限流
            return ['enabled' => false];
        }

        return array_merge($this->getDefaultRateLimitConfig(), $config);
    }

    /**
     * 获取默认速率限制配置
     *
     * @return array
     */
    private function getDefaultRateLimitConfig(): array
    {
        return [
            'enabled' => true,
            'actions' => ['*'],
            'except' => [],
            'max_requests' => 60,
            'decay_seconds' => 60,
            'http_status' => 429,
            'rules' => [],
        ];
    }

    /**
     * 解析动作级防刷规则
     *
     * @param string $action
     * @param array $config
     *
     * @return array
     */
    private function resolveRateLimitRule(string $action, array $config): array
    {
        $rule = [
            'max_requests' => intval($config['max_requests'] ?? 60),
            'decay_seconds' => intval($config['decay_seconds'] ?? 60),
        ];
        if (array_key_exists('http_status', $config)) {
            $rule['http_status'] = $config['http_status'];
        }
        $rules = $config['rules'] ?? [];
        if (is_array($rules)) {
            foreach ($rules as $actionName => $actionRule) {
                if (!is_string($actionName) || strtolower($actionName) !== strtolower($action) || !is_array($actionRule)) {
                    continue;
                }
                if (isset($actionRule['max_requests'])) {
                    $rule['max_requests'] = intval($actionRule['max_requests']);
                }
                if (isset($actionRule['decay_seconds'])) {
                    $rule['decay_seconds'] = intval($actionRule['decay_seconds']);
                }
                if (array_key_exists('http_status', $actionRule)) {
                    $rule['http_status'] = $actionRule['http_status'];
                }
                break;
            }
        }
        return $rule;
    }

    /**
     * 解析限流超限响应 HTTP 状态码（优先规则级配置，其次控制器级配置；非法值回退 429）
     *
     * @param array $rule   命中的限流规则
     * @param array $config 控制器限流配置
     * @return int
     */
    private function resolveRateLimitHttpStatus(array $rule, array $config): int
    {
        $raw = array_key_exists('http_status', $rule)
            ? $rule['http_status']
            : ($config['http_status'] ?? 429);

        if (is_int($raw) && $raw >= 100 && $raw <= 599) {
            return $raw;
        }
        if (is_string($raw) && preg_match('/^[1-5]\d{2}\z/', $raw) === 1) {
            return (int) $raw;
        }

        return 429;
    }

    /**
     * 累计本次请求次数并返回剩余窗口秒数
     *
     * @param $request
     * @param string $action
     * @param int $decaySeconds
     *
     * @return array{count: int, retry_after: int}
     */
    private function hitRateLimit($request, string $action, int $decaySeconds): array
    {
        $cacheKey = $this->buildRateLimitCacheKey($request, $action);
        $store = Cache::store();
        if ($store instanceof RedisDriver) {
            return $this->hitRateLimitByRedis($store, $cacheKey, $decaySeconds);
        }
        // 非 Redis 缓存驱动下，get/set 非原子操作，高并发精度可能略低
        return $this->hitRateLimitByCache($cacheKey, $decaySeconds);
    }

    /**
     * 使用 Redis 累计请求次数（Lua 原子 INCR+EXPIRE；兼容 Predis 自动前缀防双重拼接）
     *
     * @param RedisDriver $store        Redis 缓存驱动实例
     * @param string      $cacheKey     业务缓存键（不含驱动前缀）
     * @param int         $decaySeconds 时间窗口（秒）
     *
     * @return array{count: int, retry_after: int}
     */
    private function hitRateLimitByRedis(RedisDriver $store, string $cacheKey, int $decaySeconds): array
    {
        $handler = $store->handler();
        $isPredis = $handler instanceof \Predis\ClientInterface;
        // Predis 在 ThinkPHP Redis 驱动中已通过 KeyPrefixProcessor 自动附加 prefix，禁止手动二次拼接
        $rawKey = $isPredis ? $cacheKey : $store->getCacheKey($cacheKey);

        try {
            $evalResult = $isPredis
                ? $handler->eval(self::REDIS_RATE_LIMIT_LUA, 1, $rawKey, $decaySeconds)
                : $handler->eval(self::REDIS_RATE_LIMIT_LUA, [$rawKey, $decaySeconds], 1);

            if (is_array($evalResult) && count($evalResult) >= 2 && is_numeric($evalResult[0]) && is_numeric($evalResult[1])) {
                $ttl = intval($evalResult[1]);
                return [
                    'count' => intval($evalResult[0]),
                    'retry_after' => $ttl > 0 ? $ttl : $decaySeconds,
                ];
            }
        } catch (\Throwable $e) {
            // 受限 Redis 实例可能禁用 EVAL，自动降级为 incrby + ttl 校验 + expire 兜底
        }

        $count = intval($handler->incrby($rawKey, 1));
        $ttl = method_exists($handler, 'ttl')
            ? intval($handler->ttl($rawKey))
            : ($count === 1 ? -1 : $decaySeconds);

        if ($count === 1 || $ttl < 0) {
            $handler->expire($rawKey, $decaySeconds);
            $ttl = $decaySeconds;
        }

        return [
            'count' => $count,
            'retry_after' => $ttl > 0 ? $ttl : $decaySeconds,
        ];
    }

    /**
     * 使用通用缓存驱动累计请求次数
     *
     * @param string $cacheKey
     * @param int $decaySeconds
     *
     * @return array{count: int, retry_after: int}
     */
    private function hitRateLimitByCache(string $cacheKey, int $decaySeconds): array
    {
        $now = time();
        $current = Cache::get($cacheKey, []);
        if (!is_array($current) || empty($current['expire_at']) || intval($current['expire_at']) <= $now) {
            Cache::set($cacheKey, [
                'count' => 1,
                'expire_at' => $now + $decaySeconds,
            ], $decaySeconds);
            return [
                'count' => 1,
                'retry_after' => $decaySeconds,
            ];
        }

        $count = intval($current['count'] ?? 0) + 1;
        $expireAt = intval($current['expire_at']);
        $ttl = max(1, $expireAt - $now);
        Cache::set($cacheKey, [
            'count' => $count,
            'expire_at' => $expireAt,
        ], $ttl);
        return [
            'count' => $count,
            'retry_after' => $ttl,
        ];
    }

    /**
     * 构建防刷缓存key
     *
     * @param $request
     * @param string $action
     *
     * @return string
     */
    private function buildRateLimitCacheKey($request, string $action): string
    {
        $appName = $this->getAppName($request);
        $controller = strtolower((string)$request->controller());
        $action = strtolower($action);
        $ip = ClientIpHelper::getClientIp($request);
        return 'api_rate_limit:' . $appName . '|' . $controller . '|' . $action . '|' . $ip;
    }

    /**
     * 获取当前应用名
     *
     * @param $request
     *
     * @return string
     */
    private function getAppName($request): string
    {
        $appName = strtolower((string)app('http')->getName());
        if (!empty($appName)) {
            return $appName;
        }

        $pathInfo = trim((string)$request->pathinfo(), '/');
        if (!empty($pathInfo)) {
            $pathParts = explode('/', $pathInfo);
            return strtolower((string)($pathParts[0] ?? 'default'));
        }

        return 'default';
    }

    /**
     * 请求返回回调
     *
     * @param \think\Response $response
     */
    public function end(\think\Response $response)
    {

    }
}
