<?php

namespace app\common\model\cron;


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
    protected $pk = '';
    const OPEN_STATUS_ON = 1;
    const OPEN_STATUS_OFF = 0;
    const MAX_NEXT_TIME = 4294967295;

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
        } catch (\Exception $exception) {
            // 异常
            $this->errorCount++;
            $errorStr = $exception->getMessage() . " \r\n" . $exception->getFile() . " 第 " . $exception->getLine() . " 行.\n";
            $errorStr .= $exception->getTraceAsString();

            $result = CronLogModel::RESULT_FAIL;
            $result_msg = $errorStr;
        } catch (\Error $error) {
            // 错误
            $this->errorCount++;
            $errorStr = $error->getMessage() . " \r\n" . $error->getFile() . " 第 " . $error->getLine() . " 行.\n";
            $errorStr .= $error->getTraceAsString();

            $result = CronLogModel::RESULT_FAIL;
            $result_msg = $errorStr;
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
