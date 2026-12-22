<?php

$parsePositiveIntEnv = static function (array $keys, int $default): int {
    foreach ($keys as $key) {
        $value = env($key, null);
        if ($value === null || $value === '' || $value === false) {
            continue;
        }
        $intVal = (int) $value;
        if ($intVal > 0) {
            return $intVal;
        }
    }

    return $default;
};

$parseListEnv = static function (string $key, array $default = []): array {
    $value = env($key, null);
    if ($value === null || $value === '' || $value === false) {
        return $default;
    }
    if (is_array($value)) {
        $items = $value;
    } else {
        $items = explode(',', (string) $value);
    }

    $result = [];
    foreach ($items as $item) {
        if (!is_scalar($item)) {
            continue;
        }
        $trimmed = trim((string) $item);
        if ($trimmed !== '') {
            $result[] = $trimmed;
        }
    }

    return $result;
};

// 管理后台相关信息（全站唯一配置源，禁止在 app/admin/config/admin.php 重复定义同名键）
return [
    "cms_name"                          => "ZTBCMS开发框架", //CMS名称
    "cms_build"                         => '202612210308', //CMS流水号
    "cms_version"                       => "4.18.1", //CMS版本号
    "application_version"               => "0.0.0", //产品版本号
    "csrf_enabled"                      => env('security.admin_csrf_enabled', false),
    "admin_panel_security_code"         => (string) env('security.admin_panel_security_code', ''), //后台面板安全码
    // 登录防爆破与受信代理配置（支持通过 [SECURITY] 环境变量覆盖；Login 同时向后兼容 *_failed_* 与历史 *_faild_* 键名）
    "login_faild_time_interval"         => $parsePositiveIntEnv(['security.login_failed_time_interval', 'security.login_faild_time_interval'], 5), // 同 IP 登录失败判定时间间隔（分钟）
    "login_max_faild"                   => $parsePositiveIntEnv(['security.login_max_failed', 'security.login_max_faild'], 5), // 同 IP 登录失败判定次数
    "ban_login_time"                    => $parsePositiveIntEnv(['security.ban_login_time'], 30), // 同 IP 禁止登录时间（分钟）
    "login_account_faild_time_interval" => $parsePositiveIntEnv(['security.login_account_failed_time_interval', 'security.login_account_faild_time_interval'], 15), // 同账号连续失败判定时间间隔（分钟）
    "login_account_max_faild"           => $parsePositiveIntEnv(['security.login_account_max_failed', 'security.login_account_max_faild'], 5), // 同账号连续失败锁定阈值
    "login_account_ban_time"            => $parsePositiveIntEnv(['security.login_account_ban_time'], 15), // 同账号禁止登录时间（分钟）
    "proxy_server_ips"                  => $parseListEnv('security.proxy_server_ips', []), // 受信反向代理服务器 IP/CIDR 列表，留空表示不信任转发头
    "proxy_client_ip_headers"           => $parseListEnv('security.proxy_client_ip_headers', []), // 受信代理下允许解析的客户端 IP 请求头（需与 proxy_server_ips 显式配套配置，如 ['HTTP_X_FORWARDED_FOR']）
];
