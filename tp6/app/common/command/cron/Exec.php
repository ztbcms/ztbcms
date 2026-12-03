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
    const MAX_CRON_ID = '4294967295';

    protected function configure()
    {
        $this->setName('cron:exec')
            ->addOption('id', null, Option::VALUE_REQUIRED, '计划任务ID')
            ->addOption('class', null, Option::VALUE_REQUIRED, '计划任务类名')
            ->setDescription('执行指定计划任务');
    }

    /**
     * 解析并校验计划任务 ID 是否处于合法的无符号整型范围内（1..4294967295）
     *
     * @param string $rawId 原始 ID 字符串
     * @return int|null
     */
    private static function parseValidCronId(string $rawId): ?int
    {
        if (preg_match('/\A[0-9]+\z/', $rawId) !== 1) {
            return null;
        }

        $normalized = ltrim($rawId, '0');
        if ($normalized === '') {
            return null;
        }

        if (self::exceedsDecimalLimit($normalized, self::MAX_CRON_ID)) {
            return null;
        }
        if (PHP_INT_SIZE < 8 && self::exceedsDecimalLimit($normalized, (string) PHP_INT_MAX)) {
            return null;
        }

        return (int) $normalized;
    }

    /**
     * 判断正整数数字字符串是否超过指定十进制上限
     *
     * @param string $normalized 已去除前导零的纯数字字符串
     * @param string $limit      上限十进制字符串
     * @return bool
     */
    private static function exceedsDecimalLimit(string $normalized, string $limit): bool
    {
        $len = strlen($normalized);
        $limitLen = strlen($limit);

        return $len > $limitLen || ($len === $limitLen && strcmp($normalized, $limit) > 0);
    }

    /**
     * 提取不泄露文件路径与调用栈的简短失败原因
     *
     * @param string $rawMsg 原始错误/日志文本
     * @return string
     */
    private static function formatBriefFailureReason(string $rawMsg): string
    {
        if ($rawMsg === '') {
            return '详见计划任务执行日志';
        }

        $candidate = $rawMsg;
        $decoded = json_decode($rawMsg, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            if (isset($decoded['msg']) && is_scalar($decoded['msg'])) {
                $candidate = (string) $decoded['msg'];
            } else {
                return '任务返回失败';
            }
        }

        $parts = preg_split('/\r\n|\r|\n/', $candidate, 2);
        $firstLine = trim(is_array($parts) ? ($parts[0] ?? '') : '');
        if ($firstLine === '') {
            return '详见计划任务执行日志';
        }

        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            if (mb_strlen($firstLine, 'UTF-8') > 200) {
                return mb_substr($firstLine, 0, 200, 'UTF-8') . '...';
            }
            return $firstLine;
        }

        if (strlen($firstLine) > 200) {
            return substr($firstLine, 0, 200) . '...';
        }

        return $firstLine;
    }

    protected function execute(Input $input, Output $output)
    {
        $hasId = $input->hasOption('id');
        $hasClass = $input->hasOption('class');

        if (!$hasId && !$hasClass) {
            $output->error('参数异常: 请指定 id 或 class');
            return 1;
        }
        if ($hasId && $hasClass) {
            $output->error('参数异常: id 与 class 不能同时指定');
            return 1;
        }

        if ($hasId) {
            $rawId = $input->getOption('id');
            if (!is_string($rawId) || $rawId === '') {
                $output->error('参数异常: id 不能为空');
                return 1;
            }
            $cronId = self::parseValidCronId($rawId);
            if ($cronId === null) {
                $output->error('非法的计划任务ID:' . $rawId);
                return 1;
            }
            $_cron = CronModel::where('cron_id', $cronId)->find();
            if (!($_cron instanceof CronModel)) {
                $output->error('找不到计划任务ID:' . $rawId);
                return 1;
            }

            $res = $_cron->runAction();
            if (empty($res['status'])) {
                $rawMsg = (string) ($res['msg'] ?? '');
                $briefReason = self::formatBriefFailureReason($rawMsg);
                $output->error('执行失败(cron_id=' . $cronId . '): ' . $briefReason);
                if ($output->isVerbose() && $rawMsg !== '') {
                    $output->writeln($rawMsg);
                }
                return 1;
            }
            $output->writeln('执行完成');
            return 0;
        }

        $rawClass = $input->getOption('class');
        if (!is_string($rawClass) || trim($rawClass) === '') {
            $output->error('参数异常: class 不能为空');
            return 1;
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
            $output->error('执行异常(' . $class . '): ' . self::formatBriefFailureReason($e->getMessage()));
            if ($output->isVerbose()) {
                $output->writeln($e->getFile() . ' 第 ' . $e->getLine() . " 行.\n" . $e->getTraceAsString());
            }
            return 1;
        }

        if (CronModel::isFailureResult($rawResult)) {
            $rawDetail = $rawResult === false
                ? '任务返回失败'
                : (is_array($rawResult) ? (string) json_encode($rawResult, JSON_INVALID_UTF8_SUBSTITUTE) : '');
            $briefReason = self::formatBriefFailureReason($rawDetail);
            $output->error('执行失败(' . $class . '): ' . $briefReason);
            return 1;
        }

        $output->writeln('执行完成');
        return 0;
    }
}
