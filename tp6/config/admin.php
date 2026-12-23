<?php

$parseStrictPositiveInt = static function ($value): ?int {
    if (is_bool($value) || !is_scalar($value)) {
        return null;
    }
    if (is_int($value)) {
        return $value > 0 ? $value : null;
    }
    if (!is_string($value)) {
        return null;
    }
    $trimmed = trim($value);
    if ($trimmed === '' || !preg_match('/^[1-9]\d*$/', $trimmed)) {
        return null;
    }
    $parsed = filter_var($trimmed, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return $parsed === false ? null : (int) $parsed;
};

$parsePositiveIntEnv = static function (array $keys, int $default) use ($parseStrictPositiveInt): int {
    foreach ($keys as $key) {
        $parsed = $parseStrictPositiveInt(env($key, null));
        if ($parsed !== null) {
            return $parsed;
        }
    }

    return max(1, $default);
};

$parseRawStringEnv = static function (string $key, string $default = ''): string {
    $normalizedKey = strtoupper(str_replace('.', '_', $key));
    $allEnv = \think\facade\Env::get();
    if (is_array($allEnv) && array_key_exists($normalizedKey, $allEnv)) {
        $raw = $allEnv[$normalizedKey];
    } else {
        $sysEnv = getenv('PHP_' . $normalizedKey);
        $raw = $sysEnv === false ? null : $sysEnv;
    }

    if (is_string($raw)) {
        return $raw;
    }
    if (is_int($raw)) {
        return (string) $raw;
    }

    return $default;
};

$parseListEnv = static function (string $key, array $default = []): array {
    $value = env($key, null);
    if ($value === null || $value === '' || $value === false || is_bool($value)) {
        return $default;
    }
    if (is_array($value)) {
        $items = $value;
    } elseif (is_string($value)) {
        $items = explode(',', $value);
    } else {
        return $default;
    }

    $result = [];
    foreach ($items as $item) {
        if (is_bool($item) || !is_scalar($item)) {
            continue;
        }
        $trimmed = trim((string) $item);
        if ($trimmed !== '') {
            $result[] = $trimmed;
        }
    }

    return $result;
};

$parseProxyIpListEnv = static function (string $key, array $default = []) use ($parseListEnv): array {
    $items = $parseListEnv($key, $default);
    $valid = [];
    foreach ($items as $entry) {
        if (strpos($entry, '/') === false) {
            if (filter_var($entry, FILTER_VALIDATE_IP) !== false) {
                $valid[] = $entry;
            }
            continue;
        }

        $parts = explode('/', $entry);
        if (count($parts) !== 2) {
            continue;
        }
        [$subnet, $prefixStr] = $parts;
        if ($subnet === '' || $prefixStr === '' || !preg_match('/^(0|[1-9]\d*)$/', $prefixStr)) {
            continue;
        }
        $isIpv4 = filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        $isIpv6 = !$isIpv4 && filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        if (!$isIpv4 && !$isIpv6) {
            continue;
        }
        $prefix = (int) $prefixStr;
        $maxBits = $isIpv4 ? 32 : 128;
        if ($prefix < 0 || $prefix > $maxBits) {
            continue;
        }
        $valid[] = $subnet . '/' . $prefix;
    }

    return $valid;
};

// 管理后台相关信息（全站唯一配置源，禁止在 app/admin/config/admin.php 重复定义同名键）
return [
    "cms_name"                          => "ZTBCMS开发框架", //CMS名称
    "cms_build"                         => '202612232120', //CMS流水号
    "cms_version"                       => "4.18.3", //CMS版本号
    "application_version"               => "0.0.0", //产品版本号
    "csrf_enabled"                      => env('security.admin_csrf_enabled', false),
    "admin_panel_security_code"         => $parseRawStringEnv('security.admin_panel_security_code', ''), //后台面板安全码
    // 登录防爆破与受信代理配置（支持通过 [SECURITY] 环境变量覆盖；Login 同时向后兼容 *_failed_* 与历史 *_faild_* 键名）
    "login_faild_time_interval"         => $parsePositiveIntEnv(['security.login_failed_time_interval', 'security.login_faild_time_interval'], 5), // 同 IP 登录失败判定时间间隔（分钟）
    "login_max_faild"                   => $parsePositiveIntEnv(['security.login_max_failed', 'security.login_max_faild'], 5), // 同 IP 登录失败判定次数
    "ban_login_time"                    => $parsePositiveIntEnv(['security.ban_login_time'], 30), // 同 IP 禁止登录时间（分钟）
    "login_account_faild_time_interval" => $parsePositiveIntEnv(['security.login_account_failed_time_interval', 'security.login_account_faild_time_interval'], 15), // 同账号连续失败判定时间间隔（分钟）
    "login_account_max_faild"           => $parsePositiveIntEnv(['security.login_account_max_failed', 'security.login_account_max_faild'], 5), // 同账号连续失败锁定阈值
    "login_account_ban_time"            => $parsePositiveIntEnv(['security.login_account_ban_time'], 15), // 同账号禁止登录时间（分钟）
    "proxy_server_ips"                  => $parseProxyIpListEnv('security.proxy_server_ips', []), // 受信反向代理服务器 IP/CIDR 列表，留空表示不信任转发头
    "proxy_client_ip_headers"           => $parseListEnv('security.proxy_client_ip_headers', []), // 受信代理下允许解析的客户端 IP 请求头（需与 proxy_server_ips 显式配套配置，如 ['HTTP_X_FORWARDED_FOR']）
];
