<?php
/**
 * Author: cycle_3
 */

namespace app\downloader\service;

use app\admin\service\AdminConfigService;
use app\downloader\job\ImplementDownloaderTaskJob;
use app\downloader\libs\DownloaderTool;
use app\downloader\libs\SsrfGuard;
use app\downloader\model\DownloaderModel;
use app\common\model\upload\AttachmentModel;
use app\common\service\BaseService;
use think\Exception;
use think\facade\Db;
use think\facade\Log;
use think\facade\Queue;

/**
 * 下载服务
 *
 * @package app\downloader\service
 */
class DownloaderService extends BaseService
{
    /**
     * 可选文件下载处理器（主要用于测试注入，null 时走 DownloaderTool::downloaderFile）
     *
     * @var callable|null
     */
    protected static $fileDownloader = null;

    /**
     * 设置自定义文件下载处理器
     *
     * @param callable|null $handler 下载回调
     * @return void
     */
    public static function setFileDownloader(?callable $handler = null): void
    {
        self::$fileDownloader = $handler;
    }

    /**
     * 创建下载任务
     * @param string $url
     * @return array
     */
    static function createDownloaderTask(string $url = '')
    {
        $url = trim($url);
        $guardRes = SsrfGuard::validateUrl($url);
        if (empty($guardRes['status'])) {
            return self::createReturn(false, '', '参数异常：' . ($guardRes['msg'] ?? 'url格式错误'));
        }
        $url_hash = md5($url);
        $DownloaderModel = new DownloaderModel();
        $downloader_record = $DownloaderModel->where('downloader_url_hash', '=', $url_hash)->find();
        if (empty($downloader_record)) {
            // 未下载
            $downloader_id = $DownloaderModel->insertGetId([
                'downloader_url' => $url,
                'downloader_url_hash' => $url_hash,
                'downloader_state' => DownloaderModel::STATE_WAIT,
                'create_time' => time(),
                'update_time' => time()
            ]);
            Queue::push(ImplementDownloaderTaskJob::class, [
                'downloader_id' => $downloader_id
            ], 'downloader');
            return self::createReturn(true, [
                'downloader_id' => $downloader_id
            ], '下载任务创建成功');
        } else {
            // 已有下载记录
            $downloader_id = $downloader_record->downloader_id;
            $downloader_state = $downloader_record->downloader_state;
            if ($downloader_state == DownloaderModel::STATE_SUCCESS) {
                return self::createReturn(true, [
                    'downloader_id' => $downloader_id
                ], '已下载');
            }
            // 下载失败,失败重试
            if ($downloader_state == DownloaderModel::STATE_FAIL) {
                $downloader_record->save([
                    'downloader_state' => DownloaderModel::STATE_WAIT,
                    'process_start_time' => 0,
                    'process_end_time' => 0,
                ]);
                Queue::push(ImplementDownloaderTaskJob::class, [
                    'downloader_id' => $downloader_id
                ], 'downloader');
                return self::createReturn(true, [
                    'downloader_id' => $downloader_id
                ], '下载任务创建成功');
            }
            // 下载中、待下载
            if ($downloader_state == DownloaderModel::STATE_PROCESSING || $downloader_state == DownloaderModel::STATE_WAIT) {
                return self::createReturn(true, [
                    'downloader_id' => $downloader_id
                ], '下载中,请稍候');
            }
            return self::createReturn(false, [
                'downloader_id' => $downloader_id
            ], '状态异常，请开发人员检查');
        }
    }

    /**
     * 执行下载任务
     *
     * @param int $downloader_id 下载任务ID
     * @param bool $allowRetryFromFail 是否允许从 STATE_FAIL 状态重新执行（队列重试与人工重投时使用）
     * @param bool $throwOnExecutionFailure 发生执行异常或状态归属冲突时是否向上抛出异常（队列任务传 true，同步入口保持返回标准数组）
     * @param string|null $acquiredToken 输出本次抢占成功获得的执行归属令牌（未抢占成功为 null）
     * @param string $jobOwnerKey 队列消息链路标识（用于同消息前次滞留自愈与归属隔离）
     * @return array
     */
    static function implementDownloaderTask(
        int $downloader_id = 0,
        bool $allowRetryFromFail = false,
        bool $throwOnExecutionFailure = false,
        ?string &$acquiredToken = null,
        string $jobOwnerKey = ''
    ) {
        $acquiredToken = null;
        $start_time = time();
        $DownloaderModel = new DownloaderModel();
        $downloader = $DownloaderModel->where('downloader_id', '=', $downloader_id)->findOrEmpty();
        if ($downloader->isEmpty()) {
            return self::createReturn(false, null, '找不到下载任务');
        }
        $currentState = intval($downloader->downloader_state);
        if ($currentState === DownloaderModel::STATE_SUCCESS) {
            return self::createReturn(true, $downloader, '已下载');
        }

        $executionToken = self::generateExecutionToken($jobOwnerKey);
        $ownerPrefix = self::buildQueueOwnerPrefix($jobOwnerKey);
        $canAcquire = false;
        $acquireQuery = $DownloaderModel->where('downloader_id', '=', $downloader_id);

        if (
            $currentState === DownloaderModel::STATE_WAIT
            || ($allowRetryFromFail && $currentState === DownloaderModel::STATE_FAIL)
        ) {
            $canAcquire = true;
            $acquireQuery->where('downloader_state', '=', $currentState);
        } elseif ($currentState === DownloaderModel::STATE_PROCESSING) {
            $currentResult = (string)$downloader->downloader_result;
            $processStartTime = intval($downloader->process_start_time);
            $timeout = self::getDownloaderTimeout();
            $isSameMessageStuck = $allowRetryFromFail
                && $ownerPrefix !== ''
                && strpos($currentResult, $ownerPrefix) === 0;
            $isTimedOut = $allowRetryFromFail
                && $processStartTime > 0
                && ($start_time - $processStartTime) >= $timeout;

            if ($isSameMessageStuck) {
                // 同一消息前次尝试因写入 STATE_FAIL 失败滞留 STATE_PROCESSING，允许按原令牌 CAS 自愈接管
                $canAcquire = true;
                $acquireQuery
                    ->where('downloader_state', '=', DownloaderModel::STATE_PROCESSING)
                    ->where('downloader_result', '=', $currentResult);
            } elseif ($isTimedOut) {
                // 超时任务允许由队列重试接管，并按原 process_start_time 与原令牌做 CAS 抢占
                $canAcquire = true;
                $acquireQuery
                    ->where('downloader_state', '=', DownloaderModel::STATE_PROCESSING)
                    ->where('process_start_time', '=', $processStartTime)
                    ->where('downloader_result', '=', $currentResult);
            } else {
                if ($throwOnExecutionFailure) {
                    throw new \RuntimeException('下载任务处于处理中或等待恢复');
                }
                return self::createReturn(false, $downloader, '下载状态异常，无法执行');
            }
        } else {
            return self::createReturn(false, $downloader, '下载状态异常，无法执行');
        }

        $res = $canAcquire ? $acquireQuery->update([
            'downloader_state' => DownloaderModel::STATE_PROCESSING,
            'downloader_result' => $executionToken,
            'process_start_time' => $start_time,
            'process_end_time' => 0,
            'update_time' => $start_time,
        ]) : 0;
        // 避免并发重复执行
        if (!$res) {
            if ($throwOnExecutionFailure) {
                $latestState = intval((new DownloaderModel())->where('downloader_id', '=', $downloader_id)->value('downloader_state'));
                if ($latestState === DownloaderModel::STATE_SUCCESS) {
                    return self::createReturn(true, [], '已下载');
                }
                throw new \RuntimeException('下载任务状态冲突，等待重试');
            }
            return self::createReturn(false, $downloader, '下载状态异常，请稍候再试');
        }
        $acquiredToken = $executionToken;

        $downloader_url = (string)$downloader->downloader_url;
        try {
            $downloaderRes = self::$fileDownloader !== null
                ? (self::$fileDownloader)($downloader_url, (string)$downloader->file_name)
                : DownloaderTool::downloaderFile($downloader_url, (string)$downloader->file_name);
        } catch (\Throwable $exception) {
            $failReason = $exception->getMessage() ?: get_class($exception);
            self::markProcessingTaskFailed($downloader_id, $executionToken, $start_time, $failReason);
            if ($throwOnExecutionFailure) {
                throw $exception;
            }
            return self::createReturn(false, [], self::formatResultMessage($failReason) ?: '执行异常');
        }

        if (!is_array($downloaderRes) || empty($downloaderRes['status'])) {
            $failMsg = self::formatResultMessage((string)($downloaderRes['msg'] ?? '下载失败'));
            $failMsg = $failMsg !== '' ? $failMsg : '下载失败';
            $writeError = null;
            $marked = self::markProcessingTaskFailed($downloader_id, $executionToken, $start_time, $failMsg, $writeError);
            if (!$marked && $throwOnExecutionFailure) {
                throw $writeError ?? new \RuntimeException('更新下载任务失败状态异常，归属校验未通过');
            }
            return self::createReturn(false, [], $failMsg);
        }

        $downloaderData = is_array($downloaderRes['data'] ?? null) ? $downloaderRes['data'] : [];
        $endTime = time();
        $duration = max(1, $endTime - $start_time);
        $updateData = [
            'downloader_state' => DownloaderModel::STATE_SUCCESS,
            'file_name' => (string)($downloaderData['file_name'] ?? ''),
            'file_path' => (string)($downloaderData['file_path'] ?? ''),
            'file_url' => (string)($downloaderData['file_url'] ?? ''),
            'file_thumb' => (string)($downloaderData['file_thumb'] ?? ''),
            'file_hash' => (string)($downloaderData['file_hash'] ?? ''),
            'file_size' => intval($downloaderData['file_size'] ?? 0),
            'file_ext' => (string)($downloaderData['file_ext'] ?? ''),
            'downloader_result' => self::formatResultMessage((string)($downloaderRes['msg'] ?? 'ok')),
            'process_end_time' => $endTime,
            'downloader_duration' => $duration,
            'update_time' => $endTime,
        ];

        try {
            Db::transaction(function () use ($downloader_id, $executionToken, $updateData, $downloaderData) {
                self::syncDownloadedAttachment($downloaderData);
                $affected = (new DownloaderModel())
                    ->where('downloader_id', '=', $downloader_id)
                    ->where('downloader_state', '=', DownloaderModel::STATE_PROCESSING)
                    ->where('downloader_result', '=', $executionToken)
                    ->update($updateData);
                if ($affected === 0) {
                    throw new \RuntimeException('更新下载任务成功状态失败');
                }
            });
        } catch (\Throwable $e) {
            $failReason = '同步附件失败：' . ($e->getMessage() ?: get_class($e));
            self::markProcessingTaskFailed($downloader_id, $executionToken, $start_time, $failReason);
            if ($throwOnExecutionFailure) {
                throw $e;
            }
            return self::createReturn(false, [], self::formatResultMessage($failReason));
        }

        return self::createReturn(true, [], '执行完成');
    }

    /**
     * 规范化队列任务链路归属键
     *
     * @param string $jobOwnerKey 原始消息链路标识
     * @return string
     */
    public static function sanitizeJobOwnerKey(string $jobOwnerKey): string
    {
        return (string)preg_replace('/[^a-zA-Z0-9-]/', '', $jobOwnerKey);
    }

    /**
     * 构造队列任务链路在 downloader_result 中的前缀标识
     *
     * @param string $jobOwnerKey 原始消息链路标识
     * @return string
     */
    public static function buildQueueOwnerPrefix(string $jobOwnerKey): string
    {
        $ownerKey = self::sanitizeJobOwnerKey($jobOwnerKey);
        return $ownerKey !== '' ? '__processing:q:' . $ownerKey . ':' : '';
    }

    /**
     * 生成单次执行租约令牌，确保状态回收与成功提交时校验执行归属
     *
     * @param string $jobOwnerKey 队列消息链路标识
     * @return string
     */
    private static function generateExecutionToken(string $jobOwnerKey = ''): string
    {
        $ownerPrefix = self::buildQueueOwnerPrefix($jobOwnerKey);
        if ($ownerPrefix !== '') {
            return $ownerPrefix . bin2hex(random_bytes(4));
        }

        return '__processing:s:' . bin2hex(random_bytes(8));
    }

    /**
     * 获取下载任务超时时间（秒）
     *
     * @return int
     */
    public static function getDownloaderTimeout(): int
    {
        try {
            $timeout = intval(AdminConfigService::getInstance()->getConfig('downloader_timeout')['data'] ?? 300);
            return $timeout > 0 ? $timeout : 300;
        } catch (\Throwable $ignored) {
            return 300;
        }
    }

    /**
     * 将下载成功的文件幂等同步写入附件表
     *
     * @param array $downloaderData 下载文件元数据
     * @return void
     */
    private static function syncDownloadedAttachment(array $downloaderData): void
    {
        $fileHash = (string)($downloaderData['file_hash'] ?? '');
        if ($fileHash !== '') {
            $existing = AttachmentModel::where('hash', $fileHash)->find();
            if ($existing) {
                return;
            }
        }

        $attachment = new AttachmentModel();
        $attachment->driver = AttachmentModel::DRIVER_LOCAL;
        $attachment->module = (string)($downloaderData['module'] ?? '');
        $attachment->filename = (string)($downloaderData['file_name'] ?? '');
        $attachment->filepath = (string)($downloaderData['file_path'] ?? '');
        $attachment->fileurl = (string)($downloaderData['file_url'] ?? '');
        $attachment->filethumb = (string)($downloaderData['file_thumb'] ?? '');
        $attachment->filesize = intval($downloaderData['file_size'] ?? 0);
        $attachment->fileext = (string)($downloaderData['file_ext'] ?? '');
        $attachment->upload_ip = substr((string)(request()->ip() ?: ($_SERVER['REMOTE_ADDR'] ?? '')), 0, 16);
        $attachment->user_type = AttachmentModel::USER_TYPE_ADMIN;
        $attachment->user_id = 0;
        $attachment->hash = $fileHash;
        if ($attachment->save() === false) {
            throw new \RuntimeException('保存附件记录失败');
        }
    }

    /**
     * 按执行归属令牌将仍处于 STATE_PROCESSING 的任务安全更新为 STATE_FAIL
     *
     * @param int $downloaderId 下载任务ID
     * @param string $executionToken 执行归属令牌
     * @param int $startTime 开始时间戳
     * @param string $reason 失败原因
     * @param \Throwable|null $writeError 输出写库过程中捕获的异常
     * @return bool 是否成功更新至少 1 条记录
     */
    private static function markProcessingTaskFailed(
        int $downloaderId,
        string $executionToken,
        int $startTime,
        string $reason,
        ?\Throwable &$writeError = null
    ): bool {
        $writeError = null;
        $endTime = time();
        try {
            $affected = (new DownloaderModel())
                ->where('downloader_id', '=', $downloaderId)
                ->where('downloader_state', '=', DownloaderModel::STATE_PROCESSING)
                ->where('downloader_result', '=', $executionToken)
                ->update([
                    'downloader_state' => DownloaderModel::STATE_FAIL,
                    'downloader_result' => self::formatResultMessage($reason),
                    'process_end_time' => $endTime,
                    'downloader_duration' => max(1, $endTime - $startTime),
                    'update_time' => $endTime,
                ]);
            return $affected > 0;
        } catch (\Throwable $e) {
            $writeError = $e;
            try {
                Log::error('[downloader] 标记处理中任务失败异常(downloader_id=' . $downloaderId . '): ' . $e->getMessage());
            } catch (\Throwable $ignored) {
            }
            return false;
        }
    }

    /**
     * 截断并格式化结果消息以适配字段长度限制
     *
     * @param string $message 原始消息
     * @param int $maxChars 最大字符数
     * @return string
     */
    private static function formatResultMessage(string $message, int $maxChars = 255): string
    {
        return mb_substr(trim($message), 0, $maxChars, 'UTF-8');
    }

    /**
     * 重启失败任务
     * @param int $downloader_id
     * @return array
     */
    static function retryDownloaderTask(int $downloader_id = 0): array
    {
        $DownloaderModel = new DownloaderModel();
        $downloader = $DownloaderModel
            ->where('downloader_id', '=', $downloader_id)
            ->where('downloader_state', '=', DownloaderModel::STATE_FAIL)
            ->findOrEmpty();
        if ($downloader->isEmpty()) {
            return self::createReturn(false, '', '该任务不需要重启');
        }
        $downloader->downloader_state = DownloaderModel::STATE_WAIT;
        $downloader->downloader_implement_num += 1;
        $downloader->downloader_next_implement_time = time();
        $downloader->downloader_result = '';
        $downloader->downloader_duration = 0;
        $downloader->process_start_time = 0;
        $downloader->process_end_time = 0;
        $downloader->save();
        Queue::push(ImplementDownloaderTaskJob::class, [
            'downloader_id' => $downloader_id
        ], 'downloader');
        return self::createReturn(true, [], '下载任务已重启');
    }

    /**
     * 使下载任务失败
     * @param $downloader_id
     * @param string $faild_msg
     * @return array
     */
    static function faildDownloadTask($downloader_id, $faild_msg = '')
    {
        $DownloaderModel = new DownloaderModel();
        $downloader = $DownloaderModel
            ->where('downloader_id', '=', $downloader_id)
            ->findOrEmpty();
        if ($downloader->isEmpty()) {
            return self::createReturn(false, '', '找不到任务');
        }
        $downloader->downloader_state = DownloaderModel::STATE_FAIL;
        $downloader->downloader_result = $faild_msg;
        $downloader->save();
        return self::createReturn(true, [], '下载任务已失败');
    }
}