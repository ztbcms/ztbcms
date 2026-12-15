<?php

namespace app\common\controller\cron;

use app\BaseController;
use app\common\service\cron\CronService;

/**
 * 计划任务调度控制器（旧地址兼容过渡，待关闭 common Web 入口后移除）
 *
 * @deprecated 请改用独立 HTTP 入口 /api/cron/run?cron_secret_key={secret_key} 或 CLI 命令 `php think cron:run`
 */
class Index extends BaseController
{
    /**
     * 计划任务调度入口
     *
     * @param mixed $cron_secret_key
     *
     * @return \think\response\Json
     */
    public function index($cron_secret_key = '')
    {
        $res = CronService::runScheduler([
            'check_secret' => true,
            'secret_key' => is_string($cron_secret_key) ? $cron_secret_key : null,
            'unlimited_time' => true,
        ]);

        $data = $res['data'] ?? [];
        $reason = $data['reason'] ?? '';
        if ($reason === CronService::STATUS_DISABLED) {
            return json(['used_time' => 0, 'msg' => 'Cron status: stop']);
        }
        if ($reason === CronService::STATUS_INVALID_SECRET) {
            return json(['used_time' => 0, 'msg' => 'Secret key invalidated']);
        }
        if ($reason === CronService::STATUS_LOCKED) {
            return json(['used_time' => 0, 'msg' => 'Cron is Locked']);
        }
        if ($reason === CronService::STATUS_LOCK_ERROR) {
            return json(['used_time' => 0, 'msg' => 'Cron lock file unavailable'], 500);
        }

        return json([
            'used_time' => $data['elapsed_time'] ?? 0,
            'msg' => 'Cron status: finish',
        ]);
    }
}
