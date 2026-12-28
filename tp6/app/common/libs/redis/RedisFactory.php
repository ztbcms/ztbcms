<?php
/**
 * Author: jayinton
 */

namespace app\common\libs\redis;

use Predis\Client;
use Predis\Connection\ConnectionException;

/**
 * Redis 连接生成器
 */
class RedisFactory
{
    /**
     * @var array
     */
    private static $instance = [];

    /**
     * 创建或复用 Redis 连接
     * 未显式传入连接名时，自动读取 config('redis.default', 'default')
     *
     * @param string|null $name 连接名称
     * @return Client
     * @throws \Exception|ConnectionException
     */
    public static function connection(?string $name = null)
    {
        if ($name === null || trim($name) === '') {
            $defaultName = config('redis.default', 'default');
            $name = (is_string($defaultName) && trim($defaultName) !== '') ? trim($defaultName) : 'default';
        }
        if (isset(self::$instance[$name])) {
            return self::$instance[$name];
        }
        $connections = config('redis.connections');
        if (!is_array($connections) || !isset($connections[$name]) || !is_array($connections[$name])) {
            throw new \Exception('redis connection not found:' . $name);
        }
        return self::$instance[$name] = new Client($connections[$name], []);
    }

    private function __construct()
    {
    }

    private function __clone()
    {
    }
}
