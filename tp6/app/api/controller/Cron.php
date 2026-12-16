<?php

namespace app\api\controller;

use think\Request;
use think\response\Json;
use app\BaseController;
use app\common\service\cron\CronService;

/**
 * 计划任务 HTTP 机器调度入口
 *
 * 通过显式路由 /api/cron/run 暴露，强制校验非空 cron_secret_key，
 * 与 CLI 命令 `php think cron:run` 共享根 runtime/cron.lock 排他锁。
 */
class Cron extends BaseController
{
    /**
     * 触发一次计划任务调度
     *
     * @param Request $request HTTP 请求对象
     * @return Json
     */
    public function run(Request $request): Json
    {
        $secretKey = $this->extractSecretKey($request);
        $res = CronService::runScheduler([
            'check_secret'   => true,
            'secret_key'     => $secretKey,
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
            'msg'       => 'Cron status: finish',
        ]);
    }

    /**
     * 安全提取调度密钥（非字符串如数组参数返回 null，交由调度服务拒绝）
     *
     * @param Request $request HTTP 请求对象
     * @return string|null
     */
    private function extractSecretKey(Request $request): ?string
    {
        $raw = null;
        if ($request->isPost()) {
            $post = $request->post();
            if (array_key_exists('cron_secret_key', $post)) {
                $raw = $post['cron_secret_key'];
            } else {
                $get = $request->get();
                $raw = array_key_exists('cron_secret_key', $get) ? $get['cron_secret_key'] : '';
            }
        } else {
            $get = $request->get();
            $raw = array_key_exists('cron_secret_key', $get) ? $get['cron_secret_key'] : '';
        }

        return is_string($raw) ? $raw : null;
    }
}
