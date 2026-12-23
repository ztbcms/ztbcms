<?php

namespace app\admin\command;

use app\admin\service\ModuleService;
use app\admin\service\UserOperateLogService;
use think\console\Command;
use think\console\Input;
use think\console\input\Argument;
use think\console\Output;
use think\facade\Log;

/**
 * 模块安装命令
 * 用法: php think module:install <module_name>
 */
class ModuleInstallCommand extends Command
{
    protected function configure()
    {
        $this->setName('module:install')
            ->addArgument('module_name', Argument::REQUIRED, '模块目录名称')
            ->setDescription('安装指定模块');
    }

    protected function execute(Input $input, Output $output)
    {
        $rawModule = $input->getArgument('module_name');
        try {
            $moduleName = ModuleService::assertValidModuleName($rawModule);
        } catch (\InvalidArgumentException $e) {
            $output->writeln("<error>{$e->getMessage()}</error>");
            return 1;
        }
        $output->writeln("正在安装模块: {$moduleName} ...");

        $service = new ModuleService();
        $res = $service->install($moduleName);

        $ok = !empty($res['status']);
        $content = $ok
            ? "安装模块 {$moduleName} 成功"
            : "安装模块 {$moduleName} 失败：" . mb_substr((string) ($res['msg'] ?? ''), 0, 180, 'UTF-8');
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
                    'CLI 模块安装审计日志写入失败 module={module} error={error}',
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
