<?php
/**
 * Author: Jayin Tuang <tonjayin@gmail.com>
 */

namespace app\admin\controller\redis;

use app\admin\controller\AdminController;
use app\common\libs\redis\RedisFactory;
use think\facade\Log;
use think\Request;

/**
 * Redis 管理
 */
class Admin extends AdminController
{
    /**
     * 概览面板需要展示的 INFO 字段映射（section => field）
     */
    const INFO_FIELDS = [
        'redis_version'              => 'Server',
        'uptime_in_days'             => 'Server',
        'used_memory_human'          => 'Memory',
        'used_memory_peak_human'     => 'Memory',
        'connected_clients'          => 'Clients',
        'total_connections_received' => 'Stats',
    ];

    /**
     * 概览
     * @param Request $request
     * @return \think\response\Json|\think\response\View
     */
    public function dashboard(Request $request)
    {
        if ($request->isGet() && $request->get('_action') == 'getDashboard') {
            $connections = config('redis.connections');
            if (!is_array($connections)) {
                $connections = [];
            }

            $ret = [];
            foreach ($connections as $key => $config) {
                try {
                    $redis = RedisFactory::connection((string) $key);
                    $info = $redis->info();
                    $ret[] = [
                        'connection' => (string) $key,
                        'running' => true,
                        'info' => self::buildInfoPayload($info),
                    ];
                } catch (\Throwable $e) {
                    Log::warning(sprintf('[redis-dashboard] connection=%s failed: %s', (string) $key, $e->getMessage()));
                    $ret[] = [
                        'connection' => (string) $key,
                        'running' => false,
                        'info' => self::defaultInfoPayload(),
                    ];
                }
            }
            return self::makeJsonReturn(true, $ret);
        }
        return view();
    }

    /**
     * 构造默认占位 info 结构（所有字段统一回退 '-'）
     *
     * @return array<string, string>
     */
    private static function defaultInfoPayload(): array
    {
        $payload = [];
        foreach (self::INFO_FIELDS as $field => $section) {
            $payload[$field] = '-';
        }
        return $payload;
    }

    /**
     * 安全提取 Redis INFO 指标（兼容嵌套与扁平返回，保留 0/'0' 数值）
     *
     * @param mixed $info Predis info() 返回值
     * @return array<string, string>
     */
    private static function buildInfoPayload($info): array
    {
        $payload = self::defaultInfoPayload();
        if (!is_array($info)) {
            return $payload;
        }

        foreach (self::INFO_FIELDS as $field => $section) {
            $value = null;
            if (isset($info[$section]) && is_array($info[$section]) && array_key_exists($field, $info[$section])) {
                $value = $info[$section][$field];
            } elseif (array_key_exists($field, $info)) {
                $value = $info[$field];
            }

            if (is_scalar($value) && trim((string) $value) !== '') {
                $payload[$field] = (string) $value;
            }
        }

        return $payload;
    }
}
