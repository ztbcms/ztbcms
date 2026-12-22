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

        // 在产生任何数据库写入前，统一预检安装 SQL、Menu.php 与静态资源源/目标路径安全性
        $precheckRes = $this->precheckInstallPaths($moduleName);
        if (!$precheckRes['status']) {
            return $precheckRes;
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
        $res = $this->_copyResource($moduleName);
        if (!$res['status']) {
            $this->_installRollback($moduleName);
            return $res;
        }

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
        $relativePath = "{$dir}/{$fileName}";
        $rawPath = base_path() . "{$moduleName}/{$relativePath}";

        if (!file_exists($rawPath) && !is_link($rawPath)) {
            return self::createReturn(true, null, 'sql文件不存在，无需安装');
        }
        $realSqlPath = ModuleService::resolveSafeModuleFile($moduleName, $relativePath);
        if ($realSqlPath === null) {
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
        $relativePath = 'install/Menu.php';
        $rawPath = base_path() . "{$moduleName}/{$relativePath}";
        //检查是否有安装脚本
        if (!file_exists($rawPath) && !is_link($rawPath)) {
            return self::createReturn(true, null, '不存在Menu.php,无需安装');
        }
        $realMenuPath = ModuleService::resolveSafeModuleFile($moduleName, $relativePath);
        if ($realMenuPath === null) {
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
        try {
            $moduleName = ModuleService::assertValidModuleName($moduleName);
        } catch (\InvalidArgumentException $e) {
            return self::createReturn(false, null, $e->getMessage());
        }
        //删除安装状态及可能已写入的菜单权限
        Db::name('module')
            ->whereIn('module', array_values(array_unique([$moduleName, ucfirst($moduleName), ucwords($moduleName)])))
            ->delete();
        Db::name('access')->where('app', $moduleName)->delete();
        Db::name('menu')->where('app', $moduleName)->delete();
        return self::createReturn(true, null, '安装回滚完成');
    }

    /**
     * 校验目录树内部不包含任何符号链接，且所有真实路径均严格位于指定边界目录内
     *
     * @param string $dir          待检查目录
     * @param string $boundaryRoot 规范化边界根目录
     * @return bool
     */
    protected function assertNoSymlinkInside(string $dir, string $boundaryRoot): bool
    {
        if ($dir === '' || strpos($dir, "\0") !== false || $boundaryRoot === '' || strpos($boundaryRoot, "\0") !== false) {
            return false;
        }
        $dir = rtrim($dir, "/\\");
        $boundaryRoot = rtrim($boundaryRoot, "/\\");
        if ($dir === '' || $boundaryRoot === '') {
            return false;
        }
        if (is_link($dir) || !is_dir($dir)) {
            return false;
        }
        $realDir = realpath($dir);
        if ($realDir === false) {
            return false;
        }
        if ($realDir !== $boundaryRoot && strpos($realDir, $boundaryRoot . DIRECTORY_SEPARATOR) !== 0) {
            return false;
        }
        $handle = @opendir($realDir);
        if ($handle === false) {
            return false;
        }
        try {
            while (($entry = readdir($handle)) !== false) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $child = $realDir . DIRECTORY_SEPARATOR . $entry;
                if (is_link($child)) {
                    return false;
                }
                if (is_dir($child)) {
                    if (!$this->assertNoSymlinkInside($child, $boundaryRoot)) {
                        return false;
                    }
                } else {
                    $realChild = realpath($child);
                    if ($realChild === false || strpos($realChild, $boundaryRoot . DIRECTORY_SEPARATOR) !== 0) {
                        return false;
                    }
                }
            }
        } finally {
            closedir($handle);
        }
        return true;
    }

    /**
     * 在创建目标目录前校验从根目录到目标路径的每一级均非符号链接且不越出根目录
     *
     * @param string $rootRealPath 规范化根目录（如 public_path() 的 realpath）
     * @param array  $segments     相对路径段列表（如 ['statics', 'extra', $moduleName]）
     * @return bool
     */
    protected function assertSafeDescendantPath(string $rootRealPath, array $segments): bool
    {
        $current = $rootRealPath;
        foreach ($segments as $segment) {
            $current .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($current)) {
                return false;
            }
            if (file_exists($current)) {
                $realCurrent = realpath($current);
                if ($realCurrent === false || strpos($realCurrent, $rootRealPath . DIRECTORY_SEPARATOR) !== 0) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * 预检 SQL 脚本文件路径安全性（不存在视为无需执行；存在但为符号链接或越界时返回失败）
     *
     * @param string $moduleName 规范化后的模块名
     * @param string $dir        脚本目录（install / uninstall）
     * @return array
     */
    protected function precheckSqlPath(string $moduleName, string $dir): array
    {
        $dir = strtolower(trim($dir));
        if (!in_array($dir, ['install', 'uninstall'], true)) {
            return self::createReturn(false, null, '非法的脚本目录');
        }
        $fileName = ucfirst("{$moduleName}.sql");
        $relativePath = "{$dir}/{$fileName}";
        $rawPath = base_path() . "{$moduleName}/{$relativePath}";
        if (!file_exists($rawPath) && !is_link($rawPath)) {
            return self::createReturn(true, null, 'ok');
        }
        if (ModuleService::resolveSafeModuleFile($moduleName, $relativePath) === null) {
            return self::createReturn(false, null, 'sql文件路径非法');
        }
        return self::createReturn(true, null, 'ok');
    }

    /**
     * 预检安装阶段全部文件路径（SQL、Menu.php、静态资源源/目标目录）的安全性，防止写库后才发现路径非法
     *
     * @param string $moduleName 规范化后的模块名
     * @return array
     */
    protected function precheckInstallPaths(string $moduleName): array
    {
        $sqlCheck = $this->precheckSqlPath($moduleName, 'install');
        if (!$sqlCheck['status']) {
            return $sqlCheck;
        }

        $menuRelative = 'install/Menu.php';
        $menuRaw = base_path() . "{$moduleName}/{$menuRelative}";
        if (file_exists($menuRaw) || is_link($menuRaw)) {
            if (ModuleService::resolveSafeModuleFile($moduleName, $menuRelative) === null) {
                return self::createReturn(false, null, '菜单脚本路径非法');
            }
        }

        $resourceDir = base_path() . "{$moduleName}/install/extra";
        if (file_exists($resourceDir) || is_link($resourceDir)) {
            $baseRoot = realpath(base_path());
            $moduleDir = base_path() . $moduleName;
            if ($baseRoot === false || is_link($moduleDir) || is_link($resourceDir) || !is_dir($resourceDir)) {
                return self::createReturn(false, null, '静态资源源目录路径非法');
            }
            $realModuleDir = realpath($moduleDir);
            $realSource = realpath($resourceDir);
            if ($realModuleDir === false
                || $realSource === false
                || strpos($realModuleDir, $baseRoot . DIRECTORY_SEPARATOR) !== 0
                || strpos($realSource, $realModuleDir . DIRECTORY_SEPARATOR) !== 0
            ) {
                return self::createReturn(false, null, '静态资源源目录路径非法');
            }
            if (!$this->assertNoSymlinkInside($realSource, $realSource)) {
                return self::createReturn(false, null, '静态资源源目录包含非法符号链接');
            }
            $publicRoot = realpath(public_path());
            if ($publicRoot === false || !$this->assertSafeDescendantPath($publicRoot, ['statics', 'extra', $moduleName])) {
                return self::createReturn(false, null, '目标静态资源目录路径非法');
            }
            $existingDest = $publicRoot . DIRECTORY_SEPARATOR . 'statics' . DIRECTORY_SEPARATOR . 'extra' . DIRECTORY_SEPARATOR . $moduleName;
            if (is_dir($existingDest)) {
                $realDest = realpath($existingDest);
                if ($realDest === false || !$this->assertNoSymlinkInside($realDest, $realDest)) {
                    return self::createReturn(false, null, '目标静态资源目录包含非法符号链接');
                }
            }
        }

        return self::createReturn(true, null, 'ok');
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
        $resource_dir = base_path() . "{$moduleName}/install/extra";
        if (!file_exists($resource_dir) && !is_link($resource_dir)) {
            return self::createReturn(true, null, '资源目录不存在，无需安装');
        }
        $baseRoot = realpath(base_path());
        $moduleDir = base_path() . $moduleName;
        if ($baseRoot === false || is_link($moduleDir) || is_link($resource_dir) || !is_dir($resource_dir)) {
            return self::createReturn(false, null, '静态资源源目录路径非法');
        }
        $realModuleDir = realpath($moduleDir);
        $realSource = realpath($resource_dir);
        if ($realModuleDir === false
            || $realSource === false
            || strpos($realModuleDir, $baseRoot . DIRECTORY_SEPARATOR) !== 0
            || strpos($realSource, $realModuleDir . DIRECTORY_SEPARATOR) !== 0
        ) {
            return self::createReturn(false, null, '静态资源源目录路径非法');
        }
        if (!$this->assertNoSymlinkInside($realSource, $realSource)) {
            return self::createReturn(false, null, '静态资源源目录包含非法符号链接');
        }

        $publicRoot = realpath(public_path());
        if ($publicRoot === false) {
            return self::createReturn(false, null, '公共目录不可访问');
        }
        if (!$this->assertSafeDescendantPath($publicRoot, ['statics', 'extra', $moduleName])) {
            return self::createReturn(false, null, '目标静态资源目录路径非法');
        }

        $extraBase = $publicRoot . DIRECTORY_SEPARATOR . 'statics' . DIRECTORY_SEPARATOR . 'extra';
        $des_dir = $extraBase . DIRECTORY_SEPARATOR . $moduleName;
        if (!is_dir($des_dir)) {
            if (!@mkdir($des_dir, 0700, true) && !is_dir($des_dir)) {
                return self::createReturn(false, null, '创建目标静态资源目录失败');
            }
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
        if (!$this->assertNoSymlinkInside($realDest, $realDest)) {
            return self::createReturn(false, null, '目标静态资源目录包含非法符号链接');
        }

        $copyRes = $this->_copyDir($realSource, $realDest, $realSource, $realDest);
        if (empty($copyRes['status'])) {
            return $copyRes;
        }
        return self::createReturn(true, null, '资源安装完成');
    }

    /**
     * 复制目录（拒绝符号链接穿透并校验源/目标边界）
     *
     * @param string      $source         源目录
     * @param string      $destination    目标目录
     * @param string|null $sourceBoundary 源目录规范化边界
     * @param string|null $destBoundary   目标目录规范化边界
     *
     * @return array
     */
    function _copyDir($source, $destination, ?string $sourceBoundary = null, ?string $destBoundary = null)
    {
        if (!is_string($source) || $source === '' || strpos($source, "\0") !== false) {
            return BaseService::createReturn(false, null, '源目录路径非法');
        }
        if (!is_string($destination) || $destination === '' || strpos($destination, "\0") !== false) {
            return BaseService::createReturn(false, null, '目标目录路径非法');
        }
        $source = rtrim($source, "/\\");
        $destination = rtrim($destination, "/\\");
        if ($source === '' || $destination === '') {
            return BaseService::createReturn(false, null, '源目录或目标目录路径非法');
        }
        if (is_link($source) || is_dir($source) == false) {
            return BaseService::createReturn(false, null, '源目录不存在或非法');
        }
        if (is_link($destination)) {
            return BaseService::createReturn(false, null, '目标目录为非法符号链接');
        }
        if ($sourceBoundary !== null) {
            if ($sourceBoundary === '' || strpos($sourceBoundary, "\0") !== false) {
                return BaseService::createReturn(false, null, '源目录边界路径非法');
            }
            $sourceBoundary = rtrim($sourceBoundary, "/\\");
            if ($sourceBoundary === '') {
                return BaseService::createReturn(false, null, '源目录边界路径非法');
            }
            $realSrc = realpath($source);
            if ($realSrc === false || ($realSrc !== $sourceBoundary && strpos($realSrc, $sourceBoundary . DIRECTORY_SEPARATOR) !== 0)) {
                return BaseService::createReturn(false, null, '源目录路径越界');
            }
        }
        if (is_dir($destination) == false) {
            if (!@mkdir($destination, 0700, true) && !is_dir($destination)) {
                return BaseService::createReturn(false, null, '创建目标目录失败');
            }
        }
        if ($destBoundary !== null) {
            if ($destBoundary === '' || strpos($destBoundary, "\0") !== false) {
                return BaseService::createReturn(false, null, '目标目录边界路径非法');
            }
            $destBoundary = rtrim($destBoundary, "/\\");
            if ($destBoundary === '') {
                return BaseService::createReturn(false, null, '目标目录边界路径非法');
            }
            $realDst = realpath($destination);
            if ($realDst === false || ($realDst !== $destBoundary && strpos($realDst, $destBoundary . DIRECTORY_SEPARATOR) !== 0)) {
                return BaseService::createReturn(false, null, '目标目录路径越界');
            }
        }
        $handle = @opendir($source);
        if ($handle === false) {
            return BaseService::createReturn(false, null, '打开源目录失败');
        }
        try {
            while (false !== ($file = readdir($handle))) {
                if ($file === "." || $file === "..") {
                    continue;
                }
                $srcPath = $source . DIRECTORY_SEPARATOR . $file;
                $dstPath = $destination . DIRECTORY_SEPARATOR . $file;
                if (is_link($srcPath) || is_link($dstPath)) {
                    return BaseService::createReturn(false, null, '静态资源包含非法符号链接');
                }
                if (is_dir($srcPath)) {
                    $subRes = $this->_copyDir($srcPath, $dstPath, $sourceBoundary, $destBoundary);
                    if (empty($subRes['status'])) {
                        return $subRes;
                    }
                } else {
                    if (!@copy($srcPath, $dstPath)) {
                        return BaseService::createReturn(false, null, '复制静态资源文件失败');
                    }
                }
            }
        } finally {
            closedir($handle);
        }

        return BaseService::createReturn(true, null, '操作完成');
    }

    /**
     * 安全删除目录（包括下面的文件；拒绝符号链接穿透与越界删除）
     *
     * @param string      $directory    待删除目录
     * @param string|null $boundaryRoot 可选规范化边界根目录；提供时严格拒绝任何符号链接与越界路径
     *
     * @return array
     */
    function _delDir($directory, ?string $boundaryRoot = null)
    {
        if (!is_string($directory) || $directory === '' || strpos($directory, "\0") !== false) {
            return BaseService::createReturn(false, null, '目录路径非法');
        }
        // 必须在 is_link() 之前去除尾分隔符：Linux 下 is_link('/path/link/') 返回 false
        $directory = rtrim($directory, "/\\");
        if ($directory === '' || preg_match('/^[a-zA-Z]:$/', $directory) === 1) {
            return BaseService::createReturn(false, null, '拒绝删除根目录或非法路径');
        }
        if (is_link($directory)) {
            return BaseService::createReturn(false, null, '拒绝删除符号链接目录');
        }
        if (is_dir($directory) === false) {
            return BaseService::createReturn(false, null, '目录不存在');
        }
        if ($boundaryRoot !== null) {
            if ($boundaryRoot === '' || strpos($boundaryRoot, "\0") !== false) {
                return BaseService::createReturn(false, null, '边界目录路径非法');
            }
            $normalizedBoundary = rtrim($boundaryRoot, "/\\");
            if ($normalizedBoundary === '') {
                return BaseService::createReturn(false, null, '边界目录路径非法');
            }
            $realDir = realpath($directory);
            if ($realDir === false || ($realDir !== $normalizedBoundary && strpos($realDir, $normalizedBoundary . DIRECTORY_SEPARATOR) !== 0)) {
                return BaseService::createReturn(false, null, '待删除目录路径越界');
            }
            $boundaryRoot = $normalizedBoundary;
        }
        $handle = @opendir($directory);
        if ($handle === false) {
            return BaseService::createReturn(false, null, '打开目录失败');
        }
        try {
            while (($file = readdir($handle)) !== false) {
                if ($file === "." || $file === "..") {
                    continue;
                }
                $childPath = $directory . DIRECTORY_SEPARATOR . $file;
                // 优先判断符号链接，严禁通过 is_dir() 跟随符号链接递归删除外部目录
                if (is_link($childPath)) {
                    if ($boundaryRoot !== null) {
                        return BaseService::createReturn(false, null, '目录内包含非法符号链接，已中止删除');
                    }
                    if (!@unlink($childPath)) {
                        return BaseService::createReturn(false, null, '删除符号链接失败');
                    }
                    continue;
                }
                if (is_dir($childPath)) {
                    $subRes = $this->_delDir($childPath, $boundaryRoot);
                    if (empty($subRes['status'])) {
                        return $subRes;
                    }
                } else {
                    if (!@unlink($childPath)) {
                        return BaseService::createReturn(false, null, '删除文件失败');
                    }
                }
            }
        } finally {
            closedir($handle);
        }
        if (!@rmdir($directory)) {
            return BaseService::createReturn(false, null, '删除目录失败');
        }
        return BaseService::createReturn(true, null, '操作完成');
    }


}
