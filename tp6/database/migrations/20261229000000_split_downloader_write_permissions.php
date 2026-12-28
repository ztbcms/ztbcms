<?php

use think\facade\Cache;
use think\facade\Db;
use think\migration\Migrator;

use app\admin\service\RbacService;

/**
 * 拆分下载中心（downloader）三个控制器的写操作 RBAC 权限节点
 *
 * 仅当站点已安装 downloader 模块（菜单表中存在对应锚点菜单）时幂等补充写操作节点；
 * 新增写操作节点默认不自动授予普通只读角色，由管理员按需显式分配；
 * 既有拥有通配规则的角色与超级管理员保持原有语义。
 */
class SplitDownloaderWritePermissions extends Migrator
{
    /**
     * 本迁移新建菜单节点标记（用于 down() 精准清理本次创建的菜单，不误删存量手工节点及授权）
     */
    public const MIGRATION_REMARK_TAG = '[migration:20261229000000]';

    /**
     * 本次迁移管理的 8 个独立写操作权限节点定义
     */
    private const SPLIT_NODES = [
        ['anchor_controller' => 'config', 'controller' => 'Config', 'action' => 'save', 'name' => '保存下载配置'],
        ['anchor_controller' => 'panel', 'controller' => 'Panel', 'action' => 'submit', 'name' => '创建下载任务'],
        ['anchor_controller' => 'panel', 'controller' => 'Panel', 'action' => 'implement', 'name' => '执行下载任务'],
        ['anchor_controller' => 'panel', 'controller' => 'Panel', 'action' => 'retry', 'name' => '重试下载任务'],
        ['anchor_controller' => 'panel', 'controller' => 'Panel', 'action' => 'delete', 'name' => '删除下载任务'],
        ['anchor_controller' => 'log', 'controller' => 'Log', 'action' => 'implement', 'name' => '执行下载任务'],
        ['anchor_controller' => 'log', 'controller' => 'Log', 'action' => 'retry', 'name' => '重试下载任务'],
        ['anchor_controller' => 'log', 'controller' => 'Log', 'action' => 'delete', 'name' => '删除下载任务'],
    ];

    /**
     * 为已安装 downloader 模块的站点幂等注册写操作权限节点
     *
     * @return void
     */
    public function up()
    {
        if (!$this->hasTable('menu')) {
            return;
        }

        $anchors = [];
        foreach (['config', 'panel', 'log'] as $anchorCtrl) {
            $anchor = Db::name('menu')
                ->where('type', 1)
                ->whereRaw("LOWER(app) = 'downloader' AND LOWER(controller) = ? AND LOWER(action) = 'index'", [$anchorCtrl])
                ->order('id', 'ASC')
                ->find();
            if (!empty($anchor)) {
                $anchors[$anchorCtrl] = (int) $anchor['id'];
            }
        }

        if (empty($anchors)) {
            return;
        }

        $inserted = false;
        foreach (self::SPLIT_NODES as $node) {
            $anchorCtrl = $node['anchor_controller'];
            if (!isset($anchors[$anchorCtrl])) {
                continue;
            }
            if ($this->ensureMenuNode($anchors[$anchorCtrl], 'downloader', $node['controller'], $node['action'], $node['name'])) {
                $inserted = true;
            }
        }

        if ($inserted) {
            $this->clearRbacCache();
        }
    }

    /**
     * 精准回滚本次迁移创建的 downloader 写操作菜单节点
     *
     * @return void
     */
    public function down()
    {
        if ($this->hasTable('menu')) {
            foreach (self::SPLIT_NODES as $node) {
                Db::name('menu')
                    ->where('remark', self::MIGRATION_REMARK_TAG)
                    ->where('type', 1)
                    ->whereRaw('LOWER(app) = ? AND LOWER(controller) = ? AND LOWER(action) = ?', [
                        'downloader',
                        strtolower($node['controller']),
                        strtolower($node['action']),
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
     *
     * @return bool 是否实际执行了插入
     */
    private function ensureMenuNode(int $parentId, string $app, string $controller, string $action, string $name): bool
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
            return false;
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
        return true;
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
