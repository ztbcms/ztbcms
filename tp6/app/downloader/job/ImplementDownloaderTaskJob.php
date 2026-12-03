<?php
/**
 * Author: cycle_3
 */

namespace app\downloader\job;

use app\common\libs\queue\BaseQueueJob;
use app\common\libs\queue\connector\MonitorDatabase;
use app\downloader\model\DownloaderModel;
use app\downloader\service\DownloaderService;
use think\facade\Log;
use think\queue\Job;

class ImplementDownloaderTaskJob extends BaseQueueJob
{
    /**
     * 默认最大重试次数（MonitorDatabase 入队时自动写入 payload['maxTries']）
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
            if ($downloader_id > 0) {
                DownloaderService::implementDownloaderTask(
                    $downloader_id,
                    true,
                    true,
                    $acquiredToken,
                    $this->jobOwnerKey
                );
            }
            $job->delete();

            return true;
        } catch (\Throwable $e) {
            $maxTries = $job->maxTries();
            $shouldReleaseWithDelay = !$job->isDeletedOrReleased()
                && !$job->hasFailed()
                && $maxTries !== null
                && intval($maxTries) > 0
                && $job->attempts() < intval($maxTries);
            if ($shouldReleaseWithDelay) {
                $job->release(self::RETRY_DELAY);
            }
            throw $e;
        } finally {
            $this->executionToken = is_string($acquiredToken) ? $acquiredToken : '';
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