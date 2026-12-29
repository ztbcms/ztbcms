<?php
/**
 * Author: cycle_3
 */

namespace app\downloader\service;

use app\admin\service\AdminConfigService;
use app\common\model\upload\AttachmentModel;
use app\common\service\BaseService;
use app\downloader\job\ImplementDownloaderTaskJob;
use app\downloader\libs\DownloaderTool;
use app\downloader\libs\SsrfGuard;
use app\downloader\model\DownloaderModel;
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
     * 对外展示与入库使用的固定入队失败提示（避免泄露底层连接或异常敏感信息）
     */
    private const ENQUEUE_FAIL_MESSAGE = '任务入队失败，请稍后重试';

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
     *
     * @param string $url              目标下载 URL
     * @param bool   $allowRetryOnFail 命中已有失败记录时是否允许触发重试（默认 true 兼容存量调用）
     * @return array
     */
    static function createDownloaderTask(string $url = '', bool $allowRetryOnFail = true)
    {
        $url = trim($url);
        $guardRes = SsrfGuard::validateUrl($url);
        if (empty($guardRes['status'])) {
            return self::createReturn(false, '', '参数异常：' . ($guardRes['msg'] ?? 'url格式错误'));
        }
        // 使用 SsrfGuard 规范化后的 URL 计算 hash 并入库，避免大小写主机/默认端口/相对路径等造成等效 URL 重复建单
        $canonicalUrl = trim((string) ($guardRes['data']['url'] ?? $url));
        $url_hash = md5($canonicalUrl);
        $DownloaderModel = new DownloaderModel();
        $downloader_record = $DownloaderModel->where('downloader_url_hash', '=', $url_hash)->find();
        if (empty($downloader_record)) {
            // 未下载
            $now = time();
            $enqueueToken = self::generateEnqueueToken();
            try {
                $downloader_id = intval($DownloaderModel->insertGetId([
                    'downloader_url' => $canonicalUrl,
                    'downloader_url_hash' => $url_hash,
                    'downloader_state' => DownloaderModel::STATE_WAIT,
                    'downloader_result' => $enqueueToken,
                    'create_time' => $now,
                    'update_time' => $now,
                ]));
            } catch (\Throwable $e) {
                if (self::isDuplicateKeyException($e)) {
                    $existingRecord = (new DownloaderModel())->where('downloader_url_hash', '=', $url_hash)->find();
                    if (!empty($existingRecord)) {
                        return self::handleExistingDownloaderRecord($existingRecord, $allowRetryOnFail);
                    }
                    return self::createReturn(false, '', '下载任务已并发变更，请稍后重试');
                }
                throw $e;
            }
            if ($downloader_id <= 0) {
                return self::createReturn(false, '', '创建下载任务失败');
            }
            $enqueueRes = self::enqueueDownloaderTask($downloader_id);
            if (empty($enqueueRes['status'])) {
                $errorMsg = self::ENQUEUE_FAIL_MESSAGE;
                self::rollbackWaitingState($downloader_id, $enqueueToken, [
                    'downloader_state' => DownloaderModel::STATE_FAIL,
                    'downloader_result' => self::formatResultMessage($errorMsg),
                    'update_time' => time(),
                ]);
                return self::createReturn(false, [
                    'downloader_id' => $downloader_id
                ], $errorMsg);
            }
            self::clearEnqueueToken($downloader_id, $enqueueToken);
            return self::createReturn(true, [
                'downloader_id' => $downloader_id
            ], '下载任务创建成功');
        }

        return self::handleExistingDownloaderRecord($downloader_record, $allowRetryOnFail);
    }

    /**
     * 处理已存在相同 URL Hash 的下载记录（失败重试或复用既有状态）
     *
     * @param DownloaderModel $downloader_record 已有下载记录
     * @param bool            $allowRetryOnFail  是否允许触发失败记录重试
     * @return array
     */
    private static function handleExistingDownloaderRecord(DownloaderModel $downloader_record, bool $allowRetryOnFail): array
    {
        $downloader_id = intval($downloader_record->downloader_id);
        $downloader_state = intval($downloader_record->downloader_state);
        // 下载失败,失败重试
        if ($downloader_state == DownloaderModel::STATE_FAIL) {
            if (!$allowRetryOnFail) {
                return self::createReturn(false, [
                    'downloader_id' => $downloader_id
                ], '该下载任务已存在失败记录，无权触发重试');
            }
            $enqueueToken = self::generateEnqueueToken();
            $prevStartTime = 0;
            $prevEndTime = 0;
            $lockedRecord = null;
            $transitioned = false;

            Db::transaction(function () use (
                $downloader_id,
                $enqueueToken,
                &$prevStartTime,
                &$prevEndTime,
                &$lockedRecord,
                &$transitioned
            ) {
                $locked = (new DownloaderModel())
                    ->where('downloader_id', '=', $downloader_id)
                    ->lock(true)
                    ->find();
                if (!$locked) {
                    return;
                }
                $lockedRecord = $locked;
                if (intval($locked->downloader_state) !== DownloaderModel::STATE_FAIL) {
                    return;
                }
                $prevStartTime = intval($locked->process_start_time);
                $prevEndTime = intval($locked->process_end_time);
                $affected = (new DownloaderModel())
                    ->where([
                        ['downloader_id', '=', $downloader_id],
                        ['downloader_state', '=', DownloaderModel::STATE_FAIL],
                    ])
                    ->update([
                        'downloader_state' => DownloaderModel::STATE_WAIT,
                        'downloader_result' => $enqueueToken,
                        'process_start_time' => 0,
                        'process_end_time' => 0,
                        'update_time' => time(),
                    ]);
                $transitioned = $affected > 0;
            });

            if (!$transitioned) {
                if ($lockedRecord) {
                    return self::resolveNonFailExistingState($lockedRecord);
                }
                return self::createReturn(false, [
                    'downloader_id' => $downloader_id
                ], '状态异常，请开发人员检查');
            }
            $enqueueRes = self::enqueueDownloaderTask($downloader_id);
            if (empty($enqueueRes['status'])) {
                $errorMsg = self::ENQUEUE_FAIL_MESSAGE;
                self::rollbackWaitingState($downloader_id, $enqueueToken, [
                    'downloader_state' => DownloaderModel::STATE_FAIL,
                    'process_start_time' => $prevStartTime,
                    'process_end_time' => $prevEndTime,
                    'downloader_result' => self::formatResultMessage($errorMsg),
                    'update_time' => time(),
                ]);
                return self::createReturn(false, [
                    'downloader_id' => $downloader_id
                ], $errorMsg);
            }
            self::clearEnqueueToken($downloader_id, $enqueueToken);
            return self::createReturn(true, [
                'downloader_id' => $downloader_id
            ], '下载任务创建成功');
        }

        return self::resolveNonFailExistingState($downloader_record);
    }

    /**
     * 判断数据库异常是否为唯一索引/主键冲突（兼容 MySQL 1062 与 SQLite UNIQUE constraint，避免误匹配非空/外键约束）
     *
     * @param \Throwable $e 异常对象
     * @return bool
     */
    public static function isDuplicateKeyException(\Throwable $e): bool
    {
        $current = $e;
        while ($current !== null) {
            if ($current instanceof \PDOException && is_array($current->errorInfo ?? null)) {
                $driverCode = (int) ($current->errorInfo[1] ?? 0);
                // MySQL 1062 (ER_DUP_ENTRY)
                if ($driverCode === 1062) {
                    return true;
                }
            }
            $msg = (string) $current->getMessage();
            if (
                stripos($msg, 'Duplicate entry') !== false
                || stripos($msg, 'UNIQUE constraint failed') !== false
                || preg_match('/Integrity constraint violation:\s*1062\b/i', $msg) === 1
            ) {
                return true;
            }
            $current = $current->getPrevious();
        }
        return false;
    }

    /**
     * 判断下载失败消息是否属于可重试的瞬态故障（网络抖动、DNS 临时失败、超时、408/429/5xx、临时落盘 I/O 异常）
     *
     * 确定性错误（如 404/403/400、内网/保留 IP SSRF 拦截、MIME/扩展名不匹配、文件大小超限）返回 false，避免无效队列重试。
     *
     * @param string $message 下载失败提示信息
     * @return bool
     */
    public static function isRetryableDownloadFailure(string $message): bool
    {
        $msg = trim($message);
        if ($msg === '') {
            return true;
        }
        if (stripos($msg, 'CURL Error:') === 0) {
            return true;
        }
        if (preg_match('/^HTTP Error:\s*(\d{3})\b/i', $msg, $matches) === 1) {
            $statusCode = (int) $matches[1];
            return $statusCode === 408 || $statusCode === 429 || ($statusCode >= 500 && $statusCode <= 599);
        }
        $retryableKeywords = [
            '域名解析失败',
            '文件下载不完整',
            '文件写入失败',
            '文件写入不完整',
            '文件保存失败',
            '创建临时文件失败',
            '创建下载目录失败',
            '文件读取失败',
            '计算文件校验和失败',
        ];
        foreach ($retryableKeywords as $keyword) {
            if (strpos($msg, $keyword) !== false) {
                return true;
            }
        }
        return false;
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
            $rawRetryable = is_array($downloaderRes['data'] ?? null) && array_key_exists('retryable', $downloaderRes['data'])
                ? (bool) $downloaderRes['data']['retryable']
                : self::isRetryableDownloadFailure($failMsg);
            return self::createReturn(false, [
                'retryable' => $rawRetryable,
            ], $failMsg);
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
        $attachment->upload_ip = substr((string)(request()->ip() ?: ($_SERVER['REMOTE_ADDR'] ?? '')), 0, 45);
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
        $enqueueToken = self::generateEnqueueToken();
        $snapshot = [];
        $transitioned = false;

        Db::transaction(function () use ($downloader_id, $enqueueToken, &$snapshot, &$transitioned) {
            $downloader = (new DownloaderModel())
                ->where('downloader_id', '=', $downloader_id)
                ->where('downloader_state', '=', DownloaderModel::STATE_FAIL)
                ->lock(true)
                ->findOrEmpty();
            if ($downloader->isEmpty()) {
                return;
            }
            $prevImplementNum = intval($downloader->downloader_implement_num);
            $snapshot = [
                'downloader_state' => DownloaderModel::STATE_FAIL,
                'downloader_implement_num' => $prevImplementNum,
                'downloader_next_implement_time' => intval($downloader->downloader_next_implement_time),
                'downloader_duration' => intval($downloader->downloader_duration),
                'process_start_time' => intval($downloader->process_start_time),
                'process_end_time' => intval($downloader->process_end_time),
            ];
            $now = time();
            $affected = (new DownloaderModel())
                ->where('downloader_id', '=', $downloader_id)
                ->where('downloader_state', '=', DownloaderModel::STATE_FAIL)
                ->update([
                    'downloader_state' => DownloaderModel::STATE_WAIT,
                    'downloader_implement_num' => $prevImplementNum + 1,
                    'downloader_next_implement_time' => $now,
                    'downloader_result' => $enqueueToken,
                    'downloader_duration' => 0,
                    'process_start_time' => 0,
                    'process_end_time' => 0,
                    'update_time' => $now,
                ]);
            $transitioned = $affected > 0;
        });

        if (!$transitioned) {
            return self::createReturn(false, '', '该任务不需要重启');
        }

        $enqueueRes = self::enqueueDownloaderTask($downloader_id);
        if (empty($enqueueRes['status'])) {
            $errorMsg = self::ENQUEUE_FAIL_MESSAGE;
            $snapshot['downloader_result'] = self::formatResultMessage($errorMsg);
            $snapshot['update_time'] = time();
            self::rollbackWaitingState($downloader_id, $enqueueToken, $snapshot);
            return self::createReturn(false, ['downloader_id' => $downloader_id], $errorMsg);
        }
        self::clearEnqueueToken($downloader_id, $enqueueToken);
        return self::createReturn(true, [], '下载任务已重启');
    }

    /**
     * 处理已有非失败状态下载记录的返回响应
     *
     * @param DownloaderModel $downloaderRecord 下载记录
     * @return array
     */
    private static function resolveNonFailExistingState(DownloaderModel $downloaderRecord): array
    {
        $downloaderId = intval($downloaderRecord->downloader_id);
        $downloaderState = intval($downloaderRecord->downloader_state);
        if ($downloaderState == DownloaderModel::STATE_SUCCESS) {
            return self::createReturn(true, [
                'downloader_id' => $downloaderId
            ], '已下载');
        }
        if ($downloaderState == DownloaderModel::STATE_PROCESSING || $downloaderState == DownloaderModel::STATE_WAIT) {
            return self::createReturn(true, [
                'downloader_id' => $downloaderId
            ], '下载中,请稍候');
        }
        return self::createReturn(false, [
            'downloader_id' => $downloaderId
        ], '状态异常，请开发人员检查');
    }

    /**
     * 将下载任务投递至消息队列
     *
     * @param int $downloaderId 下载任务ID
     * @return array
     */
    private static function enqueueDownloaderTask(int $downloaderId): array
    {
        try {
            $pushRes = Queue::push(ImplementDownloaderTaskJob::class, [
                'downloader_id' => $downloaderId
            ], 'downloader');
        } catch (\Throwable $e) {
            Log::error('[downloader] 任务入队失败(downloader_id=' . $downloaderId . '): ' . $e->getMessage());
            return self::createReturn(false, null, self::ENQUEUE_FAIL_MESSAGE);
        }

        if ($pushRes === false || $pushRes === null) {
            Log::warning('[downloader] 任务入队返回空值或失败(downloader_id=' . $downloaderId . ')');
            return self::createReturn(false, null, self::ENQUEUE_FAIL_MESSAGE);
        }

        return self::createReturn(true, ['job_id' => $pushRes], 'ok');
    }

    /**
     * 生成单次入队尝试的唯一令牌，防止并发交错下旧回滚覆盖新一轮投递状态
     *
     * @return string
     */
    private static function generateEnqueueToken(): string
    {
        return '__enqueue_token:' . bin2hex(random_bytes(8));
    }

    /**
     * 入队成功后清理仍在 STATE_WAIT 的临时入队令牌
     *
     * @param int $downloaderId 下载任务ID
     * @param string $enqueueToken 入队令牌
     * @return void
     */
    private static function clearEnqueueToken(int $downloaderId, string $enqueueToken): void
    {
        try {
            (new DownloaderModel())
                ->where('downloader_id', '=', $downloaderId)
                ->where('downloader_state', '=', DownloaderModel::STATE_WAIT)
                ->where('downloader_result', '=', $enqueueToken)
                ->update(['downloader_result' => '']);
        } catch (\Throwable $e) {
            Log::warning('[downloader] 清理入队令牌异常(downloader_id=' . $downloaderId . '): ' . $e->getMessage());
        }
    }

    /**
     * 入队失败时按 STATE_WAIT 与当前入队令牌精确匹配回滚状态，避免覆盖新一轮重试或已开始执行的记录
     *
     * @param int $downloaderId 下载任务ID
     * @param string $enqueueToken 入队令牌
     * @param array $restoreData 回滚字段
     * @return void
     */
    private static function rollbackWaitingState(int $downloaderId, string $enqueueToken, array $restoreData): void
    {
        try {
            (new DownloaderModel())
                ->where('downloader_id', '=', $downloaderId)
                ->where('downloader_state', '=', DownloaderModel::STATE_WAIT)
                ->where('downloader_result', '=', $enqueueToken)
                ->update($restoreData);
        } catch (\Throwable $e) {
            Log::error('[downloader] 回滚入队失败状态异常(downloader_id=' . $downloaderId . '): ' . $e->getMessage());
        }
    }

    /**
     * 使下载任务失败
     *
     * @param int|string $downloader_id 下载任务ID
     * @param string $faild_msg 失败原因
     * @param int|null $expectedProcessStartTime 期望匹配的开始时间戳（传入时按超时快照执行原子校验）
     * @param string|null $expectedResult 期望匹配的当前结果/执行令牌（传入时防止覆盖已被接管或已完成的任务）
     * @return array
     */
    static function faildDownloadTask(
        $downloader_id,
        $faild_msg = '',
        ?int $expectedProcessStartTime = null,
        ?string $expectedResult = null
    ) {
        $downloaderId = intval($downloader_id);
        $formattedMsg = self::formatResultMessage((string)$faild_msg);
        $now = time();

        if ($expectedProcessStartTime !== null || $expectedResult !== null) {
            $query = (new DownloaderModel())
                ->where('downloader_id', '=', $downloaderId)
                ->where('downloader_state', '=', DownloaderModel::STATE_PROCESSING);
            if ($expectedProcessStartTime !== null) {
                $query->where('process_start_time', '=', $expectedProcessStartTime);
            }
            if ($expectedResult !== null) {
                $query->where('downloader_result', '=', $expectedResult);
            }
            $affected = $query->update([
                'downloader_state' => DownloaderModel::STATE_FAIL,
                'downloader_result' => $formattedMsg,
                'process_end_time' => $now,
                'downloader_duration' => $expectedProcessStartTime !== null && $expectedProcessStartTime > 0
                    ? max(1, $now - $expectedProcessStartTime)
                    : 0,
                'update_time' => $now,
            ]);
            if ($affected === 0) {
                return self::createReturn(false, '', '任务状态已变更，跳过超时失败标记');
            }
            return self::createReturn(true, [], '下载任务已失败');
        }

        $DownloaderModel = new DownloaderModel();
        $downloader = $DownloaderModel
            ->where('downloader_id', '=', $downloaderId)
            ->findOrEmpty();
        if ($downloader->isEmpty()) {
            return self::createReturn(false, '', '找不到任务');
        }
        $downloader->downloader_state = DownloaderModel::STATE_FAIL;
        $downloader->downloader_result = $formattedMsg;
        $downloader->process_end_time = $now;
        $downloader->update_time = $now;
        $downloader->save();
        return self::createReturn(true, [], '下载任务已失败');
    }
}