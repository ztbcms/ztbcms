<?php

$rawDeleteLogDays = env('cron.delete_log_days', 30);
$parsedDeleteLogDays = filter_var($rawDeleteLogDays, FILTER_VALIDATE_INT);

return [
    // 计划任务日志默认保留天数（正整数）
    'delete_log_days' => $parsedDeleteLogDays === false ? 30 : max(1, (int) $parsedDeleteLogDays),
];
