<?php

use think\facade\Cache;
use think\facade\Db;
use think\migration\Migrator;

use app\admin\service\RbacService;

/**
 * 拆分迁入后台的上传、计划任务与邮件模块写操作权限节点
 *
 * 新增写操作节点默认不自动授予普通只读角色，由管理员按需显式分配；
 * 既有拥有通配规则的角色与超级管理员保持原有语义。
 * 锚点查询同时兼容已迁入 admin 的菜单及尚未执行 admin:migrate-common-menu 的历史 common 菜单。
 */
class SplitMigratedAdminWritePermissions extends Migrator
{
    /**
     * 本迁移新建菜单节点标记（用于 down() 仅精准清理本次创建的菜单，不误删存量手工节点及授权）
     */
    public const MIGRATION_REMARK_TAG = '[migration:20261216001000]';

    /**
     * 本次迁移管理的 8 个独立写操作权限节点定义（用于 up 幂等插入与 down 精准回滚）
     */
    private const SPLIT_NODES = [
        ['controller' => 'cron.dashboard', 'action' => 'setCronEnable', 'name' => '启停计划任务'],
        ['controller' => 'cron.dashboard', 'action' => 'setCronSecretKey', 'name' => '更新调度密钥'],
        ['controller' => 'cron.dashboard', 'action' => 'submitCron', 'name' => '保存计划任务'],
        ['controller' => 'upload.upload', 'action' => 'saveSetting', 'name' => '保存上传配置'],
        ['controller' => 'upload.upload', 'action' => 'deleteAttachment', 'name' => '删除附件'],
        ['controller' => 'upload.upload', 'action' => 'batchDeleteAttachments', 'name' => '批量删除附件'],
        ['controller' => 'email.Email', 'action' => 'saveConfig', 'name' => '保存邮件配置'],
        ['controller' => 'email.Email', 'action' => 'doSendEmail', 'name' => '执行发送邮件'],
    ];

    /**
     * 注册独立写操作权限节点（兼容 admin 与历史 common 锚点，避免升级顺序依赖）
     *
     * @return void
     */
    public function up()
    {
        if (!$this->hasTable('menu')) {
            return;
        }

        // 1. 计划任务写权限节点（优先匹配 admin 锚点，兼容尚未运行 admin:migrate-common-menu 的 common 锚点）
        $cronIndex = Db::name('menu')
            ->whereRaw("LOWER(app) IN ('admin', 'common') AND LOWER(controller) = 'cron.dashboard' AND LOWER(action) IN ('index', 'cron') AND type = 1")
            ->orderRaw("CASE WHEN LOWER(app) = 'admin' THEN 0 ELSE 1 END, id ASC")
            ->find();
        if (!empty($cronIndex)) {
            $cronParentId = (int) $cronIndex['parentid'];
            $this->ensureMenuNode($cronParentId, 'admin', 'cron.dashboard', 'setCronEnable', '启停计划任务');
            $this->ensureMenuNode($cronParentId, 'admin', 'cron.dashboard', 'setCronSecretKey', '更新调度密钥');
            $this->ensureMenuNode($cronParentId, 'admin', 'cron.dashboard', 'submitCron', '保存计划任务');
        }

        // 2. 上传管理写权限节点
        $uploadAnchor = Db::name('menu')
            ->whereRaw("LOWER(app) IN ('admin', 'common') AND LOWER(controller) = 'upload.upload' AND LOWER(action) IN ('attachments', 'setting') AND type = 1")
            ->orderRaw("CASE WHEN LOWER(app) = 'admin' THEN 0 ELSE 1 END, id ASC")
            ->find();
        if (!empty($uploadAnchor)) {
            $uploadParentId = (int) $uploadAnchor['parentid'];
            $this->ensureMenuNode($uploadParentId, 'admin', 'upload.upload', 'saveSetting', '保存上传配置');
            $this->ensureMenuNode($uploadParentId, 'admin', 'upload.upload', 'deleteAttachment', '删除附件');
            $this->ensureMenuNode($uploadParentId, 'admin', 'upload.upload', 'batchDeleteAttachments', '批量删除附件');
        }

        // 3. 邮件服务写权限节点
        $emailAnchor = Db::name('menu')
            ->whereRaw("LOWER(app) IN ('admin', 'common') AND LOWER(controller) = 'email.email' AND LOWER(action) IN ('config', 'sendlog') AND type = 1")
            ->orderRaw("CASE WHEN LOWER(app) = 'admin' THEN 0 ELSE 1 END, id ASC")
            ->find();
        if (!empty($emailAnchor)) {
            $emailParentId = (int) $emailAnchor['parentid'];
            $this->ensureMenuNode($emailParentId, 'admin', 'email.Email', 'saveConfig', '保存邮件配置');
            $this->ensureMenuNode($emailParentId, 'admin', 'email.Email', 'doSendEmail', '执行发送邮件');
        }

        $this->clearRbacCache();
    }

    /**
     * 仅回滚本次迁移新建且属于本批 8 个目标路由的 type=1 菜单节点；
     * 保留迁移前既有的手工节点、无关标记节点及所有授权记录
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
                        'admin',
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
