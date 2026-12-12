<?php

use think\facade\Cache;
use think\facade\Db;
use think\migration\Migrator;

use app\admin\model\RoleModel;
use app\admin\service\RbacService;

/**
 * 拆分后台角色管理与后台消息发送的查询/写操作权限节点
 *
 * - 为既有拥有 admin/Role/roleEdit 精确授权的普通角色补齐只读详情查询节点 admin/Role/roleDetail；
 * - 新增写操作节点（Role/createRole、Role/updateRole、Role/saveAuthorize、AdminMessage/createMessage）
 *   默认不自动授予任何普通角色，由管理员按需显式分配；
 * - 既有拥有通配规则（如 admin/Role/%、admin/AdminMessage/%）的角色与超级管理员保持原有语义。
 */
class SplitAdminRoleAndMessagePermissions extends Migrator
{
    /**
     * 本迁移新建菜单节点标记（用于 down() 仅精准清理本次创建的菜单，不误删存量手工节点及授权）
     */
    public const MIGRATION_REMARK_TAG = '[migration:20261213002000]';

    /**
     * 本迁移管理的权限菜单路由白名单（供 down() 精准限定回滚范围）
     */
    private const MANAGED_ROUTES = [
        ['admin', 'role', 'createrole'],
        ['admin', 'role', 'roledetail'],
        ['admin', 'role', 'updaterole'],
        ['admin', 'role', 'saveauthorize'],
        ['admin', 'adminmessage', 'createmessage'],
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

        // 1. 注册 Role 查询与写操作节点（挂在与 admin/Role/index 同级的父菜单下）
        $roleIndex = Db::name('menu')
            ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'role' AND LOWER(action) = 'index' AND type = 1")
            ->order('id', 'ASC')
            ->find();
        if (!empty($roleIndex)) {
            $roleParentId = (int) $roleIndex['parentid'];
            $this->ensureMenuNode($roleParentId, 'admin', 'Role', 'createRole', '提交添加角色');
            $this->ensureMenuNode($roleParentId, 'admin', 'Role', 'roleDetail', '角色详情查询');
            $this->ensureMenuNode($roleParentId, 'admin', 'Role', 'updateRole', '提交编辑角色');
            $this->ensureMenuNode($roleParentId, 'admin', 'Role', 'saveAuthorize', '保存角色授权');
        }

        // 2. 注册 AdminMessage 发送提交写操作节点（挂在与 admin/AdminMessage/sendMessage 同级的父菜单下）
        $sendMessage = Db::name('menu')
            ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'adminmessage' AND LOWER(action) = 'sendmessage' AND type = 1")
            ->order('id', 'ASC')
            ->find();
        if (!empty($sendMessage)) {
            $msgParentId = (int) $sendMessage['parentid'];
            $this->ensureMenuNode($msgParentId, 'admin', 'AdminMessage', 'createMessage', '提交发送后台消息');
        }

        // 3. 为既有拥有 admin/Role/roleEdit 的普通角色补齐页面必需的只读查询权限 admin/Role/roleDetail
        if ($this->hasTable('access')) {
            $roleIds = Db::name('access')
                ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'role' AND LOWER(action) = 'roleedit'")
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
                    ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'role' AND LOWER(action) = 'roledetail'")
                    ->count();
                if ($hasDetail === 0) {
                    Db::name('access')->insert([
                        'role_id'    => $roleId,
                        'app'        => 'admin',
                        'controller' => 'Role',
                        'action'     => 'roleDetail',
                        'status'     => 1,
                    ]);
                }
            }
        }

        $this->clearRbacCache();
    }

    /**
     * 仅回滚本次迁移新建的白名单权限菜单节点（type=1 且带迁移标记）；
     * 保留迁移前既有的手工菜单节点、精确授权与通配授权（含本次补齐的只读 roleDetail 授权，避免误删存量配置）。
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
