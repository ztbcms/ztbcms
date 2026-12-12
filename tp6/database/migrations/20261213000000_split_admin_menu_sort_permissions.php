<?php

use think\facade\Cache;
use think\facade\Db;
use think\migration\Migrator;

use app\admin\model\RoleModel;
use app\admin\service\RbacService;

/**
 * 拆分后台菜单管理的列表查询与排序写权限节点，并为既有页面角色补授列表查询权限
 */
class SplitAdminMenuSortPermissions extends Migrator
{
    /**
     * 新增 admin/Menu/menuList 与 admin/Menu/updateSort 权限节点，并补授既有页面角色只读查询权限
     *
     * @return void
     */
    public function up()
    {
        if (!$this->hasTable('menu') || !$this->hasTable('access')) {
            return;
        }

        $menuIndex = Db::name('menu')
            ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'menu' AND LOWER(action) = 'index'")
            ->order('id', 'ASC')
            ->find();

        if (empty($menuIndex)) {
            return;
        }

        $parentId = (int) $menuIndex['id'];
        $nodes = [
            ['action' => 'menuList', 'name' => '菜单列表查询'],
            ['action' => 'updateSort', 'name' => '菜单排序'],
        ];

        foreach ($nodes as $node) {
            $actionLower = strtolower($node['action']);
            $exists = Db::name('menu')
                ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'menu' AND LOWER(action) = ?", [$actionLower])
                ->count();
            if ($exists > 0) {
                continue;
            }
            Db::name('menu')->insert([
                'name'       => $node['name'],
                'parentid'   => $parentId,
                'app'        => 'admin',
                'controller' => 'Menu',
                'action'     => $node['action'],
                'parameter'  => '',
                'type'       => 1,
                'status'     => 0,
                'remark'     => '',
                'listorder'  => 0,
                'icon'       => '',
            ]);
        }

        // 仅给已有菜单列表/新增/编辑权限的普通角色补授只读查询权限 admin/Menu/menuList；
        // 新增写权限 admin/Menu/updateSort 不自动授予，由管理员显式分配。
        $roleRows = Db::name('access')
            ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'menu' AND LOWER(action) IN ('index', 'menuadd', 'menuedit')")
            ->field('role_id')
            ->distinct(true)
            ->select()
            ->toArray();

        foreach ($roleRows as $row) {
            $roleId = (int) ($row['role_id'] ?? 0);
            if ($roleId <= 0 || $roleId === RoleModel::SUPER_ADMIN_ROLE_ID) {
                continue;
            }
            $hasMenuList = Db::name('access')
                ->where('role_id', $roleId)
                ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'menu' AND LOWER(action) = 'menulist'")
                ->count();
            if ($hasMenuList > 0) {
                continue;
            }
            Db::name('access')->insert([
                'role_id'    => $roleId,
                'app'        => 'admin',
                'controller' => 'Menu',
                'action'     => 'menuList',
                'status'     => 1,
            ]);
        }

        $this->clearRbacCache();
    }

    /**
     * 回滚本次新增的菜单权限节点与精确授权记录
     *
     * @return void
     */
    public function down()
    {
        if ($this->hasTable('access')) {
            Db::name('access')
                ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'menu' AND LOWER(action) IN ('menulist', 'updatesort')")
                ->delete();
        }
        if ($this->hasTable('menu')) {
            Db::name('menu')
                ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'menu' AND LOWER(action) IN ('menulist', 'updatesort')")
                ->delete();
        }

        $this->clearRbacCache();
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
