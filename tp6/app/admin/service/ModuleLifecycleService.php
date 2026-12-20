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
     * @param string $module
     *
     * @return array
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    public function install($module)
    {
        try {
            $moduleName = ModuleService::assertValidModuleName($module);
        } catch (\InvalidArgumentException $e) {
            return self::createReturn(false, null, $e->getMessage());
        }

        $installer = new ModuleInstaller($moduleName);
        return $installer->run();
    }

    /**
     * 卸载模块
     *
     * @param string $module          模块名
     * @param bool   $allowCoreModule 是否允许卸载核心/系统模块（仅限安装失败回滚等内部流程显式开启）
     *
     * @return array
     * @throws \think\db\exception\DbException
     */
    public function uninstall($module, bool $allowCoreModule = false)
    {
        try {
            $moduleName = ModuleService::assertValidModuleName($module);
        } catch (\InvalidArgumentException $e) {
            return self::createReturn(false, null, $e->getMessage());
        }

        $uninstaller = new ModuleUninstaller($moduleName);
        return $uninstaller->run($allowCoreModule);
    }
}
