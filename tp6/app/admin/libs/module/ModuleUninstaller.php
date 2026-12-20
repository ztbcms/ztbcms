<?php
/**
 * User: jayinton
 * Date: 2020/10/10
 */

namespace app\admin\libs\module;

use think\facade\Db;

use app\admin\service\ModuleService;

/**
 * 模块卸载器
 * Class ModuleUninstaller
 *
 * @package app\admin\libs\module
 */
class ModuleUninstaller extends ModuleInstaller
{
    /**
     * 执行模块卸载
     *
     * @param bool $allowCoreModule 是否允许卸载核心/系统模块（仅限安装失败回滚等内部流程显式开启）
     * @return array
     * @throws \think\db\exception\DbException
     */
    function run(bool $allowCoreModule = false)
    {
        $moduleName = ModuleService::assertValidModuleName($this->module);

        // 核心系统模块保护：默认严禁卸载 admin / common / install
        if (!$allowCoreModule && ModuleService::isSystemModule($moduleName)) {
            return self::createReturn(false, null, "核心系统模块 {$moduleName} 禁止卸载");
        }

        //设置脚本最大执行时间
        set_time_limit(0);
        $moduleService = new ModuleService();
        //取得该模块数据库中记录的安装信息
        $moduleInfoRes = $moduleService->getModuleInfo($moduleName);
        $moduleInfo = is_array($moduleInfoRes['data'] ?? null) ? $moduleInfoRes['data'] : [];

        // 数据库或配置文件标记 iscore == 1 的核心模块禁止卸载
        if (!$allowCoreModule && (int) ($moduleInfo['iscore'] ?? 0) === 1) {
            return self::createReturn(false, null, "核心模块 {$moduleName} 禁止卸载");
        }

        if (empty($moduleInfo['install_time'])) {
            return self::createReturn(true, null, '该模块未安装，无需卸载');
        }

        //删除安装记录（兼容数据库小写及首字母大写存储）
        Db::name('module')
            ->whereIn('module', array_values(array_unique([$moduleName, ucfirst($moduleName), ucwords($moduleName)])))
            ->delete();
        //删除菜单项
        $this->_uninstallMenu($moduleName);
        //执行数据库卸载脚本
        $this->_runSQL($moduleName, 'uninstall');
        //静态资源移除
        $this->_removeResource($moduleName);

        return self::createReturn(true, null, '卸载完成');
    }

    /**
     * 卸载菜单
     *
     * @param $moduleName
     *
     * @throws \think\db\exception\DbException
     */
    function _uninstallMenu($moduleName)
    {
        $moduleName = ModuleService::assertValidModuleName($moduleName);
        //删除权限
        Db::name('access')->where('app', $moduleName)->delete();
        //移除菜单项和权限项
        Db::name('menu')->where([
            ['app', '=', $moduleName],
        ])->delete();
    }

    /**
     * 安全删除模块静态资源（强制校验模块名白名单与 realpath 边界，拒绝符号链接越界）
     *
     * @param $moduleName
     * @return array
     */
    function _removeResource($moduleName)
    {
        try {
            $moduleName = ModuleService::assertValidModuleName($moduleName);
        } catch (\InvalidArgumentException $e) {
            return self::createReturn(false, null, $e->getMessage());
        }

        $publicRoot = realpath(public_path());
        $extraBase = realpath(public_path() . 'statics/extra');
        if ($publicRoot === false || $extraBase === false) {
            return self::createReturn(true, null, '静态资源目录不存在，无需清理');
        }
        if (strpos($extraBase, $publicRoot . DIRECTORY_SEPARATOR) !== 0) {
            return self::createReturn(false, null, '静态资源根目录越界');
        }

        $targetDir = $extraBase . DIRECTORY_SEPARATOR . $moduleName;
        if (!file_exists($targetDir) && !is_link($targetDir)) {
            return self::createReturn(true, null, '静态资源目录不存在，无需清理');
        }
        if (is_link($targetDir)) {
            return self::createReturn(false, null, '拒绝删除符号链接静态资源目录');
        }

        $realTarget = realpath($targetDir);
        if ($realTarget === false
            || strpos($realTarget, $extraBase . DIRECTORY_SEPARATOR) !== 0
            || $realTarget === $extraBase
        ) {
            return self::createReturn(false, null, '静态资源目录路径越界');
        }

        return $this->_delDir($realTarget);
    }
}
