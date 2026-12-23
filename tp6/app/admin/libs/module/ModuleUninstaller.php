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

        //设置脚本最大执行时间
        set_time_limit(0);
        $moduleService = new ModuleService();

        try {
            if (!$allowCoreModule) {
                $checkRes = $moduleService->checkUninstallAllowed($moduleName);
                if (!$checkRes['status']) {
                    return $checkRes;
                }
                $installedRecord = $checkRes['data']['record'] ?? null;
            } else {
                $installedRecord = $moduleService->findInstalledModuleRecord($moduleName);
            }

            if (empty($installedRecord)) {
                return self::createReturn(true, null, '该模块未安装，无需卸载');
            }

            // 常规卸载前执行逆向依赖检查：若存在其他已安装模块依赖当前模块，则拒绝卸载
            if (!$allowCoreModule) {
                $dependers = $this->findReverseDependents($moduleName, $moduleService);
                if (!empty($dependers)) {
                    return self::createReturn(false, null, '以下已安装模块依赖当前模块，无法卸载：' . implode('、', $dependers));
                }
            }

            // 在产生任何磁盘删除或数据库变更前，统一预检卸载 SQL 与静态资源路径安全性
            $precheckRes = $this->precheckUninstallPaths($moduleName);
            if (!$precheckRes['status']) {
                return $precheckRes;
            }

            // 先执行数据库卸载脚本，再清理静态资源、菜单权限与安装记录
            $sqlRes = $this->_runSQL($moduleName, 'uninstall');
            if (!$sqlRes['status']) {
                return $sqlRes;
            }

            $resourceRes = $this->_removeResource($moduleName);
            if (!$resourceRes['status']) {
                return $resourceRes;
            }

            // 删除菜单与权限
            $this->_uninstallMenu($moduleName);

            // 最后删除安装记录（大小写无关匹配，确保混合大小写记录也能彻底清理）
            Db::name('module')
                ->whereRaw('LOWER(`module`) = ?', [$moduleName])
                ->delete();
        } catch (\Throwable $e) {
            return self::createReturn(false, null, '模块卸载异常：' . $e->getMessage());
        }

        // 清理 RBAC 缓存：若数据已卸载但缓存刷新失败，参照 ModuleMenuSynchronizer 明确提示人工清理
        try {
            if (!$this->clearRbacCache()) {
                return self::createReturn(false, [
                    'data_committed' => true,
                    'cache_cleared'  => false,
                ], '模块数据已卸载，但 RBAC 缓存清理失败，请人工清理缓存');
            }
        } catch (\Throwable $e) {
            $this->logModuleWarning(
                '模块卸载后清理 RBAC 缓存失败 module={module} error={error}',
                [
                    'module' => $moduleName,
                    'error'  => $e->getMessage(),
                ]
            );
            return self::createReturn(false, [
                'data_committed' => true,
                'cache_cleared'  => false,
                'cache_error'    => $e->getMessage(),
            ], '模块数据已卸载，但 RBAC 缓存清理失败，请人工清理缓存');
        }

        return self::createReturn(true, null, '卸载完成');
    }

    /**
     * 查找依赖当前模块的其他已安装模块（逆向依赖检查）
     *
     * @param string        $moduleName    待卸载的小写模块名
     * @param ModuleService $moduleService 模块服务实例
     * @return array<int, string>
     */
    protected function findReverseDependents(string $moduleName, ModuleService $moduleService): array
    {
        $installedMap = $moduleService->getInstallModuleMap()['data'] ?? [];
        $dependers = [];
        foreach ($installedMap as $otherMod => $record) {
            $otherModName = strtolower(trim((string) $otherMod));
            if ($otherModName === '' || $otherModName === $moduleName) {
                continue;
            }
            $cfgFile = ModuleService::resolveSafeModuleFile($otherModName, 'Config.inc.php');
            if ($cfgFile === null) {
                continue;
            }
            try {
                $otherCfg = include $cfgFile;
            } catch (\Throwable $e) {
                $this->logModuleWarning(
                    '逆向依赖检查读取模块配置失败 module={module} target={target} error={error}',
                    [
                        'module' => $otherModName,
                        'target' => $moduleName,
                        'error'  => $e->getMessage(),
                    ]
                );
                continue;
            }
            if (!is_array($otherCfg) || empty($otherCfg['depend']) || !is_array($otherCfg['depend'])) {
                continue;
            }
            foreach (ModuleService::normalizeDepends($otherCfg['depend']) as $dep) {
                if (!empty($dep['valid']) && $dep['module'] === $moduleName) {
                    $dependers[] = $otherModName;
                    break;
                }
            }
        }
        sort($dependers);
        return $dependers;
    }

    /**
     * 预检卸载阶段的卸载 SQL 与静态资源目录安全性，避免部分删除后才失败
     *
     * @param string $moduleName 规范化后的模块名
     * @return array
     */
    protected function precheckUninstallPaths(string $moduleName): array
    {
        $sqlCheck = $this->precheckSqlPath($moduleName, 'uninstall');
        if (!$sqlCheck['status']) {
            return $sqlCheck;
        }

        $publicRoot = realpath(public_path());
        if ($publicRoot === false) {
            return self::createReturn(false, null, '公共目录不可访问');
        }
        if (!$this->assertSafeDescendantPath($publicRoot, ['statics', 'extra', $moduleName])) {
            return self::createReturn(false, null, '拒绝删除符号链接或越界静态资源目录');
        }
        $extraBasePath = $publicRoot . DIRECTORY_SEPARATOR . 'statics' . DIRECTORY_SEPARATOR . 'extra';
        $extraBase = realpath($extraBasePath);
        if ($extraBase === false) {
            return self::createReturn(true, null, 'ok');
        }
        if (strpos($extraBase, $publicRoot . DIRECTORY_SEPARATOR) !== 0) {
            return self::createReturn(false, null, '静态资源根目录越界');
        }
        $targetDir = $extraBase . DIRECTORY_SEPARATOR . $moduleName;
        if (!file_exists($targetDir) && !is_link($targetDir)) {
            return self::createReturn(true, null, 'ok');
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
        if (!$this->assertNoSymlinkInside($realTarget, $realTarget)) {
            return self::createReturn(false, null, '静态资源目录内包含非法符号链接，已拒绝删除');
        }

        return self::createReturn(true, null, 'ok');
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
        // 删除权限（大小写无关匹配）
        Db::name('access')->whereRaw('LOWER(`app`) = ?', [$moduleName])->delete();
        // 移除菜单项和权限项（大小写无关匹配）
        Db::name('menu')->whereRaw('LOWER(`app`) = ?', [$moduleName])->delete();
    }

    /**
     * 安全删除模块静态资源（强制校验模块名白名单、顶层与嵌套符号链接及 realpath 边界）
     *
     * @param $moduleName
     * @return array
     */
    function _removeResource($moduleName)
    {
        return $this->removeModuleExtraResource((string) $moduleName);
    }
}
