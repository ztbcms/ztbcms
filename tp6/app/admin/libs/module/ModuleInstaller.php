<?php
/**
 * User: jayinton
 * Date: 2020/10/10
 */

namespace app\admin\libs\module;

use app\common\libs\helper\SqlHelper;
use app\admin\model\MenuModel;
use app\admin\model\ModuleModel;
use app\admin\service\AdminConfigService;
use app\admin\service\ModuleService;
use app\common\service\BaseService;
use think\facade\Config;
use think\facade\Db;

/**
 * 模块安装器
 * Class ModuleInstaller
 *
 * @package app\admin\libs\module
 */
class ModuleInstaller extends BaseService
{
    protected $module = '';

    public function __construct($module)
    {
        $this->module = ModuleService::assertValidModuleName($module);
    }

    /**
     * 执行
     *
     * @return array|int|string
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    public function run()
    {
        $moduleName = $this->module;
        //设置脚本最大执行时间
        set_time_limit(0);
        $moduleService = new ModuleService();
        //加载模块基本配置
        $res = $moduleService->getModuleInfo($moduleName);
        if (!$res['status']) {
            return $res;
        }
        $config = $res['data'];
        //版本检查
        if ($config['adaptation']) {
            if (version_compare(Config::get('admin.cms_version'), $config['adaptation'], '>=') == false) {
                return self::createReturn(false, null, '该模块要求系统最低版本为：'.$config['adaptation']);
            }
        }
        //依赖模块检测
        if (!empty($config['depend']) && is_array($config['depend'])) {
            $installedModuleMap = $moduleService->getInstallModuleMap()['data'];
            foreach ($config['depend'] as $key => $value) {
                if(is_int($key)){
                    // 没有指定版本的模块
                    $mod = $value;
                    $version = '^1.0.0';
                } else {
                    $mod = $key;
                    $version = $value;
                }
                if (!isset($installedModuleMap[$mod])) {
                    return self::createReturn(false, null, "缺少依赖模块 {$mod}");
                }
                if (!empty($version)) {
                    $modInfo = $installedModuleMap[$mod];
                    if (version_compare($modInfo['version'], $version) == -1) {
                        return self::createReturn(false, null, "依赖模块 {$mod} 版本不兼容");
                    }
                }
            }
        }
        //检查模块是否已经安装
        if ($moduleService->isInstall($moduleName)) {
            return self::createReturn(false, null, "该模块已经安装，无法重复安装");
        }

        $moduleModel = new ModuleModel();
        $data = [
            'module'      => ucwords($config['module']),
            'modulename'  => $config['modulename'],
            'sign'        => $config['sign'] ?? '',
            'iscore'      => isset($config['iscore']) ? $config['iscore'] : 0,
            'disabled'    => 0,
            'version'     => $config['version'],
            'setting'     => isset($config['setting']) ? json_encode($config['setting']) : '',
            'installtime' => time(),
            'updatetime'  => time(),
            'listorder'   => 0,
        ];
        $res = $moduleModel->insert($data);
        if (!$res) {
            return self::createReturn(false, null, "安装初始化失败");
        }

        //执行数据库脚本安装
        $res = $this->_runSQL($moduleName, 'install');
        if (!$res['status']) {
            $this->_installRollback($moduleName);
            return $res;
        }

        //执行菜单项安装
        $res = $this->_installMenu($moduleName, $config);
        if (!$res['status']) {
            $this->_installRollback($moduleName);
            return $res;
        }

        //静态资源文件
        $this->_copyResource($moduleName);

        return self::createReturn(true, null, '安装完成');
    }

    /**
     * 执行安装或卸载数据库脚本
     *
     * @param  string  $moduleName
     * @param  string  $dir
     *
     * @return array
     */
    function _runSQL($moduleName = '', $dir = 'install')
    {
        try {
            $moduleName = ModuleService::assertValidModuleName($moduleName);
        } catch (\InvalidArgumentException $e) {
            return self::createReturn(false, null, $e->getMessage());
        }
        $dir = strtolower(trim((string) $dir));
        if (!in_array($dir, ['install', 'uninstall'], true)) {
            return self::createReturn(false, null, '非法的脚本目录');
        }
        $fileName = ucfirst("{$moduleName}.sql"); //文件需要首字母大写
        //sql文件
        $path = base_path() . "{$moduleName}/{$dir}/{$fileName}";

        if (!is_file($path)) {
            return self::createReturn(true, null, 'sql文件不存在，无需安装');
        }
        $baseRoot = realpath(base_path());
        $realSqlPath = realpath($path);
        if ($baseRoot === false || $realSqlPath === false || strpos($realSqlPath, $baseRoot . DIRECTORY_SEPARATOR) !== 0) {
            return self::createReturn(false, null, 'sql文件路径非法');
        }
        $sql = file_get_contents($realSqlPath);
        $sql = $this->_resolveSQL($sql);
        if (!empty($sql) && is_array($sql)) {
            foreach ($sql as $sql_split) {
                Db::execute($sql_split);
            }
            // 模块 SQL 可增删站点配置，安装和卸载后均需刷新缓存。
            AdminConfigService::getInstance()->clearConfigCache();
        }
        return self::createReturn(true, null, 'sql安装完成');
    }

    /**
     * 处理sql语句，执行替换前缀都功能
     *
     * @param  string  $sql  原始的sql
     *
     * @return array
     */
    function _resolveSQL($sql)
    {
        // 前缀
        $tablepre = Config::get('database.connections.'.Config::get('database.default').'.prefix');
        return SqlHelper::splitSQL($sql, $tablepre);
    }

    /**
     * 安装菜单
     * @param $moduleName
     * @param $moduleConfig
     *
     * @return array
     */
    function _installMenu($moduleName, $moduleConfig)
    {
        try {
            $moduleName = ModuleService::assertValidModuleName($moduleName);
        } catch (\InvalidArgumentException $e) {
            return self::createReturn(false, null, $e->getMessage());
        }
        $path = base_path() . "{$moduleName}/install/Menu.php";
        //检查是否有安装脚本
        if (!is_file($path)) {
            return self::createReturn(true, null, '不存在Menu.php,无需安装');
        }
        $baseRoot = realpath(base_path());
        $realMenuPath = realpath($path);
        if ($baseRoot === false || $realMenuPath === false || strpos($realMenuPath, $baseRoot . DIRECTORY_SEPARATOR) !== 0) {
            return self::createReturn(false, null, '菜单脚本路径非法');
        }
        $menu = include $realMenuPath;

        if (empty($menu)) {
            return self::createReturn(true, null, '菜单为空，安装完成');
        }
        $menuModel = new MenuModel();
        return $menuModel->installModuleMenu($menu, $moduleConfig);
    }

    /**
     * 安装回滚
     *
     * @param $moduleName
     *
     * @return array
     * @throws \think\db\exception\DbException
     */
    function _installRollback($moduleName)
    {
        if (empty($moduleName)) {
            return self::createReturn(false, null, '模块名称不能为空');
        }
        //删除安装状态
        Db::name('module')->where('module', $moduleName)->delete();
        return self::createReturn(true, null, '安装回滚完成');
    }

    /**
     * 资源迁移
     *
     * @param $moduleName
     *
     * @return array
     */
    function _copyResource($moduleName)
    {
        try {
            $moduleName = ModuleService::assertValidModuleName($moduleName);
        } catch (\InvalidArgumentException $e) {
            return self::createReturn(false, null, $e->getMessage());
        }
        $resource_dir = base_path() . "{$moduleName}/install/extra/";
        if (is_dir($resource_dir)) {
            $baseRoot = realpath(base_path());
            $realSource = realpath($resource_dir);
            if ($baseRoot === false || $realSource === false || strpos($realSource, $baseRoot . DIRECTORY_SEPARATOR) !== 0) {
                return self::createReturn(false, null, '静态资源源目录路径非法');
            }
            $publicRoot = realpath(public_path());
            if ($publicRoot === false) {
                return self::createReturn(false, null, '公共目录不可访问');
            }
            $extraBase = public_path() . 'statics/extra';
            if (is_link($extraBase)) {
                return self::createReturn(false, null, '静态资源目录路径非法');
            }
            $des_dir = $extraBase . '/' . $moduleName;
            if (is_link($des_dir)) {
                return self::createReturn(false, null, '目标静态资源目录路径非法');
            }
            if (!is_dir($des_dir)) {
                mkdir($des_dir, 0700, true);
            }
            $realExtraBase = realpath($extraBase);
            $realDest = realpath($des_dir);
            if ($realExtraBase === false
                || $realDest === false
                || strpos($realExtraBase, $publicRoot . DIRECTORY_SEPARATOR) !== 0
                || strpos($realDest, $realExtraBase . DIRECTORY_SEPARATOR) !== 0
                || $realDest === $realExtraBase
            ) {
                return self::createReturn(false, null, '目标静态资源目录越界');
            }
            $this->_copyDir($realSource, $realDest);
        }
        return self::createReturn(true, null, '资源安装完成');
    }

    /**
     * 复制目录
     *
     * @param $source
     * @param $destination
     *
     * @return array
     */
    function _copyDir($source, $destination)
    {
        if (is_dir($source) == false) {
            return BaseService::createReturn(false, null, '源目录不存在');
        }
        if (is_dir($destination) == false) {
            mkdir($destination, 0700, true);
        }
        $handle = opendir($source);
        while (false !== ($file = readdir($handle))) {
            if ($file != "." && $file != "..") {
                is_dir("$source/$file")
                    ?
                    $this->_copyDir("$source/$file", "$destination/$file")
                    :
                    copy("$source/$file", "$destination/$file");
            }
        }
        closedir($handle);

        return BaseService::createReturn(true, null, '操作完成');
    }

    /**
     * 删除目录（包括下面的文件）
     *
     * @param $directory
     *
     * @return array
     */
    function _delDir($directory)
    {
        if (is_dir($directory) == false) {
            return BaseService::createReturn(false, null, '目录不存在');
        }
        $handle = opendir($directory);
        while (($file = readdir($handle)) !== false) {
            if ($file != "." && $file != "..") {
                is_dir("$directory/$file")
                    ?
                    $this->_delDir("$directory/$file")
                    :
                    unlink("$directory/$file");
            }
        }
        if (readdir($handle) == false) {
            closedir($handle);
            rmdir($directory);
        }
        return BaseService::createReturn(true, null, '操作完成');
    }


}
