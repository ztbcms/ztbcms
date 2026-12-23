<?php
/**
 * Author: Jayin Taung <tonjayin@gmail.com>
 */

namespace app\common\service\kv;

use app\common\model\kv\KvModel;
use app\common\service\BaseService;
use think\facade\Cache;

/**
 * Key-value 组件
 * 注：需要配合 redis 缓存使用，请配置`cache.php`,开启`type`为`redis`
 */
class KV extends BaseService
{
    /**
     * KV 缓存键命名空间前缀，避免污染全局缓存键
     */
    public const CACHE_PREFIX = 'kv:';

    /**
     * 缓存包装标记字段，用于区分“键不存在”与实际存储值（含空串/0/null）
     */
    private const CACHE_MARKER = '__kv_cache__';

    /**
     * 构造隔离前缀后的缓存键
     *
     * @param string|int $key 业务键名
     * @return string
     */
    public static function buildCacheKey($key): string
    {
        return self::CACHE_PREFIX . (string) $key;
    }

    /**
     * 打包缓存条目
     *
     * @param bool  $exists 数据库中是否存在该键
     * @param mixed $value  实际值（不存在时固定存 null，绝不缓存业务 defaultValue）
     * @return array{__kv_cache__: bool, exists: bool, value: mixed}
     */
    private static function wrapCacheValue(bool $exists, $value): array
    {
        return [
            self::CACHE_MARKER => true,
            'exists'           => $exists,
            'value'            => $exists ? $value : null,
        ];
    }

    /**
     * 识别是否为 KV 合法包装缓存条目
     *
     * @param mixed $cached 缓存原始返回值
     * @return bool
     */
    private static function isWrappedCacheValue($cached): bool
    {
        return is_array($cached)
            && ($cached[self::CACHE_MARKER] ?? false) === true
            && array_key_exists('exists', $cached)
            && array_key_exists('value', $cached);
    }

    /**
     * 判断异常是否由主键或唯一索引冲突引起
     *
     * @param \Throwable $e 捕获到的异常
     * @return bool
     */
    public static function isDuplicateKeyException(\Throwable $e): bool
    {
        $current = $e;
        while ($current !== null) {
            $code = (string) $current->getCode();
            $message = $current->getMessage();
            if ($code === '23000'
                || $code === '23505'
                || preg_match('/Duplicate entry|UNIQUE constraint failed|PRIMARY KEY constraint failed/i', $message) === 1
            ) {
                return true;
            }
            $current = $current->getPrevious();
        }
        return false;
    }

    /**
     * 解析数据库原始 update_time 字段为 Unix 秒时间戳（兼容整型、数字字符串及日期时间字符串）
     *
     * @param mixed $rawValue 原始字段值
     * @return int|null
     */
    public static function parseTimestamp($rawValue): ?int
    {
        if (is_int($rawValue)) {
            return $rawValue >= 0 ? $rawValue : null;
        }
        if (is_string($rawValue)) {
            $trimmed = trim($rawValue);
            if ($trimmed === '') {
                return null;
            }
            if (ctype_digit($trimmed)) {
                return (int) $trimmed;
            }
            $parsed = strtotime($trimmed);
            return $parsed === false ? null : $parsed;
        }
        return null;
    }

    /**
     * 删除指定 KV 的带前缀缓存
     *
     * @param string|int $key 业务键名
     * @return void
     */
    private static function invalidateCache($key): void
    {
        Cache::delete(self::buildCacheKey($key));
    }

    /**
     * 添加 key
     * 若存在则返回添加失败
     * @param string|int $key
     * @param mixed      $value
     * @return bool
     */
    static function addKv($key, $value)
    {
        try {
            $model = new KvModel();
            $res = $model->save([
                'key'   => $key,
                'value' => $value,
            ]);
            if ($res) {
                self::invalidateCache($key);
                return true;
            }
            return false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 覆写 key-value（原子更新优先，未命中则插入；并发唯一键冲突时重试更新）
     * @param string|int $key
     * @param mixed      $value
     * @return bool
     */
    static function setKv($key, $value)
    {
        $now = time();
        $affected = KvModel::where('key', $key)->update([
            'value'       => $value,
            'update_time' => $now,
        ]);
        if ($affected > 0) {
            self::invalidateCache($key);
            return true;
        }

        // MySQL 同秒同值更新可能返回 affected=0；先尝试插入，若遇唯一键冲突则重试更新
        try {
            $model = new KvModel();
            $res = $model->save([
                'key'         => $key,
                'value'       => $value,
                'create_time' => $now,
                'update_time' => $now,
            ]);
            if ($res) {
                self::invalidateCache($key);
                return true;
            }
            return false;
        } catch (\Throwable $e) {
            if (!self::isDuplicateKeyException($e)) {
                return false;
            }
            $retryAffected = KvModel::where('key', $key)->update([
                'value'       => $value,
                'update_time' => time(),
            ]);
            if ($retryAffected > 0 || KvModel::where('key', $key)->count() > 0) {
                self::invalidateCache($key);
                return true;
            }
            return false;
        }
    }

    /**
     * 覆写 key-value 并设置缓存
     * @param string|int $key
     * @param mixed      $value
     * @param int        $ttl 缓存时间
     * @return bool
     */
    static function setKvWithCache($key, $value, $ttl = 60)
    {
        $res = self::setKv($key, $value);
        if ($res) {
            Cache::set(self::buildCacheKey($key), self::wrapCacheValue(true, $value), $ttl);
        }
        return $res;
    }

    /**
     * 获取 kv
     * @param string|int $key
     * @param mixed|null $defaultValue 默认值
     * @return mixed|null
     */
    static function getKv($key, $defaultValue = null)
    {
        $model = KvModel::where('key', $key)->find();
        if (!$model) {
            return $defaultValue;
        }
        return $model->value;
    }

    /**
     * 获取 kv 缓存
     * @param string|int $key
     * @param mixed|null $defaultValue 默认值（仅在键不存在时返回，不写入缓存避免跨调用方串扰）
     * @param int        $ttl          缓存时间
     * @return mixed|null
     */
    static function getKvWithCache($key, $defaultValue = null, $ttl = 60)
    {
        $cacheKey = self::buildCacheKey($key);
        $cached = Cache::get($cacheKey);
        if (self::isWrappedCacheValue($cached)) {
            return $cached['exists'] ? $cached['value'] : $defaultValue;
        }

        $model = KvModel::where('key', $key)->find();
        if (!$model) {
            Cache::set($cacheKey, self::wrapCacheValue(false, null), $ttl);
            return $defaultValue;
        }

        $value = $model->value;
        Cache::set($cacheKey, self::wrapCacheValue(true, $value), $ttl);
        return $value;
    }

    /**
     * 删除 kv
     * @param string|int $key
     * @return bool
     */
    static function delKv($key)
    {
        $res = KvModel::where('key', $key)->delete();
        self::invalidateCache($key);
        return !!$res;
    }

    /**
     * 删除超时的 KV（兼容整型/字符串时间戳并使用 update_time 条件原子删除防并发误删）
     * @param string|int $key
     * @param int|string $ttl
     * @return bool
     */
    static function delExpiredKv($key, $ttl)
    {
        if (!is_numeric($ttl)) {
            return false;
        }
        $ttlSeconds = (int) $ttl;
        if ($ttlSeconds < 0) {
            return false;
        }

        $model = KvModel::where('key', $key)->find();
        if (!$model) {
            return false;
        }

        $rawUpdateTime = $model->getData('update_time');
        $updateTs = self::parseTimestamp($rawUpdateTime);
        if ($updateTs === null || (time() - $updateTs) <= $ttlSeconds) {
            return false;
        }

        $deleted = KvModel::where('key', $key)
            ->where('update_time', '=', $rawUpdateTime)
            ->delete();
        if ($deleted > 0) {
            self::invalidateCache($key);
            return true;
        }
        return false;
    }
}