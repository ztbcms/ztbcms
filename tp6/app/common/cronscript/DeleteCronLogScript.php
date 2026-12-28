<?php

namespace app\common\cronscript;

use app\common\model\cron\CronLogModel;
use app\common\model\cron\CronSchedulingLogModel;
use think\facade\Config;

/**
 * 删除过期计划任务日志
 *
 * @package app\common\cronscript
 */
class DeleteCronLogScript extends CronScript
{
    /**
     * 执行日志清理
     *
     * @param int|string $cronId 计划任务 ID
     * @return array
     */
    public function run($cronId)
    {
        $deleteLogDays = $this->resolveDeleteLogDays();
        $limitTime = strtotime(date('Y-m-d')) - $deleteLogDays * 86400 - 1;
        $limit = 1000;
        $res1 = $this->deleteCronLog($limitTime, $limit);
        $res2 = $this->deleteCronSchedulingLog($limitTime, $limit);

        return self::createReturn(true, [
            'delete_cron_log_amount' => $res1,
            'delete_cron_scheduling_log_amount' => $res2,
        ]);
    }

    /**
     * 解析计划任务日志保留天数（非法值回退 30，整数约束为正整数）
     *
     * @return int
     */
    protected function resolveDeleteLogDays(): int
    {
        $raw = Config::get('cron.delete_log_days', 30);
        $parsed = (is_int($raw) || is_string($raw))
            ? filter_var($raw, FILTER_VALIDATE_INT)
            : false;

        return $parsed === false ? 30 : max(1, (int) $parsed);
    }

    /**
     * 分批删除过期计划任务执行日志
     *
     * @param int $limit_time 截止时间戳（含）
     * @param int $limit      单批删除上限
     * @return int 删除总条数
     */
    public function deleteCronLog($limit_time, $limit)
    {
        return $this->deleteExpiredByModel(CronLogModel::class, (int) $limit_time, (int) $limit);
    }

    /**
     * 分批删除过期计划任务调度日志
     *
     * @param int $limit_time 截止时间戳（含）
     * @param int $limit      单批删除上限
     * @return int 删除总条数
     */
    public function deleteCronSchedulingLog($limit_time, $limit)
    {
        return $this->deleteExpiredByModel(CronSchedulingLogModel::class, (int) $limit_time, (int) $limit);
    }

    /**
     * 按过期条件分批取出主键 ID 再批量删除，避免 ID 断层导致提前终止
     *
     * @param string $modelClass 模型类名
     * @param int    $limitTime  截止时间戳（含）
     * @param int    $limit      单批删除上限
     * @return int 删除总条数
     */
    protected function deleteExpiredByModel(string $modelClass, int $limitTime, int $limit): int
    {
        $batchSize = max(1, $limit);
        $total = 0;

        while (true) {
            $ids = $modelClass::where('start_time', '<=', $limitTime)
                ->order('id', 'asc')
                ->limit($batchSize)
                ->column('id');
            if (empty($ids)) {
                break;
            }
            $deleted = (int) $modelClass::whereIn('id', $ids)->delete();
            $total += $deleted;
            if (count($ids) < $batchSize || $deleted <= 0) {
                break;
            }
        }

        return $total;
    }
}
