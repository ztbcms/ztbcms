<?php

namespace app\common\model\cron;


use app\common\libs\helper\DbConnectionHelper;
use app\common\service\cron\CronService;
use think\Model;

class CronModel extends Model
{
    protected $name = 'cron';
    protected $type
        = [
            'modified_time' => 'timestamp',
            'next_time' => 'timestamp'
        ];
    protected $pk = 'cron_id';
    const OPEN_STATUS_ON = 1;
    const OPEN_STATUS_OFF = 0;
    const MAX_NEXT_TIME = 4294967295;
    const MAX_RESULT_MSG_BYTES = 65535;

    /**
     * 判断计划任务脚本返回值是否显式表示执行失败
     * 兼容仅返回统计数组（不含 status 键）、true、字符串或空返回（null/''/[]）的既有脚本
     *
     * @param mixed $rawResult 脚本 run() 原始返回值
     * @return bool
     */
    public static function isFailureResult($rawResult): bool
    {
        if ($rawResult === false) {
            return true;
        }
        if (is_array($rawResult) && array_key_exists('status', $rawResult)) {
            return empty($rawResult['status']);
        }
        return false;
    }

    /**
     * 按最大字节数安全截断 UTF-8 字符串，避免保留不完整的多字节尾巴
     *
     * @param string $text     原始字符串
     * @param int    $maxBytes 最大字节数
     * @return string
     */
    private static function truncateUtf8Bytes(string $text, int $maxBytes): string
    {
        if ($maxBytes <= 0) {
            return '';
        }
        if (strlen($text) <= $maxBytes) {
            return $text;
        }

        $cut = substr($text, 0, $maxBytes);
        $len = strlen($cut);
        $contCount = 0;
        while ($contCount < 3 && $len > $contCount && (ord($cut[$len - 1 - $contCount]) & 0xC0) === 0x80) {
            $contCount++;
        }
        if ($len === $contCount) {
            return substr($cut, 0, $len - $contCount);
        }

        $leadPos = $len - 1 - $contCount;
        $lead = ord($cut[$leadPos]);
        if ($lead < 0x80) {
            $expectedLen = 1;
        } elseif (($lead & 0xE0) === 0xC0) {
            $expectedLen = 2;
        } elseif (($lead & 0xF0) === 0xE0) {
            $expectedLen = 3;
        } elseif (($lead & 0xF8) === 0xF0) {
            $expectedLen = 4;
        } else {
            return substr($cut, 0, $leadPos);
        }

        if ($len - $leadPos < $expectedLen) {
            return substr($cut, 0, $leadPos);
        }

        return $cut;
    }

    /**
     * 将字符串截断至 JSON 编码后不超过指定字节预算
     *
     * @param string $text            原始文本
     * @param int    $maxEncodedBytes json_encode($result) 允许的最大字节数
     * @param string $suffix          截断后缀
     * @return string
     */
    private static function fitStringToJsonBytes(string $text, int $maxEncodedBytes, string $suffix = '...'): string
    {
        $encodedFull = json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE);
        if (is_string($encodedFull) && strlen($encodedFull) <= $maxEncodedBytes) {
            return $text;
        }
        if ($maxEncodedBytes < 2) {
            return '';
        }

        $suffixJson = json_encode($suffix, JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($suffixJson) || strlen($suffixJson) > $maxEncodedBytes) {
            $suffix = '';
        }

        $sanitized = is_string($encodedFull) ? json_decode($encodedFull, true) : '';
        if (!is_string($sanitized)) {
            return '';
        }

        $low = 0;
        $high = strlen($sanitized);
        $best = '';
        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);
            $candidate = self::truncateUtf8Bytes($sanitized, $mid) . $suffix;
            $candidateJson = json_encode($candidate, JSON_INVALID_UTF8_SUBSTITUTE);
            if (is_string($candidateJson) && strlen($candidateJson) <= $maxEncodedBytes) {
                $best = $candidate;
                $low = $mid + 1;
            } else {
                $high = $mid - 1;
            }
        }

        return $best;
    }

    /**
     * 清理非法字节及四字节 UTF-8 字符并截断纯文本或异常消息至指定字节上限
     *
     * @param string $text     原始文本
     * @param int    $maxBytes 最大字节数
     * @return string
     */
    private static function truncatePlainMessage(string $text, int $maxBytes = self::MAX_RESULT_MSG_BYTES): string
    {
        $encoded = json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE);
        $validUtf8 = is_string($encoded) ? json_decode($encoded, true) : '';
        $safeText = is_string($validUtf8) ? $validUtf8 : '';
        $cleaned = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '?', $safeText);
        $normalized = is_string($cleaned) ? $cleaned : $safeText;

        if (strlen($normalized) <= $maxBytes) {
            return $normalized;
        }
        if ($maxBytes <= 3) {
            return self::truncateUtf8Bytes($normalized, $maxBytes);
        }

        return self::truncateUtf8Bytes($normalized, $maxBytes - 3) . '...';
    }

    /**
     * 序列化任务执行结果消息（保留四字节 ASCII 转义并严格控制在 65,535 字节内）
     *
     * @param mixed $payload   序列化数据
     * @param bool  $isFailure 是否失败
     * @return string
     */
    public static function encodeResultMessage($payload, bool $isFailure): string
    {
        if (is_string($payload)) {
            return self::truncatePlainMessage($payload, self::MAX_RESULT_MSG_BYTES);
        }

        $encoded = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
        if (is_string($encoded) && strlen($encoded) <= self::MAX_RESULT_MSG_BYTES) {
            return $encoded;
        }

        $base = [
            'status' => !$isFailure,
            'truncated' => true,
        ];
        if (is_array($payload) && array_key_exists('code', $payload) && is_scalar($payload['code'])) {
            $rawCode = $payload['code'];
            if (is_int($rawCode) || is_bool($rawCode) || (is_float($rawCode) && is_finite($rawCode))) {
                $base['code'] = $rawCode;
            } elseif (is_string($rawCode)) {
                $base['code'] = self::fitStringToJsonBytes($rawCode, 256);
            }
        }

        $rawMsg = (is_array($payload) && isset($payload['msg']) && is_scalar($payload['msg']))
            ? (string) $payload['msg']
            : ($encoded === false
                ? ($isFailure ? '任务执行失败（返回值序列化失败）' : '执行完成（返回值序列化失败）')
                : ($isFailure ? '任务执行失败（返回值超长已截断）' : '执行完成（返回值超长已截断）'));

        $skeleton = $base;
        $skeleton['msg'] = '';
        $skeletonJson = json_encode($skeleton, JSON_INVALID_UTF8_SUBSTITUTE);
        $overhead = is_string($skeletonJson) ? (strlen($skeletonJson) - 2) : 64;
        $msgBudget = max(2, self::MAX_RESULT_MSG_BYTES - $overhead);

        $base['msg'] = self::fitStringToJsonBytes($rawMsg, $msgBudget);
        $compactJson = json_encode($base, JSON_INVALID_UTF8_SUBSTITUTE);
        if (is_string($compactJson) && strlen($compactJson) <= self::MAX_RESULT_MSG_BYTES) {
            return $compactJson;
        }

        return $isFailure ? '{"status":false,"truncated":true}' : '{"status":true,"truncated":true}';
    }

    /**
     * 是否已注册进程退出兜底回调
     *
     * @var bool
     */
    private static bool $shutdownHandlerRegistered = false;

    /**
     * 当前进程内处于执行中状态的日志上下文，键为 cron_log.id
     *
     * @var array<int, array{start_ms:int}>
     */
    private static array $activeProcessingLogs = [];

    /**
     * 获取当前进程内仍在执行中的日志 ID 列表（供滞留回收排除）
     *
     * @return int[]
     */
    public static function getActiveProcessingLogIds(): array
    {
        return array_map('intval', array_keys(self::$activeProcessingLogs));
    }

    /**
     * 注册处于执行中的任务日志并在首次调用时挂接进程退出兜底处理器
     *
     * @param int $logId   日志主键 ID
     * @param int $startMs 开始毫秒时间戳
     * @return void
     */
    private static function registerProcessingLog(int $logId, int $startMs): void
    {
        if ($logId <= 0) {
            return;
        }
        self::$activeProcessingLogs[$logId] = ['start_ms' => $startMs];
        if (!self::$shutdownHandlerRegistered) {
            self::$shutdownHandlerRegistered = true;
            register_shutdown_function([self::class, 'finalizeInterruptedLogs']);
        }
    }

    /**
     * 净化兜底失败消息：修复非法 UTF-8、移除四字节字符并按字符边界安全截断
     *
     * @param string $rawMsg   原始错误文本
     * @param int    $maxBytes 最大字节数
     * @return string
     */
    private static function sanitizeFallbackMessage(string $rawMsg, int $maxBytes): string
    {
        $encoded = json_encode($rawMsg, JSON_INVALID_UTF8_SUBSTITUTE);
        $validUtf8 = is_string($encoded) ? json_decode($encoded, true) : '';
        if (!is_string($validUtf8)) {
            return 'Cron task failed';
        }

        $cleaned = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '?', $validUtf8);
        $safe = is_string($cleaned) ? $cleaned : $validUtf8;
        $truncated = self::truncateUtf8Bytes($safe, $maxBytes);
        if (preg_match('//u', $truncated) !== 1) {
            return 'Cron task failed';
        }

        return $truncated;
    }

    /**
     * 检测数据库连接当前是否处于未提交事务中
     *
     * @param mixed $connection ThinkORM 数据库连接实例
     * @return bool
     */
    private static function isConnectionInTransaction($connection): bool
    {
        return DbConnectionHelper::isInTransaction($connection);
    }

    /**
     * 原子回滚连接上悬空未提交的事务并同步清零 ThinkORM 事务计数，防止日志状态更新随任务事务一起被回滚
     *
     * @param mixed $connection ThinkORM 数据库连接实例
     * @return void
     */
    private static function rollbackDanglingTransactions($connection): void
    {
        DbConnectionHelper::rollbackDanglingTransactions($connection);
    }

    /**
     * 进程意外退出或发生致命错误时，将仍处于执行中的日志收敛为失败终态
     *
     * @return void
     */
    public static function finalizeInterruptedLogs(): void
    {
        if (empty(self::$activeProcessingLogs)) {
            return;
        }

        $pending = self::$activeProcessingLogs;
        self::$activeProcessingLogs = [];

        $lastError = error_get_last();
        $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];
        if (is_array($lastError) && in_array($lastError['type'] ?? 0, $fatalTypes, true)) {
            $rawMsg = sprintf(
                '任务异常终止: %s (%s:%d)',
                (string) ($lastError['message'] ?? ''),
                (string) ($lastError['file'] ?? ''),
                (int) ($lastError['line'] ?? 0)
            );
        } else {
            $rawMsg = '任务进程提前退出（未正常返回）';
        }

        $msg = self::sanitizeFallbackMessage($rawMsg, 1000);
        $now = time();
        $endMs = intval(microtime(true) * 1000);

        foreach ($pending as $logId => $meta) {
            $useTime = $endMs - (int) ($meta['start_ms'] ?? $endMs);
            if ($useTime <= 0) {
                $useTime = 1;
            }
            try {
                $connection = (new CronLogModel())->db()->getConnection();
                self::rollbackDanglingTransactions($connection);
                DbConnectionHelper::executeWithReconnect($connection, function () use ($logId, $now, $useTime, $msg) {
                    CronLogModel::where('id', (int) $logId)
                        ->where('result', CronLogModel::RESULT_PROCESSING)
                        ->update([
                            'end_time' => $now,
                            'result' => CronLogModel::RESULT_FAIL,
                            'use_time' => $useTime,
                            'result_msg' => $msg,
                        ]);
                }, true);
            } catch (\Throwable $e) {
                // 回滚或更新失败时重新保留登记，待恢复或后续清理阶段仍可尝试收敛
                self::$activeProcessingLogs[(int) $logId] = $meta;
            }
        }
    }

    /**
     * 执行任务
     *
     * @param int|null $now 可选基准时间戳，默认使用实时 time()
     * @return array
     */
    public function runAction(?int $now = null)
    {
        //载入文件
        $class = CronService::normalizeCronClass((string) $this->cron_file);
        $cronLog = new CronLogModel();
        $cronId = (int) $this->cron_id;
        $cronLog->cron_id = $cronId;
        $cronLog->start_time = $now ?? time();
        $cronLog->end_time = 0;
        $cronLog->result = CronLogModel::RESULT_PROCESSING;
        $cronLog->use_time = 0;
        $cronLog->result_msg = '';
        $start_time = intval(microtime(true) * 1000);
        $logId = 0;
        $hadTransactionBeforeRun = self::isConnectionInTransaction($cronLog->db()->getConnection());

        try {
            if (!CronService::isValidCronClass($class)) {
                throw new \InvalidArgumentException('非法的计划任务脚本类：' . $class);
            }
            // 先写入执行中记录，确保状态页与日志页能实时展示正在执行的任务
            if (!$cronLog->save() || (int) $cronLog->id <= 0) {
                throw new \RuntimeException('计划任务执行中日志写入失败');
            }
            $logId = (int) $cronLog->id;
            self::registerProcessingLog($logId, $start_time);

            $cron = new $class();
            $rawResult = $cron->run($cronId);
            $isFailure = self::isFailureResult($rawResult);
            if ($rawResult === false) {
                $payload = [
                    'status' => false,
                    'msg' => '执行失败',
                ];
            } elseif (!$rawResult && !$isFailure) {
                $payload = [
                    'status' => true,
                    'msg' => '执行完成，未返回结果',
                ];
            } else {
                $payload = $rawResult;
            }
            $result_msg = self::encodeResultMessage($payload, $isFailure);
            //处理完成
            $result = $isFailure ? CronLogModel::RESULT_FAIL : CronLogModel::RESULT_SUCCESS;
        } catch (\Throwable $exception) {
            // 异常或错误
            $errorStr = $exception->getMessage() . " \r\n" . $exception->getFile() . " 第 " . $exception->getLine() . " 行.\n";
            $errorStr .= $exception->getTraceAsString();

            $result = CronLogModel::RESULT_FAIL;
            $result_msg = self::truncatePlainMessage($errorStr);
        } finally {
            $end_time = intval(microtime(true) * 1000);
            $use_time = ($end_time - $start_time) <= 0 ? 1 : $end_time - $start_time;
            if ($logId > 0 && !$hadTransactionBeforeRun) {
                try {
                    self::rollbackDanglingTransactions($cronLog->db()->getConnection());
                } catch (\Throwable $rollbackEx) {
                    // 回滚悬空事务异常不应覆盖或阻断后续终态保存尝试
                }
            }
        }

        $cronLog->end_time = $now ?? time();
        $cronLog->result = $result;
        $cronLog->use_time = $use_time;
        $cronLog->result_msg = $result_msg;
        $persisted = false;
        $logConnection = $cronLog->db()->getConnection();
        // 仅在调用方不存在外部事务时允许断线重连；若存在外部事务则直接保存，禁止重连导致脱离原事务
        $saveLog = static function () use ($cronLog, $logConnection, $hadTransactionBeforeRun) {
            if ($hadTransactionBeforeRun) {
                return $cronLog->save();
            }
            return DbConnectionHelper::executeWithReconnect($logConnection, function () use ($cronLog) {
                return $cronLog->save();
            }, true);
        };
        try {
            $saved = $saveLog();
            if (!$saved) {
                throw new \RuntimeException('计划任务执行日志更新失败');
            }
            $persisted = true;
        } catch (\Throwable $saveException) {
            // 存在外部事务且遭遇断线异常时，移除本进程活跃登记并直接向上传播交由调用方回滚，避免脱离事务继续写入
            if ($hadTransactionBeforeRun && DbConnectionHelper::isBreakException($saveException)) {
                if ($logId > 0) {
                    unset(self::$activeProcessingLogs[$logId]);
                }
                throw $saveException;
            }
            // 若完整正文落库失败或被模型事件拒绝，尝试兜底将同一条记录收敛至失败终态（仅无外部事务时重连一次）
            $result = CronLogModel::RESULT_FAIL;
            $fallbackMsg = self::sanitizeFallbackMessage('执行日志保存失败: ' . $saveException->getMessage(), 500);
            $cronLog->result = $result;
            $cronLog->result_msg = $fallbackMsg;
            $result_msg = $fallbackMsg;
            $fallbackSaved = $saveLog();
            if (!$fallbackSaved) {
                throw new \RuntimeException('计划任务执行日志兜底更新失败', 0, $saveException);
            }
            $persisted = true;
        } finally {
            if ($persisted && $logId > 0) {
                unset(self::$activeProcessingLogs[$logId]);
            }
        }
        return createReturn($result == CronLogModel::RESULT_SUCCESS, $cronLog, $result_msg);
    }

    /**
     * 获取指定年月的总天数
     *
     * @param int $year  年份
     * @param int $month 月份（1-12）
     * @return int
     */
    private static function _getMonthDays(int $year, int $month): int
    {
        return (int) date('t', mktime(0, 0, 0, $month, 1, $year));
    }

    /**
     * 计算下一次计划任务执行时间戳
     *
     * @param string   $loopType 循环类型（month/week/day/hour/now）
     * @param int|string $day    日期/星期/间隔天数
     * @param int|string $hour   小时/间隔小时数
     * @param int|string $minute 分钟/间隔分钟数
     * @param int|null $now      基准时间戳，默认当前时间
     * @return int
     */
    static function getNextTime($loopType, $day, $hour, $minute = 0, ?int $now = null)
    {
        $time = $now ?? time();
        $_minute = (int) date('i', $time);
        $_hour = (int) date('G', $time);
        $_day = (int) date('j', $time);
        $_week = (int) date('w', $time);
        $_month = (int) date('n', $time);
        $_year = (int) date('Y', $time);
        $nexttime = mktime($_hour, 0, 0, $_month, $_day, $_year);
        switch ($loopType) {
            case 'month':
                $monthDay = (int) $day;
                $monthHour = (int) $hour;
                $targetYear = $_year;
                $targetMonth = $_month;
                $monthDays = self::_getMonthDays($targetYear, $targetMonth);
                $targetDay = ($monthDay === 99) ? $monthDays : max(1, min($monthDay, $monthDays));
                $candidate = mktime($monthHour, 0, 0, $targetMonth, $targetDay, $targetYear);
                if ($candidate <= $time) {
                    $targetMonth++;
                    if ($targetMonth > 12) {
                        $targetMonth = 1;
                        $targetYear++;
                    }
                    $monthDays = self::_getMonthDays($targetYear, $targetMonth);
                    $targetDay = ($monthDay === 99) ? $monthDays : max(1, min($monthDay, $monthDays));
                    $candidate = mktime($monthHour, 0, 0, $targetMonth, $targetDay, $targetYear);
                }
                $nexttime = $candidate;
                break;
            case 'week':
                $weekDay = (int) $day;
                $weekHour = (int) $hour;
                $normalizedWeekDay = (($weekDay % 7) + 7) % 7;
                $dayOffset = ($normalizedWeekDay - $_week + 7) % 7;
                $candidate = mktime($weekHour, 0, 0, $_month, $_day + $dayOffset, $_year);
                if ($candidate <= $time) {
                    $candidate = mktime($weekHour, 0, 0, $_month, $_day + $dayOffset + 7, $_year);
                }
                $nexttime = $candidate;
                break;
            case 'day':
                $dayHour = (int) $hour;
                $candidate = mktime($dayHour, 0, 0, $_month, $_day, $_year);
                if ($candidate <= $time) {
                    $candidate = mktime($dayHour, 0, 0, $_month, $_day + 1, $_year);
                }
                $nexttime = $candidate;
                break;
            case 'hour':
                $hourMinute = max(0, min(59, (int) $minute));
                $minuteStart = $time - ((int) date('s', $time));
                // 按实际时间戳顺序查找严格晚于 $time 的下一个匹配分钟，避免 DST 回拨导致时间倒退
                $probe = $minuteStart + 60;
                for ($step = 0; $step < 120; $step++) {
                    if ((int) date('i', $probe) === $hourMinute) {
                        break;
                    }
                    $probe += 60;
                }
                $nexttime = $probe;
                break;
            case 'now':
                $nowDays = (int) $day;
                $nowHours = (int) $hour;
                $nowMinutes = (int) $minute;
                $intervalSeconds = ($nowDays * 86400) + ($nowHours * 3600) + ($nowMinutes * 60);
                $minuteStart = $time - ((int) date('s', $time));
                $nexttime = $minuteStart + $intervalSeconds;
                if ($nexttime <= $time) {
                    // 若配置间隔异常或未超过当前秒，在真实时间轴上推进至下一分钟起点，保证严格晚于当前时间
                    $nexttime = $minuteStart + 60;
                }
                break;
        }
        return $nexttime;
    }

    private static function _capitalWeek($select = 0)
    {
        $array = array('日', '一', '二', '三', '四', '五', '六');
        return $array[$select];
    }

    static function getLoopText($loopType, $loopDaytime)
    {
        $array = array('month' => '每月', 'week' => '每周', 'day' => '每日', 'hour' => '每小时', 'now' => '每隔');
        $type = $loopType ? $array[$loopType] : $array;

        list($day, $hour, $minute) = explode('-', $loopDaytime);
        if ($loopType == 'week') {
            $type .= '星期' . self::_capitalWeek($day);
        } elseif ($day == 99) {
            $type .= '最后一天';
        } else {
            $type .= $day ? $day . '日' : '';
        }
        if ($loopType == 'week' || $loopType == 'month') {
            $type .= $hour . '时';
        } else {
            $type .= $hour ? $hour . '时' : '';
        }
        $type .= $minute ? $minute . '分' : '00分';
        return $type;
    }

    /**
     * 解析整数或纯数字字符串并校验是否处于允许的闭区间内
     *
     * @param mixed $value 原始输入
     * @param int   $min   最小值
     * @param int   $max   最大值
     * @return int|null
     */
    private static function _parseStrictInt($value, int $min, int $max): ?int
    {
        if (is_int($value)) {
            $intVal = $value;
        } elseif (is_string($value) && preg_match('/\A[0-9]+\z/', $value) === 1) {
            if ((float) $value < (float) $min || (float) $value > (float) $max) {
                return null;
            }
            $intVal = (int) $value;
        } else {
            return null;
        }

        if ($intVal < $min || $intVal > $max) {
            return null;
        }

        return $intVal;
    }

    static function getLoopData($loopType, $loopData)
    {
        if (!is_array($loopData)) {
            return false;
        }
        //计划任务循环类型
        switch ($loopType) {
            case 'month':
                //月份日期（1-31 或 99 表示最后一天）
                $day = self::_parseStrictInt($loopData['month_day'] ?? null, 1, 99);
                if ($day === null || ($day > 31 && $day !== 99)) {
                    return false;
                }
                //几点（0-23）
                $hour = self::_parseStrictInt($loopData['month_hour'] ?? null, 0, 23);
                if ($hour === null) {
                    return false;
                }
                //获取 计划任务 下一次执行时间
                $nextTime = self::getNextTime('month', $day, $hour);
                //循环类型时间（日-时-分）
                $loopDaytime = $day . '-' . $hour . '-0';
                break;
            case 'week':
                $day = self::_parseStrictInt($loopData['week_day'] ?? null, 0, 6);
                $hour = self::_parseStrictInt($loopData['week_hour'] ?? null, 0, 23);
                if ($day === null || $hour === null) {
                    return false;
                }
                //获取 计划任务 下一次执行时间
                $nextTime = self::getNextTime('week', $day, $hour);
                //循环类型时间（日-时-分）
                $loopDaytime = $day . '-' . $hour . '-0';
                break;
            case 'day':
                $hour = self::_parseStrictInt($loopData['day_hour'] ?? null, 0, 23);
                if ($hour === null) {
                    return false;
                }
                $nextTime = self::getNextTime('day', 0, $hour);
                //循环类型时间（日-时-分）
                $loopDaytime = '0-' . $hour . '-0';
                break;
            case 'hour':
                $minute = self::_parseStrictInt($loopData['hour_minute'] ?? null, 0, 59);
                if ($minute === null) {
                    return false;
                }
                //获取 计划任务 下一次执行时间
                $nextTime = self::getNextTime('hour', 0, 0, $minute);
                $loopDaytime = '0-0-' . $minute;
                break;
            case 'now':
                $type = $loopData['now_type'] ?? null;
                $unitSecondsMap = [
                    'minute' => 60,
                    'hour' => 3600,
                    'day' => 86400,
                ];
                if (!is_string($type) || !isset($unitSecondsMap[$type])) {
                    return false;
                }
                $unitSeconds = $unitSecondsMap[$type];
                $nowTs = time();
                $minuteStart = $nowTs - ((int) date('s', $nowTs));
                $maxIntervalCount = intdiv(max(0, self::MAX_NEXT_TIME - $minuteStart), $unitSeconds);
                if ($maxIntervalCount < 1) {
                    return false;
                }
                $time = self::_parseStrictInt($loopData['now_time'] ?? null, 1, $maxIntervalCount);
                if ($time === null) {
                    return false;
                }
                $minute = $type === 'minute' ? $time : 0;
                $hour = $type === 'hour' ? $time : 0;
                $day = $type === 'day' ? $time : 0;
                $nexttime = self::getNextTime('now', $day, $hour, $minute, $nowTs);
                $nextTime = $nexttime;
                $loopDaytime = $day . '-' . $hour . '-' . $minute;
                break;
            default:
                return false;
        }

        return [$nextTime, $loopDaytime];
    }
}
