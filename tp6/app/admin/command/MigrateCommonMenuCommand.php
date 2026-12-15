<?php

namespace app\admin\command;

use Throwable;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\console\Table;
use app\admin\libs\migration\CommonMenuMigrator;
use app\admin\service\UserOperateLogService;

/**
 * common 内置管理菜单与角色授权迁移命令
 *
 * 用法：
 *   php think admin:migrate-common-menu --dry-run
 *   php think admin:migrate-common-menu --force [--snapshot=/path/to/snapshot.json]
 *   php think admin:migrate-common-menu --rollback --dry-run [--snapshot=/path/to/snapshot.json]
 *   php think admin:migrate-common-menu --rollback --force [--snapshot=/path/to/snapshot.json]
 */
class MigrateCommonMenuCommand extends Command
{
    /**
     * 配置命令选项
     *
     * @return void
     */
    protected function configure()
    {
        $this->setName('admin:migrate-common-menu')
            ->addOption('dry-run', null, Option::VALUE_NONE, '仅预览菜单与角色授权迁移差异，不写数据库')
            ->addOption('force', 'f', Option::VALUE_NONE, '跳过交互确认直接执行')
            ->addOption('rollback', null, Option::VALUE_NONE, '执行逆向回滚（admin -> common）')
            ->addOption('snapshot', null, Option::VALUE_REQUIRED, '正向迁移时保存回滚快照路径；配合 --rollback 使用时按快照精确回滚')
            ->addOption('overwrite-snapshot', null, Option::VALUE_NONE, '正向迁移时允许覆盖已存在的回滚快照文件（默认拒绝覆盖）')
            ->setDescription('原位迁移 common 内置系统管理菜单与角色授权至 admin（支持 dry-run 与回滚）');
    }

    /**
     * 执行命令
     *
     * @param Input  $input  命令输入
     * @param Output $output 命令输出
     * @return int
     */
    protected function execute(Input $input, Output $output)
    {
        $dryRun = (bool) $input->getOption('dry-run');
        $force = (bool) $input->getOption('force');
        $rollback = (bool) $input->getOption('rollback');
        $overwriteSnapshot = (bool) $input->getOption('overwrite-snapshot');
        $snapshotOption = $input->getOption('snapshot');
        $snapshotFile = null;
        if ($snapshotOption !== null) {
            if (!is_string($snapshotOption) || trim($snapshotOption) === '') {
                $output->writeln('<error>--snapshot 参数不能为空路径</error>');
                return 1;
            }
            $snapshotFile = trim($snapshotOption);
        }

        if (!$input->isInteractive() && !$dryRun && !$force) {
            $output->writeln('<error>非交互环境必须显式传入 --dry-run 或 --force</error>');
            return 1;
        }

        $migrator = new CommonMenuMigrator();
        $analysis = $migrator->analyze($rollback, $snapshotFile);
        if (is_array($analysis['data'] ?? null) && isset($analysis['data']['summary'])) {
            $this->renderPlan($output, $analysis['data']);
            $this->renderSummary($output, $analysis['data']);
        }
        if (!$analysis['status']) {
            $output->writeln('<error>' . $analysis['msg'] . '</error>');
            return 1;
        }

        $plan = $analysis['data'];
        if ($dryRun) {
            $output->writeln('<info>仅预览差异，未写入数据库</info>');
            return 0;
        }

        if (($plan['summary']['executable'] ?? 0) === 0) {
            $output->writeln('<info>无需变更，所有内置菜单与角色授权均已处于目标状态</info>');
            return 0;
        }

        if (!$force) {
            $actionLabel = $rollback ? '回滚' : '迁移';
            $output->writeln("<warning>即将执行 common -> admin 内置菜单与角色授权{$actionLabel}</warning>");
            $confirm = $output->ask($input, "确认执行{$actionLabel}吗？(yes/no)", 'no');
            if (strtolower((string) $confirm) !== 'yes') {
                $output->writeln("已取消{$actionLabel}");
                return 0;
            }
        }

        $result = $migrator->execute($rollback, $snapshotFile, $plan['fingerprint'], $overwriteSnapshot);
        $resultData = is_array($result['data'] ?? null) ? $result['data'] : [];
        if (($resultData['reason'] ?? '') === 'fingerprint_changed' && isset($resultData['summary'])) {
            $output->writeln('<warning>菜单或角色授权数据已变化，最新差异如下</warning>');
            $this->renderPlan($output, $resultData);
            $this->renderSummary($output, $resultData);
        }

        if (!empty($resultData['data_committed'])) {
            if (!$this->writeOperateLog($output, $rollback, $resultData)) {
                return 1;
            }
        }

        if (!$result['status']) {
            $output->writeln('<error>' . $result['msg'] . '</error>');
            return 1;
        }

        if (!empty($resultData['snapshot_file'])) {
            $output->writeln('<info>回滚快照已保存：' . $resultData['snapshot_file'] . '</info>');
        }
        $output->writeln('<info>' . $result['msg'] . '</info>');
        return 0;
    }

    /**
     * 渲染迁移或回滚计划明细
     *
     * @param Output $output 命令输出
     * @param array  $plan   计划数据
     * @return void
     */
    private function renderPlan(Output $output, array $plan): void
    {
        if (!empty($plan['menu_updates'])) {
            $output->writeln('<info>[内置菜单原位更新]</info>');
            $table = new Table();
            $table->setHeader(['菜单 ID', '类型', '菜单路径', '原路由', '目标路由']);
            foreach ($plan['menu_updates'] as $item) {
                $table->addRow([
                    (string) $item['menu_id'],
                    (int) $item['type'] === 0 ? '目录(0)' : '权限(1)',
                    $item['path'],
                    $item['old_route'],
                    $item['new_route'],
                ]);
            }
            $output->writeln($table->render());
        }

        if (!empty($plan['access_operations'])) {
            $output->writeln('<info>[角色授权同步]</info>');
            $table = new Table();
            $table->setHeader(['动作', '授权 ID', '角色 ID', '原路由', '目标路由']);
            foreach ($plan['access_operations'] as $op) {
                $label = strtoupper((string) $op['op']);
                $table->addRow([
                    $label,
                    (string) $op['access_id'],
                    (string) $op['role_id'],
                    $op['old_route'],
                    $op['new_route'],
                ]);
            }
            $output->writeln($table->render());
        }

        if (!empty($plan['conflicts'])) {
            $output->writeln('<error>[冲突项（已阻断写入，请人工处理）]</error>');
            $table = new Table();
            $table->setHeader(['范围', '菜单 ID', '路径', '原路由', '目标路由', '冲突原因']);
            foreach ($plan['conflicts'] as $item) {
                $table->addRow([
                    (string) $item['scope'],
                    $item['menu_id'] === null ? '-' : (string) $item['menu_id'],
                    (string) $item['path'],
                    (string) $item['old_route'],
                    (string) $item['new_route'],
                    (string) $item['message'],
                ]);
            }
            $output->writeln($table->render());
        }

        if (!empty($plan['custom_menus'])) {
            $output->writeln('<warning>[自定义 common 菜单（仅报告不修改）]</warning>');
            $table = new Table();
            $table->setHeader(['菜单 ID', '类型', '菜单路径', '路由', '处理建议']);
            foreach ($plan['custom_menus'] as $item) {
                $table->addRow([
                    (string) $item['menu_id'],
                    (int) $item['type'] === 0 ? '目录(0)' : '权限(1)',
                    $item['path'],
                    $item['route'],
                    $item['hint'],
                ]);
            }
            $output->writeln($table->render());
        }

        if (!empty($plan['custom_accesses'])) {
            $output->writeln('<warning>[自定义 common 角色授权（仅报告不修改）]</warning>');
            $table = new Table();
            $table->setHeader(['授权 ID', '角色 ID', '路由', '状态', '处理建议']);
            foreach ($plan['custom_accesses'] as $item) {
                $table->addRow([
                    (string) $item['access_id'],
                    (string) $item['role_id'],
                    $item['route'],
                    (string) $item['status'],
                    $item['hint'],
                ]);
            }
            $output->writeln($table->render());
        }

        if (!empty($plan['wildcard_accesses'])) {
            $output->writeln('<warning>[通配角色授权（仅报告不修改）]</warning>');
            $table = new Table();
            $table->setHeader(['授权 ID', '角色 ID', '通配规则', '状态', '复核建议']);
            foreach ($plan['wildcard_accesses'] as $item) {
                $table->addRow([
                    (string) $item['access_id'],
                    (string) $item['role_id'],
                    $item['route'],
                    (string) $item['status'],
                    $item['hint'],
                ]);
            }
            $output->writeln($table->render());
        }

        foreach ($plan['warnings'] ?? [] as $warning) {
            $output->writeln('<warning>' . $warning . '</warning>');
        }
    }

    /**
     * 渲染计划汇总
     *
     * @param Output $output 命令输出
     * @param array  $plan   计划数据
     * @return void
     */
    private function renderSummary(Output $output, array $plan): void
    {
        $s = $plan['summary'] ?? [];
        $output->writeln(sprintf(
            '汇总 [%s/%s] 菜单更新=%d 菜单已就位=%d 自定义菜单=%d | 授权更新=%d 授权去重=%d 授权恢复=%d 授权已就位=%d 自定义授权=%d 通配授权=%d | 冲突=%d',
            $plan['direction'] ?? 'forward',
            $plan['mode'] ?? 'rule',
            $s['menu_update'] ?? 0,
            $s['menu_unchanged'] ?? 0,
            $s['menu_custom'] ?? 0,
            $s['access_update'] ?? 0,
            $s['access_dedup'] ?? 0,
            $s['access_restore'] ?? 0,
            $s['access_unchanged'] ?? 0,
            $s['access_custom'] ?? 0,
            $s['access_wildcard'] ?? 0,
            $s['conflict'] ?? 0
        ));
    }

    /**
     * 记录 CLI 迁移操作日志
     *
     * @param Output $output     命令输出
     * @param bool   $rollback   是否回滚
     * @param array  $resultData 执行结果
     * @return bool
     */
    private function writeOperateLog(Output $output, bool $rollback, array $resultData): bool
    {
        $summary = $resultData['summary'] ?? [];
        $action = $rollback ? '回滚' : '迁移';
        $content = sprintf(
            '%s common 内置菜单至 admin（%s），更新菜单 %d 条，更新授权 %d 条，去重授权 %d 条，恢复授权 %d 条',
            $action,
            $resultData['mode'] ?? 'rule',
            $summary['menu_update'] ?? 0,
            $summary['access_update'] ?? 0,
            $summary['access_dedup'] ?? 0,
            $summary['access_restore'] ?? 0
        );
        if (empty($resultData['cache_cleared'])) {
            $content .= '，RBAC 缓存清理失败';
        }

        try {
            UserOperateLogService::addUserOperateLog([
                'user_id'     => 0,
                'user_name'   => 'cli',
                'ip'          => '127.0.0.1',
                'source_type' => 'admin_menu_migration',
                'source'      => 'common_to_admin',
                'content'     => $content,
            ]);
            return true;
        } catch (Throwable $e) {
            $output->writeln('<error>迁移已写入，但操作日志记录失败：' . $e->getMessage() . '</error>');
            return false;
        }
    }
}
