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
            return !$rawResult['status'];
        }
        return false;
    }

    /**
     * 清洗字符串中的非法 UTF-8 字节序列
     *
     * @param string $value 原始字符串
     * @return string
     */
    private static function _sanitizeUtf8(string $value): string
    {
        $encoded = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE);
        $decoded = is_string($encoded) ? json_decode($encoded, true) : '';
        return is_string($decoded) ? $decoded : '';
    }

    /**
     * 清理四字节 UTF-8 字符以兼容默认 MySQL utf8 字符集连接下的纯文本写入
     *
     * @param string $value 已规范化为合法 UTF-8 的字符串
     * @return string
     */
    private static function _stripFourByteChars(string $value): string
    {
        $cleaned = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '?', $value);
        return is_string($cleaned) ? $cleaned : $value;
    }

    /**
     * 安全截取不超过指定字节数的 UTF-8 字符串
     *
     * @param string $value    原始字符串
     * @param int    $maxBytes 最大字节数
     * @return string
     */
    private static function _truncateUtf8Bytes(string $value, int $maxBytes): string
    {
        if ($maxBytes <= 0) {
            return '';
        }
        if (strlen($value) <= $maxBytes) {
            return $value;
        }
        if (function_exists('mb_strcut')) {
            return (string) mb_strcut($value, 0, $maxBytes, 'UTF-8');
        }
        return substr($value, 0, $maxBytes);
    }

    /**
     * 序列化并裁剪任务返回日志（采用 ASCII 转义兼容传统 utf8 字符集，且严格控制在 65535 字节内）
     *
     * @param mixed $payload  日志正文原始值（字符串或结构化数据）
     * @param int   $maxBytes 最大字节数，默认 MySQL TEXT 上限 65535
     * @return string
     */
    private static function _formatResultMessage($payload, int $maxBytes = self::MAX_RESULT_MSG_BYTES): string
    {
        $jsonFlags = JSON_INVALID_UTF8_SUBSTITUTE;

        if (is_string($payload)) {
            $sanitized = self::_stripFourByteChars(self::_sanitizeUtf8($payload));
            if (strlen($sanitized) <= $maxBytes) {
                return $sanitized;
            }
            $suffix = '...[truncated]';
            return self::_truncateUtf8Bytes($sanitized, max(0, $maxBytes - strlen($suffix))) . $suffix;
        }

        $encoded = json_encode($payload, $jsonFlags);
        if (is_string($encoded) && strlen($encoded) <= $maxBytes) {
            return $encoded;
        }

        if (is_array($payload)) {
            $compact = [];
            if (array_key_exists('status', $payload)) {
                $compact['status'] = (bool) $payload['status'];
            }
            $compact['truncated'] = true;

            $rawMsg = isset($payload['msg']) && is_scalar($payload['msg'])
                ? self::_sanitizeUtf8((string) $payload['msg'])
                : '';

            // 按最终 JSON 字节上限控制 code，避免控制字符或 unicode 转义挤占 msg 空间
            if (array_key_exists('code', $payload)) {
                $rawCode = $payload['code'];
                if (is_int($rawCode) || is_bool($rawCode) || (is_float($rawCode) && is_finite($rawCode)) || $rawCode === null) {
                    $compact['code'] = $rawCode;
                } else {
                    $codeStr = is_scalar($rawCode)
                        ? self::_sanitizeUtf8((string) $rawCode)
                        : (json_encode($rawCode, $jsonFlags) ?: '');
                    $maxCodeJsonBytes = 512;
                    $lowCode = 0;
                    $highCode = strlen($codeStr);
                    $bestCode = '';
                    while ($lowCode <= $highCode) {
                        $mid = intdiv($lowCode + $highCode, 2);
                        $candCode = self::_truncateUtf8Bytes($codeStr, $mid);
                        if ($mid < strlen($codeStr)) {
                            $candCode .= '...';
                        }
                        $candJson = json_encode($candCode, $jsonFlags);
                        if (is_string($candJson) && strlen($candJson) <= $maxCodeJsonBytes) {
                            $bestCode = $candCode;
                            $lowCode = $mid + 1;
                        } else {
                            $highCode = $mid - 1;
                        }
                    }
                    $compact['code'] = $bestCode;
                }
            }

            if (array_key_exists('data', $payload)) {
                $compact['data'] = '[truncated]';
            }

            $compact['msg'] = '';
            $skeleton = json_encode($compact, $jsonFlags);
            $skeletonLen = is_string($skeleton) ? strlen($skeleton) : 128;
            $availBytes = max(0, $maxBytes - $skeletonLen);

            if ($rawMsg !== '' && $availBytes > 0) {
                $low = 0;
                $high = strlen($rawMsg);
                $bestMsg = '';
                while ($low <= $high) {
                    $mid = intdiv($low + $high, 2);
                    $candidateMsg = self::_truncateUtf8Bytes($rawMsg, $mid);
                    $compact['msg'] = $candidateMsg;
                    $candidateJson = json_encode($compact, $jsonFlags);
                    if (is_string($candidateJson) && strlen($candidateJson) <= $maxBytes) {
                        $bestMsg = $candidateMsg;
                        $low = $mid + 1;
                    } else {
                        $high = $mid - 1;
                    }
                }
                $compact['msg'] = $bestMsg;
            }

            $candidate = json_encode($compact, $jsonFlags);
            if (is_string($candidate) && strlen($candidate) <= $maxBytes) {
                return $candidate;
            }

            unset($compact['data']);
            $candidate = json_encode($compact, $jsonFlags);
            if (is_string($candidate) && strlen($candidate) <= $maxBytes) {
                return $candidate;
            }

            unset($compact['msg'], $compact['code']);
            $fallbackJson = json_encode($compact, $jsonFlags);
            if (is_string($fallbackJson) && strlen($fallbackJson) <= $maxBytes) {
                return $fallbackJson;
            }
        }

        $fallbackText = self::_stripFourByteChars(self::_sanitizeUtf8(is_string($encoded) ? $encoded : var_export($payload, true)));
        if (strlen($fallbackText) <= $maxBytes) {
            return $fallbackText;
        }
        $suffix = '...[truncated]';
        return self::_truncateUtf8Bytes($fallbackText, max(0, $maxBytes - strlen($suffix))) . $suffix;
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
        $cronLog->start_time = $now ?? time();
        $cronLog->cron_id = $this->cron_id;
        $start_time = intval(microtime(true) * 1000);
        try {
            if (!CronService::isValidCronClass($class)) {
                throw new \InvalidArgumentException('非法的计划任务脚本类：' . $class);
            }
            $cron = new $class();
            $rawResult = $cron->run($this->cron_id);
            if (self::isFailureResult($rawResult)) {
                $result = CronLogModel::RESULT_FAIL;
                $payload = $rawResult === false
                    ? ['status' => false, 'msg' => '执行失败']
                    : $rawResult;
            } else {
                $result = CronLogModel::RESULT_SUCCESS;
                $payload = ($rawResult === null || $rawResult === '' || $rawResult === [])
                    ? ['status' => true, 'msg' => '执行完成，未返回结果']
                    : $rawResult;
            }
            $result_msg = self::_formatResultMessage($payload);
        } catch (\Throwable $exception) {
            // 异常或错误
            $errorStr = $exception->getMessage() . " \r\n" . $exception->getFile() . " 第 " . $exception->getLine() . " 行.\n";
            $errorStr .= $exception->getTraceAsString();

            $result = CronLogModel::RESULT_FAIL;
            $result_msg = self::_formatResultMessage($errorStr);
        } finally {
            $end_time = intval(microtime(true) * 1000);
            $use_time = ($end_time - $start_time) <= 0 ? 1 : $end_time - $start_time;
        }

        $cronLog->end_time = $now ?? time();
        $cronLog->result = $result;
        $cronLog->use_time = $use_time;
        $cronLog->result_msg = $result_msg;
        $cronLog->save();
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
