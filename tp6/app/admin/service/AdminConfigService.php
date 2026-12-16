<?php
/**
 * User: jayinton
 * Date: 2020/9/19
 */

namespace app\admin\service;

use think\facade\Db;
use app\common\service\BaseService;
use app\common\service\ConfigService;

/**
 * 管理后台配置服务（共享读写与缓存已收口至 app\common\service\ConfigService）
 * Class AdminConfigService
 *
 * @package app\admin\service
 */
class AdminConfigService extends BaseService
{
    /**
     * 缓存 Tag 名称（与 ConfigService 保持同一标签）
     */
    const CacheTagName = ConfigService::CacheTagName;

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
     * 获取配置
     *
     * @param  string|null  $key          配置键，为空时返回全部
     * @param  bool         $enable_cache 是否启用缓存
     *
     * @return array
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    function getConfig($key = '', $enable_cache = true)
    {
        $configService = ConfigService::getInstance();
        $useCache = (bool) $enable_cache;
        if (empty($key)) {
            return self::createReturn(true, $configService->getConfigList($useCache));
        }

        return self::createReturn(true, $configService->getRawConfigValue((string) $key, $useCache));
    }

    /**
     * 更新配置项（仅更新已存在的配置键并失效共享配置缓存）
     *
     * @param  array  $keyValue
     *
     * @return array
     * @throws \Throwable
     */
    function updateConfig(array $keyValue = [])
    {
        ConfigService::getInstance()->updateExistingConfigs($keyValue);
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
        ConfigService::getInstance()->clearConfigCache();
    }
}
