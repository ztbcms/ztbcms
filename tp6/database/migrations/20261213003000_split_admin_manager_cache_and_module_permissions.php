<?php

use think\facade\Cache;
use think\facade\Db;
use think\migration\Migrator;

use app\admin\model\RoleModel;
use app\admin\service\RbacService;

/**
 * 拆分后台管理员管理、缓存清理与模块管理的查询/写操作权限节点
 *
 * - 为既有拥有 admin/AdminManager/managerEdit 精确授权的普通角色补齐只读详情查询节点 admin/AdminManager/managerDetail；
 * - 新增写/管理节点（AdminManager/createManager、AdminManager/updateManager、Cache/clear、
 *   Module/install、Module/doInstallModule、Module/doUninstallModule）默认不自动授予任何普通角色，由管理员按需显式分配；
 * - 既有拥有通配规则的角色与超级管理员保持原有语义。
 */
class SplitAdminManagerCacheAndModulePermissions extends Migrator
{
    /**
     * 本迁移新建菜单节点标记（用于 down() 精准清理本次创建的菜单，不误删存量手工节点及授权）
     */
    public const MIGRATION_REMARK_TAG = '[migration:20261213003000]';

    /**
     * 本迁移管理的权限菜单路由白名单（供 down() 精准限定回滚范围）
     */
    private const MANAGED_ROUTES = [
        ['admin', 'adminmanager', 'createmanager'],
        ['admin', 'adminmanager', 'managerdetail'],
        ['admin', 'adminmanager', 'updatemanager'],
        ['admin', 'cache', 'clear'],
        ['admin', 'module', 'install'],
        ['admin', 'module', 'doinstallmodule'],
        ['admin', 'module', 'douninstallmodule'],
    ];

    /**
     * 注册独立权限节点并补齐只读详情查询授权
     *
     * @return void
     */
    public function up()
    {
        if (!$this->hasTable('menu')) {
            return;
        }

        // 1. 注册 AdminManager 查询与写操作节点（挂在与 admin/AdminManager/index 同级的父菜单下）
        $mgrIndex = Db::name('menu')
            ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'adminmanager' AND LOWER(action) = 'index' AND type = 1")
            ->order('id', 'ASC')
            ->find();
        if (!empty($mgrIndex)) {
            $mgrParentId = (int) $mgrIndex['parentid'];
            $this->ensureMenuNode($mgrParentId, 'admin', 'AdminManager', 'createManager', '提交添加管理员');
            $this->ensureMenuNode($mgrParentId, 'admin', 'AdminManager', 'managerDetail', '管理员详情查询');
            $this->ensureMenuNode($mgrParentId, 'admin', 'AdminManager', 'updateManager', '提交编辑管理员');
        }

        // 2. 注册 Cache 执行清理写操作节点（与 admin/Cache/cache 平级，避免权限树级联误授）
        $cachePage = Db::name('menu')
            ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'cache' AND LOWER(action) = 'cache' AND type = 1")
            ->order('id', 'ASC')
            ->find();
        if (!empty($cachePage)) {
            $this->ensureMenuNode((int) $cachePage['parentid'], 'admin', 'Cache', 'clear', '执行清除缓存');
        }

        // 3. 注册 Module 安装详情及安装/卸载写操作节点（与 admin/Module/index 平级挂在模块目录下，避免权限树级联误授）
        $moduleIndex = Db::name('menu')
            ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'module' AND LOWER(action) = 'index' AND type = 1")
            ->order('id', 'ASC')
            ->find();
        if (!empty($moduleIndex)) {
            $moduleParentId = (int) $moduleIndex['parentid'];
            $this->ensureMenuNode($moduleParentId, 'admin', 'Module', 'install', '模块安装详情页');
            $this->ensureMenuNode($moduleParentId, 'admin', 'Module', 'doInstallModule', '安装模块');
            $this->ensureMenuNode($moduleParentId, 'admin', 'Module', 'doUninstallModule', '卸载模块');
        }

        // 4. 为既有拥有 admin/AdminManager/managerEdit 的普通角色补齐页面必需的只读查询权限 admin/AdminManager/managerDetail
        if ($this->hasTable('access')) {
            $roleIds = Db::name('access')
                ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'adminmanager' AND LOWER(action) = 'manageredit'")
                ->where('role_id', '<>', RoleModel::SUPER_ADMIN_ROLE_ID)
                ->distinct(true)
                ->column('role_id');

            foreach ($roleIds as $roleId) {
                $roleId = (int) $roleId;
                if ($roleId <= 0) {
                    continue;
                }
                $hasDetail = Db::name('access')
                    ->where('role_id', $roleId)
                    ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'adminmanager' AND LOWER(action) = 'managerdetail'")
                    ->count();
                if ($hasDetail === 0) {
                    Db::name('access')->insert([
                        'role_id'    => $roleId,
                        'app'        => 'admin',
                        'controller' => 'AdminManager',
                        'action'     => 'managerDetail',
                        'status'     => 1,
                    ]);
                }
            }
        }

        $this->clearRbacCache();
    }

    /**
     * 仅回滚本次迁移新建的白名单权限菜单节点（type=1 且带迁移标记）；
     * 保留迁移前既有的手工菜单节点、精确授权与通配授权（含本次补齐的只读 managerDetail 授权）。
     *
     * @return void
     */
    public function down()
    {
        if ($this->hasTable('menu')) {
            foreach (self::MANAGED_ROUTES as [$app, $controller, $action]) {
                Db::name('menu')
                    ->where('remark', self::MIGRATION_REMARK_TAG)
                    ->where('type', 1)
                    ->whereRaw('LOWER(app) = ? AND LOWER(controller) = ? AND LOWER(action) = ?', [
                        $app,
                        $controller,
                        $action,
                    ])
                    ->delete();
            }
        }

        $this->clearRbacCache();
    }

    /**
     * 幂等插入权限菜单节点（type=1, status=0）
     *
     * @param int    $parentId   父级菜单 ID
     * @param string $app        应用名
     * @param string $controller 控制器名
     * @param string $action     操作名
     * @param string $name       菜单名称
     * @return void
     */
    private function ensureMenuNode(int $parentId, string $app, string $controller, string $action, string $name): void
    {
        $exists = Db::name('menu')
            ->where('type', 1)
            ->whereRaw('LOWER(app) = ? AND LOWER(controller) = ? AND LOWER(action) = ?', [
                strtolower($app),
                strtolower($controller),
                strtolower($action),
            ])
            ->count();
        if ($exists > 0) {
            return;
        }
        Db::name('menu')->insert([
            'name'       => $name,
            'parentid'   => $parentId,
            'app'        => $app,
            'controller' => $controller,
            'action'     => $action,
            'parameter'  => '',
            'type'       => 1,
            'status'     => 0,
            'remark'     => self::MIGRATION_REMARK_TAG,
            'listorder'  => 0,
            'icon'       => '',
        ]);
    }

    /**
     * 清理 RBAC 权限缓存
     *
     * @return void
     */
    private function clearRbacCache(): void
    {
        try {
            Cache::tag(RbacService::CacheTagName)->clear();
        } catch (\Throwable $e) {
            if (property_exists($this, 'output') && $this->output !== null) {
                $this->output->writeln('<comment>RBAC 缓存清理失败（请手工执行 php think clear）：' . $e->getMessage() . '</comment>');
            }
        }
    }
}
