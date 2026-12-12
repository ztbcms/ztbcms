<?php

use think\facade\Cache;
use think\facade\Db;
use think\migration\Migrator;

use app\admin\service\RbacService;

/**
 * 拆分后台站点配置、拓展配置与操作日志开关的写操作权限节点
 *
 * 新增写/设置节点默认不自动授予任何普通角色，由管理员按需显式分配；
 * 既有拥有通配规则（如 admin/Config/%、admin/Logs/%）的角色与超级管理员保持原有语义。
 */
class SplitAdminConfigAndLogsPermissions extends Migrator
{
    /**
     * 注册独立写操作权限节点
     *
     * @return void
     */
    public function up()
    {
        if (!$this->hasTable('menu')) {
            return;
        }

        // 1. 注册 Config 写权限节点（挂在与 admin/Config/index 同级的父菜单下）
        $configIndex = Db::name('menu')
            ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'config' AND LOWER(action) = 'index' AND type = 1")
            ->order('id', 'ASC')
            ->find();
        if (!empty($configIndex)) {
            $configParentId = (int) $configIndex['parentid'];
            $this->ensureMenuNode($configParentId, 'admin', 'Config', 'save', '保存站点设置');
            $this->ensureMenuNode($configParentId, 'admin', 'Config', 'saveExtend', '保存拓展配置');
        }

        // 2. 注册 Logs 操作开关页面与保存写权限节点（挂在与 admin/Logs/adminOperationLogList 同级的父菜单下）
        $logsList = Db::name('menu')
            ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'logs' AND LOWER(action) = 'adminoperationloglist' AND type = 1")
            ->order('id', 'ASC')
            ->find();
        if (!empty($logsList)) {
            $logsParentId = (int) $logsList['parentid'];
            $this->ensureMenuNode($logsParentId, 'admin', 'Logs', 'setOperationLog', '操作日志设置页');
            $this->ensureMenuNode($logsParentId, 'admin', 'Logs', 'updateOperationConfig', '更新操作日志配置');
        }

        $this->clearRbacCache();
    }

    /**
     * 回滚本次新增的菜单节点与精确授权记录（保留原有通配授权）
     *
     * @return void
     */
    public function down()
    {
        if ($this->hasTable('access')) {
            Db::name('access')
                ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'config' AND LOWER(action) IN ('save', 'saveextend')")
                ->delete();
            Db::name('access')
                ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'logs' AND LOWER(action) IN ('setoperationlog', 'updateoperationconfig')")
                ->delete();
        }
        if ($this->hasTable('menu')) {
            Db::name('menu')
                ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'config' AND LOWER(action) IN ('save', 'saveextend')")
                ->delete();
            Db::name('menu')
                ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'logs' AND LOWER(action) IN ('setoperationlog', 'updateoperationconfig')")
                ->delete();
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
            'remark'     => '',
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
