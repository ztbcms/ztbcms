<?php
/**
 * Author: cycle_3
 */

namespace app\downloader\cronscript;

use app\common\cronscript\CronScript;
use app\downloader\model\DownloaderModel;
use app\downloader\service\DownloaderService;

/**
 * 下载中心-处理下载任务任务超时
 * 下载中+执行超时 => 下载失败
 */
class DownloaderProcessTimeoutScript extends CronScript
{
    public const REQUIRED_MODULE = 'downloader';

    public function run($cronId)
    {
        $downloader_timeout = DownloaderService::getDownloaderTimeout();
        $total = 0;
        $success = 0;
        $error = 0;
        $limit_time = time() - $downloader_timeout;
        $task = $this->getNextTimeoutTask(0, $limit_time);
        while ($task) {
            $downloader_id = intval($task['downloader_id']);
            $expectedStartTime = intval($task['process_start_time']);
            $expectedResult = (string)($task['downloader_result'] ?? '');
            try {
                $result = DownloaderService::faildDownloadTask(
                    $downloader_id,
                    '执行超时',
                    $expectedStartTime,
                    $expectedResult
                );
            } catch (\Exception $e) {
                $result['status'] = false;
                $result['code'] = 400;
                $result['msg'] = $e->getMessage();
            }
            $total++;
            if ($result['status']) {
                $success++;
            } else {
                $error++;
            }
            $task = $this->getNextTimeoutTask($downloader_id, $limit_time);
        }
        return [
            'total' => $total,
            'success' => $success,
            'error' => $error
        ];
    }

    /**
     * 获取下一条待处理的超时任务快照（携带开始时间与执行令牌以支持原子校验）
     *
     * @param int $downloader_id 上一次扫描到的任务ID
     * @param int $limit_time 超时阈值时间戳
     * @return array|null
     */
    protected function getNextTimeoutTask(int $downloader_id, int $limit_time): ?array
    {
        $task = DownloaderModel::where([
            ['downloader_state', '=', DownloaderModel::STATE_PROCESSING],
            ['downloader_id', '>', $downloader_id],
            ['process_start_time', '<', $limit_time],
        ])->field(['downloader_id', 'process_start_time', 'downloader_result'])
            ->order('downloader_id', 'asc')
            ->find();

        return $task ? $task->toArray() : null;
    }

    function getNextTask($downloader_id, $limit_time)
    {
        return DownloaderModel::where([
            ['downloader_state', '=', DownloaderModel::STATE_PROCESSING],
            ['downloader_id', '>', $downloader_id],
            ['process_start_time', '<', $limit_time],
        ])->order('downloader_id', 'asc')->value('downloader_id');
    }
}
