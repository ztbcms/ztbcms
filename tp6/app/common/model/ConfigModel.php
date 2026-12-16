<?php
namespace app\common\model;


use think\Model;
use app\common\service\ConfigService;

/**
 *  网站配置
 * Class ConfigModel
 * @package app\common\model
 */
class ConfigModel extends Model
{
    /** @var string 站点配置表名。 */
    protected $name = 'config';

    /** @var string 配置模型主键。 */
    protected $pk = "varname";


    /**
     * 保存旧接口传入的配置，并使全量快照失效。
     *
     * @deprecated 请使用 ConfigService
     * @param $configs
     *
     * @return array|mixed
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    static function editConfigs($configs)
    {
        $updataData = [];
        foreach ($configs as $key => $value) {
            $updataData[] = ['varname' => $key, 'value' => $value];
        }
        $configModel = new self();
        $configModel->saveAll($updataData);
        ConfigService::getInstance()->clearConfigCache();
        return self::getConfigs(true);
    }

    /**
     * 获取配置
     *
     * @param  bool  $force
     *
     * @return array|mixed
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    static function getConfigs($force = false)
    {
        return ConfigService::getInstance()->getConfigList(!$force);
    }
}
