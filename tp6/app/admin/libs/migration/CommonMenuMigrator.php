<?php

namespace app\admin\libs\migration;

use RuntimeException;
use Throwable;
use think\facade\Cache;
use think\facade\Db;
use app\admin\service\RbacService;
use app\common\service\BaseService;

/**
 * common 内置系统管理菜单与 RBAC 角色授权幂等迁移器
 *
 * 对齐 ModuleMenuSynchronizer 的大小写不敏感匹配与指纹校验语义，
 * 支持正向迁移（common -> admin）、逆向回滚（admin -> common）及基于快照的精确回滚。
 */
class CommonMenuMigrator extends BaseService
{
    /**
     * 快照文件结构版本
     */
    public const SNAPSHOT_SCHEMA_VERSION = 1;

    /**
     * 菜单内置路由映射（权威对照表）
     *
     * - allowed_types：允许匹配的 cms_menu.type 列表（0=目录菜单，1=权限节点）
     * - canonical_reverse：是否在无快照的通用 --rollback 模式下作为标准逆向映射目标
     */
    private const MENU_ROUTE_MAPPINGS = [
        // 历史顶层“系统管理”根菜单兼容别名（仅限 type=0 目录节点）
        [
            'group'             => '系统管理（历史根菜单兼容）',
            'old_app'           => 'common',
            'old_controller'    => 'index',
            'old_action'        => 'index',
            'new_app'           => 'admin',
            'new_controller'    => 'cron.dashboard',
            'new_action'        => 'index',
            'allowed_types'     => [0],
            'canonical_reverse' => false,
        ],
        // 计划任务（含顶层系统管理/计划任务目录 type=0 及概况权限节点 type=1）
        [
            'group'             => '计划任务',
            'old_app'           => 'common',
            'old_controller'    => 'cron.dashboard',
            'old_action'        => 'index',
            'new_app'           => 'admin',
            'new_controller'    => 'cron.dashboard',
            'new_action'        => 'index',
            'allowed_types'     => [0, 1],
            'canonical_reverse' => true,
        ],
        [
            'group'             => '计划任务',
            'old_app'           => 'common',
            'old_controller'    => 'cron.dashboard',
            'old_action'        => 'cron',
            'new_app'           => 'admin',
            'new_controller'    => 'cron.dashboard',
            'new_action'        => 'cron',
            'allowed_types'     => [1],
            'canonical_reverse' => true,
        ],
        [
            'group'             => '计划任务',
            'old_app'           => 'common',
            'old_controller'    => 'cron.dashboard',
            'old_action'        => 'addOrEditCron',
            'new_app'           => 'admin',
            'new_controller'    => 'cron.dashboard',
            'new_action'        => 'addOrEditCron',
            'allowed_types'     => [1],
            'canonical_reverse' => true,
        ],
        [
            'group'             => '计划任务',
            'old_app'           => 'common',
            'old_controller'    => 'cron.dashboard',
            'old_action'        => 'runAction',
            'new_app'           => 'admin',
            'new_controller'    => 'cron.dashboard',
            'new_action'        => 'runAction',
            'allowed_types'     => [1],
            'canonical_reverse' => true,
        ],
        [
            'group'             => '计划任务',
            'old_app'           => 'common',
            'old_controller'    => 'cron.dashboard',
            'old_action'        => 'deleteCron',
            'new_app'           => 'admin',
            'new_controller'    => 'cron.dashboard',
            'new_action'        => 'deleteCron',
            'allowed_types'     => [1],
            'canonical_reverse' => true,
        ],
        [
            'group'             => '计划任务',
            'old_app'           => 'common',
            'old_controller'    => 'cron.dashboard',
            'old_action'        => 'schedulingLog',
            'new_app'           => 'admin',
            'new_controller'    => 'cron.dashboard',
            'new_action'        => 'schedulingLog',
            'allowed_types'     => [1],
            'canonical_reverse' => true,
        ],
        [
            'group'             => '计划任务',
            'old_app'           => 'common',
            'old_controller'    => 'cron.dashboard',
            'old_action'        => 'cronLog',
            'new_app'           => 'admin',
            'new_controller'    => 'cron.dashboard',
            'new_action'        => 'cronLog',
            'allowed_types'     => [1],
            'canonical_reverse' => true,
        ],
        // 队列监控
        [
            'group'             => '队列监控',
            'old_app'           => 'common',
            'old_controller'    => 'queue.dashboard',
            'old_action'        => 'index',
            'new_app'           => 'admin',
            'new_controller'    => 'queue.dashboard',
            'new_action'        => 'index',
            'allowed_types'     => [0, 1],
            'canonical_reverse' => true,
        ],
        [
            'group'             => '队列监控',
            'old_app'           => 'common',
            'old_controller'    => 'queue.dashboard',
            'old_action'        => 'monitorLog',
            'new_app'           => 'admin',
            'new_controller'    => 'queue.dashboard',
            'new_action'        => 'monitorLog',
            'allowed_types'     => [1],
            'canonical_reverse' => true,
        ],
        [
            'group'             => '队列监控',
            'old_app'           => 'common',
            'old_controller'    => 'queue.dashboard',
            'old_action'        => 'monitorDetail',
            'new_app'           => 'admin',
            'new_controller'    => 'queue.dashboard',
            'new_action'        => 'monitorDetail',
            'allowed_types'     => [1],
            'canonical_reverse' => true,
        ],
        [
            'group'             => '队列监控',
            'old_app'           => 'common',
            'old_controller'    => 'queue.dashboard',
            'old_action'        => 'failedJobs',
            'new_app'           => 'admin',
            'new_controller'    => 'queue.dashboard',
            'new_action'        => 'failedJobs',
            'allowed_types'     => [1],
            'canonical_reverse' => true,
        ],
        [
            'group'             => '队列监控',
            'old_app'           => 'common',
            'old_controller'    => 'queue.dashboard',
            'old_action'        => 'failedJobDetail',
            'new_app'           => 'admin',
            'new_controller'    => 'queue.dashboard',
            'new_action'        => 'failedJobDetail',
            'allowed_types'     => [1],
            'canonical_reverse' => true,
        ],
        [
            'group'             => '队列监控',
            'old_app'           => 'common',
            'old_controller'    => 'queue.dashboard',
            'old_action'        => 'retryFailedJob',
            'new_app'           => 'admin',
            'new_controller'    => 'queue.dashboard',
            'new_action'        => 'retryFailedJob',
            'allowed_types'     => [1],
            'canonical_reverse' => true,
        ],
        [
            'group'             => '队列监控',
            'old_app'           => 'common',
            'old_controller'    => 'queue.dashboard',
            'old_action'        => 'deleteFailedJob',
            'new_app'           => 'admin',
            'new_controller'    => 'queue.dashboard',
            'new_action'        => 'deleteFailedJob',
            'allowed_types'     => [1],
            'canonical_reverse' => true,
        ],
        // 上传管理
        [
            'group'             => '上传管理',
            'old_app'           => 'common',
            'old_controller'    => 'upload.upload',
            'old_action'        => 'setting',
            'new_app'           => 'admin',
            'new_controller'    => 'upload.upload',
            'new_action'        => 'setting',
            'allowed_types'     => [0, 1],
            'canonical_reverse' => true,
        ],
        [
            'group'             => '上传管理',
            'old_app'           => 'common',
            'old_controller'    => 'upload.upload',
            'old_action'        => 'attachments',
            'new_app'           => 'admin',
            'new_controller'    => 'upload.upload',
            'new_action'        => 'attachments',
            'allowed_types'     => [1],
            'canonical_reverse' => true,
        ],
        [
            'group'             => '上传管理',
            'old_app'           => 'common',
            'old_controller'    => 'upload.upload',
            'old_action'        => 'getUploadToken',
            'new_app'           => 'admin',
            'new_controller'    => 'upload.upload',
            'new_action'        => 'getUploadToken',
            'allowed_types'     => [1],
            'canonical_reverse' => true,
        ],
        // 邮件服务
        [
            'group'             => '邮件服务',
            'old_app'           => 'common',
            'old_controller'    => 'email.Email',
            'old_action'        => 'config',
            'new_app'           => 'admin',
            'new_controller'    => 'email.Email',
            'new_action'        => 'config',
            'allowed_types'     => [0, 1],
            'canonical_reverse' => true,
        ],
        [
            'group'             => '邮件服务',
            'old_app'           => 'common',
            'old_controller'    => 'email.Email',
            'old_action'        => 'sendLog',
            'new_app'           => 'admin',
            'new_controller'    => 'email.Email',
            'new_action'        => 'sendLog',
            'allowed_types'     => [1],
            'canonical_reverse' => true,
        ],
        [
            'group'             => '邮件服务',
            'old_app'           => 'common',
            'old_controller'    => 'email.Email',
            'old_action'        => 'sendEmail',
            'new_app'           => 'admin',
            'new_controller'    => 'email.Email',
            'new_action'        => 'sendEmail',
            'allowed_types'     => [1],
            'canonical_reverse' => true,
        ],
        // Redis 管理
        [
            'group'             => 'Redis管理',
            'old_app'           => 'common',
            'old_controller'    => 'redis.Admin',
            'old_action'        => 'dashboard',
            'new_app'           => 'admin',
            'new_controller'    => 'redis.Admin',
            'new_action'        => 'dashboard',
            'allowed_types'     => [1],
            'canonical_reverse' => true,
        ],
    ];

    /**
     * 非菜单内置 Web URL 参考替换映射（用于自定义项提示与文档对齐，不自动修改数据库）
     */
    private const NON_MENU_URL_HINTS = [
        'common/upload.panel/index'                 => 'admin/upload.panel/index（上传面板，默认免 RBAC 菜单节点）',
        'common/upload.panel/getfilesbygroupidlist' => 'admin/upload.panel/getFilesByGroupIdList',
        'common/upload.panel/getgallerygroup'       => 'admin/upload.panel/getGalleryGroup',
        'common/upload.panel/addgallerygroup'       => 'admin/upload.panel/addGalleryGroup',
        'common/upload.panel/editgallerygroup'      => 'admin/upload.panel/editGalleryGroup',
        'common/upload.panel/delgallerygroup'       => 'admin/upload.panel/delGalleryGroup',
        'common/upload.panel/movegallerygroup'      => 'admin/upload.panel/moveGalleryGroup',
        'common/upload.panel/deletefiles'           => 'admin/upload.panel/deleteFiles',
        'common/cron.index/index'                   => 'GET /api/cron/run?cron_secret_key=...（或改用 CLI php think cron:run）',
        'common/upload.api/getuploadconfig'         => 'GET /api/upload/config（#131 已迁至 api 应用）',
        'common/upload.api/upload'                  => 'POST /api/upload/file（#131 已迁至 api 应用）',
        'common/upload.api/uploadlocaldirect'       => 'POST /api/upload/local-direct（#131 已迁至 api 应用）',
        'common/upload.api/getdirectuploadcredential' => 'GET /api/upload/credential（#131 已迁至 api 应用）',
        'common/upload.api/savedirectuploadrecord'  => 'POST /api/upload/record（#131 已迁至 api 应用）',
        'common/upload.upload/demo'                 => 'demo/admin.upload/demo（#130 已迁至 demo 模块）',
        'common/upload.upload/directuploaddemo'     => 'demo/admin.upload/directUploadDemo（#130 已迁至 demo 模块）',
    ];

    /**
     * 获取内置菜单路由映射表
     *
     * @return array
     */
    public static function getRouteMappings(): array
    {
        return self::MENU_ROUTE_MAPPINGS;
    }

    /**
     * 获取非菜单 Web URL 参考替换提示表
     *
     * @return array
     */
    public static function getNonMenuUrlHints(): array
    {
        return self::NON_MENU_URL_HINTS;
    }

    /**
     * 预览迁移或回滚计划（不写入数据库）
     *
     * @param bool        $reverse      true=逆向回滚（admin -> common），false=正向迁移（common -> admin）
     * @param string|null $snapshotFile 回滚快照文件路径（仅 $reverse=true 时生效）
     * @return array
     */
    public function analyze(bool $reverse = false, ?string $snapshotFile = null): array
    {
        try {
            if ($snapshotFile !== null && trim($snapshotFile) === '') {
                throw new RuntimeException('回滚快照路径不能为空');
            }
            if ($reverse && $snapshotFile !== null) {
                $snapshot = $this->loadSnapshotFile(trim($snapshotFile));
                $plan = $this->analyzeSnapshotRollbackPlan($snapshot, false);
            } else {
                $plan = $this->analyzeRulePlan($reverse, false);
            }

            if (!empty($plan['conflicts'])) {
                return self::createReturn(false, $plan, $plan['conflicts'][0]['message']);
            }
            return self::createReturn(true, $plan, '迁移分析完成');
        } catch (Throwable $e) {
            return self::createReturn(false, null, $e->getMessage());
        }
    }

    /**
     * 执行迁移或回滚（事务保护 + 幂等 + 清理 RBAC 缓存）
     *
     * @param bool        $reverse             true=逆向回滚，false=正向迁移
     * @param string|null $snapshotFile        正向迁移时保存回滚快照的路径；回滚时读取快照的路径
     * @param string|null $expectedFingerprint 可选预览阶段计划指纹，传入时校验数据未发生变化
     * @param bool        $overwriteSnapshot   正向迁移时是否允许覆盖已存在的快照文件（默认拒绝覆盖）
     * @return array
     */
    public function execute(
        bool $reverse = false,
        ?string $snapshotFile = null,
        ?string $expectedFingerprint = null,
        bool $overwriteSnapshot = false
    ): array {
        if ($snapshotFile !== null && trim($snapshotFile) === '') {
            return self::createReturn(false, ['data_committed' => false], '回滚快照路径不能为空');
        }
        $snapshotPath = $snapshotFile !== null ? trim($snapshotFile) : null;
        $loadedSnapshot = null;

        try {
            if ($reverse && $snapshotPath !== null) {
                $loadedSnapshot = $this->loadSnapshotFile($snapshotPath);
            } elseif (!$reverse && $snapshotPath !== null) {
                $this->assertSnapshotPathWritable($snapshotPath, $overwriteSnapshot);
            }
        } catch (Throwable $e) {
            return self::createReturn(false, ['data_committed' => false], $e->getMessage());
        }

        $tempSnapshotPath = null;
        $committed = false;

        Db::startTrans();
        try {
            if ($reverse && $loadedSnapshot !== null) {
                $plan = $this->analyzeSnapshotRollbackPlan($loadedSnapshot, true);
            } else {
                $plan = $this->analyzeRulePlan($reverse, true);
            }

            if (!empty($plan['conflicts'])) {
                Db::rollback();
                return self::createReturn(false, $plan, $plan['conflicts'][0]['message']);
            }

            if ($expectedFingerprint !== null && $expectedFingerprint !== '' && !hash_equals($expectedFingerprint, $plan['fingerprint'])) {
                Db::rollback();
                $plan['reason'] = 'fingerprint_changed';
                return self::createReturn(false, $plan, '菜单、角色授权或快照数据已变化，请重新预览后执行');
            }

            if ($plan['summary']['executable'] === 0) {
                Db::commit();
                return self::createReturn(true, [
                    'direction'          => $plan['direction'],
                    'mode'               => $plan['mode'],
                    'summary'            => $plan['summary'],
                    'fingerprint'        => $plan['fingerprint'],
                    'snapshot_file'      => null,
                    'temp_snapshot_file' => null,
                    'data_committed'     => false,
                    'cache_cleared'      => true,
                ], '无需变更，所有内置菜单与角色授权均已处于目标状态');
            }

            // 正向迁移且要求生成快照时，在提交前将快照写入同目录临时文件
            if (!$reverse && $snapshotPath !== null) {
                $snapshotPayload = $this->buildSnapshotPayload($plan);
                $tempSnapshotPath = $this->writeTempSnapshotFile($snapshotPath, $snapshotPayload);
            }

            $this->applyPlan($plan);
            Db::commit();
            $committed = true;
        } catch (Throwable $e) {
            if (!$committed) {
                try {
                    Db::rollback();
                } catch (Throwable $rollbackError) {
                    // 忽略二次 rollback 异常
                }
            }
            if ($tempSnapshotPath !== null && is_file($tempSnapshotPath)) {
                @unlink($tempSnapshotPath);
            }
            return self::createReturn(false, [
                'data_committed' => $committed,
            ], '迁移执行失败：' . $e->getMessage());
        }

        // 数据提交后独立执行快照发布与 RBAC 缓存清理，互不短路
        $snapshotWritten = false;
        $snapshotError = null;
        $preservedTempSnapshot = null;
        if ($tempSnapshotPath !== null && $snapshotPath !== null) {
            try {
                $publishRes = $this->publishSnapshotFile($tempSnapshotPath, $snapshotPath, $overwriteSnapshot);
                if ($publishRes['ok']) {
                    $snapshotWritten = true;
                } else {
                    $snapshotError = $publishRes['error'];
                    $preservedTempSnapshot = is_file($tempSnapshotPath) ? $tempSnapshotPath : null;
                }
            } catch (Throwable $e) {
                $snapshotError = $e->getMessage();
                $preservedTempSnapshot = is_file($tempSnapshotPath) ? $tempSnapshotPath : null;
            }
        }

        $cacheCleared = false;
        $cacheError = null;
        try {
            if (Cache::tag(RbacService::CacheTagName)->clear()) {
                $cacheCleared = true;
            } else {
                $cacheError = 'Cache::tag(Rbac)->clear() 返回 false';
            }
        } catch (Throwable $e) {
            $cacheError = $e->getMessage();
        }

        $result = [
            'direction'          => $plan['direction'],
            'mode'               => $plan['mode'],
            'summary'            => $plan['summary'],
            'fingerprint'        => $plan['fingerprint'],
            'snapshot_file'      => $snapshotWritten ? $snapshotPath : null,
            'temp_snapshot_file' => $preservedTempSnapshot,
            'snapshot_error'     => $snapshotError,
            'data_committed'     => true,
            'cache_cleared'      => $cacheCleared,
            'cache_error'        => $cacheError,
        ];

        $postErrors = [];
        if ($snapshotError !== null) {
            $tempHint = $preservedTempSnapshot !== null ? "（临时快照已保留在 {$preservedTempSnapshot}）" : '';
            $postErrors[] = "回滚快照落盘失败：{$snapshotError}{$tempHint}";
        }
        if (!$cacheCleared) {
            $postErrors[] = 'RBAC 缓存清理失败，请人工执行 php think clear';
        }
        if (!empty($postErrors)) {
            return self::createReturn(false, $result, '迁移数据已写入，但' . implode('；', $postErrors));
        }

        return self::createReturn(true, $result, $reverse ? '菜单与角色授权回滚完成' : '菜单与角色授权迁移完成');
    }

    /**
     * 基于映射规则构建正向迁移或逆向回滚计划
     *
     * @param bool $reverse 是否逆向回滚
     * @param bool $lock    是否锁定查询行
     * @return array
     */
    private function analyzeRulePlan(bool $reverse, bool $lock): array
    {
        $sourceApp = $reverse ? 'admin' : 'common';
        $menus = $this->loadAllMenus($lock);
        $accesses = $this->loadAllAccesses($lock);

        $menuById = [];
        foreach ($menus as $menu) {
            $menuById[$menu['id']] = $menu;
        }

        // 建立映射索引：按 (type, source_route_key) 索引源路由，并记录所有目标路由键
        $sourceRuleMap = [];
        $targetRouteSet = [];
        $type1SourceRuleMap = [];
        $type1TargetRouteSet = [];
        // type=0 反向查找：按目标键列出对应的全部合法源路由（含历史 common/index/index 别名）
        $type0TargetToSources = [];

        foreach (self::MENU_ROUTE_MAPPINGS as $rule) {
            if ($reverse && !$rule['canonical_reverse']) {
                continue;
            }
            $srcApp = $reverse ? $rule['new_app'] : $rule['old_app'];
            $srcCtrl = $reverse ? $rule['new_controller'] : $rule['old_controller'];
            $srcAct = $reverse ? $rule['new_action'] : $rule['old_action'];
            $dstApp = $reverse ? $rule['old_app'] : $rule['new_app'];
            $dstCtrl = $reverse ? $rule['old_controller'] : $rule['new_controller'];
            $dstAct = $reverse ? $rule['old_action'] : $rule['new_action'];

            $srcKey = $this->routeKey($srcApp, $srcCtrl, $srcAct);
            $dstKey = $this->routeKey($dstApp, $dstCtrl, $dstAct);

            foreach ($rule['allowed_types'] as $type) {
                $sourceRuleMap[$type][$srcKey] = [
                    'group'          => $rule['group'],
                    'src_app'        => $srcApp,
                    'src_controller' => $srcCtrl,
                    'src_action'     => $srcAct,
                    'dst_app'        => $dstApp,
                    'dst_controller' => $dstCtrl,
                    'dst_action'     => $dstAct,
                ];
                $targetRouteSet[$type][$dstKey] = true;
            }

            if (in_array(1, $rule['allowed_types'], true)) {
                $type1SourceRuleMap[$srcKey] = [
                    'group'          => $rule['group'],
                    'src_app'        => $srcApp,
                    'src_controller' => $srcCtrl,
                    'src_action'     => $srcAct,
                    'dst_app'        => $dstApp,
                    'dst_controller' => $dstCtrl,
                    'dst_action'     => $dstAct,
                ];
                $type1TargetRouteSet[$dstKey] = true;
            }

            if (in_array(0, $rule['allowed_types'], true)) {
                $type0TargetToSources[$dstKey][] = [
                    'src_app'        => $srcApp,
                    'src_controller' => $srcCtrl,
                    'src_action'     => $srcAct,
                    'dst_app'        => $dstApp,
                    'dst_controller' => $dstCtrl,
                    'dst_action'     => $dstAct,
                ];
            }
        }

        // 第一阶段：筛选候选待更新菜单、已迁移菜单与自定义菜单
        $candidateUpdates = [];
        $candidateIds = [];
        $menuUnchanged = [];
        $customMenus = [];
        $conflicts = [];

        foreach ($menus as $menu) {
            $type = $menu['type'];
            $rKey = $this->routeKey($menu['app'], $menu['controller'], $menu['action']);
            if (isset($sourceRuleMap[$type][$rKey])) {
                $rule = $sourceRuleMap[$type][$rKey];
                $candidateUpdates[$menu['id']] = [
                    'menu' => $menu,
                    'rule' => $rule,
                    'path' => $this->buildMenuPath($menu['id'], $menuById),
                ];
                $candidateIds[$menu['id']] = true;
                continue;
            }
            if (isset($targetRouteSet[$type][$rKey])) {
                $menuUnchanged[] = [
                    'menu_id' => $menu['id'],
                    'type'    => $type,
                    'path'    => $this->buildMenuPath($menu['id'], $menuById),
                    'route'   => $this->routeText($menu['app'], $menu['controller'], $menu['action']),
                    'menu'    => $menu,
                ];
                continue;
            }
            if (!$reverse && strtolower($menu['app']) === 'common') {
                $hint = self::NON_MENU_URL_HINTS[$rKey] ?? '未在内置菜单映射表中，请站点管理员确认是否需要手工迁移';
                $customMenus[] = [
                    'menu_id' => $menu['id'],
                    'type'    => $type,
                    'path'    => $this->buildMenuPath($menu['id'], $menuById),
                    'route'   => $this->routeText($menu['app'], $menu['controller'], $menu['action']),
                    'hint'    => $hint,
                ];
            }
        }

        // 第二阶段：检测目标冲突（与已有非候选菜单冲突，或候选之间映射到同一目标键）
        $existingSiblingBuckets = [];
        $existingType1Buckets = [];
        foreach ($menus as $menu) {
            if (isset($candidateIds[$menu['id']])) {
                continue;
            }
            $sKey = $this->menuSiblingIdentityKey(
                $menu['parentid'],
                $menu['app'],
                $menu['controller'],
                $menu['action'],
                $menu['parameter'],
                $menu['type']
            );
            $existingSiblingBuckets[$sKey][] = $menu['id'];
            if ($menu['type'] === 1) {
                $t1Key = $this->routeKey($menu['app'], $menu['controller'], $menu['action']);
                $existingType1Buckets[$t1Key][] = $menu['id'];
            }
        }

        $plannedSiblingTargets = [];
        $plannedType1Targets = [];
        foreach ($candidateUpdates as $menuId => $candidate) {
            $menu = $candidate['menu'];
            $rule = $candidate['rule'];
            $targetSiblingKey = $this->menuSiblingIdentityKey(
                $menu['parentid'],
                $rule['dst_app'],
                $rule['dst_controller'],
                $rule['dst_action'],
                $menu['parameter'],
                $menu['type']
            );
            $plannedSiblingTargets[$targetSiblingKey][] = $menuId;
            if ($menu['type'] === 1) {
                $targetT1Key = $this->routeKey($rule['dst_app'], $rule['dst_controller'], $rule['dst_action']);
                $plannedType1Targets[$targetT1Key][] = $menuId;
            }
        }

        $menuUpdates = [];
        $conflictedType1SrcKeys = [];
        foreach ($candidateUpdates as $menuId => $candidate) {
            $menu = $candidate['menu'];
            $rule = $candidate['rule'];
            $oldRoute = $this->routeText($menu['app'], $menu['controller'], $menu['action']);
            $newRoute = $this->routeText($rule['dst_app'], $rule['dst_controller'], $rule['dst_action']);
            $targetSiblingKey = $this->menuSiblingIdentityKey(
                $menu['parentid'],
                $rule['dst_app'],
                $rule['dst_controller'],
                $rule['dst_action'],
                $menu['parameter'],
                $menu['type']
            );
            $targetT1Key = $this->routeKey($rule['dst_app'], $rule['dst_controller'], $rule['dst_action']);

            $conflictReasons = [];
            if (!empty($existingSiblingBuckets[$targetSiblingKey])) {
                $conflictReasons[] = '同父级下已存在目标菜单 ID：' . implode(',', $existingSiblingBuckets[$targetSiblingKey]);
            }
            if (count($plannedSiblingTargets[$targetSiblingKey] ?? []) > 1) {
                $conflictReasons[] = '存在多条同级源菜单映射到同一目标（菜单 ID：' . implode(',', $plannedSiblingTargets[$targetSiblingKey]) . '）';
            }
            if ($menu['type'] === 1) {
                if (!empty($existingType1Buckets[$targetT1Key])) {
                    $conflictReasons[] = '已存在相同目标权限节点（菜单 ID：' . implode(',', $existingType1Buckets[$targetT1Key]) . '）';
                }
                if (count($plannedType1Targets[$targetT1Key] ?? []) > 1) {
                    $conflictReasons[] = '存在多条源权限节点映射到同一目标（菜单 ID：' . implode(',', $plannedType1Targets[$targetT1Key]) . '）';
                }
            }

            if (!empty($conflictReasons)) {
                if ($menu['type'] === 1) {
                    $conflictedType1SrcKeys[$this->routeKey($menu['app'], $menu['controller'], $menu['action'])] = true;
                }
                $conflicts[] = [
                    'scope'     => 'menu',
                    'menu_id'   => $menuId,
                    'type'      => $menu['type'],
                    'path'      => $candidate['path'],
                    'old_route' => $oldRoute,
                    'new_route' => $newRoute,
                    'message'   => "菜单 #{$menuId}（{$candidate['path']}）{$oldRoute} -> {$newRoute} 存在冲突：" . implode('；', array_unique($conflictReasons)),
                ];
                continue;
            }

            $menuUpdates[] = [
                'menu_id'        => $menuId,
                'parentid'       => $menu['parentid'],
                'name'           => $menu['name'],
                'parameter'      => $menu['parameter'],
                'type'           => $menu['type'],
                'path'           => $candidate['path'],
                'group'          => $rule['group'],
                'old_app'        => $menu['app'],
                'old_controller' => $menu['controller'],
                'old_action'     => $menu['action'],
                'new_app'        => $rule['dst_app'],
                'new_controller' => $rule['dst_controller'],
                'new_action'     => $rule['dst_action'],
                'old_route'      => $oldRoute,
                'new_route'      => $newRoute,
            ];
        }

        // 第三阶段：对所有待更新与已就位 type=0 目录统一按目标路由反查全部合法历史源路由，构建 cms_access 映射
        $type0AccessSourceMap = [];
        $type0AccessTargetMap = [];
        $registerType0AccessRules = function (
            int $menuId,
            string $dstApp,
            string $dstCtrl,
            string $dstAct,
            ?array $currentSource = null
        ) use (&$type0AccessSourceMap, &$type0AccessTargetMap, $type0TargetToSources): void {
            $dstRouteKey = $this->routeKey($dstApp, $dstCtrl, $dstAct);
            $dstAccessKey = $this->routeKey($dstApp, $dstCtrl . $menuId, $dstAct . $menuId);
            $targetMeta = [
                'menu_id'        => $menuId,
                'dst_app'        => $dstApp,
                'dst_controller' => $dstCtrl . $menuId,
                'dst_action'     => $dstAct . $menuId,
            ];
            $type0AccessTargetMap[$dstAccessKey] = $targetMeta;

            if ($currentSource !== null) {
                $curSrcKey = $this->routeKey(
                    $currentSource['app'],
                    $currentSource['controller'] . $menuId,
                    $currentSource['action'] . $menuId
                );
                $type0AccessSourceMap[$curSrcKey] = $targetMeta;
            }

            foreach ($type0TargetToSources[$dstRouteKey] ?? [] as $pair) {
                $srcAccessKey = $this->routeKey(
                    $pair['src_app'],
                    $pair['src_controller'] . $menuId,
                    $pair['src_action'] . $menuId
                );
                if (!isset($type0AccessSourceMap[$srcAccessKey])) {
                    $type0AccessSourceMap[$srcAccessKey] = $targetMeta;
                }
            }
        };

        foreach ($menuUpdates as $update) {
            if ($update['type'] !== 0) {
                continue;
            }
            $registerType0AccessRules(
                $update['menu_id'],
                $update['new_app'],
                $update['new_controller'],
                $update['new_action'],
                [
                    'app'        => $update['old_app'],
                    'controller' => $update['old_controller'],
                    'action'     => $update['old_action'],
                ]
            );
        }
        foreach ($menuUnchanged as $unchanged) {
            if ($unchanged['type'] !== 0) {
                continue;
            }
            $menu = $unchanged['menu'];
            $registerType0AccessRules($menu['id'], $menu['app'], $menu['controller'], $menu['action'], null);
        }

        // 第四阶段：扫描 cms_access，按 (role_id, 归一化目标路由) 分组聚合全部源行与已有目标行
        $wildcardAccesses = [];
        $customAccesses = [];
        $accessGroups = [];
        $accessUnchanged = [];

        foreach ($accesses as $acc) {
            $appLower = strtolower($acc['app']);
            $ctrlLower = strtolower($acc['controller']);
            $actLower = strtolower($acc['action']);
            $accRouteKey = $this->routeKey($acc['app'], $acc['controller'], $acc['action']);

            // 1. 通配授权检出（全局 % 或源应用下的 % 通配）
            $isGlobalWildcard = $acc['app'] === '%';
            $isAppWildcard = $appLower === $sourceApp
                && (strpos($ctrlLower, '%') !== false || strpos($actLower, '%') !== false);
            if ($isGlobalWildcard || $isAppWildcard) {
                $wildcardAccesses[] = [
                    'access_id' => $acc['id'],
                    'role_id'   => $acc['role_id'],
                    'route'     => $this->routeText($acc['app'], $acc['controller'], $acc['action']),
                    'status'    => $acc['status'],
                    'hint'      => $isGlobalWildcard
                        ? '全局通配授权（%），迁移后仍对全部模块生效，请确认是否符合最小权限原则'
                        : "包含通配符的 {$sourceApp} 授权，脚本不会自动扩大或改写通配规则，请按需为角色重新授予目标菜单",
                ];
                continue;
            }

            // 2. 命中 type=0 目录菜单源授权映射
            if (isset($type0AccessSourceMap[$accRouteKey])) {
                $target = $type0AccessSourceMap[$accRouteKey];
                $dstKey = $this->routeKey($target['dst_app'], $target['dst_controller'], $target['dst_action']);
                $groupKey = $acc['role_id'] . '|' . $dstKey;
                $accessGroups[$groupKey]['has_source'] = true;
                $accessGroups[$groupKey]['match_kind'] = 'menu_type_0';
                $accessGroups[$groupKey]['dst_app'] = $target['dst_app'];
                $accessGroups[$groupKey]['dst_controller'] = $target['dst_controller'];
                $accessGroups[$groupKey]['dst_action'] = $target['dst_action'];
                $accessGroups[$groupKey]['rows'][] = ['access' => $acc, 'is_source' => true];
                continue;
            }

            // 3. 命中 type=1 权限节点源授权映射
            if (isset($type1SourceRuleMap[$accRouteKey])) {
                if (isset($conflictedType1SrcKeys[$accRouteKey])) {
                    continue;
                }
                $rule = $type1SourceRuleMap[$accRouteKey];
                $dstKey = $this->routeKey($rule['dst_app'], $rule['dst_controller'], $rule['dst_action']);
                $groupKey = $acc['role_id'] . '|' . $dstKey;
                $accessGroups[$groupKey]['has_source'] = true;
                $accessGroups[$groupKey]['match_kind'] = 'permission_type_1';
                $accessGroups[$groupKey]['dst_app'] = $rule['dst_app'];
                $accessGroups[$groupKey]['dst_controller'] = $rule['dst_controller'];
                $accessGroups[$groupKey]['dst_action'] = $rule['dst_action'];
                $accessGroups[$groupKey]['rows'][] = ['access' => $acc, 'is_source' => true];
                continue;
            }

            // 4. 已处于目标路由状态（先归组，若同组存在源行则统一参与去重与状态合并）
            if (isset($type0AccessTargetMap[$accRouteKey])) {
                $target = $type0AccessTargetMap[$accRouteKey];
                $groupKey = $acc['role_id'] . '|' . $accRouteKey;
                $accessGroups[$groupKey]['has_source'] = $accessGroups[$groupKey]['has_source'] ?? false;
                $accessGroups[$groupKey]['match_kind'] = 'menu_type_0';
                $accessGroups[$groupKey]['dst_app'] = $target['dst_app'];
                $accessGroups[$groupKey]['dst_controller'] = $target['dst_controller'];
                $accessGroups[$groupKey]['dst_action'] = $target['dst_action'];
                $accessGroups[$groupKey]['rows'][] = ['access' => $acc, 'is_source' => false];
                continue;
            }
            if (isset($type1TargetRouteSet[$accRouteKey])) {
                $groupKey = $acc['role_id'] . '|' . $accRouteKey;
                $accessGroups[$groupKey]['has_source'] = $accessGroups[$groupKey]['has_source'] ?? false;
                $accessGroups[$groupKey]['match_kind'] = $accessGroups[$groupKey]['match_kind'] ?? 'permission_type_1';
                $accessGroups[$groupKey]['dst_app'] = $accessGroups[$groupKey]['dst_app'] ?? $acc['app'];
                $accessGroups[$groupKey]['dst_controller'] = $accessGroups[$groupKey]['dst_controller'] ?? $acc['controller'];
                $accessGroups[$groupKey]['dst_action'] = $accessGroups[$groupKey]['dst_action'] ?? $acc['action'];
                $accessGroups[$groupKey]['rows'][] = ['access' => $acc, 'is_source' => false];
                continue;
            }

            // 5. 正向迁移时，未命中的 common/* 授权记为自定义项
            if (!$reverse && $appLower === 'common') {
                $hint = self::NON_MENU_URL_HINTS[$accRouteKey] ?? '未在内置权限映射表中，请站点管理员核查是否为自定义控制器或残留目录授权';
                $customAccesses[] = [
                    'access_id' => $acc['id'],
                    'role_id'   => $acc['role_id'],
                    'route'     => $this->routeText($acc['app'], $acc['controller'], $acc['action']),
                    'status'    => $acc['status'],
                    'hint'      => $hint,
                ];
            }
        }

        // 第五阶段：按分组确定唯一保留行、合并有效状态并删除组内全部其余重复行
        $accessOperations = [];
        foreach ($accessGroups as $group) {
            $rows = $group['rows'];
            if (empty($group['has_source']) && count($rows) === 1) {
                $acc = $rows[0]['access'];
                $accessUnchanged[] = [
                    'access_id' => $acc['id'],
                    'role_id'   => $acc['role_id'],
                    'route'     => $this->routeText($acc['app'], $acc['controller'], $acc['action']),
                    'status'    => $acc['status'],
                ];
                continue;
            }

            $mergedStatus = 0;
            foreach ($rows as $rowItem) {
                if ((int) $rowItem['access']['status'] === 1) {
                    $mergedStatus = 1;
                    break;
                }
            }

            // 选出唯一保留主行：优先已有目标行且 status=1，其次已有目标行，其次源行且 status=1，最后最小 ID
            $keeperIndex = $this->selectKeeperAccessIndex($rows);
            $keeperItem = $rows[$keeperIndex];
            $keeper = $keeperItem['access'];

            $targetApp = $keeperItem['is_source'] ? $group['dst_app'] : $keeper['app'];
            $targetCtrl = $keeperItem['is_source'] ? $group['dst_controller'] : $keeper['controller'];
            $targetAct = $keeperItem['is_source'] ? $group['dst_action'] : $keeper['action'];
            $keeperNeedsUpdate = $keeperItem['is_source'] || ((int) $keeper['status'] !== $mergedStatus);
            $keptPostIdentity = [
                'access_id'  => (int) $keeper['id'],
                'role_id'    => (int) $keeper['role_id'],
                'app'        => $targetApp,
                'controller' => $targetCtrl,
                'action'     => $targetAct,
                'status'     => $mergedStatus,
            ];

            if ($keeperNeedsUpdate) {
                $accessOperations[] = [
                    'op'             => 'update',
                    'access_id'      => $keeper['id'],
                    'role_id'        => $keeper['role_id'],
                    'match_kind'     => $group['match_kind'],
                    'old_app'        => $keeper['app'],
                    'old_controller' => $keeper['controller'],
                    'old_action'     => $keeper['action'],
                    'old_status'     => (int) $keeper['status'],
                    'new_app'        => $targetApp,
                    'new_controller' => $targetCtrl,
                    'new_action'     => $targetAct,
                    'new_status'     => $mergedStatus,
                    'old_route'      => $this->routeText($keeper['app'], $keeper['controller'], $keeper['action']),
                    'new_route'      => $this->routeText($targetApp, $targetCtrl, $targetAct),
                ];
            } else {
                $accessUnchanged[] = [
                    'access_id' => $keeper['id'],
                    'role_id'   => $keeper['role_id'],
                    'route'     => $this->routeText($keeper['app'], $keeper['controller'], $keeper['action']),
                    'status'    => (int) $keeper['status'],
                ];
            }

            foreach ($rows as $idx => $rowItem) {
                if ($idx === $keeperIndex) {
                    continue;
                }
                $acc = $rowItem['access'];
                $accessOperations[] = [
                    'op'             => 'delete_duplicate',
                    'access_id'      => $acc['id'],
                    'role_id'        => $acc['role_id'],
                    'match_kind'     => $group['match_kind'],
                    'old_app'        => $acc['app'],
                    'old_controller' => $acc['controller'],
                    'old_action'     => $acc['action'],
                    'old_status'     => (int) $acc['status'],
                    'new_app'        => $targetApp,
                    'new_controller' => $targetCtrl,
                    'new_action'     => $targetAct,
                    'new_status'     => $mergedStatus,
                    'old_route'      => $this->routeText($acc['app'], $acc['controller'], $acc['action']),
                    'new_route'      => $this->routeText($targetApp, $targetCtrl, $targetAct),
                    'kept_access_id' => $keeper['id'],
                    'kept_access'    => $keptPostIdentity,
                ];
            }
        }

        // 清理 menuUnchanged 中内部字段，保持输出简洁
        $cleanMenuUnchanged = array_map(function (array $item) {
            unset($item['menu']);
            return $item;
        }, $menuUnchanged);

        $accessUpdateCount = 0;
        $accessDedupCount = 0;
        foreach ($accessOperations as $op) {
            if ($op['op'] === 'delete_duplicate') {
                $accessDedupCount++;
            } else {
                $accessUpdateCount++;
            }
        }

        $summary = [
            'menu_update'      => count($menuUpdates),
            'menu_unchanged'   => count($cleanMenuUnchanged),
            'menu_custom'      => count($customMenus),
            'access_update'    => $accessUpdateCount,
            'access_dedup'     => $accessDedupCount,
            'access_restore'   => 0,
            'access_unchanged' => count($accessUnchanged),
            'access_custom'    => count($customAccesses),
            'access_wildcard'  => count($wildcardAccesses),
            'conflict'         => count($conflicts),
            'executable'       => count($menuUpdates) + count($accessOperations),
        ];

        $fingerprint = $this->buildPlanFingerprint($menus, $accesses, $reverse ? 'rollback' : 'forward', 'rule');

        return [
            'direction'         => $reverse ? 'rollback' : 'forward',
            'mode'              => 'rule',
            'menu_updates'      => $menuUpdates,
            'menu_unchanged'    => $cleanMenuUnchanged,
            'custom_menus'      => $customMenus,
            'access_operations' => $accessOperations,
            'access_unchanged'  => $accessUnchanged,
            'custom_accesses'   => $customAccesses,
            'wildcard_accesses' => $wildcardAccesses,
            'conflicts'         => $conflicts,
            'warnings'          => [],
            'summary'           => $summary,
            'fingerprint'       => $fingerprint,
        ];
    }

    /**
     * 在同组授权记录中选择唯一保留主行索引
     *
     * 优先级：已有目标行(status=1) > 已有目标行(status=0) > 源行(status=1) > 源行(status=0)，同级按最小 ID。
     *
     * @param array $rows 分组行列表
     * @return int
     */
    private function selectKeeperAccessIndex(array $rows): int
    {
        $bestIndex = 0;
        $bestRank = null;
        foreach ($rows as $idx => $item) {
            $acc = $item['access'];
            $tier = ($item['is_source'] ? 2 : 0) + ((int) $acc['status'] === 1 ? 0 : 1);
            $rank = [$tier, (int) $acc['id']];
            if ($bestRank === null || $rank < $bestRank) {
                $bestRank = $rank;
                $bestIndex = $idx;
            }
        }
        return $bestIndex;
    }

    /**
     * 基于正向迁移快照构建精确回滚计划
     *
     * @param array $snapshot 快照数据
     * @param bool  $lock     是否锁定查询行
     * @return array
     */
    private function analyzeSnapshotRollbackPlan(array $snapshot, bool $lock): array
    {
        $menus = $this->loadAllMenus($lock);
        $accesses = $this->loadAllAccesses($lock);

        $menuById = [];
        foreach ($menus as $menu) {
            $menuById[$menu['id']] = $menu;
        }
        $accessById = [];
        foreach ($accesses as $acc) {
            $accessById[$acc['id']] = $acc;
        }

        $menuUpdates = [];
        $menuUnchanged = [];
        $conflicts = [];
        $warnings = [];

        // 1. 校验并规划菜单精确回滚
        $candidateMenuEntries = [];
        $candidateMenuIds = [];
        foreach ($snapshot['menus'] as $entry) {
            $menuId = (int) $entry['menu_id'];
            if (!isset($menuById[$menuId])) {
                $warnings[] = "快照中的菜单 #{$menuId}（{$entry['old_route']}）在当前数据库中已不存在，已跳过";
                continue;
            }
            $current = $menuById[$menuId];

            if (
                $current['app'] === $entry['old_app']
                && $current['controller'] === $entry['old_controller']
                && $current['action'] === $entry['old_action']
            ) {
                $menuUnchanged[] = [
                    'menu_id' => $menuId,
                    'type'    => $current['type'],
                    'path'    => $this->buildMenuPath($menuId, $menuById),
                    'route'   => $this->routeText($current['app'], $current['controller'], $current['action']),
                ];
                continue;
            }
            $matchesExpectedPost = $current['app'] === $entry['new_app']
                && $current['controller'] === $entry['new_controller']
                && $current['action'] === $entry['new_action'];
            if (!$matchesExpectedPost) {
                $conflicts[] = [
                    'scope'     => 'menu',
                    'menu_id'   => $menuId,
                    'type'      => $current['type'],
                    'path'      => $this->buildMenuPath($menuId, $menuById),
                    'old_route' => $this->routeText($current['app'], $current['controller'], $current['action']),
                    'new_route' => $entry['old_route'],
                    'message'   => "菜单 #{$menuId} 当前路由为 {$current['app']}/{$current['controller']}/{$current['action']}，与快照预期 {$entry['new_route']} 不一致，已阻止回滚以避免覆盖人工修改",
                ];
                continue;
            }

            $candidateMenuEntries[$menuId] = [
                'current' => $current,
                'entry'   => $entry,
                'path'    => $this->buildMenuPath($menuId, $menuById),
            ];
            $candidateMenuIds[$menuId] = true;
        }

        $existingSiblingBuckets = [];
        $existingType1Buckets = [];
        foreach ($menus as $menu) {
            if (isset($candidateMenuIds[$menu['id']])) {
                continue;
            }
            $sKey = $this->menuSiblingIdentityKey(
                $menu['parentid'],
                $menu['app'],
                $menu['controller'],
                $menu['action'],
                $menu['parameter'],
                $menu['type']
            );
            $existingSiblingBuckets[$sKey][] = $menu['id'];
            if ($menu['type'] === 1) {
                $existingType1Buckets[$this->routeKey($menu['app'], $menu['controller'], $menu['action'])][] = $menu['id'];
            }
        }

        foreach ($candidateMenuEntries as $menuId => $item) {
            $current = $item['current'];
            $entry = $item['entry'];
            $targetSiblingKey = $this->menuSiblingIdentityKey(
                $current['parentid'],
                $entry['old_app'],
                $entry['old_controller'],
                $entry['old_action'],
                $current['parameter'],
                $current['type']
            );
            $targetT1Key = $this->routeKey($entry['old_app'], $entry['old_controller'], $entry['old_action']);

            $reasons = [];
            if (!empty($existingSiblingBuckets[$targetSiblingKey])) {
                $reasons[] = '同父级下已存在回滚目标菜单 ID：' . implode(',', $existingSiblingBuckets[$targetSiblingKey]);
            }
            if ($current['type'] === 1 && !empty($existingType1Buckets[$targetT1Key])) {
                $reasons[] = '已存在相同回滚目标权限节点（菜单 ID：' . implode(',', $existingType1Buckets[$targetT1Key]) . '）';
            }
            if (!empty($reasons)) {
                $conflicts[] = [
                    'scope'     => 'menu',
                    'menu_id'   => $menuId,
                    'type'      => $current['type'],
                    'path'      => $item['path'],
                    'old_route' => $this->routeText($current['app'], $current['controller'], $current['action']),
                    'new_route' => $this->routeText($entry['old_app'], $entry['old_controller'], $entry['old_action']),
                    'message'   => "快照回滚菜单 #{$menuId} 存在冲突：" . implode('；', array_unique($reasons)),
                ];
                continue;
            }

            $menuUpdates[] = [
                'menu_id'        => $menuId,
                'parentid'       => $current['parentid'],
                'name'           => $current['name'],
                'parameter'      => $current['parameter'],
                'type'           => $current['type'],
                'path'           => $item['path'],
                'group'          => $entry['group'] ?? '',
                'old_app'        => $current['app'],
                'old_controller' => $current['controller'],
                'old_action'     => $current['action'],
                'new_app'        => $entry['old_app'],
                'new_controller' => $entry['old_controller'],
                'new_action'     => $entry['old_action'],
                'old_route'      => $this->routeText($current['app'], $current['controller'], $current['action']),
                'new_route'      => $this->routeText($entry['old_app'], $entry['old_controller'], $entry['old_action']),
            ];
        }

        // 2. 合并同一 access_id 的多条快照操作（兼容历史可能包含 update + promote_status 的快照）
        $mergedUpdateEntries = [];
        $deletedEntries = [];
        foreach ($snapshot['accesses'] as $entry) {
            $op = (string) ($entry['op'] ?? '');
            $accessId = (int) $entry['access_id'];
            if ($op === 'update' || $op === 'promote_status') {
                if (!isset($mergedUpdateEntries[$accessId])) {
                    $mergedUpdateEntries[$accessId] = [
                        'access_id'      => $accessId,
                        'role_id'        => (int) $entry['role_id'],
                        'match_kind'     => (string) ($entry['match_kind'] ?? ''),
                        'old_app'        => (string) $entry['old_app'],
                        'old_controller' => (string) $entry['old_controller'],
                        'old_action'     => (string) $entry['old_action'],
                        'old_status'     => (int) $entry['old_status'],
                        'new_app'        => (string) $entry['new_app'],
                        'new_controller' => (string) $entry['new_controller'],
                        'new_action'     => (string) $entry['new_action'],
                        'new_status'     => (int) ($entry['new_status'] ?? $entry['old_status']),
                    ];
                } else {
                    if ($op === 'promote_status') {
                        $mergedUpdateEntries[$accessId]['new_status'] = (int) ($entry['new_status'] ?? 1);
                    } else {
                        $mergedUpdateEntries[$accessId]['new_app'] = (string) $entry['new_app'];
                        $mergedUpdateEntries[$accessId]['new_controller'] = (string) $entry['new_controller'];
                        $mergedUpdateEntries[$accessId]['new_action'] = (string) $entry['new_action'];
                        $mergedUpdateEntries[$accessId]['new_status'] = (int) ($entry['new_status'] ?? $mergedUpdateEntries[$accessId]['new_status']);
                    }
                }
            } elseif ($op === 'delete_duplicate') {
                $keptAccess = null;
                if (isset($entry['kept_access']) && is_array($entry['kept_access'])) {
                    $keptAccess = [
                        'access_id'  => (int) ($entry['kept_access']['access_id'] ?? 0),
                        'role_id'    => (int) ($entry['kept_access']['role_id'] ?? $entry['role_id']),
                        'app'        => (string) ($entry['kept_access']['app'] ?? $entry['new_app']),
                        'controller' => (string) ($entry['kept_access']['controller'] ?? $entry['new_controller']),
                        'action'     => (string) ($entry['kept_access']['action'] ?? $entry['new_action']),
                        'status'     => (int) ($entry['kept_access']['status'] ?? ($entry['new_status'] ?? $entry['old_status'])),
                    ];
                } elseif (isset($entry['kept_access_id']) && (int) $entry['kept_access_id'] > 0) {
                    $keptAccess = [
                        'access_id'  => (int) $entry['kept_access_id'],
                        'role_id'    => (int) $entry['role_id'],
                        'app'        => (string) $entry['new_app'],
                        'controller' => (string) $entry['new_controller'],
                        'action'     => (string) $entry['new_action'],
                        'status'     => (int) ($entry['new_status'] ?? $entry['old_status']),
                    ];
                }
                $deletedEntries[$accessId] = [
                    'access_id'      => $accessId,
                    'role_id'        => (int) $entry['role_id'],
                    'match_kind'     => (string) ($entry['match_kind'] ?? ''),
                    'old_app'        => (string) $entry['old_app'],
                    'old_controller' => (string) $entry['old_controller'],
                    'old_action'     => (string) $entry['old_action'],
                    'old_status'     => (int) $entry['old_status'],
                    'new_app'        => (string) $entry['new_app'],
                    'new_controller' => (string) $entry['new_controller'],
                    'new_action'     => (string) $entry['new_action'],
                    'kept_access'    => $keptAccess,
                ];
            }
        }

        // 3. 按完整身份 (id, role_id, app, controller, action, status) 严格校验并规划授权精确回滚
        $accessOperations = [];
        $accessUnchanged = [];

        foreach ($mergedUpdateEntries as $accessId => $entry) {
            $roleId = $entry['role_id'];
            $expectedOldRoute = $this->routeText($entry['old_app'], $entry['old_controller'], $entry['old_action']);
            $expectedNewRoute = $this->routeText($entry['new_app'], $entry['new_controller'], $entry['new_action']);

            if (!isset($accessById[$accessId])) {
                $conflicts[] = [
                    'scope'     => 'access',
                    'menu_id'   => null,
                    'type'      => null,
                    'path'      => "role_id={$roleId} access#{$accessId}",
                    'old_route' => '(missing)',
                    'new_route' => $expectedOldRoute,
                    'message'   => "授权记录 #{$accessId}（role_id={$roleId}）在当前数据库中已不存在，与快照预期不一致，已阻止回滚",
                ];
                continue;
            }

            $current = $accessById[$accessId];
            $matchesOriginal = (int) $current['role_id'] === $roleId
                && $current['app'] === $entry['old_app']
                && $current['controller'] === $entry['old_controller']
                && $current['action'] === $entry['old_action']
                && (int) $current['status'] === (int) $entry['old_status'];

            if ($matchesOriginal) {
                $accessUnchanged[] = [
                    'access_id' => $accessId,
                    'role_id'   => $roleId,
                    'route'     => $expectedOldRoute,
                    'status'    => (int) $current['status'],
                ];
                continue;
            }

            $matchesPostMigration = (int) $current['role_id'] === $roleId
                && $current['app'] === $entry['new_app']
                && $current['controller'] === $entry['new_controller']
                && $current['action'] === $entry['new_action']
                && (int) $current['status'] === (int) $entry['new_status'];

            if (!$matchesPostMigration) {
                $conflicts[] = [
                    'scope'     => 'access',
                    'menu_id'   => null,
                    'type'      => null,
                    'path'      => "role_id={$roleId} access#{$accessId}",
                    'old_route' => $this->routeText($current['app'], $current['controller'], $current['action']),
                    'new_route' => $expectedOldRoute,
                    'message'   => sprintf(
                        '授权记录 #%d 当前为 (role_id=%d, %s, status=%d)，与快照预期 (role_id=%d, %s, status=%d) 不一致，已阻止回滚以避免覆盖人工修改',
                        $accessId,
                        $current['role_id'],
                        $this->routeText($current['app'], $current['controller'], $current['action']),
                        $current['status'],
                        $roleId,
                        $expectedNewRoute,
                        $entry['new_status']
                    ),
                ];
                continue;
            }

            $accessOperations[] = [
                'op'             => 'update',
                'access_id'      => $accessId,
                'role_id'        => $roleId,
                'match_kind'     => $entry['match_kind'],
                'old_app'        => $current['app'],
                'old_controller' => $current['controller'],
                'old_action'     => $current['action'],
                'old_status'     => (int) $current['status'],
                'new_app'        => $entry['old_app'],
                'new_controller' => $entry['old_controller'],
                'new_action'     => $entry['old_action'],
                'new_status'     => (int) $entry['old_status'],
                'old_route'      => $this->routeText($current['app'], $current['controller'], $current['action']),
                'new_route'      => $expectedOldRoute,
            ];
        }

        $checkedKeptIds = [];
        foreach ($deletedEntries as $accessId => $entry) {
            $roleId = $entry['role_id'];
            $expectedOldRoute = $this->routeText($entry['old_app'], $entry['old_controller'], $entry['old_action']);

            if (isset($accessById[$accessId])) {
                $current = $accessById[$accessId];
                $matchesOriginal = (int) $current['role_id'] === $roleId
                    && $current['app'] === $entry['old_app']
                    && $current['controller'] === $entry['old_controller']
                    && $current['action'] === $entry['old_action']
                    && (int) $current['status'] === (int) $entry['old_status'];

                if ($matchesOriginal) {
                    $accessUnchanged[] = [
                        'access_id' => $accessId,
                        'role_id'   => $roleId,
                        'route'     => $expectedOldRoute,
                        'status'    => (int) $current['status'],
                    ];
                    continue;
                }

                $conflicts[] = [
                    'scope'     => 'access',
                    'menu_id'   => null,
                    'type'      => null,
                    'path'      => "role_id={$roleId} access#{$accessId}",
                    'old_route' => $this->routeText($current['app'], $current['controller'], $current['action']),
                    'new_route' => $expectedOldRoute,
                    'message'   => sprintf(
                        '待恢复的授权主键 #%d 已被其他记录占用 (role_id=%d, %s, status=%d)，已阻止回滚',
                        $accessId,
                        $current['role_id'],
                        $this->routeText($current['app'], $current['controller'], $current['action']),
                        $current['status']
                    ),
                ];
                continue;
            }

            // 校验去重时未经 update 的保留主行，防止管理员已撤销或改写主行后回滚误恢复旧权限
            $kept = $entry['kept_access'] ?? null;
            if ($kept !== null && $kept['access_id'] > 0 && !isset($mergedUpdateEntries[$kept['access_id']])) {
                $keptId = $kept['access_id'];
                if (!isset($checkedKeptIds[$keptId])) {
                    $keptRoute = $this->routeText($kept['app'], $kept['controller'], $kept['action']);
                    if (!isset($accessById[$keptId])) {
                        $checkedKeptIds[$keptId] = false;
                        $conflicts[] = [
                            'scope'     => 'access',
                            'menu_id'   => null,
                            'type'      => null,
                            'path'      => "role_id={$kept['role_id']} access#{$keptId}",
                            'old_route' => '(missing)',
                            'new_route' => $keptRoute,
                            'message'   => "去重保留主授权记录 #{$keptId}（role_id={$kept['role_id']}, {$keptRoute}, status={$kept['status']}）已不存在（可能已被人工撤销），已阻止回滚以避免恢复已撤销权限",
                        ];
                    } else {
                        $keptCurrent = $accessById[$keptId];
                        $keptMatches = (int) $keptCurrent['role_id'] === (int) $kept['role_id']
                            && $keptCurrent['app'] === $kept['app']
                            && $keptCurrent['controller'] === $kept['controller']
                            && $keptCurrent['action'] === $kept['action']
                            && (int) $keptCurrent['status'] === (int) $kept['status'];
                        $checkedKeptIds[$keptId] = $keptMatches;
                        if (!$keptMatches) {
                            $conflicts[] = [
                                'scope'     => 'access',
                                'menu_id'   => null,
                                'type'      => null,
                                'path'      => "role_id={$kept['role_id']} access#{$keptId}",
                                'old_route' => $this->routeText($keptCurrent['app'], $keptCurrent['controller'], $keptCurrent['action']),
                                'new_route' => $keptRoute,
                                'message'   => sprintf(
                                    '去重保留主授权记录 #%d 当前为 (role_id=%d, %s, status=%d)，与快照预期 (role_id=%d, %s, status=%d) 不一致，已阻止回滚以避免恢复已修改/撤销权限',
                                    $keptId,
                                    $keptCurrent['role_id'],
                                    $this->routeText($keptCurrent['app'], $keptCurrent['controller'], $keptCurrent['action']),
                                    $keptCurrent['status'],
                                    $kept['role_id'],
                                    $keptRoute,
                                    $kept['status']
                                ),
                            ];
                        }
                    }
                }
                if ($checkedKeptIds[$keptId] === false) {
                    continue;
                }
            }

            $accessOperations[] = [
                'op'             => 'restore',
                'access_id'      => $accessId,
                'role_id'        => $roleId,
                'match_kind'     => $entry['match_kind'],
                'old_app'        => $entry['new_app'],
                'old_controller' => $entry['new_controller'],
                'old_action'     => $entry['new_action'],
                'old_status'     => (int) $entry['old_status'],
                'new_app'        => $entry['old_app'],
                'new_controller' => $entry['old_controller'],
                'new_action'     => $entry['old_action'],
                'new_status'     => (int) $entry['old_status'],
                'old_route'      => '(deleted)',
                'new_route'      => $expectedOldRoute,
            ];
        }

        $accessUpdateCount = 0;
        $accessRestoreCount = 0;
        foreach ($accessOperations as $op) {
            if ($op['op'] === 'restore') {
                $accessRestoreCount++;
            } else {
                $accessUpdateCount++;
            }
        }

        $summary = [
            'menu_update'      => count($menuUpdates),
            'menu_unchanged'   => count($menuUnchanged),
            'menu_custom'      => 0,
            'access_update'    => $accessUpdateCount,
            'access_dedup'     => 0,
            'access_restore'   => $accessRestoreCount,
            'access_unchanged' => count($accessUnchanged),
            'access_custom'    => 0,
            'access_wildcard'  => 0,
            'conflict'         => count($conflicts),
            'executable'       => count($menuUpdates) + count($accessOperations),
        ];

        $fingerprint = $this->buildPlanFingerprint($menus, $accesses, 'rollback', 'snapshot', $snapshot);

        return [
            'direction'         => 'rollback',
            'mode'              => 'snapshot',
            'menu_updates'      => $menuUpdates,
            'menu_unchanged'    => $menuUnchanged,
            'custom_menus'      => [],
            'access_operations' => $accessOperations,
            'access_unchanged'  => $accessUnchanged,
            'custom_accesses'   => [],
            'wildcard_accesses' => [],
            'conflicts'         => $conflicts,
            'warnings'          => $warnings,
            'summary'           => $summary,
            'fingerprint'       => $fingerprint,
        ];
    }

    /**
     * 在当前事务中执行迁移/回滚写入
     *
     * @param array $plan 分析计划
     * @return void
     */
    private function applyPlan(array $plan): void
    {
        foreach ($plan['menu_updates'] as $update) {
            $affected = Db::name('menu')
                ->where('id', '=', $update['menu_id'])
                ->update([
                    'app'        => $update['new_app'],
                    'controller' => $update['new_controller'],
                    'action'     => $update['new_action'],
                ]);
            if ($affected === false) {
                throw new RuntimeException("更新菜单 #{$update['menu_id']} 失败");
            }
        }

        foreach ($plan['access_operations'] as $op) {
            if ($op['op'] === 'update') {
                $affected = Db::name('access')
                    ->where('id', '=', $op['access_id'])
                    ->update([
                        'app'        => $op['new_app'],
                        'controller' => $op['new_controller'],
                        'action'     => $op['new_action'],
                        'status'     => (int) $op['new_status'],
                    ]);
                if ($affected === false) {
                    throw new RuntimeException("更新角色授权 #{$op['access_id']} 失败");
                }
            } elseif ($op['op'] === 'delete_duplicate') {
                $deleted = Db::name('access')
                    ->where('id', '=', $op['access_id'])
                    ->delete();
                if ($deleted === false) {
                    throw new RuntimeException("清理重复角色授权 #{$op['access_id']} 失败");
                }
            } elseif ($op['op'] === 'restore') {
                $inserted = Db::name('access')->insert([
                    'id'         => (int) $op['access_id'],
                    'role_id'    => (int) $op['role_id'],
                    'app'        => $op['new_app'],
                    'controller' => $op['new_controller'],
                    'action'     => $op['new_action'],
                    'status'     => (int) $op['new_status'],
                ]);
                if (!$inserted) {
                    throw new RuntimeException("恢复角色授权 #{$op['access_id']} 失败（role_id={$op['role_id']}）");
                }
            }
        }
    }

    /**
     * 读取全量菜单记录
     *
     * @param bool $lock 是否加排他锁
     * @return array
     */
    private function loadAllMenus(bool $lock): array
    {
        $query = Db::name('menu')->order('id', 'ASC');
        if ($lock) {
            $query->lock(true);
        }
        $rows = $query->select()->toArray();
        return array_map(function (array $row): array {
            return [
                'id'         => (int) $row['id'],
                'name'       => (string) ($row['name'] ?? ''),
                'parentid'   => (int) ($row['parentid'] ?? 0),
                'app'        => (string) ($row['app'] ?? ''),
                'controller' => (string) ($row['controller'] ?? ''),
                'action'     => (string) ($row['action'] ?? ''),
                'parameter'  => (string) ($row['parameter'] ?? ''),
                'type'       => (int) ($row['type'] ?? 0),
                'status'     => (int) ($row['status'] ?? 0),
                'remark'     => (string) ($row['remark'] ?? ''),
                'listorder'  => (int) ($row['listorder'] ?? 0),
                'icon'       => (string) ($row['icon'] ?? ''),
            ];
        }, $rows);
    }

    /**
     * 读取全量角色授权记录
     *
     * @param bool $lock 是否加排他锁
     * @return array
     */
    private function loadAllAccesses(bool $lock): array
    {
        $query = Db::name('access')->order('id', 'ASC');
        if ($lock) {
            $query->lock(true);
        }
        $rows = $query->select()->toArray();
        return array_map(function (array $row): array {
            return [
                'id'         => (int) $row['id'],
                'role_id'    => (int) ($row['role_id'] ?? 0),
                'app'        => (string) ($row['app'] ?? ''),
                'controller' => (string) ($row['controller'] ?? ''),
                'action'     => (string) ($row['action'] ?? ''),
                'status'     => (int) ($row['status'] ?? 1),
            ];
        }, $rows);
    }

    /**
     * 构建快照数据结构
     *
     * @param array $plan 正向迁移计划
     * @return array
     */
    private function buildSnapshotPayload(array $plan): array
    {
        return [
            'schema_version' => self::SNAPSHOT_SCHEMA_VERSION,
            'created_at'     => date('c'),
            'direction'      => 'forward',
            'fingerprint'    => $plan['fingerprint'],
            'menus'          => array_values($plan['menu_updates']),
            'accesses'       => array_values($plan['access_operations']),
        ];
    }

    /**
     * 校验快照输出路径是否可写（默认拒绝覆盖已有文件）
     *
     * @param string $snapshotPath      快照路径
     * @param bool   $overwriteSnapshot 是否允许覆盖已有文件
     * @return void
     */
    private function assertSnapshotPathWritable(string $snapshotPath, bool $overwriteSnapshot = false): void
    {
        $dir = dirname($snapshotPath);
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new RuntimeException("无法创建快照目录：{$dir}");
            }
        }
        if (!is_writable($dir)) {
            throw new RuntimeException("快照目录不可写：{$dir}");
        }
        if (is_dir($snapshotPath)) {
            throw new RuntimeException("快照路径不能是目录：{$snapshotPath}");
        }
        if (file_exists($snapshotPath)) {
            if (!$overwriteSnapshot) {
                throw new RuntimeException("回滚快照文件已存在，已拒绝覆盖（请指定新路径或显式传入 --overwrite-snapshot）：{$snapshotPath}");
            }
            if (!is_writable($snapshotPath)) {
                throw new RuntimeException("快照文件不可写：{$snapshotPath}");
            }
        }
    }

    /**
     * 将快照写入同目录临时文件
     *
     * @param string $snapshotPath 目标快照路径
     * @param array  $payload      快照载荷
     * @return string 临时文件路径
     */
    private function writeTempSnapshotFile(string $snapshotPath, array $payload): string
    {
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new RuntimeException('回滚快照序列化失败');
        }
        $tempPath = $snapshotPath . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tempPath, $json . PHP_EOL, LOCK_EX) === false) {
            throw new RuntimeException("写入回滚快照临时文件失败：{$tempPath}");
        }
        return $tempPath;
    }

    /**
     * 原子发布快照文件（非覆盖模式通过硬链接避免覆盖已有快照，失败时保留临时文件）
     *
     * @param string $tempPath          临时快照路径
     * @param string $targetPath        最终快照路径
     * @param bool   $overwriteSnapshot 是否允许覆盖
     * @return array{ok:bool,error:?string}
     */
    private function publishSnapshotFile(string $tempPath, string $targetPath, bool $overwriteSnapshot): array
    {
        if ($overwriteSnapshot) {
            if (@rename($tempPath, $targetPath)) {
                return ['ok' => true, 'error' => null];
            }
            return ['ok' => false, 'error' => "无法覆盖发布快照文件：{$targetPath}"];
        }

        if (@link($tempPath, $targetPath)) {
            @unlink($tempPath);
            return ['ok' => true, 'error' => null];
        }
        if (file_exists($targetPath)) {
            return ['ok' => false, 'error' => "目标快照文件在提交期间已存在，拒绝覆盖：{$targetPath}"];
        }
        return ['ok' => false, 'error' => "无法发布快照文件：{$targetPath}"];
    }

    /**
     * 读取并校验回滚快照文件
     *
     * @param string $snapshotPath 快照路径
     * @return array
     */
    private function loadSnapshotFile(string $snapshotPath): array
    {
        if (!is_file($snapshotPath) || !is_readable($snapshotPath)) {
            throw new RuntimeException("回滚快照文件不存在或不可读：{$snapshotPath}");
        }
        $raw = file_get_contents($snapshotPath);
        if ($raw === false) {
            throw new RuntimeException("读取回滚快照文件失败：{$snapshotPath}");
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new RuntimeException("回滚快照 JSON 格式非法：{$snapshotPath}");
        }
        if ((int) ($data['schema_version'] ?? 0) !== self::SNAPSHOT_SCHEMA_VERSION) {
            throw new RuntimeException('不支持的回滚快照版本');
        }
        if (($data['direction'] ?? '') !== 'forward') {
            throw new RuntimeException('回滚快照方向非法，仅支持由正向迁移生成的快照');
        }
        if (!isset($data['menus']) || !is_array($data['menus']) || !isset($data['accesses']) || !is_array($data['accesses'])) {
            throw new RuntimeException('回滚快照缺少 menus 或 accesses 字段');
        }
        foreach ($data['menus'] as $idx => $menuEntry) {
            if (
                !is_array($menuEntry)
                || !isset($menuEntry['menu_id'], $menuEntry['old_app'], $menuEntry['old_controller'], $menuEntry['old_action'], $menuEntry['new_app'], $menuEntry['new_controller'], $menuEntry['new_action'])
            ) {
                throw new RuntimeException("回滚快照 menus[{$idx}] 缺少必要字段");
            }
        }
        foreach ($data['accesses'] as $idx => $accEntry) {
            if (
                !is_array($accEntry)
                || !isset($accEntry['op'], $accEntry['access_id'], $accEntry['role_id'], $accEntry['old_app'], $accEntry['old_controller'], $accEntry['old_action'], $accEntry['new_app'], $accEntry['new_controller'], $accEntry['new_action'], $accEntry['old_status'])
            ) {
                throw new RuntimeException("回滚快照 accesses[{$idx}] 缺少必要字段");
            }
        }
        return $data;
    }

    /**
     * 生成计划指纹（覆盖数据库记录与快照内容，防止预览后变化导致误写入）
     *
     * @param array      $menus     当前菜单全集
     * @param array      $accesses  当前授权全集
     * @param string     $direction 方向
     * @param string     $mode      模式
     * @param array|null $snapshot  快照回滚时纳入指纹的快照载荷
     * @return string
     */
    private function buildPlanFingerprint(
        array $menus,
        array $accesses,
        string $direction,
        string $mode,
        ?array $snapshot = null
    ): string {
        $payload = [
            'direction' => $direction,
            'mode'      => $mode,
            'menus'     => $menus,
            'accesses'  => $accesses,
        ];
        if ($snapshot !== null) {
            $payload['snapshot'] = [
                'schema_version' => $snapshot['schema_version'] ?? null,
                'direction'      => $snapshot['direction'] ?? null,
                'menus'          => $snapshot['menus'] ?? [],
                'accesses'       => $snapshot['accesses'] ?? [],
            ];
        }
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new RuntimeException('迁移计划指纹生成失败');
        }
        return hash('sha256', $json);
    }

    /**
     * 构建小写路由匹配键
     *
     * @param string $app        应用名
     * @param string $controller 控制器名
     * @param string $action     操作名
     * @return string
     */
    private function routeKey(string $app, string $controller, string $action): string
    {
        return strtolower($app) . '/' . strtolower($controller) . '/' . strtolower($action);
    }

    /**
     * 构建同级菜单身份键（对齐 ModuleMenuSynchronizer）
     *
     * @param int    $parentId   父级 ID
     * @param string $app        应用名
     * @param string $controller 控制器名
     * @param string $action     操作名
     * @param string $parameter  附加参数
     * @param int    $type       类型
     * @return string
     */
    private function menuSiblingIdentityKey(
        int $parentId,
        string $app,
        string $controller,
        string $action,
        string $parameter,
        int $type
    ): string {
        return implode("\x1F", [
            (string) $parentId,
            strtolower($app),
            strtolower($controller),
            strtolower($action),
            $parameter,
            (string) $type,
        ]);
    }

    /**
     * 格式化可读路由字符串
     *
     * @param string $app        应用名
     * @param string $controller 控制器名
     * @param string $action     操作名
     * @return string
     */
    private function routeText(string $app, string $controller, string $action): string
    {
        return $app . '/' . $controller . '/' . $action;
    }

    /**
     * 构建菜单可读层级路径（防环）
     *
     * @param int   $menuId   菜单 ID
     * @param array $menuById 菜单索引
     * @return string
     */
    private function buildMenuPath(int $menuId, array $menuById): string
    {
        $names = [];
        $visited = [];
        while (isset($menuById[$menuId]) && !isset($visited[$menuId])) {
            $visited[$menuId] = true;
            array_unshift($names, $menuById[$menuId]['name']);
            $menuId = $menuById[$menuId]['parentid'];
        }
        return implode('/', $names);
    }
}
