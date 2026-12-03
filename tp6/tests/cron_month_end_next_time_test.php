<?php

use app\common\model\cron\CronModel;

require dirname(__DIR__) . '/vendor/autoload.php';

error_reporting(E_ALL);

set_error_handler(
    function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

/**
 * 断言条件成立
 *
 * @param bool   $condition 条件表达式
 * @param string $message   失败提示
 * @return void
 */
function assertCronMonthEnd(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$originalTz = date_default_timezone_get();
$exitCode = 0;

try {
    date_default_timezone_set('Asia/Shanghai');

    $cases = [
        // [描述, 当前时间, day, hour, 预期下次执行时间]
        ['Issue 复现：2026-01-31 09:00:01 月末应推至 2026-02-28 09:00:00', '2026-01-31 09:00:01', 99, 9, '2026-02-28 09:00:00'],
        ['整点匹配边界：2026-01-31 09:00:00 月末应推至 2026-02-28 09:00:00', '2026-01-31 09:00:00', 99, 9, '2026-02-28 09:00:00'],
        ['当月月末未到点：2026-01-31 08:59:59 应取当日 09:00:00', '2026-01-31 08:59:59', 99, 9, '2026-01-31 09:00:00'],
        ['平年 2 月月中：2026-02-15 10:00:00 月末应取 2026-02-28 09:00:00', '2026-02-15 10:00:00', 99, 9, '2026-02-28 09:00:00'],
        ['平年 2 月末过后：2026-02-28 09:00:01 应推至 2026-03-31 09:00:00', '2026-02-28 09:00:01', 99, 9, '2026-03-31 09:00:00'],
        ['大月切小月：2026-03-31 09:00:01 应推至 2026-04-30 09:00:00', '2026-03-31 09:00:01', 99, 9, '2026-04-30 09:00:00'],
        ['小月切大月：2026-04-30 09:00:01 应推至 2026-05-31 09:00:00', '2026-04-30 09:00:01', 99, 9, '2026-05-31 09:00:00'],
        ['闰年 1 月末切 2 月：2024-01-31 09:00:01 应推至 2024-02-29 09:00:00', '2024-01-31 09:00:01', 99, 9, '2024-02-29 09:00:00'],
        ['闰年 2 月月中：2024-02-15 10:00:00 应取 2024-02-29 09:00:00', '2024-02-15 10:00:00', 99, 9, '2024-02-29 09:00:00'],
        ['闰年 2 月末过后：2024-02-29 09:00:01 应推至 2024-03-31 09:00:00', '2024-02-29 09:00:01', 99, 9, '2024-03-31 09:00:00'],
        ['世纪平年 2100：2100-01-31 09:00:01 应推至 2100-02-28 09:00:00', '2100-01-31 09:00:01', 99, 9, '2100-02-28 09:00:00'],
        ['世纪闰年 2000：2000-01-31 09:00:01 应推至 2000-02-29 09:00:00', '2000-01-31 09:00:01', 99, 9, '2000-02-29 09:00:00'],
        ['跨年切换：2026-12-31 09:00:01 应推至 2027-01-31 09:00:00', '2026-12-31 09:00:01', 99, 9, '2027-01-31 09:00:00'],
        ['7月切8月（连续大月）：2026-07-31 09:00:01 应推至 2026-08-31 09:00:00', '2026-07-31 09:00:01', 99, 9, '2026-08-31 09:00:00'],
        ['固定31日遇到平年2月：2026-01-31 09:00:01 应钳制到 2026-02-28 09:00:00', '2026-01-31 09:00:01', 31, 9, '2026-02-28 09:00:00'],
        ['固定30日遇到闰年2月：2024-01-30 09:00:01 应钳制到 2024-02-29 09:00:00', '2024-01-30 09:00:01', 30, 9, '2024-02-29 09:00:00'],
        ['固定31日遇到4月小月：2026-03-31 09:00:01 应钳制到 2026-04-30 09:00:00', '2026-03-31 09:00:01', 31, 9, '2026-04-30 09:00:00'],
        ['普通日期跨月（未到）：2026-01-10 08:00:00 day=15 -> 2026-01-15 09:00:00', '2026-01-10 08:00:00', 15, 9, '2026-01-15 09:00:00'],
        ['普通日期跨月（已过）：2026-01-15 09:00:01 day=15 -> 2026-02-15 09:00:00', '2026-01-15 09:00:01', 15, 9, '2026-02-15 09:00:00'],
        ['字符串参数兼容：2026-01-31 09:00:01 day="99" hour="9"', '2026-01-31 09:00:01', '99', '9', '2026-02-28 09:00:00'],
    ];

    foreach ($cases as [$label, $nowStr, $day, $hour, $expectedStr]) {
        $nowTs = strtotime($nowStr);
        $expectedTs = strtotime($expectedStr);
        assertCronMonthEnd(is_int($nowTs) && is_int($expectedTs), '测试时间解析失败: ' . $label);

        $actualTs = CronModel::getNextTime('month', $day, $hour, 0, $nowTs);
        assertCronMonthEnd(
            $actualTs === $expectedTs,
            sprintf('%s 失败：预期 %s (%d)，实际 %s (%d)', $label, $expectedStr, $expectedTs, date('Y-m-d H:i:s', $actualTs), $actualTs)
        );
        assertCronMonthEnd($actualTs > $nowTs, $label . '：返回值必须严格晚于当前时间');
    }

    // 兼容不传第 5 个参数（默认 time()）与 getLoopData 调用
    $before = time();
    $defaultCallNext = CronModel::getNextTime('month', 99, 9);
    assertCronMonthEnd($defaultCallNext > $before, '省略 $now 参数时应基于当前时间返回严格未来的时间戳');

    $loopDataRes = CronModel::getLoopData('month', ['month_day' => 99, 'month_hour' => 9]);
    assertCronMonthEnd(
        is_array($loopDataRes) && count($loopDataRes) === 2 && $loopDataRes[0] > $before && $loopDataRes[1] === '99-9-0',
        'CronModel::getLoopData(month) 应正常返回 [nextTime, loopDaytime]'
    );

    // 合法整数字符串仍应正常保存
    $stringLoopDataRes = CronModel::getLoopData('month', ['month_day' => '99', 'month_hour' => '9']);
    assertCronMonthEnd(
        is_array($stringLoopDataRes) && count($stringLoopDataRes) === 2 && $stringLoopDataRes[0] > $before && $stringLoopDataRes[1] === '99-9-0',
        'CronModel::getLoopData(month) 传入合法数字字符串时应正常返回'
    );
    $boundaryLoopDataRes = CronModel::getLoopData('month', ['month_day' => '1', 'month_hour' => '0']);
    assertCronMonthEnd(
        is_array($boundaryLoopDataRes) && $boundaryLoopDataRes[1] === '1-0-0',
        'CronModel::getLoopData(month) 传入边界 1 日 0 时应正常返回'
    );

    // 非法日期或小时不得静默转为 0 点并保存，应返回 false
    $invalidMonthInputs = [
        ['month_day' => 99, 'month_hour' => 'nine'],
        ['month_day' => 99, 'month_hour' => "9\n"],
        ['month_day' => "99\n", 'month_hour' => 9],
        ['month_day' => 99, 'month_hour' => '9.5'],
        ['month_day' => 99, 'month_hour' => -1],
        ['month_day' => 99, 'month_hour' => 24],
        ['month_day' => 99, 'month_hour' => null],
        ['month_day' => 99, 'month_hour' => ['9']],
        ['month_day' => 0, 'month_hour' => 9],
        ['month_day' => 32, 'month_hour' => 9],
        ['month_day' => 98, 'month_hour' => 9],
        ['month_day' => 'abc', 'month_hour' => 9],
    ];
    foreach ($invalidMonthInputs as $badInput) {
        assertCronMonthEnd(
            CronModel::getLoopData('month', $badInput) === false,
            'CronModel::getLoopData(month) 传入非法参数必须返回 false: ' . json_encode($badInput, JSON_UNESCAPED_UNICODE)
        );
    }

    echo "cron_month_end_next_time_test passed\n";
} catch (\Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    date_default_timezone_set($originalTz);
    restore_error_handler();
}

if ($exitCode !== 0) {
    exit($exitCode);
}
