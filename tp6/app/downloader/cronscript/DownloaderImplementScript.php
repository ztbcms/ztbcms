<?php
/**
 * Author: cycle_3
 */

namespace app\downloader\cronscript;

use app\common\cronscript\CronScript;
use app\downloader\model\DownloaderModel;
use app\downloader\service\DownloaderService;

/**
 * 下载中心-执行待开始的下载任务
 * 建议采用队列方式启动，大文件下载比较耗时，以计划任务形式启动会影响其他任务
 */
class DownloaderImplementScript extends CronScript
{
    public const REQUIRED_MODULE = 'downloader';

    public function run($cronId): array
    {
        $downloader_id = $this->getNextTask();

        $total = 0;
        $success = 0;
        $error = 0;

        while ($downloader_id) {
            try {
                $result = DownloaderService::implementDownloaderTask($downloader_id);
            } catch (\Throwable $e) {
                $result['status'] = false;
                $result['code'] = 400;
                $result['msg'] = $e->getMessage();
            }

            $total++;
            if ($result['status'])  {
                $success++;
            } else {
                $error ++;
            }
            $downloader_id = $this->getNextTask($downloader_id);
        }

        return [
            'total' => $total,
            'success' => $success,
            'error' => $error
        ];
    }


    function getNextTask($downloader_id = 0)
    {
        return DownloaderModel::where([
            ['downloader_state', '=', DownloaderModel::STATE_WAIT],
            ['downloader_id', '>', $downloader_id],
        ])->order('downloader_id', 'asc')->value('downloader_id');
    }

}
