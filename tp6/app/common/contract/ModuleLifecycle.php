<?php

namespace app\common\contract;

/**
 * 安装向导与后台模块管理共用的模块生命周期操作。
 */
interface ModuleLifecycle
{
    /**
     * @param string $module 模块名
     * @return array
     */
    public function install($module);

    /**
     * @param string $module 模块名
     * @return array
     */
    public function uninstall($module);
}
