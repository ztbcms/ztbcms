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
 */
class SplitMigratedAdminWritePermissions extends Migrator
{
    /**
     * 本迁移新建菜单节点标记（用于 down() 仅精准清理本次创建的菜单，不误删存量手工节点及授权）
     */
    public const MIGRATION_REMARK_TAG = '[migration:20261216001000]';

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

        // 1. 计划任务写权限节点（挂在与 admin/cron.dashboard/index 同级的父菜单下）
        $cronIndex = Db::name('menu')
            ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'cron.dashboard' AND LOWER(action) = 'index' AND type = 1")
            ->order('id', 'ASC')
            ->find();
        if (!empty($cronIndex)) {
            $cronParentId = (int) $cronIndex['parentid'];
            $this->ensureMenuNode($cronParentId, 'admin', 'cron.dashboard', 'setCronEnable', '启停计划任务');
            $this->ensureMenuNode($cronParentId, 'admin', 'cron.dashboard', 'setCronSecretKey', '更新调度密钥');
            $this->ensureMenuNode($cronParentId, 'admin', 'cron.dashboard', 'submitCron', '保存计划任务');
        }

        // 2. 上传管理写权限节点（挂在与 admin/upload.upload/attachments 或 setting 同级的父菜单下）
        $uploadAnchor = Db::name('menu')
            ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'upload.upload' AND LOWER(action) IN ('attachments', 'setting') AND type = 1")
            ->order('id', 'ASC')
            ->find();
        if (!empty($uploadAnchor)) {
            $uploadParentId = (int) $uploadAnchor['parentid'];
            $this->ensureMenuNode($uploadParentId, 'admin', 'upload.upload', 'saveSetting', '保存上传配置');
            $this->ensureMenuNode($uploadParentId, 'admin', 'upload.upload', 'deleteAttachment', '删除附件');
            $this->ensureMenuNode($uploadParentId, 'admin', 'upload.upload', 'batchDeleteAttachments', '批量删除附件');
        }

        // 3. 邮件服务写权限节点（挂在与 admin/email.Email/config 或 sendLog 同级的父菜单下）
        $emailAnchor = Db::name('menu')
            ->whereRaw("LOWER(app) = 'admin' AND LOWER(controller) = 'email.email' AND LOWER(action) IN ('config', 'sendlog') AND type = 1")
            ->order('id', 'ASC')
            ->find();
        if (!empty($emailAnchor)) {
            $emailParentId = (int) $emailAnchor['parentid'];
            $this->ensureMenuNode($emailParentId, 'admin', 'email.Email', 'saveConfig', '保存邮件配置');
            $this->ensureMenuNode($emailParentId, 'admin', 'email.Email', 'doSendEmail', '执行发送邮件');
        }

        $this->clearRbacCache();
    }

    /**
     * 仅回滚本次迁移新建的菜单节点；保留迁移前既有的同路由菜单、精确授权与通配授权
     *
     * @return void
     */
    public function down()
    {
        if ($this->hasTable('menu')) {
            Db::name('menu')
                ->where('remark', self::MIGRATION_REMARK_TAG)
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
