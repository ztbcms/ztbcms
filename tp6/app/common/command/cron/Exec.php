<?php
/**
 * Author: jayinton
 */

namespace app\common\command\cron;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use app\common\model\cron\CronModel;
use app\common\service\cron\CronService;

/**
 * 计划任务：执行指定任务
 */
class Exec extends Command
{
    protected function configure()
    {
        $this->setName('cron:exec')
            ->addOption('id', null, Option::VALUE_OPTIONAL, '计划任务ID')
            ->addOption('class', null, Option::VALUE_OPTIONAL, '计划任务类名')
            ->setDescription('执行指定计划任务');
    }

    protected function execute(Input $input, Output $output)
    {
        $rawId = $input->getOption('id');
        $rawClass = $input->getOption('class');
        $hasId = is_string($rawId) && $rawId !== '';
        $hasClass = is_string($rawClass) && $rawClass !== '';

        if (!$hasId && !$hasClass) {
            $output->error('参数异常: 请指定 id 或 class');
            return 1;
        }
        if ($hasId && $hasClass) {
            $output->error('参数异常: id 与 class 不能同时指定');
            return 1;
        }

        if ($hasId) {
            if (
                preg_match('/\A[0-9]+\z/', $rawId) !== 1
                || (float) $rawId < 1
                || (float) $rawId > (float) PHP_INT_MAX
            ) {
                $output->error('非法的计划任务ID:' . $rawId);
                return 1;
            }
            $cronId = (int) $rawId;
            $_cron = CronModel::where('cron_id', $cronId)->find();
            if (!($_cron instanceof CronModel)) {
                $output->error('找不到计划任务ID:' . $rawId);
                return 1;
            }

            $res = $_cron->runAction();
            if (empty($res['status'])) {
                $output->error('执行失败: ' . (string) ($res['msg'] ?? ''));
                return 1;
            }
            $output->writeln('执行完成');
            return 0;
        }

        $class = CronService::normalizeCronClass($rawClass);
        if ($class === '' || !class_exists($class)) {
            $output->error('找不到计划任务:' . $class);
            return 1;
        }
        if (!CronService::isValidCronClass($class)) {
            $output->error('非法的计划任务脚本类:' . $class);
            return 1;
        }

        try {
            $cron = new $class();
            $rawResult = $cron->run(0);
        } catch (\Throwable $e) {
            $output->error('执行异常:' . $e->getMessage());
            return 1;
        }

        $isFail = method_exists(CronModel::class, 'isFailureResult')
            ? CronModel::isFailureResult($rawResult)
            : ($rawResult === false || (is_array($rawResult) && array_key_exists('status', $rawResult) && !$rawResult['status']));
        if ($isFail) {
            $output->error('执行失败');
            return 1;
        }

        $output->writeln('执行完成');
        return 0;
    }
}