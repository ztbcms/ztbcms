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
        if (function_exists('mb_convert_encoding')) {
            return (string) mb_convert_encoding($value, 'UTF-8', 'UTF-8');
        }
        $converted = @iconv('UTF-8', 'UTF-8//IGNORE', $value);
        return is_string($converted) ? $converted : $value;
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
     * 序列化并裁剪任务返回日志，避免无效 UTF-8 丢失消息或超出 TEXT 字段 65535 字节上限阻断调度
     *
     * @param mixed $payload  日志正文原始值（字符串或结构化数据）
     * @param int   $maxBytes 最大字节数，默认 MySQL TEXT 上限 65535
     * @return string
     */
    private static function _formatResultMessage($payload, int $maxBytes = self::MAX_RESULT_MSG_BYTES): string
    {
        $jsonFlags = JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE;

        if (is_string($payload)) {
            $sanitized = self::_sanitizeUtf8($payload);
            if (strlen($sanitized) <= $maxBytes) {
                return $sanitized;
            }
            $suffix = '...[truncated]';
            return self::_truncateUtf8Bytes($sanitized, max(0, $maxBytes - strlen($suffix))) . $suffix;
        }

        $encoded = json_encode($payload, $jsonFlags);
        if (!is_string($encoded)) {
            $encoded = self::_sanitizeUtf8(var_export($payload, true));
        }
        if (strlen($encoded) <= $maxBytes) {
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

            // 限制 code 最大预算，优先将可用空间留给可读的 msg，确保始终输出合法 JSON
            if (array_key_exists('code', $payload)) {
                $rawCode = $payload['code'];
                if (is_int($rawCode) || is_float($rawCode) || is_bool($rawCode) || $rawCode === null) {
                    $compact['code'] = $rawCode;
                } else {
                    $codeStr = is_scalar($rawCode)
                        ? self::_sanitizeUtf8((string) $rawCode)
                        : (json_encode($rawCode, $jsonFlags) ?: '');
                    $maxCodeBytes = max(16, min(1024, intdiv($maxBytes, 8)));
                    if (strlen($codeStr) > $maxCodeBytes) {
                        $codeSuffix = '...[truncated]';
                        $codeStr = self::_truncateUtf8Bytes($codeStr, max(0, $maxCodeBytes - strlen($codeSuffix))) . $codeSuffix;
                    }
                    $compact['code'] = $codeStr;
                }
            }

            if (array_key_exists('data', $payload)) {
                $compact['data'] = '[truncated]';
            }

            // 按字节预算裁剪 msg；先扣除固定骨架字节，再二分/收敛直到 json_encode 结果 <= $maxBytes
            $compact['msg'] = '';
            $skeleton = json_encode($compact, $jsonFlags);
            $skeletonLen = is_string($skeleton) ? strlen($skeleton) : 128;
            $availBytes = max(0, $maxBytes - $skeletonLen);

            if ($rawMsg !== '' && $availBytes > 0) {
                $low = 0;
                $high = min(strlen($rawMsg), $availBytes);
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

        $suffix = '...[truncated]';
        return self::_truncateUtf8Bytes($encoded, max(0, $maxBytes - strlen($suffix))) . $suffix;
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
        $cronLog->start_time = time();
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

        $cronLog->end_time = time();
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
