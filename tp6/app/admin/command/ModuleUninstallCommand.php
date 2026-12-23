<?php

namespace app\admin\command;

use app\admin\service\ModuleService;
use app\admin\service\UserOperateLogService;
use think\console\Command;
use think\console\Input;
use think\console\input\Argument;
use think\console\input\Option;
use think\console\Output;
use think\facade\Log;

/**
 * 模块卸载命令
 * 用法: php think module:uninstall <module_name> [--force]
 */
class ModuleUninstallCommand extends Command
{
    protected function configure()
    {
        $this->setName('module:uninstall')
            ->addArgument('module_name', Argument::REQUIRED, '模块目录名称')
            ->addOption('force', 'f', Option::VALUE_NONE, '跳过确认直接卸载')
            ->setDescription('卸载指定模块');
    }

    protected function execute(Input $input, Output $output)
    {
        $rawModule = $input->getArgument('module_name');
        $service = new ModuleService();
        $checkRes = $service->checkUninstallAllowed($rawModule);
        if (!$checkRes['status']) {
            $output->writeln("<error>{$checkRes['msg']}</error>");
            return 1;
        }
        $moduleName = $checkRes['data']['module'];

        // 交互确认
        if (!$input->getOption('force')) {
            $output->writeln("<warning>即将卸载模块: {$moduleName}</warning>");
            $confirm = $output->ask($input, "确认要卸载模块 {$moduleName} 吗？(yes/no)", 'no');
            if (strtolower($confirm) !== 'yes') {
                $output->writeln('已取消卸载');
                return 0;
            }
        }

        $output->writeln("正在卸载模块: {$moduleName} ...");

        $service = new ModuleService();
        $res = $service->uninstall($moduleName);

        $ok = !empty($res['status']);
        $content = $ok
            ? "卸载模块 {$moduleName} 成功"
            : "卸载模块 {$moduleName} 失败：" . mb_substr((string) ($res['msg'] ?? ''), 0, 180, 'UTF-8');
        try {
            UserOperateLogService::addUserOperateLog([
                'user_id'     => 0,
                'user_name'   => 'cli',
                'ip'          => '127.0.0.1',
                'source_type' => 'admin_module',
                'source'      => $moduleName,
                'content'     => mb_substr($content, 0, 255, 'UTF-8'),
            ]);
        } catch (\Throwable $e) {
            try {
                Log::warning(
                    'CLI 模块卸载审计日志写入失败 module={module} error={error}',
                    [
                        'module' => $moduleName,
                        'error'  => preg_replace('/[\r\n]+/', ' ', $e->getMessage()),
                    ]
                );
            } catch (\Throwable $ignore) {
                // 忽略日志通道异常
            }
        }

        if ($ok) {
            $output->writeln("<info>{$res['msg']}</info>");
            return 0;
        } else {
            $output->writeln("<error>{$res['msg']}</error>");
            return 1;
        }
    }
}
