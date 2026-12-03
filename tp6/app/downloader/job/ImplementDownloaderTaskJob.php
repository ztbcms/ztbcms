<?php
/**
 * Author: cycle_3
 */

namespace app\downloader\job;

use app\common\libs\queue\BaseQueueJob;
use app\downloader\model\DownloaderModel;
use app\downloader\service\DownloaderService;
use think\facade\Log;
use think\queue\Job;

class ImplementDownloaderTaskJob extends BaseQueueJob
{

    function fire(Job $job, $data): bool
    {
        $downloader_id = intval($data['downloader_id'] ?? 0);
        if ($downloader_id > 0) {
            DownloaderService::implementDownloaderTask($downloader_id, true, true);
        }
        $job->delete();

        return true;
    }

    function failed($data, $exception = null)
    {
        $downloader_id = intval($data['downloader_id'] ?? 0);
        $errorDetail = $exception instanceof \Throwable ? $exception->getMessage() : '';
        if ($downloader_id > 0) {
            try {
                (new DownloaderModel())
                    ->where('downloader_id', '=', $downloader_id)
                    ->where('downloader_state', '=', DownloaderModel::STATE_PROCESSING)
                    ->update([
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

}