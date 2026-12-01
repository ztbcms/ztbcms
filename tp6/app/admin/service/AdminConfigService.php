<?php
/**
 * User: jayinton
 * Date: 2020/9/19
 */

namespace app\admin\service;


use think\facade\App;
use think\facade\Cache;
use think\facade\Db;
use think\Request;
use app\common\service\BaseService;

/**
 * 管理后台配置（建议使用 app\common\service\ConfigService）
 * Class AdminConfigService
 *
 * @package app\admin\service
 */
class AdminConfigService extends BaseService
{
    /**
     * 缓存Tag名称
     */
    const CacheTagName = 'AdminConfig';

    /** @var string 全量配置缓存键，沿用已有缓存格式。 */
    private const CACHE_KEY = 'AdminConfig_';

    /**
     * 创建后台配置服务。
     *
     * @return self
     */
    static function getInstance()
    {
        return new AdminConfigService();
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
     * 获取配置
     *
     * @param  string|null  $key  配置键，为空时返回全部
     * @param  bool  $enable_cache  是否启用缓存
     *
     * @return array
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    function getConfig($key = '', $enable_cache = true)
    {
        if (!$enable_cache) {
            $value = empty($key) ? $this->readConfigList() : $this->readConfigValue($key);
            return self::createReturn(true, $value);
        }

        $configs = $this->getCachedConfigList();
        if (empty($key)) {
            return self::createReturn(true, $configs);
        }

        // 精确键缺失时，沿用数据库列的排序规则查找，兼容历史配置键。
        $value = array_key_exists($key, $configs) ? $configs[$key] : $this->readConfigValue($key);
        return self::createReturn(true, $value);
    }

    /**
     * 先读取请求内快照，再从共享缓存或数据库加载配置。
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
            $configs = $this->readConfigList();
            Cache::tag(self::CacheTagName)->set(self::CACHE_KEY, $configs);
        }
        if ($request !== null) {
            $request->adminConfigSnapshot = $configs;
        }

        return $configs;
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
     * 从数据库读取单项配置，缺失时返回空字符串。
     *
     * @param string $key
     * @return mixed
     * @throws \think\db\exception\DbException
     */
    private function readConfigValue($key)
    {
        $config = Db::name('config')->where('varname', $key)->field('varname,value')->find();
        return $config ? $config['value'] : '';
    }

    /**
     * 更新配置项
     *
     * @param  array  $keyValue
     *
     * @return array
     * @throws \Throwable
     */
    function updateConfig(array $keyValue = [])
    {
        if ($keyValue !== []) {
            Db::transaction(function () use ($keyValue): void {
                foreach ($keyValue as $key => $value) {
                    Db::name('config')->where('varname', $key)->update(['value' => $value]);
                }
            });
            $this->clearConfigCache();
        }
        return self::createReturn(true, null, '配置更新完成');
    }

    /**
     * 获取配置字段列表
     *
     * @return array
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    function getConfigFielList()
    {
        $lists = Db::name('config_field')->select()->toArray();
        foreach ($lists as &$item) {
            $item['setting'] = unserialize($item['setting']);
        }

        return self::createReturn(true, $lists);
    }

    /**
     * 清理请求内配置快照和共享配置缓存。
     *
     * @return void
     */
    function clearConfigCache()
    {
        $request = $this->getConfigRequest();
        if ($request !== null) {
            $request->adminConfigSnapshot = null;
        }
        Cache::tag(self::CacheTagName)->clear();
    }
}
