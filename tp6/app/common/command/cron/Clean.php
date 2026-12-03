<?php
/**
 * Author: jayinton
 */

namespace app\common\command\cron;

use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * 计划任务：清理
 */
class Clean extends Command
{
    protected function configure()
    {
        $this->setName('cron:clean')
            ->setDescription('计划任务清理（保留调度锁文件，仅作兼容保留）');
    }

    protected function execute(Input $input, Output $output)
    {
        // 调度锁采用 flock 机制，进程退出后由内核自动释放；保留该命令兼容旧脚本，不再删除 cron.lock
        $output->writeln('调度锁采用 flock 机制，已保留锁文件 cron.lock（进程退出后自动释放，无需删除）');
        $output->writeln('已清理完成');
        return 0;
    }
}