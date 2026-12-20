<?php
/**
 * User: jayinton
 * Date: 2020/10/9
 */

namespace app\admin\service;


use Throwable;
use think\facade\Db;
use app\admin\libs\module\ModuleMenuSynchronizer;

/**
 * 模块服务
 * Class ModuleService
 *
 * @package app\admin\service
 */
class ModuleService extends ModuleLifecycleService
{
    //系统模块，隐藏
    const SystemModuleList = ['admin', 'common', 'install'];

    /** 合法模块名称正则：小写字母开头，仅含小写字母/数字/下划线，长度 1~64 */
    public const MODULE_NAME_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';

    /**
     * 校验并规范化模块名称（拒绝路径遍历、斜杠、点号、控制字符及非法字符）
     *
     * @param mixed $module 模块名称
     * @return string 规范化后的小写模块名
     * @throws \InvalidArgumentException
     */
    public static function assertValidModuleName($module): string
    {
        if (!is_scalar($module) || is_bool($module)) {
            throw new \InvalidArgumentException('模块名称格式不正确');
        }
        $raw = (string) $module;
        if (preg_match('/[\x00-\x1F\x7F]/', $raw) === 1) {
            throw new \InvalidArgumentException('模块名称格式不正确');
        }
        $normalized = strtolower(trim($raw));
        if ($normalized === '' || preg_match(self::MODULE_NAME_PATTERN, $normalized) !== 1) {
            throw new \InvalidArgumentException('模块名称格式不正确');
        }

        return $normalized;
    }

    /**
     * 判断模块是否属于核心系统模块（禁止通过后台/CLI 卸载）
     *
     * @param string $module 模块名称
     * @return bool
     */
    public static function isSystemModule(string $module): bool
    {
        return in_array(strtolower(trim($module)), self::SystemModuleList, true);
    }

    /**
     * 是否已安装
     *
     * @param $module
     *
     * @return bool
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    function isInstall($module)
    {
        try {
            $moduleName = self::assertValidModuleName($module);
        } catch (\InvalidArgumentException $e) {
            return false;
        }
        $map = $this->getInstallModuleMap()['data'];
        return isset($map[$moduleName]);
    }

    /**
     * 分析模块菜单同步计划
     *
     * @param string $module 模块目录名称
     * @return array
     */
    public function analyzeMenuSync(string $module): array
    {
        try {
            $moduleName = self::assertValidModuleName($module);
        } catch (\InvalidArgumentException $e) {
            return self::createReturn(false, null, $e->getMessage());
        }
        if (self::isSystemModule($moduleName)) {
            return self::createReturn(false, null, "系统模块 {$moduleName} 不支持菜单同步");
        }

        try {
            return (new ModuleMenuSynchronizer($moduleName))->analyze();
        } catch (Throwable $e) {
            return self::createReturn(false, null, $e->getMessage());
        }
    }

    /**
     * 执行模块菜单同步
     *
     * @param string $module 模块目录名称
     * @param string $expectedFingerprint 预览阶段计划指纹
     * @return array
     */
    public function syncMenu(string $module, string $expectedFingerprint): array
    {
        try {
            $moduleName = self::assertValidModuleName($module);
        } catch (\InvalidArgumentException $e) {
            return self::createReturn(false, null, $e->getMessage());
        }
        if (self::isSystemModule($moduleName)) {
            return self::createReturn(false, null, "系统模块 {$moduleName} 不支持菜单同步");
        }

        try {
            return (new ModuleMenuSynchronizer($moduleName))->sync($expectedFingerprint);
        } catch (Throwable $e) {
            return self::createReturn(false, null, $e->getMessage());
        }
    }

    /**
     * 获取已安装模块列表
     *
     * @return array
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    function getInstallModuleList()
    {
        $moduleList = Db::name('module')->select() ?: [];
        return self::createReturn(true, $moduleList);
    }

    /**
     * 获取已安装的模块对照表
     *
     * @return array
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    function getInstallModuleMap()
    {
        $list = $this->getInstallModuleList()['data'];
        $map = [];
        foreach ($list as $item) {
            $map[strtolower($item['module'])] = $item;
        }

        return self::createReturn(true, $map);
    }

    /**
     * 获取模块信息
     *
     * @param $module
     *
     * @return array
     */
    function getModuleInfo($module)
    {
        try {
            $moduleName = self::assertValidModuleName($module);
        } catch (\InvalidArgumentException $e) {
            return self::createReturn(false, null, $e->getMessage());
        }

        $baseRoot = realpath(base_path());
        $config_file = base_path() . $moduleName . '/Config.inc.php';
        if ($baseRoot === false || !is_file($config_file)) {
            return self::createReturn(false, null, '找不到模块配置文件');
        }
        $realConfigFile = realpath($config_file);
        if ($realConfigFile === false || strpos($realConfigFile, $baseRoot . DIRECTORY_SEPARATOR) !== 0) {
            return self::createReturn(false, null, '模块配置文件路径非法');
        }

        $moduleConfig = include $realConfigFile;
        $depend = [];
        // 适配部分依赖没有写明版本，默认 ^1.0.0
        if (isset($moduleConfig['depend'])) {
            foreach ($moduleConfig['depend'] as $key => $value) {
                if (is_int($key)) {
                    // 没有指定版本
                    $depend [] = ['module' => $key, 'version' => '^1.0.0'];
                } else {
                    $depend [] = ['module' => $key, 'version' => $value];
                }
            }
        }
        $moduleConfig['depend_list'] = $depend;
        $moduleConfig['module'] = $moduleName;
        $moduleConfig['install_time'] = '';
        $installedMap = $this->getInstallModuleMap()['data'];
        $moduleInfo = $installedMap[$moduleName] ?? null;
        if (!empty($moduleInfo) && isset($moduleInfo['installtime'])) {
            $moduleConfig['install_time'] = date('Y-m-d H:i', $moduleInfo['installtime']);
        }
        if (!empty($moduleInfo) && isset($moduleInfo['iscore'])) {
            $moduleConfig['iscore'] = max((int) ($moduleConfig['iscore'] ?? 0), (int) $moduleInfo['iscore']);
        }
        return self::createReturn(true, $moduleConfig);
    }

    /**
     * 获取本地模块
     *
     * @return array
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    function getLocalModuleList()
    {
        //取得模块目录名称
        $dirs = glob(base_path().'*');
        $dirs_arr = [];

        foreach ($dirs as $path) {
            if (is_dir($path)) {
                //目录名称
                $pathName = basename($path);
                //系统模块隐藏
                if (in_array($pathName, self::SystemModuleList)) {
                    continue;
                }
                $dirs_arr[$pathName] = $path.'/Config.inc.php';
            }
        }

        $installedModuleMap = $this->getInstallModuleMap()['data'];
        $moduleList = [];
        foreach ($dirs_arr as $moduleName => $moduleFilePath) {
            $moduleDir = strtolower($moduleName);
            $moduleName = ucwords($moduleName);
            $moduleInfo = isset($installedModuleMap[strtolower($moduleName)]) ? $installedModuleMap[strtolower($moduleName)] : null;
            $config = array(
                //真实模块目录
                'module_dir'   => $moduleDir,
                //模块目录
                'module'       => $moduleName,
                //模块名称
                'modulename'   => $moduleName,
                //图标地址，远程地址
                'icon'         => '',
                //模块介绍地址
                'address'      => '',
                //模块简介
                'introduce'    => '',
                //模块作者
                'author'       => '',
                //作者地址
                'authorsite'   => '',
                //作者邮箱
                'authoremail'  => '',
                //版本号，请不要带除数字外的其他字符
                'version'      => '',
                //适配最低CMS版本，
                'adaptation'   => '',
                //签名
                'sign'         => '',
                //依赖模块
                'depend'       => array(),
                //行为
                'tags'         => array(),
                //缓存
                'cache'        => array(),
                // 安装时间
                'install_time' => $moduleInfo && isset($moduleInfo['installtime']) ? date('Y-m-d H:i', $moduleInfo['installtime']) : ''
            );
            // Config.inc.php 存在才认为是模块
            if (is_file($moduleFilePath)) {
                $moduleConfig = include $moduleFilePath;
                $moduleList[] = array_merge($config, $moduleConfig);
            }
        }

        return self::createReturn(true, $moduleList);
    }

}
