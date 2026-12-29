<?php
/**
 * 计划任务公共调度服务
 */

namespace app\common\service\cron;

use think\facade\Config;
use think\facade\Db;
use think\facade\Log;
use app\common\cronscript\CronScript;
use app\common\libs\helper\DbConnectionHelper;
use app\common\model\cron\CronConfigModel;
use app\common\model\cron\CronLogModel;
use app\common\model\cron\CronModel;
use app\common\model\cron\CronSchedulingLogModel;
use app\common\service\BaseService;

/**
 * 计划任务调度服务
 */
class CronService extends BaseService
{
    const STATUS_DISABLED = 'disabled';
    const STATUS_INVALID_SECRET = 'invalid_secret';
    const STATUS_LOCKED = 'locked';
    const STATUS_LOCK_ERROR = 'lock_error';
    const STATUS_FINISHED = 'finished';

    /**
     * 执行一轮计划任务调度
     *
     * @param array $options 调度参数：
     *                       - check_secret (bool): 是否校验调度私钥，默认 false
     *                       - secret_key (string): 请求传入的调度私钥，默认 ''
     *                       - unlimited_time (bool): 是否解除脚本超时并忽略客户端断开，默认 false
     *                       - on_progress (callable|null): 调度进度回调 function(string $message): void
     *                       - now (int|null): 可选固定调度基准时间戳，默认 null（使用实时 time()）
     * @return array 统一返回结构，data 中包含 reason、used_time、elapsed_time、total_amount、error_amount
     */
    public static function runScheduler(array $options = []): array
    {
        $cronConfig = CronConfigModel::column('value', 'key');
        // 判断计划任务是否关闭
        if (($cronConfig[CronConfigModel::KEY_ENABLE_CRON] ?? '') != CronConfigModel::ENABLE_YES) {
            return self::createReturn(false, [
                'reason' => self::STATUS_DISABLED,
                'used_time' => 0,
                'elapsed_time' => 0,
                'total_amount' => 0,
                'error_amount' => 0,
            ], '计划任务功能已关闭');
        }

        // 可选密钥检测（Web 入口启用）
        if (!empty($options['check_secret'])) {
            $expectedSecretRaw = $cronConfig[CronConfigModel::KEY_ENABLE_SECRET_KEY] ?? '';
            $providedSecretRaw = $options['secret_key'] ?? '';
            if (
                !is_string($expectedSecretRaw)
                || !is_string($providedSecretRaw)
                || self::isBlankSecretKey($expectedSecretRaw)
                || !hash_equals($expectedSecretRaw, $providedSecretRaw)
            ) {
                return self::createReturn(false, [
                    'reason' => self::STATUS_INVALID_SECRET,
                    'used_time' => 0,
                    'elapsed_time' => 0,
                    'total_amount' => 0,
                    'error_amount' => 0,
                ], 'Secret key invalidated');
            }
        }

        // 使用 flock 非阻塞排他锁，避免进程异常退出后残留锁文件导致永久停摆
        $lockfile = self::getLockFilePath();
        $lockDir = dirname($lockfile);
        if (!is_dir($lockDir) && !@mkdir($lockDir, 0777, true) && !is_dir($lockDir)) {
            Log::error('Cron lock directory unavailable: ' . $lockDir);
            return self::createReturn(false, [
                'reason' => self::STATUS_LOCK_ERROR,
                'used_time' => 0,
                'elapsed_time' => 0,
                'total_amount' => 0,
                'error_amount' => 0,
            ], 'Cron lock file unavailable');
        }
        $lockHandle = @fopen($lockfile, 'c+');
        if ($lockHandle === false && is_file($lockfile)) {
            // 跨系统账号（如 CLI 先以 0644 创建锁文件，Web 进程无写权限）时，只读句柄在 Linux 下仍可执行 flock 排他锁
            $lockHandle = @fopen($lockfile, 'rb');
        }
        if (!is_resource($lockHandle)) {
            Log::error('Cron lock file unavailable: ' . $lockfile);
            return self::createReturn(false, [
                'reason' => self::STATUS_LOCK_ERROR,
                'used_time' => 0,
                'elapsed_time' => 0,
                'total_amount' => 0,
                'error_amount' => 0,
            ], 'Cron lock file unavailable');
        }
        $wouldBlock = 0;
        if (!flock($lockHandle, LOCK_EX | LOCK_NB, $wouldBlock)) {
            fclose($lockHandle);
            if ((int) $wouldBlock === 1) {
                return self::createReturn(false, [
                    'reason' => self::STATUS_LOCKED,
                    'used_time' => 0,
                    'elapsed_time' => 0,
                    'total_amount' => 0,
                    'error_amount' => 0,
                ], 'Cron is Locked');
            }
            Log::error('Cron lock acquire failed (would_block=' . $wouldBlock . '): ' . $lockfile);
            return self::createReturn(false, [
                'reason' => self::STATUS_LOCK_ERROR,
                'used_time' => 0,
                'elapsed_time' => 0,
                'total_amount' => 0,
                'error_amount' => 0,
            ], 'Cron lock file unavailable');
        }

        $progressCallback = isset($options['on_progress']) && is_callable($options['on_progress'])
            ? $options['on_progress']
            : null;

        try {
            if (!empty($options['unlimited_time'])) {
                set_time_limit(0);
                ignore_user_abort(true);
            }

            $fixedNow = isset($options['now']) && is_int($options['now']) ? $options['now'] : null;
            $startTime = $fixedNow ?? time();
            $cronCount = 0;
            $errorCount = 0;
            $processedCronIds = [];

            // 调度前先兜底回收因 SIGKILL/OOM 等原因永久滞留在 RESULT_PROCESSING 的历史日志
            try {
                self::recoverStaleProcessingLogs($fixedNow);
            } catch (\Throwable $recoverEx) {
                Log::warning('Cron recover stale processing logs failed: ' . $recoverEx->getMessage());
            }

            $progressCallback = isset($options['on_progress']) && is_callable($options['on_progress'])
                ? $options['on_progress']
                : null;
            $notifyProgress = static function (string $message) use ($progressCallback): void {
                if ($progressCallback === null) {
                    return;
                }
                try {
                    $progressCallback($message);
                } catch (\Throwable $callbackEx) {
                    Log::warning('Cron progress callback failed: ' . $callbackEx->getMessage());
                }
            };

            while ($cron = self::getNextDueCron($processedCronIds, $fixedNow)) {
                $processedCronIds[] = $cron->cron_id;
                $cronCount++;

                try {
                    $taskNow = $fixedNow ?? time();
                    list($day, $hour, $minute) = array_pad(explode('-', (string) $cron->loop_daytime), 3, 0);
                    $nexttime = CronModel::getNextTime($cron->loop_type, $day, $hour, $minute, $taskNow);
                    $updateData = [
                        'modified_time' => $taskNow,
                        'next_time' => $nexttime,
                    ];
                    if ($nexttime > CronModel::MAX_NEXT_TIME) {
                        $updateData['next_time'] = CronModel::MAX_NEXT_TIME;
                        $updateData['isopen'] = CronModel::OPEN_STATUS_OFF;
                        Log::warning('Cron next_time overflowed uint32 range, disabled task cron_id=' . $cron->cron_id);
                    }

                    // 先推进下一次执行时间，防止单个任务执行耗时较长或失败时被重复调度（遇断线重连一次）
                    $cronConn = $cron->db()->getConnection();
                    DbConnectionHelper::executeWithReconnect($cronConn, function () use ($cron, $updateData) {
                        CronModel::where('cron_id', $cron->cron_id)->update($updateData);
                    });

                    $notifyProgress('Processing:' . $cron->cron_file);
                    $res = $cron->runAction($fixedNow);
                    $notifyProgress('Processed :' . $cron->cron_file);
                    if (empty($res['status'])) {
                        $errorCount++;
                    }
                } catch (\Throwable $taskException) {
                    $errorCount++;
                    $message = 'Task execution failed for cron_id=' . $cron->cron_id . ': ' . $taskException->getMessage();
                    Log::error($message);
                    $notifyProgress($message);
                }
            }

            $endTime = $fixedNow ?? time();
            $elapsedTime = max(0, $endTime - $startTime);
            $logUseTime = $elapsedTime <= 0 ? 1 : $elapsedTime;

            $schedulingLogModel = new CronSchedulingLogModel();
            $schedulingLogModel->start_time = $startTime;
            $schedulingLogModel->end_time = $endTime;
            $schedulingLogModel->use_time = $logUseTime;
            $schedulingLogModel->error_count = $errorCount;
            $schedulingLogModel->cron_count = $cronCount;
            DbConnectionHelper::executeWithReconnect($schedulingLogModel->db()->getConnection(), function () use ($schedulingLogModel) {
                $schedulingLogModel->save();
            });

            return self::createReturn(true, [
                'reason' => self::STATUS_FINISHED,
                'used_time' => $logUseTime,
                'elapsed_time' => $elapsedTime,
                'total_amount' => $cronCount,
                'error_amount' => $errorCount,
            ], 'Cron status: finish');
        } finally {
            // 释放文件锁并关闭句柄（不删除锁文件以免造成 inode 竞态）
            if (is_resource($lockHandle)) {
                flock($lockHandle, LOCK_UN);
                fclose($lockHandle);
            }
        }
    }

    /**
     * 获取计划任务调度锁文件路径（Web 多应用与 CLI 入口共享根 runtime 目录下同一把锁）
     *
     * @return string
     */
    public static function getLockFilePath(): string
    {
        return root_path('runtime') . 'cron.lock';
    }

    /**
     * 回收超时滞留的 RESULT_PROCESSING 计划任务日志（兜底 SIGKILL / OOM 导致的永久执行中状态）
     * 使用原生 Db::table() 读取整数 start_time，避免 Model timestamp 类型转换干扰差值计算
     *
     * @param int|null $now            可选基准时间戳，默认使用实时 time()
     * @param int|null $timeoutSeconds 可选超时阈值（秒），默认读取 config('cron.stale_processing_timeout', 3600)
     * @return int 实际回收条数
     */
    public static function recoverStaleProcessingLogs(?int $now = null, ?int $timeoutSeconds = null): int
    {
        $rawTimeout = $timeoutSeconds !== null
            ? $timeoutSeconds
            : Config::get('cron.stale_processing_timeout', 3600);
        $parsedTimeout = (is_int($rawTimeout) || is_string($rawTimeout))
            ? filter_var($rawTimeout, FILTER_VALIDATE_INT)
            : false;
        $timeout = $parsedTimeout === false ? 3600 : max(60, (int) $parsedTimeout);

        $currentTime = $now ?? time();
        $cutoff = $currentTime - $timeout;
        $activeIds = CronModel::getActiveProcessingLogIds();
        $tableName = CronLogModel::getTable();
        $batchSize = 500;
        $lastId = 0;
        $recovered = 0;
        $msg = sprintf('任务执行超过 %d 秒未结束，判定为异常中断（进程可能被强杀或 OOM）', $timeout);

        while (true) {
            $query = Db::table($tableName)
                ->field('id, start_time')
                ->where('id', '>', $lastId)
                ->where('result', CronLogModel::RESULT_PROCESSING)
                ->where('start_time', '>', 0)
                ->where('start_time', '<=', $cutoff);
            if (!empty($activeIds)) {
                $query->whereNotIn('id', $activeIds);
            }
            $rows = $query->order('id', 'asc')->limit($batchSize)->select()->toArray();
            if (empty($rows)) {
                break;
            }

            foreach ($rows as $row) {
                $id = (int) ($row['id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                $lastId = $id;
                $startTime = (int) ($row['start_time'] ?? 0);
                $useTime = min(2147483647, max(1, ($currentTime - $startTime) * 1000));
                $affected = (int) Db::table($tableName)
                    ->where('id', $id)
                    ->where('result', CronLogModel::RESULT_PROCESSING)
                    ->update([
                        'end_time' => $currentTime,
                        'result' => CronLogModel::RESULT_FAIL,
                        'use_time' => $useTime,
                        'result_msg' => $msg,
                    ]);
                if ($affected > 0) {
                    $recovered += $affected;
                }
            }

            if (count($rows) < $batchSize) {
                break;
            }
        }

        return $recovered;
    }

    /**
     * 获取下一条待执行的已开启计划任务
     *
     * @param array    $excludeCronIds 本轮已处理过的任务 ID 列表，防止遗漏小 ID 任务或更新失败时死循环
     * @param int|null $now            基准时间戳，默认当前时间
     * @return CronModel|null
     */
    private static function getNextDueCron(array $excludeCronIds = [], ?int $now = null): ?CronModel
    {
        $conn = (new CronModel())->db()->getConnection();
        return DbConnectionHelper::executeWithReconnect($conn, function () use ($excludeCronIds, $now) {
            $query = CronModel::where([
                ['isopen', '=', CronModel::OPEN_STATUS_ON],
                ['next_time', '<=', $now ?? time()],
            ]);
            if (!empty($excludeCronIds)) {
                $query->where('cron_id', 'not in', $excludeCronIds);
            }
            $cron = $query->order(['next_time' => 'ASC', 'cron_id' => 'ASC'])->find();
            return $cron instanceof CronModel ? $cron : null;
        });
    }

    /**
     * 去除调度密钥首尾的 ASCII 及 Unicode 空白/控制字符
     *
     * @param string $secret 原始密钥
     * @return string
     */
    public static function trimSecretKey(string $secret): string
    {
        $trimmed = preg_replace('/^[\s\p{Z}\p{Cc}\x{FEFF}\x{200B}-\x{200D}\x{2060}]+|[\s\p{Z}\p{Cc}\x{FEFF}\x{200B}-\x{200D}\x{2060}]+$/u', '', $secret);
        return is_string($trimmed) ? $trimmed : trim($secret);
    }

    /**
     * 判断调度密钥是否为空或仅包含空白字符
     *
     * @param string $secret 密钥字符串
     * @return bool
     */
    public static function isBlankSecretKey(string $secret): bool
    {
        return self::trimSecretKey($secret) === '';
    }

    /**
     * 规范化计划任务脚本类名
     *
     * @param string $class 原始类名
     * @return string
     */
    public static function normalizeCronClass(string $class): string
    {
        return ltrim(trim($class), '\\');
    }

    /**
     * 扫描所有模块 cronscript 目录下的合法计划任务脚本类白名单
     *
     * @return array
     */
    public static function getAllowedCronFiles(): array
    {
        $moduleDirs = glob(base_path() . '*', GLOB_ONLYDIR);
        if (!is_array($moduleDirs)) {
            return [];
        }

        $cronFileList = [];
        foreach ($moduleDirs as $moduleDir) {
            $module = strtolower(basename($moduleDir));
            $cronscriptDir = $moduleDir . DIRECTORY_SEPARATOR . 'cronscript';
            if (!is_dir($cronscriptDir)) {
                continue;
            }
            $files = glob($cronscriptDir . DIRECTORY_SEPARATOR . '*.php');
            if (!is_array($files)) {
                continue;
            }
            foreach ($files as $filePath) {
                $className = pathinfo($filePath, PATHINFO_FILENAME);
                if ($className === '' || $className === 'CronScript') {
                    continue;
                }
                $fqcn = 'app\\' . $module . '\\cronscript\\' . $className;
                if (self::isValidCronClass($fqcn, false)) {
                    $cronFileList[$fqcn] = true;
                }
            }
        }

        $result = array_keys($cronFileList);
        sort($result);
        return $result;
    }

    /**
     * 校验计划任务脚本类是否继承自 CronScript 基类且可实例化
     *
     * @param string $class            计划任务类名
     * @param bool   $requireWhitelist 是否同时要求命中模块 cronscript 目录白名单
     * @return bool
     */
    public static function isValidCronClass(string $class, bool $requireWhitelist = false): bool
    {
        $normalized = self::normalizeCronClass($class);
        if ($normalized === '' || !class_exists($normalized)) {
            return false;
        }
        if (!is_subclass_of($normalized, CronScript::class)) {
            return false;
        }
        try {
            $ref = new \ReflectionClass($normalized);
            if ($ref->isAbstract()) {
                return false;
            }
        } catch (\ReflectionException $e) {
            return false;
        }

        $module = $normalized::REQUIRED_MODULE;
        if ($module !== '' && !Db::name('module')->where('module', ucfirst($module))->value('module')) {
            return false;
        }

        if ($requireWhitelist && !in_array($normalized, self::getAllowedCronFiles(), true)) {
            return false;
        }

        return true;
    }
}
