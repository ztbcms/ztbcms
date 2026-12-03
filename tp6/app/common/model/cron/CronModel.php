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
     * 判断计划任务脚本返回值是否明确表示执行失败
     *
     * @param mixed $rawResult 脚本 run() 返回值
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
     * 截断纯文本或异常消息至指定字节上限
     *
     * @param string $text     原始文本
     * @param int    $maxBytes 最大字节数
     * @return string
     */
    private static function truncatePlainMessage(string $text, int $maxBytes = self::MAX_RESULT_MSG_BYTES): string
    {
        if (strlen($text) <= $maxBytes) {
            return $text;
        }
        if ($maxBytes <= 3) {
            return self::truncateUtf8Bytes($text, $maxBytes);
        }

        return self::truncateUtf8Bytes($text, $maxBytes - 3) . '...';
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
     * 执行任务
     * @return array
     */
    public function runAction()
    {
        //载入文件
        $class = CronService::normalizeCronClass((string) $this->cron_file);
        $cronLog = new CronLogModel();
        $cronLog->start_time = time();
        $cronId = (int) $this->cron_id;
        $cronLog->cron_id = $cronId;
        $start_time = intval(microtime(true) * 1000);
        try {
            if (!CronService::isValidCronClass($class)) {
                throw new \InvalidArgumentException('非法的计划任务脚本类：' . $class);
            }
            $cron = new $class();
            $rawResult = $cron->run($cronId);
            $isFailure = self::isFailureResult($rawResult);
            if ($rawResult === false) {
                $payload = [
                    'status' => false,
                    'msg' => '任务返回失败',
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
        } catch (\Exception $exception) {
            // 异常
            $this->errorCount++;
            $errorStr = $exception->getMessage() . " \r\n" . $exception->getFile() . " 第 " . $exception->getLine() . " 行.\n";
            $errorStr .= $exception->getTraceAsString();

            $result = CronLogModel::RESULT_FAIL;
            $result_msg = self::truncatePlainMessage($errorStr);
        } catch (\Error $error) {
            // 错误
            $this->errorCount++;
            $errorStr = $error->getMessage() . " \r\n" . $error->getFile() . " 第 " . $error->getLine() . " 行.\n";
            $errorStr .= $error->getTraceAsString();

            $result = CronLogModel::RESULT_FAIL;
            $result_msg = self::truncatePlainMessage($errorStr);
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
