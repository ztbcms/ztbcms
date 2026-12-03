<?php

namespace app\common\model\cron;


use think\Model;
use app\common\service\cron\CronService;

class CronModel extends Model
{
    protected $name = 'cron';
    protected $type
        = [
            'modified_time' => 'timestamp',
            'next_time' => 'timestamp'
        ];
    protected $pk = '';
    const OPEN_STATUS_ON = 1;
    const OPEN_STATUS_OFF = 0;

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
        if (!is_object($connection) || !method_exists($connection, 'getPdo')) {
            return false;
        }
        $pdo = $connection->getPdo();
        return $pdo instanceof \PDO && $pdo->inTransaction();
    }

    /**
     * 原子回滚连接上悬空未提交的事务并同步清零 ThinkORM 事务计数，防止日志状态更新随任务事务一起被回滚
     *
     * @param mixed $connection ThinkORM 数据库连接实例
     * @return void
     */
    private static function rollbackDanglingTransactions($connection): void
    {
        if (!is_object($connection) || !method_exists($connection, 'getPdo')) {
            return;
        }
        $pdo = $connection->getPdo();
        if ($pdo instanceof \PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (!($pdo instanceof \PDO) || !$pdo->inTransaction()) {
            $ref = new \ReflectionObject($connection);
            while ($ref !== false) {
                if ($ref->hasProperty('transTimes')) {
                    $prop = $ref->getProperty('transTimes');
                    $prop->setAccessible(true);
                    $prop->setValue($connection, 0);
                    break;
                }
                $ref = $ref->getParentClass();
            }
        }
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
                self::rollbackDanglingTransactions((new CronLogModel())->db()->getConnection());
                CronLogModel::where('id', (int) $logId)
                    ->where('result', CronLogModel::RESULT_PROCESSING)
                    ->update([
                        'end_time' => $now,
                        'result' => CronLogModel::RESULT_FAIL,
                        'use_time' => $useTime,
                        'result_msg' => $msg,
                    ]);
            } catch (\Throwable $e) {
                // 回滚或更新失败时重新保留登记，待恢复或后续清理阶段仍可尝试收敛
                self::$activeProcessingLogs[(int) $logId] = $meta;
            }
        }
    }

    /**
     * 执行任务
     * @return array
     */
    public function runAction()
    {
        //载入文件
        $class = CronService::normalizeCronClass((string) $this->cron_file);
        $cronLog = new CronLogModel();
        $cronLog->cron_id = (int) $this->cron_id;
        $cronLog->start_time = time();
        $cronLog->end_time = 0;
        $cronLog->result = CronLogModel::RESULT_PROCESSING;
        $cronLog->use_time = 0;
        $cronLog->result_msg = '';
        $start_time = intval(microtime(true) * 1000);
        $logId = 0;
        $hadTransactionBeforeRun = false;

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
            $hadTransactionBeforeRun = self::isConnectionInTransaction($cronLog->db()->getConnection());

            $cron = new $class();
            $result_msg = $cron->run($this->cron_id);
            if (!$result_msg) {
                $result_msg = [
                    'status' => true,
                    'msg' => '执行完成，未返回结果',
                ];
            }
            if (!is_string($result_msg)) {
                $result_msg = json_encode($result_msg, true);
            }
            //处理完成
            $result = CronLogModel::RESULT_SUCCESS;
        } catch (\Throwable $exception) {
            // 异常或错误
            $errorStr = $exception->getMessage() . " \r\n" . $exception->getFile() . " 第 " . $exception->getLine() . " 行.\n";
            $errorStr .= $exception->getTraceAsString();

            $result = CronLogModel::RESULT_FAIL;
            $result_msg = $errorStr;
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

        $cronLog->end_time = time();
        $cronLog->result = $result;
        $cronLog->use_time = $use_time;
        $cronLog->result_msg = $result_msg;
        $persisted = false;
        try {
            if (!$cronLog->save()) {
                throw new \RuntimeException('计划任务执行日志更新失败');
            }
            $persisted = true;
        } catch (\Throwable $saveException) {
            // 若完整正文落库失败或被模型事件拒绝，尝试兜底将同一条记录收敛至失败终态
            $result = CronLogModel::RESULT_FAIL;
            $fallbackMsg = self::sanitizeFallbackMessage('执行日志保存失败: ' . $saveException->getMessage(), 500);
            $cronLog->result = $result;
            $cronLog->result_msg = $fallbackMsg;
            $result_msg = $fallbackMsg;
            if (!$cronLog->save()) {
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
                $nexttime += ($hour < $_hour ? -($_hour - $hour) : $hour - $_hour) * 3600;
                if ($hour <= $_hour && $day == $_week) {
                    $nexttime += (7 - $_week + $day) * 86400;
                } else {
                    $nexttime += ($day < $_week ? 7 - $_week + $day : $day - $_week) * 86400;
                }
                break;
            case 'day':
                $nexttime += ($hour < $_hour ? -($_hour - $hour) : $hour - $_hour) * 3600;
                if ($hour <= $_hour) {
                    $nexttime += 86400;
                }
                break;
            case 'hour':
                $nexttime += $minute < $_minute ? 3600 + $minute * 60 : $minute * 60;
                break;
            case 'now':
                $nexttime = mktime($_hour, $_minute, 0, $_month, $_day, $_year);
                $_time = $day * 24 * 60;
                $_time += $hour * 60;
                $_time += $minute;
                $_time = $_time * 60;
                $nexttime += $_time;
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
                $day = $loopData['week_day'];
                $hour = $loopData['week_hour'];
                //获取 计划任务 下一次执行时间
                $nextTime = self::getNextTime('week', $day, $hour);
                //循环类型时间（日-时-分）
                $loopDaytime = $day . '-' . $hour . '-0';
                break;
            case 'day':
                $hour = $loopData['day_hour'];
                $nextTime = self::getNextTime('day', 0, $hour);
                //循环类型时间（日-时-分）
                $loopDaytime = '0-' . $hour . '-0';
                break;
            case 'hour':
                $minute = $loopData['hour_minute'];
                //获取 计划任务 下一次执行时间
                $nextTime = self::getNextTime('hour', 0, 0, $minute);
                $loopDaytime = '0-0-' . $minute;
                break;
            case 'now':
                $time = (int)$loopData['now_time'];
                $type = $loopData['now_type'];
                if (!$time) {
                    return false;
                }
                $minute = $type == 'minute' ? $time : 0;
                $hour = $type == 'hour' ? $time : 0;
                $day = $type == 'day' ? $time : 0;
                $nexttime = self::getNextTime('now', $day, $hour, $minute);
                $nextTime = $nexttime;
                $loopDaytime = $day . '-' . $hour . '-' . $minute;
                break;
            default:
                return false;
        }

        return [$nextTime, $loopDaytime];
    }
}
