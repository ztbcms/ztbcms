<?php

$rawDeleteLogDays = env('cron.delete_log_days', 30);
$parsedDeleteLogDays = (is_int($rawDeleteLogDays) || is_string($rawDeleteLogDays))
    ? filter_var($rawDeleteLogDays, FILTER_VALIDATE_INT)
    : false;

$rawStaleTimeout = env('cron.stale_processing_timeout', 3600);
$parsedStaleTimeout = (is_int($rawStaleTimeout) || is_string($rawStaleTimeout))
    ? filter_var($rawStaleTimeout, FILTER_VALIDATE_INT)
    : false;

return [
    // 计划任务日志默认保留天数（正整数）
    'delete_log_days' => $parsedDeleteLogDays === false ? 30 : max(1, (int) $parsedDeleteLogDays),
    // 滞留 RESULT_PROCESSING 日志自动回收超时阈值（秒，最小 60）
    'stale_processing_timeout' => $parsedStaleTimeout === false ? 3600 : max(60, (int) $parsedStaleTimeout),
];
