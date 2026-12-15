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
        'common/cron.index/index'                   => '独立 HTTP Cron 调度入口（或改用 CLI php think cron:run）',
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
            if ($reverse && $snapshotFile !== null && $snapshotFile !== '') {
                $snapshot = $this->loadSnapshotFile($snapshotFile);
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
     * @return array
     */
    public function execute(
        bool $reverse = false,
        ?string $snapshotFile = null,
        ?string $expectedFingerprint = null
    ): array {
        $snapshotPath = ($snapshotFile !== null && trim($snapshotFile) !== '') ? trim($snapshotFile) : null;
        $loadedSnapshot = null;

        try {
            if ($reverse && $snapshotPath !== null) {
                $loadedSnapshot = $this->loadSnapshotFile($snapshotPath);
            } elseif (!$reverse && $snapshotPath !== null) {
                $this->assertSnapshotPathWritable($snapshotPath);
            }
        } catch (Throwable $e) {
            return self::createReturn(false, ['data_committed' => false], $e->getMessage());
        }

        $tempSnapshotPath = null;
        $snapshotWritten = false;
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
                return self::createReturn(false, $plan, '菜单或角色授权数据已变化，请重新预览后执行');
            }

            if ($plan['summary']['executable'] === 0) {
                Db::commit();
                return self::createReturn(true, [
                    'direction'        => $plan['direction'],
                    'mode'             => $plan['mode'],
                    'summary'          => $plan['summary'],
                    'fingerprint'      => $plan['fingerprint'],
                    'snapshot_file'    => null,
                    'data_committed'   => false,
                    'cache_cleared'    => true,
                ], '无需变更，所有内置菜单与角色授权均已处于目标状态');
            }

            // 正向迁移且要求生成快照时，在提交前将快照写入临时文件，确保快照可持久化
            if (!$reverse && $snapshotPath !== null) {
                $snapshotPayload = $this->buildSnapshotPayload($plan);
                $tempSnapshotPath = $this->writeTempSnapshotFile($snapshotPath, $snapshotPayload);
            }

            $this->applyPlan($plan);
            Db::commit();
            $committed = true;

            if ($tempSnapshotPath !== null && $snapshotPath !== null) {
                if (!@rename($tempSnapshotPath, $snapshotPath)) {
                    @unlink($tempSnapshotPath);
                    throw new RuntimeException("数据已提交，但回滚快照落盘失败：{$snapshotPath}");
                }
                $snapshotWritten = true;
            }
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

        $result = [
            'direction'      => $plan['direction'],
            'mode'           => $plan['mode'],
            'summary'        => $plan['summary'],
            'fingerprint'    => $plan['fingerprint'],
            'snapshot_file'  => $snapshotWritten ? $snapshotPath : null,
            'data_committed' => true,
            'cache_cleared'  => false,
        ];

        try {
            if (!Cache::tag(RbacService::CacheTagName)->clear()) {
                return self::createReturn(false, $result, '迁移数据已写入，但 RBAC 缓存清理失败，请人工清理缓存');
            }
            $result['cache_cleared'] = true;
        } catch (Throwable $e) {
            $result['cache_error'] = $e->getMessage();
            return self::createReturn(false, $result, '迁移数据已写入，但 RBAC 缓存清理失败，请人工清理缓存');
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
        // type=0 反向查找：按目标键列出对应的历史/标准源路由（用于补齐已先修改菜单但未同步 access 的场景）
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
                    'menu_id'  => $menu['id'],
                    'type'     => $type,
                    'path'     => $this->buildMenuPath($menu['id'], $menuById),
                    'route'    => $this->routeText($menu['app'], $menu['controller'], $menu['action']),
                    'menu'     => $menu,
                ];
                continue;
            }
            // 正向迁移时，未命中的 common/* 菜单归为自定义项供人工核查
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
        $conflictedMenuIds = [];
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
                $conflictedMenuIds[$menuId] = true;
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

        // 第三阶段：构建 type=0 目录菜单对应的 cms_access 映射索引（含已先修改菜单但 access 尚未同步的补齐）
        $type0AccessSourceMap = [];
        $type0AccessTargetSet = [];
        foreach ($menuUpdates as $update) {
            if ($update['type'] !== 0) {
                continue;
            }
            $id = $update['menu_id'];
            $srcAccessKey = $this->routeKey(
                $update['old_app'],
                $update['old_controller'] . $id,
                $update['old_action'] . $id
            );
            $dstAccessKey = $this->routeKey(
                $update['new_app'],
                $update['new_controller'] . $id,
                $update['new_action'] . $id
            );
            $type0AccessSourceMap[$srcAccessKey] = [
                'menu_id'        => $id,
                'dst_app'        => $update['new_app'],
                'dst_controller' => $update['new_controller'] . $id,
                'dst_action'     => $update['new_action'] . $id,
            ];
            $type0AccessTargetSet[$dstAccessKey] = true;
        }
        foreach ($menuUnchanged as $unchanged) {
            if ($unchanged['type'] !== 0) {
                continue;
            }
            $menu = $unchanged['menu'];
            $id = $menu['id'];
            $dstRouteKey = $this->routeKey($menu['app'], $menu['controller'], $menu['action']);
            $dstAccessKey = $this->routeKey(
                $menu['app'],
                $menu['controller'] . $id,
                $menu['action'] . $id
            );
            $type0AccessTargetSet[$dstAccessKey] = true;

            foreach ($type0TargetToSources[$dstRouteKey] ?? [] as $pair) {
                $srcAccessKey = $this->routeKey(
                    $pair['src_app'],
                    $pair['src_controller'] . $id,
                    $pair['src_action'] . $id
                );
                if (!isset($type0AccessSourceMap[$srcAccessKey])) {
                    $type0AccessSourceMap[$srcAccessKey] = [
                        'menu_id'        => $id,
                        'dst_app'        => $menu['app'],
                        'dst_controller' => $menu['controller'] . $id,
                        'dst_action'     => $menu['action'] . $id,
                    ];
                }
            }
        }

        // 第四阶段：扫描 cms_access，识别通配符、精确待更新、去重删除、已迁移与自定义授权
        $wildcardAccesses = [];
        $accessCandidates = [];
        $accessUnchanged = [];
        $customAccesses = [];
        // 记录数据库中原本就属于目标态（非本次迁走）的 access 记录，按 role_id|routeKey 索引，用于去重判定
        $existingTargetAccessByRoleKey = [];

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

            // 2. 命中 type=0 目录菜单授权映射
            if (isset($type0AccessSourceMap[$accRouteKey])) {
                $target = $type0AccessSourceMap[$accRouteKey];
                $accessCandidates[] = [
                    'access'         => $acc,
                    'match_kind'     => 'menu_type_0',
                    'menu_id'        => $target['menu_id'],
                    'dst_app'        => $target['dst_app'],
                    'dst_controller' => $target['dst_controller'],
                    'dst_action'     => $target['dst_action'],
                ];
                continue;
            }

            // 3. 命中 type=1 权限节点授权映射
            if (isset($type1SourceRuleMap[$accRouteKey])) {
                if (isset($conflictedType1SrcKeys[$accRouteKey])) {
                    continue;
                }
                $rule = $type1SourceRuleMap[$accRouteKey];
                $accessCandidates[] = [
                    'access'         => $acc,
                    'match_kind'     => 'permission_type_1',
                    'menu_id'        => null,
                    'dst_app'        => $rule['dst_app'],
                    'dst_controller' => $rule['dst_controller'],
                    'dst_action'     => $rule['dst_action'],
                ];
                continue;
            }

            // 4. 已处于目标路由状态
            if (isset($type0AccessTargetSet[$accRouteKey]) || isset($type1TargetRouteSet[$accRouteKey])) {
                $accessUnchanged[] = [
                    'access_id' => $acc['id'],
                    'role_id'   => $acc['role_id'],
                    'route'     => $this->routeText($acc['app'], $acc['controller'], $acc['action']),
                    'status'    => $acc['status'],
                ];
                $rk = $acc['role_id'] . '|' . $accRouteKey;
                if (!isset($existingTargetAccessByRoleKey[$rk]) || $acc['status'] === 1) {
                    $existingTargetAccessByRoleKey[$rk] = $acc;
                }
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

        // 第五阶段：对 accessCandidates 进行去重与状态合并规划
        $accessOperations = [];
        $promotedTargetIds = [];
        $claimedTargetByRoleKey = $existingTargetAccessByRoleKey;

        foreach ($accessCandidates as $candidate) {
            $acc = $candidate['access'];
            $oldRoute = $this->routeText($acc['app'], $acc['controller'], $acc['action']);
            $newRoute = $this->routeText($candidate['dst_app'], $candidate['dst_controller'], $candidate['dst_action']);
            $dstKey = $this->routeKey($candidate['dst_app'], $candidate['dst_controller'], $candidate['dst_action']);
            $rk = $acc['role_id'] . '|' . $dstKey;

            if (isset($claimedTargetByRoleKey[$rk])) {
                $kept = $claimedTargetByRoleKey[$rk];
                // 若保留行状态为 0 而待删旧行状态为 1，则先将保留行状态提升为 1，确保不丢失有效授权
                if ((int) $kept['status'] === 0 && (int) $acc['status'] === 1 && !isset($promotedTargetIds[$kept['id']])) {
                    $promotedTargetIds[$kept['id']] = true;
                    $claimedTargetByRoleKey[$rk]['status'] = 1;
                    $accessOperations[] = [
                        'op'             => 'promote_status',
                        'access_id'      => $kept['id'],
                        'role_id'        => $kept['role_id'],
                        'match_kind'     => $candidate['match_kind'],
                        'old_app'        => $kept['app'],
                        'old_controller' => $kept['controller'],
                        'old_action'     => $kept['action'],
                        'old_status'     => (int) $kept['status'],
                        'new_app'        => $kept['app'],
                        'new_controller' => $kept['controller'],
                        'new_action'     => $kept['action'],
                        'new_status'     => 1,
                        'old_route'      => $this->routeText($kept['app'], $kept['controller'], $kept['action']),
                        'new_route'      => $this->routeText($kept['app'], $kept['controller'], $kept['action']),
                    ];
                }
                $accessOperations[] = [
                    'op'             => 'delete_duplicate',
                    'access_id'      => $acc['id'],
                    'role_id'        => $acc['role_id'],
                    'match_kind'     => $candidate['match_kind'],
                    'old_app'        => $acc['app'],
                    'old_controller' => $acc['controller'],
                    'old_action'     => $acc['action'],
                    'old_status'     => (int) $acc['status'],
                    'new_app'        => $candidate['dst_app'],
                    'new_controller' => $candidate['dst_controller'],
                    'new_action'     => $candidate['dst_action'],
                    'new_status'     => (int) $acc['status'],
                    'old_route'      => $oldRoute,
                    'new_route'      => $newRoute,
                    'kept_access_id' => $kept['id'],
                ];
                continue;
            }

            $claimedTargetByRoleKey[$rk] = [
                'id'         => $acc['id'],
                'role_id'    => $acc['role_id'],
                'app'        => $candidate['dst_app'],
                'controller' => $candidate['dst_controller'],
                'action'     => $candidate['dst_action'],
                'status'     => (int) $acc['status'],
            ];
            $accessOperations[] = [
                'op'             => 'update',
                'access_id'      => $acc['id'],
                'role_id'        => $acc['role_id'],
                'match_kind'     => $candidate['match_kind'],
                'old_app'        => $acc['app'],
                'old_controller' => $acc['controller'],
                'old_action'     => $acc['action'],
                'old_status'     => (int) $acc['status'],
                'new_app'        => $candidate['dst_app'],
                'new_controller' => $candidate['dst_controller'],
                'new_action'     => $candidate['dst_action'],
                'new_status'     => (int) $acc['status'],
                'old_route'      => $oldRoute,
                'new_route'      => $newRoute,
            ];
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
        $accessByRoleRoute = [];
        foreach ($accesses as $acc) {
            $accessById[$acc['id']] = $acc;
            $rk = $acc['role_id'] . '|' . $this->routeKey($acc['app'], $acc['controller'], $acc['action']);
            $accessByRoleRoute[$rk][] = $acc;
        }

        $menuUpdates = [];
        $menuUnchanged = [];
        $conflicts = [];
        $warnings = [];

        // 收集本次快照中待还原的菜单 ID，排除自身后再做目标冲突检测
        $candidateMenuEntries = [];
        $candidateMenuIds = [];
        foreach ($snapshot['menus'] as $entry) {
            $menuId = (int) $entry['menu_id'];
            if (!isset($menuById[$menuId])) {
                $warnings[] = "快照中的菜单 #{$menuId}（{$entry['old_route']}）在当前数据库中已不存在，已跳过";
                continue;
            }
            $current = $menuById[$menuId];
            $currentKey = $this->routeKey($current['app'], $current['controller'], $current['action']);
            $oldKey = $this->routeKey($entry['old_app'], $entry['old_controller'], $entry['old_action']);
            $newKey = $this->routeKey($entry['new_app'], $entry['new_controller'], $entry['new_action']);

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
            if ($currentKey !== $newKey && $currentKey !== $oldKey) {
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

        // 回滚 cms_access 记录
        $accessOperations = [];
        $accessUnchanged = [];
        $plannedRestoreRoleRoutes = [];

        foreach ($snapshot['accesses'] as $entry) {
            $op = (string) ($entry['op'] ?? '');
            $accessId = (int) $entry['access_id'];
            $roleId = (int) $entry['role_id'];

            if ($op === 'update') {
                if (!isset($accessById[$accessId])) {
                    $warnings[] = "快照中的授权记录 #{$accessId}（role_id={$roleId}, {$entry['old_route']}）在当前数据库中已不存在，已跳过";
                    continue;
                }
                $current = $accessById[$accessId];
                if (
                    $current['app'] === $entry['old_app']
                    && $current['controller'] === $entry['old_controller']
                    && $current['action'] === $entry['old_action']
                ) {
                    $accessUnchanged[] = [
                        'access_id' => $accessId,
                        'role_id'   => $roleId,
                        'route'     => $this->routeText($current['app'], $current['controller'], $current['action']),
                        'status'    => $current['status'],
                    ];
                    continue;
                }
                $curKey = $this->routeKey($current['app'], $current['controller'], $current['action']);
                $expectedNewKey = $this->routeKey($entry['new_app'], $entry['new_controller'], $entry['new_action']);
                $expectedOldKey = $this->routeKey($entry['old_app'], $entry['old_controller'], $entry['old_action']);
                if ($curKey !== $expectedNewKey && $curKey !== $expectedOldKey) {
                    $conflicts[] = [
                        'scope'     => 'access',
                        'menu_id'   => null,
                        'type'      => null,
                        'path'      => "role_id={$roleId} access#{$accessId}",
                        'old_route' => $this->routeText($current['app'], $current['controller'], $current['action']),
                        'new_route' => $entry['old_route'],
                        'message'   => "授权记录 #{$accessId} 当前路由与快照预期不一致，已阻止回滚以避免覆盖人工修改",
                    ];
                    continue;
                }
                $accessOperations[] = [
                    'op'             => 'update',
                    'access_id'      => $accessId,
                    'role_id'        => $roleId,
                    'match_kind'     => $entry['match_kind'] ?? '',
                    'old_app'        => $current['app'],
                    'old_controller' => $current['controller'],
                    'old_action'     => $current['action'],
                    'old_status'     => (int) $current['status'],
                    'new_app'        => $entry['old_app'],
                    'new_controller' => $entry['old_controller'],
                    'new_action'     => $entry['old_action'],
                    'new_status'     => (int) $entry['old_status'],
                    'old_route'      => $this->routeText($current['app'], $current['controller'], $current['action']),
                    'new_route'      => $this->routeText($entry['old_app'], $entry['old_controller'], $entry['old_action']),
                ];
                $plannedRestoreRoleRoutes[$roleId . '|' . $expectedOldKey] = true;
            } elseif ($op === 'promote_status') {
                if (!isset($accessById[$accessId])) {
                    $warnings[] = "快照中的状态提升授权记录 #{$accessId}（role_id={$roleId}）已不存在，已跳过";
                    continue;
                }
                $current = $accessById[$accessId];
                if ((int) $current['status'] === (int) $entry['old_status']) {
                    $accessUnchanged[] = [
                        'access_id' => $accessId,
                        'role_id'   => $roleId,
                        'route'     => $this->routeText($current['app'], $current['controller'], $current['action']),
                        'status'    => $current['status'],
                    ];
                    continue;
                }
                $accessOperations[] = [
                    'op'             => 'restore_status',
                    'access_id'      => $accessId,
                    'role_id'        => $roleId,
                    'match_kind'     => $entry['match_kind'] ?? '',
                    'old_app'        => $current['app'],
                    'old_controller' => $current['controller'],
                    'old_action'     => $current['action'],
                    'old_status'     => (int) $current['status'],
                    'new_app'        => $current['app'],
                    'new_controller' => $current['controller'],
                    'new_action'     => $current['action'],
                    'new_status'     => (int) $entry['old_status'],
                    'old_route'      => $this->routeText($current['app'], $current['controller'], $current['action']),
                    'new_route'      => $this->routeText($current['app'], $current['controller'], $current['action']),
                ];
            } elseif ($op === 'delete_duplicate') {
                $oldRk = $roleId . '|' . $this->routeKey($entry['old_app'], $entry['old_controller'], $entry['old_action']);
                if (!empty($accessByRoleRoute[$oldRk]) || isset($plannedRestoreRoleRoutes[$oldRk])) {
                    $accessUnchanged[] = [
                        'access_id' => $accessId,
                        'role_id'   => $roleId,
                        'route'     => $this->routeText($entry['old_app'], $entry['old_controller'], $entry['old_action']),
                        'status'    => (int) $entry['old_status'],
                    ];
                    continue;
                }
                $plannedRestoreRoleRoutes[$oldRk] = true;
                $accessOperations[] = [
                    'op'             => 'restore',
                    'access_id'      => $accessId,
                    'role_id'        => $roleId,
                    'match_kind'     => $entry['match_kind'] ?? '',
                    'old_app'        => $entry['new_app'],
                    'old_controller' => $entry['new_controller'],
                    'old_action'     => $entry['new_action'],
                    'old_status'     => (int) $entry['old_status'],
                    'new_app'        => $entry['old_app'],
                    'new_controller' => $entry['old_controller'],
                    'new_action'     => $entry['old_action'],
                    'new_status'     => (int) $entry['old_status'],
                    'old_route'      => '(deleted)',
                    'new_route'      => $this->routeText($entry['old_app'], $entry['old_controller'], $entry['old_action']),
                ];
            }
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

        $fingerprint = $this->buildPlanFingerprint($menus, $accesses, 'rollback', 'snapshot');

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
            } elseif ($op['op'] === 'promote_status' || $op['op'] === 'restore_status') {
                $affected = Db::name('access')
                    ->where('id', '=', $op['access_id'])
                    ->update([
                        'status' => (int) $op['new_status'],
                    ]);
                if ($affected === false) {
                    throw new RuntimeException("更新角色授权状态 #{$op['access_id']} 失败");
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
                    'role_id'    => (int) $op['role_id'],
                    'app'        => $op['new_app'],
                    'controller' => $op['new_controller'],
                    'action'     => $op['new_action'],
                    'status'     => (int) $op['new_status'],
                ]);
                if (!$inserted) {
                    throw new RuntimeException("恢复角色授权失败（role_id={$op['role_id']}）");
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
     * 校验快照输出路径是否可写
     *
     * @param string $snapshotPath 快照路径
     * @return void
     */
    private function assertSnapshotPathWritable(string $snapshotPath): void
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
        if (file_exists($snapshotPath) && !is_writable($snapshotPath)) {
            throw new RuntimeException("快照文件不可写：{$snapshotPath}");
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
     * 生成计划指纹（防止预览后数据库变更导致误写入）
     *
     * @param array  $menus     当前菜单全集
     * @param array  $accesses  当前授权全集
     * @param string $direction 方向
     * @param string $mode      模式
     * @return string
     */
    private function buildPlanFingerprint(array $menus, array $accesses, string $direction, string $mode): string
    {
        $json = json_encode([
            'direction' => $direction,
            'mode'      => $mode,
            'menus'     => $menus,
            'accesses'  => $accesses,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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
