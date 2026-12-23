<?php
/**
 * User: jayinton
 * Date: 2020/10/10
 */

namespace app\admin\libs\module;

use app\common\libs\helper\FileHelper;
use app\common\libs\helper\SqlHelper;
use app\admin\model\MenuModel;
use app\admin\model\ModuleModel;
use app\admin\service\AdminConfigService;
use app\admin\service\ModuleService;
use app\admin\service\RbacService;
use app\common\service\BaseService;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;
use think\facade\Log;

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
        if (array_key_exists('depend', $config) && !is_array($config['depend'])) {
            return self::createReturn(false, null, '依赖模块配置格式无效');
        }
        if (!empty($config['depend']) && is_array($config['depend'])) {
            $installedModuleMap = $moduleService->getInstallModuleMap()['data'];
            foreach (ModuleService::normalizeDepends($config['depend']) as $dep) {
                if (empty($dep['valid']) || $dep['module'] === '') {
                    return self::createReturn(false, null, '依赖模块配置格式无效');
                }
                $mod = $dep['module'];
                $version = $dep['version'];
                if (!isset($installedModuleMap[$mod])) {
                    return self::createReturn(false, null, "缺少依赖模块 {$mod}");
                }
                $modInfo = $installedModuleMap[$mod];
                $installedVersion = (string) ($modInfo['version'] ?? '');
                if (!ModuleService::satisfiesVersionConstraint($installedVersion, $version)) {
                    $displayVer = $installedVersion !== '' ? $installedVersion : '未知';
                    return self::createReturn(false, null, "依赖模块 {$mod} 版本不兼容（要求 {$version}，当前 {$displayVer}）");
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

        $rollbackContext = [
            'module_inserted'     => false,
            'resource_attempted'  => false,
            'resource_backup_dir' => null,
            'installed_menu_ids'  => [],
            'created_tables'      => [],
            'need_cache_clear'    => false,
        ];
        $rolledBack = false;
        $rollbackOnce = function () use (&$rolledBack, $moduleName, &$rollbackContext): void {
            if ($rolledBack) {
                return;
            }
            $rolledBack = true;
            $this->_installRollback($moduleName, $rollbackContext);
        };

        $publicExtraDir = public_path() . 'statics' . DIRECTORY_SEPARATOR . 'extra' . DIRECTORY_SEPARATOR . $moduleName;
        $extraBaseDir = public_path() . 'statics' . DIRECTORY_SEPARATOR . 'extra';

        try {
            // 1. 执行数据库脚本安装（先于写 cms_module；仅记录本次实际新建的表，绝不误删已有业务表）
            $res = $this->_runSQL($moduleName, 'install', $rollbackContext['created_tables']);
            if (!empty($rollbackContext['created_tables'])) {
                $rollbackContext['need_cache_clear'] = true;
            }
            if (!$res['status']) {
                $rollbackOnce();
                return $res;
            }

            // 2. 执行菜单项安装（仅记录本次实际新增的菜单 ID 集合，绝不误删历史菜单与历史权限）
            $menuFilePath = base_path() . "{$moduleName}/install/Menu.php";
            $beforeMenuIds = is_file($menuFilePath)
                ? array_map('intval', Db::name('menu')->whereRaw('LOWER(`app`) = ?', [$moduleName])->column('id'))
                : [];
            $res = $this->_installMenu($moduleName, $config);
            if (!$res['status']) {
                $rollbackOnce();
                return $res;
            }
            if (is_file($menuFilePath)) {
                $afterMenuIds = array_map('intval', Db::name('menu')->whereRaw('LOWER(`app`) = ?', [$moduleName])->column('id'));
                $newMenuIds = array_values(array_diff($afterMenuIds, $beforeMenuIds));
                if (!empty($newMenuIds)) {
                    $rollbackContext['installed_menu_ids'] = $newMenuIds;
                    $rollbackContext['need_cache_clear'] = true;
                }
            }

            // 3. 静态资源文件复制（0755）：若目标目录已存在先原子移至备份目录，支持失败原样恢复
            $sourceExtraDir = base_path() . "{$moduleName}/install/extra";
            if (is_dir($sourceExtraDir)) {
                if (is_dir($publicExtraDir)) {
                    $backupName = '.ztbcms_bak_' . $moduleName . '_' . bin2hex(random_bytes(4));
                    $backupDir = $extraBaseDir . DIRECTORY_SEPARATOR . $backupName;
                    if (!@rename($publicExtraDir, $backupDir)) {
                        $rollbackOnce();
                        return self::createReturn(false, null, '备份既有静态资源目录失败');
                    }
                    $rollbackContext['resource_backup_dir'] = $backupDir;
                }
                $rollbackContext['resource_attempted'] = true;
                $res = $this->_copyResource($moduleName);
                if (!$res['status']) {
                    $rollbackOnce();
                    return $res;
                }
            }

            // 4. 最后写入 cms_module 安装记录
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
            $inserted = $moduleModel->insert($data);
            if (!$inserted) {
                $rollbackOnce();
                return self::createReturn(false, null, '安装初始化失败');
            }
            $rollbackContext['module_inserted'] = true;
            $rollbackContext['need_cache_clear'] = true;

            // 5. 刷新 RBAC 缓存（纳入安装成功条件；失败时触发回滚）
            if (!$this->clearRbacCache()) {
                $rollbackOnce();
                return self::createReturn(false, null, 'RBAC 缓存清理失败，安装已回滚');
            }
        } catch (\Throwable $e) {
            $rollbackOnce();
            return self::createReturn(false, null, '模块安装异常：' . $e->getMessage());
        }

        // 安装全部成功后清理静态资源备份目录（异常仅记 warning，不影响已完成的安装）
        if (!empty($rollbackContext['resource_backup_dir']) && is_dir($rollbackContext['resource_backup_dir'])) {
            $realExtraBase = realpath($extraBaseDir);
            if ($realExtraBase !== false) {
                $delBackupRes = $this->_delDir($rollbackContext['resource_backup_dir'], $realExtraBase);
                if (empty($delBackupRes['status'])) {
                    $this->logModuleWarning('模块安装后清理资源备份目录失败 module={module} error={error}', [
                        'module' => $moduleName,
                        'error'  => (string) ($delBackupRes['msg'] ?? ''),
                    ]);
                }
            }
        }

        return self::createReturn(true, null, '安装完成');
    }

    /**
     * 清理 RBAC 缓存（异常向上抛出，供正常装卸阶段判定成败）
     *
     * @return bool
     */
    protected function clearRbacCache(): bool
    {
        return (bool) Cache::tag(RbacService::CacheTagName)->clear();
    }

    /**
     * 安全记录模块生命周期警告日志（不掩盖主流程返回值）
     *
     * @param string $message 带 {key} 占位符的消息模板
     * @param array  $context 替换上下文
     * @return void
     */
    protected function logModuleWarning(string $message, array $context): void
    {
        try {
            $sanitized = [];
            foreach ($context as $k => $v) {
                $sanitized[$k] = preg_replace('/[\r\n]+/', ' ', (string) $v);
            }
            Log::warning($message, $sanitized);
        } catch (\Throwable $ignore) {
            // 忽略日志通道异常
        }
    }

    /**
     * 安全清理 RBAC 缓存（仅用于回滚补偿阶段，异常时仅记日志）
     *
     * @param string $moduleName 模块名称
     * @param string $stage      操作阶段（rollback）
     * @return void
     */
    protected function clearRbacCacheSafely(string $moduleName, string $stage): void
    {
        try {
            if (!$this->clearRbacCache()) {
                $this->logModuleWarning(
                    '模块操作后清理 RBAC 缓存返回失败 module={module} stage={stage}',
                    [
                        'module' => $moduleName,
                        'stage'  => $stage,
                    ]
                );
            }
        } catch (\Throwable $e) {
            $this->logModuleWarning(
                '模块操作后清理 RBAC 缓存失败 module={module} stage={stage} error={error}',
                [
                    'module' => $moduleName,
                    'stage'  => $stage,
                    'error'  => $e->getMessage(),
                ]
            );
        }
    }

    /**
     * 检测指定数据表当前是否已存在（适配 SQLite 与 MySQL）
     *
     * @param string $tableName 表名
     * @return bool
     */
    protected function tableExists(string $tableName): bool
    {
        if (preg_match('/^[A-Za-z0-9_]+$/', $tableName) !== 1) {
            return false;
        }
        $defaultConn = (string) Config::get('database.default');
        $driver = strtolower((string) Config::get("database.connections.{$defaultConn}.type"));
        if ($driver === 'sqlite') {
            $rows = Db::query(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name = ? COLLATE NOCASE LIMIT 1",
                [$tableName]
            );
            return !empty($rows);
        }
        $rows = Db::query(
            'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND LOWER(table_name) = LOWER(?) LIMIT 1',
            [$tableName]
        );
        return !empty($rows);
    }

    /**
     * 执行安装或卸载数据库脚本
     *
     * @param string     $moduleName    模块名
     * @param string     $dir           脚本目录（install / uninstall）
     * @param array|null $createdTables 可选出参：记录本次 install 新创建的表名，供安全回滚使用
     *
     * @return array
     */
    function _runSQL($moduleName = '', $dir = 'install', ?array &$createdTables = null)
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
        $sql = @file_get_contents($realSqlPath);
        if ($sql === false) {
            return self::createReturn(false, null, '读取sql文件失败');
        }
        $sql = $this->_resolveSQL($sql);
        if (!empty($sql) && is_array($sql)) {
            $executedAny = false;
            try {
                foreach ($sql as $sql_split) {
                    $newTableName = null;
                    if ($dir === 'install'
                        && is_array($createdTables)
                        && preg_match('/^\s*CREATE\s+(?:TEMPORARY\s+)?TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', $sql_split, $m) === 1
                    ) {
                        $candidate = $m[1];
                        if (!$this->tableExists($candidate)) {
                            $newTableName = $candidate;
                        }
                    }
                    Db::execute($sql_split);
                    $executedAny = true;
                    if ($newTableName !== null) {
                        $createdTables[] = $newTableName;
                    }
                }
            } catch (\Throwable $e) {
                if ($executedAny) {
                    try {
                        AdminConfigService::getInstance()->clearConfigCache();
                    } catch (\Throwable $ignore) {
                        // 忽略缓存清理异常，保留原始 SQL 错误
                    }
                }
                return self::createReturn(false, null, 'SQL执行失败: ' . $e->getMessage());
            }
            // 模块 SQL 可增删站点配置，安装和卸载后均需刷新缓存。
            AdminConfigService::getInstance()->clearConfigCache();
        }
        return self::createReturn(true, null, $dir === 'uninstall' ? 'sql卸载完成' : 'sql安装完成');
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
     * 安全删除模块在 public/statics/extra/<moduleName> 下的静态资源目录
     *
     * @param string $moduleName 规范化后的小写模块名
     * @return array
     */
    protected function removeModuleExtraResource(string $moduleName): array
    {
        try {
            $moduleName = ModuleService::assertValidModuleName($moduleName);
        } catch (\InvalidArgumentException $e) {
            return self::createReturn(false, null, $e->getMessage());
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

        // 删除前整树预检：确保目录内无任何嵌套符号链接或越界路径，避免半途删除
        if (!$this->assertNoSymlinkInside($realTarget, $realTarget)) {
            return self::createReturn(false, null, '静态资源目录内包含非法符号链接，已拒绝删除');
        }

        return $this->_delDir($realTarget, $realTarget);
    }

    /**
     * 安装回滚（按阶段标记严格逆序清理；每步独立隔离异常，绝不执行完整卸载 SQL 误删既有数据）
     *
     * @param string     $moduleName 模块名称
     * @param array|null $context    可选阶段上下文；传 null 保持单参历史兼容（清理 module/access/menu）
     *
     * @return array
     */
    function _installRollback($moduleName, ?array $context = null)
    {
        try {
            $moduleName = ModuleService::assertValidModuleName($moduleName);
        } catch (\InvalidArgumentException $e) {
            return self::createReturn(false, null, $e->getMessage());
        }

        // 兼容历史单参调用：显式传 null 时清理 module / access / menu 并刷新缓存
        $cleanModule = $context === null ? true : !empty($context['module_inserted']);
        $cleanResource = $context !== null && !empty($context['resource_attempted']);
        $backupDir = ($context !== null && !empty($context['resource_backup_dir'])) ? (string) $context['resource_backup_dir'] : '';
        $installedMenuIds = ($context !== null && !empty($context['installed_menu_ids']) && is_array($context['installed_menu_ids']))
            ? array_values(array_filter(array_map('intval', $context['installed_menu_ids']), static function (int $id): bool {
                return $id > 0;
            }))
            : [];
        $createdTables = ($context !== null && !empty($context['created_tables']) && is_array($context['created_tables']))
            ? $context['created_tables']
            : [];
        $needCacheClear = $context === null ? true : (!empty($context['need_cache_clear']) || $cleanModule || !empty($installedMenuIds) || !empty($createdTables));

        // 1. 删除安装记录（大小写无关匹配）
        if ($cleanModule) {
            try {
                Db::name('module')->whereRaw('LOWER(`module`) = ?', [$moduleName])->delete();
            } catch (\Throwable $e) {
                $this->logModuleWarning('模块安装回滚删除 module 记录失败 module={module} error={error}', [
                    'module' => $moduleName,
                    'error'  => $e->getMessage(),
                ]);
            }
        }

        // 2. 清理本次创建的静态资源目录，并在存在备份目录时原样恢复既有资源
        if ($cleanResource || $backupDir !== '') {
            try {
                if ($cleanResource) {
                    $rmRes = $this->removeModuleExtraResource($moduleName);
                    if (empty($rmRes['status'])) {
                        $this->logModuleWarning('模块安装回滚清理静态资源失败 module={module} error={error}', [
                            'module' => $moduleName,
                            'error'  => (string) ($rmRes['msg'] ?? ''),
                        ]);
                    }
                }
                if ($backupDir !== '' && is_dir($backupDir)) {
                    $targetDir = public_path() . 'statics' . DIRECTORY_SEPARATOR . 'extra' . DIRECTORY_SEPARATOR . $moduleName;
                    if (!file_exists($targetDir) && !@rename($backupDir, $targetDir)) {
                        $this->logModuleWarning('模块安装回滚恢复既有静态资源目录失败 module={module} backup={backup}', [
                            'module' => $moduleName,
                            'backup' => $backupDir,
                        ]);
                    }
                }
            } catch (\Throwable $e) {
                $this->logModuleWarning('模块安装回滚处理静态资源异常 module={module} error={error}', [
                    'module' => $moduleName,
                    'error'  => $e->getMessage(),
                ]);
            }
        }

        // 3. 清理本次已安装的菜单（仅按本次新增 ID 精确删除；单参 null 历史模式保留全量清理 access 与 menu）
        if ($context === null) {
            try {
                Db::name('access')->whereRaw('LOWER(`app`) = ?', [$moduleName])->delete();
            } catch (\Throwable $e) {
                $this->logModuleWarning('模块安装回滚删除 access 失败 module={module} error={error}', [
                    'module' => $moduleName,
                    'error'  => $e->getMessage(),
                ]);
            }
            try {
                Db::name('menu')->whereRaw('LOWER(`app`) = ?', [$moduleName])->delete();
            } catch (\Throwable $e) {
                $this->logModuleWarning('模块安装回滚删除 menu 失败 module={module} error={error}', [
                    'module' => $moduleName,
                    'error'  => $e->getMessage(),
                ]);
            }
        } elseif (!empty($installedMenuIds)) {
            try {
                Db::name('menu')->whereIn('id', $installedMenuIds)->delete();
            } catch (\Throwable $e) {
                $this->logModuleWarning('模块安装回滚删除本次新增 menu 失败 module={module} error={error}', [
                    'module' => $moduleName,
                    'error'  => $e->getMessage(),
                ]);
            }
        }

        // 4. 仅逆序删除本次安装 SQL 实际新创建的表（绝不执行完整卸载 SQL 以防误删既有业务表/数据）
        if (!empty($createdTables)) {
            foreach (array_reverse($createdTables) as $tableName) {
                if (!is_string($tableName) || preg_match('/^[A-Za-z0-9_]+$/', $tableName) !== 1) {
                    continue;
                }
                try {
                    Db::execute('DROP TABLE IF EXISTS `' . $tableName . '`');
                } catch (\Throwable $e) {
                    $this->logModuleWarning('模块安装回滚删除新建表失败 module={module} table={table} error={error}', [
                        'module' => $moduleName,
                        'table'  => $tableName,
                        'error'  => $e->getMessage(),
                    ]);
                }
            }
            try {
                AdminConfigService::getInstance()->clearConfigCache();
            } catch (\Throwable $e) {
                $this->logModuleWarning('模块安装回滚清理配置缓存失败 module={module} error={error}', [
                    'module' => $moduleName,
                    'error'  => $e->getMessage(),
                ]);
            }
        }

        // 5. 尽力刷新 RBAC 缓存
        if ($needCacheClear) {
            $this->clearRbacCacheSafely($moduleName, 'rollback');
        }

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
        $dir = FileHelper::normalizeDirectoryPath($dir);
        $boundaryRoot = FileHelper::normalizeDirectoryPath($boundaryRoot);
        if ($dir === null || $boundaryRoot === null) {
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
            if (!@mkdir($des_dir, 0755, true) && !is_dir($des_dir)) {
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
        $source = FileHelper::normalizeDirectoryPath($source);
        if ($source === null) {
            return BaseService::createReturn(false, null, '源目录路径非法');
        }
        $destination = FileHelper::normalizeDirectoryPath($destination);
        if ($destination === null) {
            return BaseService::createReturn(false, null, '目标目录路径非法');
        }
        if (is_link($source) || is_dir($source) == false) {
            return BaseService::createReturn(false, null, '源目录不存在或非法');
        }
        if (is_link($destination)) {
            return BaseService::createReturn(false, null, '目标目录为非法符号链接');
        }
        if ($sourceBoundary !== null) {
            $sourceBoundary = FileHelper::normalizeDirectoryPath($sourceBoundary);
            if ($sourceBoundary === null) {
                return BaseService::createReturn(false, null, '源目录边界路径非法');
            }
            $realSrc = realpath($source);
            if ($realSrc === false || ($realSrc !== $sourceBoundary && strpos($realSrc, $sourceBoundary . DIRECTORY_SEPARATOR) !== 0)) {
                return BaseService::createReturn(false, null, '源目录路径越界');
            }
        }
        if (is_dir($destination) == false) {
            if (!@mkdir($destination, 0755, true) && !is_dir($destination)) {
                return BaseService::createReturn(false, null, '创建目标目录失败');
            }
        }
        if ($destBoundary !== null) {
            $destBoundary = FileHelper::normalizeDirectoryPath($destBoundary);
            if ($destBoundary === null) {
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
        $directory = FileHelper::normalizeDirectoryPath($directory);
        if ($directory === null) {
            return BaseService::createReturn(false, null, '拒绝删除根目录或非法路径');
        }
        if (is_link($directory)) {
            return BaseService::createReturn(false, null, '拒绝删除符号链接目录');
        }
        if (is_dir($directory) === false) {
            return BaseService::createReturn(false, null, '目录不存在');
        }
        $realDir = realpath($directory);
        if ($realDir === false || dirname($realDir) === $realDir) {
            return BaseService::createReturn(false, null, '拒绝删除根目录或非法路径');
        }
        if ($boundaryRoot !== null) {
            $normalizedBoundary = FileHelper::normalizeDirectoryPath($boundaryRoot);
            if ($normalizedBoundary === null) {
                return BaseService::createReturn(false, null, '边界目录路径非法');
            }
            if ($realDir !== $normalizedBoundary && strpos($realDir, $normalizedBoundary . DIRECTORY_SEPARATOR) !== 0) {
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
