<?php

namespace app\admin\service;

use app\admin\libs\module\ModuleInstaller;
use app\admin\libs\module\ModuleUninstaller;
use app\common\contract\ModuleLifecycle;
use app\common\service\BaseService;

/**
 * 使用 CMS 模块安装器执行安装及卸载。
 */
class ModuleLifecycleService extends BaseService implements ModuleLifecycle
{
    /**
     * 安装模块
     *
     * @param $module
     *
     * @return array|int|string
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    public function install($module)
    {
        $moduleName = strtolower($module);
        if (empty($moduleName)) {
            return self::createReturn(false, null, '参数异常');
        }
        $installer = new ModuleInstaller($moduleName);
        return $installer->run();
    }

    /**
     * 卸载模块
     *
     * @param $module
     *
     * @return array|int|string
     * @throws \think\db\exception\DbException
     */
    public function uninstall($module)
    {
        $moduleName = strtolower($module);
        if (empty($moduleName)) {
            return self::createReturn(false, null, '参数异常');
        }
        $installer = new ModuleUninstaller($moduleName);
        return $installer->run();
    }
}
