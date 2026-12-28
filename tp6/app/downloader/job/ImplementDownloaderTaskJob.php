<?php
/**
 * Author: cycle_3
 */

namespace app\downloader\job;

use think\facade\Event;
use think\facade\Log;
use think\queue\event\JobFailed;
use think\queue\Job;

use app\common\libs\queue\BaseQueueJob;
use app\common\libs\queue\connector\MonitorDatabase;
use app\downloader\model\DownloaderModel;
use app\downloader\service\DownloaderService;

class ImplementDownloaderTaskJob extends BaseQueueJob
{
    /**
     * 默认最大重试次数（MonitorDatabase 入队时自动写入 payload['maxTries']；Redis 等驱动未注入时在 fire() 回退该值）
     */
    const MAX_TRIES = 3;

    /**
     * 异常重试默认延迟（秒）
     */
    const RETRY_DELAY = 5;

    /**
     * 本次执行持有的下载任务租约令牌
     *
     * @var string
     */
    protected string $executionToken = '';

    /**
     * 当前队列消息链路标识
     *
     * @var string
     */
    protected string $jobOwnerKey = '';

    function fire(Job $job, $data): bool
    {
        $downloader_id = intval($data['downloader_id'] ?? 0);
        $this->executionToken = '';
        $this->jobOwnerKey = self::resolveJobOwnerKey($job);

        $acquiredToken = null;
        try {
            if ($downloader_id <= 0) {
                $this->failJobNow($job, new \RuntimeException('下载任务参数无效：缺少合法 downloader_id'));
                return false;
            }

            $taskRes = DownloaderService::implementDownloaderTask(
                $downloader_id,
                true,
                true,
                $acquiredToken,
                $this->jobOwnerKey
            );
            $this->executionToken = is_string($acquiredToken) ? $acquiredToken : '';

            if (empty($taskRes['status'])) {
                $failMsg = (string) ($taskRes['msg'] ?? '下载失败');
                $retryable = (bool) ($taskRes['data']['retryable'] ?? false);
                $failureException = new \RuntimeException($failMsg !== '' ? $failMsg : '下载失败');
                if ($retryable) {
                    // 可重试下载失败（如网络错误 / 408 / 429 / 5xx）走队列重试与最大次数限制
                    throw $failureException;
                }
                // 不可重试业务失败（如 404 / 403 / SSRF / MIME / 超限 / 任务不存在）直接标记队列任务失败，避免误判 succeeded 或无效重试
                $this->failJobNow($job, $failureException);
                return false;
            }

            $job->delete();

            return true;
        } catch (\Throwable $e) {
            $this->executionToken = is_string($acquiredToken) ? $acquiredToken : '';
            $payloadMaxTries = $job->maxTries();
            $hasPayloadMaxTries = ($payloadMaxTries !== null && intval($payloadMaxTries) > 0);
            $effectiveMaxTries = $hasPayloadMaxTries ? intval($payloadMaxTries) : self::MAX_TRIES;

            if (!$job->isDeletedOrReleased() && !$job->hasFailed()) {
                if ($hasPayloadMaxTries) {
                    // payload 已显式声明 maxTries（如 MonitorDatabase）：Worker 优先遵循 payload maxTries，未达上限时可安全按 RETRY_DELAY 延迟重投
                    if ($job->attempts() < $effectiveMaxTries) {
                        $job->release(self::RETRY_DELAY);
                    }
                } elseif ($job->attempts() >= $effectiveMaxTries) {
                    // Redis 等未在 payload 注入 maxTries 的队列驱动：
                    // 未达兜底上限时交给 Worker 根据 --tries / --delay 统一决定失败或重投（避免 --tries=1/2 时提前 release 导致残留延迟消息与重复写失败表）；
                    // 达到或超过 MAX_TRIES 兜底上限时由 Job 主动终结失败，彻底防止未配 --tries 无限重试
                    $this->failJobNow($job, $e);
                }
            }
            throw $e;
        } finally {
            $this->executionToken = is_string($acquiredToken) ? $acquiredToken : '';
        }
    }

    /**
     * 立即将队列任务标记为终态失败（删除队列消息、执行 failed 回调并触发 JobFailed 事件，确保队列监控与失败表一致）
     *
     * @param Job        $job 队列任务实例
     * @param \Throwable $e   失败原因异常
     * @return void
     */
    private function failJobNow(Job $job, \Throwable $e): void
    {
        if ($job->hasFailed()) {
            return;
        }

        $job->markAsFailed();
        if ($job->isDeleted()) {
            return;
        }

        try {
            $job->delete();
            $job->failed($e);
        } finally {
            $connection = (string) ($job->getConnection() ?: config('queue.default', 'database'));
            Event::trigger(new JobFailed($connection, $job, $e));
        }
    }

    function failed($data, $exception = null)
    {
        $downloader_id = intval($data['downloader_id'] ?? 0);
        $errorDetail = $exception instanceof \Throwable ? $exception->getMessage() : '';
        if ($downloader_id > 0) {
            try {
                $query = (new DownloaderModel())
                    ->where('downloader_id', '=', $downloader_id)
                    ->where('downloader_state', '=', DownloaderModel::STATE_PROCESSING);

                $ownerPrefix = DownloaderService::buildQueueOwnerPrefix($this->jobOwnerKey);
                if ($this->executionToken !== '') {
                    $query->where('downloader_result', '=', $this->executionToken);
                } elseif ($ownerPrefix !== '') {
                    $query->whereLike('downloader_result', $ownerPrefix . '%');
                } else {
                    $cutoff = time() - DownloaderService::getDownloaderTimeout();
                    $query->where('process_start_time', '>', 0)
                        ->where('process_start_time', '<=', $cutoff);
                }

                $query->update([
                    'downloader_state' => DownloaderModel::STATE_FAIL,
                    'downloader_result' => mb_substr(
                        $errorDetail !== '' ? $errorDetail : '队列任务执行达到最大重试次数后失败',
                        0,
                        255,
                        'UTF-8'
                    ),
                    'process_end_time' => time(),
                    'update_time' => time(),
                ]);
            } catch (\Throwable $ignored) {
            }
        }
        try {
            Log::error('ImplementDownloaderTaskJob::下载失败(downloader_id : ' . $downloader_id . ($errorDetail !== '' ? ', error: ' . $errorDetail : '') . ')');
        } catch (\Throwable $ignored) {
        }
    }

    /**
     * 提取用于区分同消息重试与并发活跃执行者的链路键
     *
     * @param Job $job 队列任务实例
     * @return string
     */
    private static function resolveJobOwnerKey(Job $job): string
    {
        $uuid = (string)($job->payload(MonitorDatabase::PAYLOAD_UUID) ?? '');
        $sanitized = DownloaderService::sanitizeJobOwnerKey($uuid);
        if ($sanitized !== '') {
            return $sanitized;
        }

        $jobId = (string)$job->getJobId();
        return $jobId !== '' ? 'jid-' . DownloaderService::sanitizeJobOwnerKey($jobId) : '';
    }

}
