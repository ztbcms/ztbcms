<?php
/**
 * Author: cycle_3
 */

namespace app\downloader\service;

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
            $now = time();
            $enqueueToken = self::generateEnqueueToken();
            $downloader_id = intval($DownloaderModel->insertGetId([
                'downloader_url' => $url,
                'downloader_url_hash' => $url_hash,
                'downloader_state' => DownloaderModel::STATE_WAIT,
                'downloader_result' => $enqueueToken,
                'create_time' => $now,
                'update_time' => $now,
            ]));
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
        } else {
            // 已有下载记录
            $downloader_id = intval($downloader_record->downloader_id);
            $downloader_state = intval($downloader_record->downloader_state);
            // 下载失败,失败重试
            if ($downloader_state == DownloaderModel::STATE_FAIL) {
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
    }

    /**
     * 执行下载任务
     * @param int $downloader_id
     * @return array
     */
    static function implementDownloaderTask(int $downloader_id = 0)
    {
        $start_time = time();
        $DownloaderModel = new DownloaderModel();
        $downloader = $DownloaderModel->where([
            ['downloader_id', '=', $downloader_id],
            ['downloader_state', '<>', DownloaderModel::STATE_SUCCESS],
        ])->findOrEmpty();
        if ($downloader->isEmpty()) {
            return self::createReturn(false, null, '找不到下载任务');
        }
        if ($downloader->downloader_state !== DownloaderModel::STATE_WAIT) {
            return self::createReturn(false, $downloader, '下载状态异常，无法执行');
        }
        $res = $DownloaderModel->where([
            ['downloader_id', '=', $downloader_id],
            ['downloader_state', '=', DownloaderModel::STATE_WAIT],
        ])->update([
            'downloader_state' => DownloaderModel::STATE_PROCESSING,
            'downloader_result' => '',
            'process_start_time' => $start_time,
            'process_end_time' => 0,
        ]);
        // 避免重复操作
        if(!$res){
            return self::createReturn(false, $downloader, '下载状态异常，请稍候再试');
        }
        $downloader_url = $downloader->downloader_url;
        try {
            $downloaderRes = self::$fileDownloader !== null
                ? (self::$fileDownloader)($downloader_url, $downloader->file_name)
                : DownloaderTool::downloaderFile($downloader_url, $downloader->file_name);
            $downloaderData = $downloaderRes['data'];
            if ($downloaderRes['status']) {
                $updateData['downloader_state'] = DownloaderModel::STATE_SUCCESS;
                $updateData['file_name'] = $downloaderData['file_name'] ?? '';
                $updateData['file_path'] = $downloaderData['file_path'] ?? '';
                $updateData['file_url'] = $downloaderData['file_url'] ?? '';
                $updateData['file_thumb'] = $downloaderData['file_thumb'] ?? '';
                $updateData['file_hash'] = $downloaderData['file_hash'] ?? '';
                $updateData['file_size'] = $downloaderData['file_size'] ?? '';
                $updateData['file_ext'] = $downloaderData['file_ext'] ?? '';
            } else {
                $updateData['downloader_state'] = DownloaderModel::STATE_FAIL;
                $updateData['downloader_result'] = $downloaderRes['msg'];
            }
            $updateData['downloader_result'] = $downloaderRes['msg'];
        } catch (\Exception | \Error $exception) {
            $updateData['downloader_state'] = DownloaderModel::STATE_FAIL;
            $updateData['downloader_result'] = $exception->getMessage();
        }
        $updateData['process_end_time'] = time();
        $updateData['downloader_duration'] = $updateData['process_end_time'] - $start_time;
        if ($updateData['downloader_duration'] <= 0) {
            $updateData['downloader_duration'] = 1;
        }
        $DownloaderModel->where('downloader_id', '=', $downloader_id)
            ->update($updateData);

        if ($updateData['downloader_state'] == DownloaderModel::STATE_SUCCESS) {
            //文件下载成功的情况 ，将文件同步进入附件表, 默认为本地上传
            $attachment = AttachmentModel::where('hash', $downloaderData['file_hash'])->find();
            if (!$attachment) {
                $attachment = new AttachmentModel();
                $attachment->driver = 'Local';
                $attachment->module = $downloaderData['module'] ?? '';
                $attachment->filename = $downloaderData['file_name'] ?? '';
                $attachment->filepath = $downloaderData['file_path'] ?? '';
                $attachment->fileurl = $downloaderData['file_url'] ?? '';
                $attachment->filethumb = $downloaderData['file_thumb'] ?? '';
                $attachment->filesize = $downloaderData['file_size'] ?? 0;
                $attachment->fileext = $downloaderData['file_ext'] ?? '';
                $attachment->upload_ip = request()->ip() ?: ($_SERVER['REMOTE_ADDR'] ?? '');
                $attachment->user_type = 'admin';
                $attachment->user_id = 0;
                $attachment->hash = $downloaderData['file_hash'] ?? '';
                $attachment->save();
            }
        }
        return self::createReturn(true, [], '执行完成');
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