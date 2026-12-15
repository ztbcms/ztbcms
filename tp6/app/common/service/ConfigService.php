<?php
/**
 * User: zhlhuang
 */

namespace app\common\service;

use think\facade\App;
use think\facade\Cache;
use think\facade\Db;
use think\Request;
use app\common\model\ConfigModel;

/**
 * 统一共享站点配置服务
 *
 * 提供全量与单项配置读取（请求内快照 + 共享缓存二级缓存）、
 * 配置写入（支持新增键的 upsert 与仅更新已有键两种语义）及统一缓存失效。
 */
class ConfigService
{
    /**
     * 共享配置缓存 Tag 名称（保持与历史 AdminConfig 一致以平滑过渡存量缓存）
     */
    public const CacheTagName = 'AdminConfig';

    /**
     * 全量配置缓存键（沿用已有缓存格式）
     */
    private const CACHE_KEY = 'AdminConfig_';

    /**
     * 共享配置缓存版本键（不纳入 AdminConfig Tag，用于防止并发读将旧配置回填到共享缓存）
     */
    private const CACHE_VERSION_KEY = 'AdminConfig_version';

    /**
     * SQLite 并发写锁冲突时的最大事务重试次数
     */
    private const SQLITE_LOCK_MAX_RETRIES = 4;

    /** @var self|null 配置服务实例。 */
    static $_instance;

    /**
     * 通过 getInstance() 获取服务。
     */
    private function __construct()
    {
    }

    /**
     * 获取配置服务实例。
     *
     * @return self
     */
    public static function getInstance(): ConfigService
    {
        if (!(self::$_instance instanceof self)) {
            self::$_instance = new self();
        }

        return self::$_instance;
    }

    /**
     * 读取单项配置，键缺失或值为 null 时返回调用方指定的默认值。
     *
     * @param string $key         配置键
     * @param mixed  $default     默认值
     * @param bool   $enableCache 是否启用二级缓存
     * @return mixed
     * @throws \think\db\exception\DbException
     */
    public function getConfig($key, $default = '', bool $enableCache = true)
    {
        $key = (string) $key;
        if (!$enableCache) {
            $entry = $this->readConfigEntry($key);
            return ($entry['exists'] && $entry['value'] !== null) ? $entry['value'] : $default;
        }

        return $this->getConfigList(true)[$key] ?? $default;
    }

    /**
     * 读取单项配置原始值（保留 null 原样返回，键缺失时返回空字符串，供后台配置接口复用）。
     *
     * @param string $key         配置键
     * @param bool   $enableCache 是否启用二级缓存
     * @return mixed
     * @throws \think\db\exception\DbException
     */
    public function getRawConfigValue(string $key, bool $enableCache = true)
    {
        if (!$enableCache) {
            return $this->readConfigValue($key);
        }

        $configs = $this->getConfigList(true);
        if (array_key_exists($key, $configs)) {
            return $configs[$key];
        }

        return $this->readConfigValue($key);
    }

    /**
     * 批量写入配置，已有键更新值，新键写入后清理两级配置缓存。
     *
     * @param array $keyValue 配置键值对
     * @return bool
     * @throws \Throwable
     */
    public function updateConfig(array $keyValue = []): bool
    {
        if ($keyValue !== []) {
            $driverType = strtolower((string) Db::connect()->getConfig('type'));
            $this->runConfigWriteTransaction($driverType, function () use ($keyValue, $driverType): void {
                $sqliteTable = $driverType === 'sqlite'
                    ? '"' . str_replace('"', '""', (new ConfigModel())->getTable()) . '"'
                    : '';
                foreach ($keyValue as $key => $value) {
                    if ($driverType === 'mysql') {
                        (new ConfigModel())
                            ->duplicate(['value' => $value])
                            ->insert([
                                'varname' => $key,
                                'value'   => $value,
                            ]);
                    } elseif ($driverType === 'sqlite') {
                        Db::execute(
                            'INSERT INTO ' . $sqliteTable . ' (varname, value) VALUES (?, ?) ON CONFLICT(varname) DO UPDATE SET value = excluded.value',
                            [$key, $value]
                        );
                    } else {
                        $exists = Db::name('config')->where('varname', $key)->count();
                        if ($exists > 0) {
                            Db::name('config')->where('varname', $key)->update(['value' => $value]);
                        } else {
                            Db::name('config')->insert([
                                'varname' => $key,
                                'value'   => $value,
                            ]);
                        }
                    }
                }
            });
            $this->clearConfigCache();
        }

        return true;
    }

    /**
     * 仅更新数据库中已存在的配置键（忽略不存在的键），完成后清理两级配置缓存。
     *
     * @param array $keyValue 配置键值对
     * @return bool
     * @throws \Throwable
     */
    public function updateExistingConfigs(array $keyValue = []): bool
    {
        if ($keyValue !== []) {
            $driverType = strtolower((string) Db::connect()->getConfig('type'));
            $this->runConfigWriteTransaction($driverType, function () use ($keyValue): void {
                foreach ($keyValue as $key => $value) {
                    Db::name('config')->where('varname', $key)->update(['value' => $value]);
                }
            });
            $this->clearConfigCache();
        }

        return true;
    }

    /**
     * 读取全量配置。
     *
     * @param bool $enableCache 是否启用二级缓存（false 时强制读库且不覆盖当前请求快照）
     * @return array
     * @throws \think\db\exception\DbException
     */
    public function getConfigList(bool $enableCache = true): array
    {
        if (!$enableCache) {
            return $this->readConfigList();
        }

        return $this->getCachedConfigList();
    }

    /**
     * 清理请求内配置快照和共享配置缓存。
     *
     * @return void
     */
    public function clearConfigCache(): void
    {
        $request = $this->getConfigRequest();
        if ($request !== null) {
            $request->adminConfigSnapshot = null;
        }
        Cache::set(self::CACHE_VERSION_KEY, $this->generateCacheVersion());
        Cache::tag(self::CacheTagName)->clear();
        // 显式按主缓存键删除，防止并发回填导致 AdminConfig_ 脱离标签索引后无法被后续清理命中
        Cache::delete(self::CACHE_KEY);
    }

    /**
     * 获取配置快照所属的 HTTP 请求。CLI 任务仅读取共享缓存。
     *
     * @return Request|null
     */
    private function getConfigRequest(): ?Request
    {
        return App::runningInConsole() ? null : App::get('request');
    }

    /**
     * 先读取请求内快照，再从共享缓存或数据库加载全量配置。
     *
     * @return array
     * @throws \think\db\exception\DbException
     */
    private function getCachedConfigList(): array
    {
        $request = $this->getConfigRequest();
        $configs = $request->adminConfigSnapshot ?? null;
        if (is_array($configs)) {
            return $configs;
        }

        $configs = Cache::get(self::CACHE_KEY);
        if (!is_array($configs)) {
            $versionBefore = Cache::get(self::CACHE_VERSION_KEY);
            if (!is_string($versionBefore) || $versionBefore === '') {
                $versionBefore = $this->generateCacheVersion();
                Cache::set(self::CACHE_VERSION_KEY, $versionBefore);
            }

            $configs = $this->readConfigList();
            if (Cache::get(self::CACHE_VERSION_KEY) !== $versionBefore) {
                return $configs;
            }

            Cache::tag(self::CacheTagName)->set(self::CACHE_KEY, $configs);
            if (Cache::get(self::CACHE_VERSION_KEY) !== $versionBefore) {
                Cache::delete(self::CACHE_KEY);
                return $configs;
            }
        }
        if ($request !== null) {
            $request->adminConfigSnapshot = $configs;
        }

        return $configs;
    }

    /**
     * 生成单调区分的缓存版本标识。
     *
     * @return string
     */
    private function generateCacheVersion(): string
    {
        try {
            return uniqid('', true) . '_' . bin2hex(random_bytes(8));
        } catch (\Throwable $e) {
            return uniqid('', true) . '_' . mt_rand();
        }
    }

    /**
     * 执行配置写入事务，并对 SQLite 可重试锁冲突执行有限次完整事务重试。
     *
     * @param string   $driverType 数据库驱动类型
     * @param callable $callback   事务回调
     * @return void
     * @throws \Throwable
     */
    private function runConfigWriteTransaction(string $driverType, callable $callback): void
    {
        if ($driverType !== 'sqlite') {
            Db::transaction($callback);
            return;
        }

        $attempt = 0;
        while (true) {
            try {
                Db::transaction($callback);
                return;
            } catch (\Throwable $e) {
                $attempt++;
                if ($attempt >= self::SQLITE_LOCK_MAX_RETRIES || !$this->isRetryableSqliteLockException($e)) {
                    throw $e;
                }
                usleep(10000 * $attempt);
            }
        }
    }

    /**
     * 判断异常是否为 SQLite 可重试锁冲突。
     *
     * @param \Throwable $exception 捕获到的异常
     * @return bool
     */
    private function isRetryableSqliteLockException(\Throwable $exception): bool
    {
        $message = strtolower($exception->getMessage());
        return strpos($message, 'database is locked') !== false
            || strpos($message, 'database table is locked') !== false;
    }

    /**
     * 从数据库读取全量配置，保留各配置项的原始值。
     *
     * @return array
     * @throws \think\db\exception\DbException
     */
    private function readConfigList(): array
    {
        $rows = Db::name('config')->field('varname,value')->select();
        $configs = [];
        foreach ($rows as $row) {
            $configs[$row['varname']] = $row['value'];
        }
        return $configs;
    }

    /**
     * 从数据库读取单项配置及其存在状态。
     *
     * @param string $key 配置键
     * @return array{exists:bool,value:mixed}
     * @throws \think\db\exception\DbException
     */
    private function readConfigEntry(string $key): array
    {
        $config = Db::name('config')->where('varname', $key)->field('varname,value')->find();
        if (!is_array($config)) {
            return ['exists' => false, 'value' => null];
        }
        return ['exists' => true, 'value' => $config['value']];
    }

    /**
     * 从数据库读取单项配置，缺失时返回空字符串。
     *
     * @param string $key 配置键
     * @return mixed
     * @throws \think\db\exception\DbException
     */
    private function readConfigValue(string $key)
    {
        $entry = $this->readConfigEntry($key);
        return $entry['exists'] ? $entry['value'] : '';
    }
}
