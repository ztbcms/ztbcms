<?php
/**
 * User: zhlhuang
 */

namespace app\common\service;

use think\facade\Db;
use app\admin\service\AdminConfigService;
use app\common\model\ConfigModel;

/**
 * 提供站点配置读取和支持新增配置键的写入入口。
 */
class ConfigService
{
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
     * @param string $key 配置键
     * @param mixed $default 默认值
     * @return mixed
     * @throws \think\db\exception\DbException
     */
    public function getConfig($key, $default = '')
    {
        $configs = $this->getConfigList();
        return $configs[$key] ?? $default;
    }

    /**
     * 批量写入配置，已有键更新值，新键写入后清理配置缓存。
     *
     * @param array $keyValue 配置键值对
     * @return bool
     * @throws \Throwable
     */
    public function updateConfig(array $keyValue = []): bool
    {
        if ($keyValue !== []) {
            Db::transaction(function () use ($keyValue): void {
                foreach ($keyValue as $key => $value) {
                    (new ConfigModel())
                        ->duplicate(['value' => $value])
                        ->insert([
                            'varname' => $key,
                            'value' => $value,
                        ]);
                }
            });
            AdminConfigService::getInstance()->clearConfigCache();
        }

        return true;
    }

    /**
     * 读取当前请求的全量配置。
     *
     * @return array
     * @throws \think\db\exception\DbException
     */
    public function getConfigList(): array
    {
        return AdminConfigService::getInstance()->getConfig()['data'];
    }
}
