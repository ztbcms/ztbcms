<?php

$parseCorsListEnv = static function (string $key, array $default = []): array {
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

$parseCorsBoolEnv = static function (string $key, bool $default = false): bool {
    $value = env($key, null);
    if ($value === null || $value === '') {
        return $default;
    }
    if (is_bool($value)) {
        return $value;
    }
    if (is_int($value)) {
        return $value !== 0;
    }
    if (is_string($value)) {
        $lower = strtolower(trim($value));
        if (in_array($lower, ['1', 'true', 'on', 'yes'], true)) {
            return true;
        }
        if (in_array($lower, ['0', 'false', 'off', 'no'], true)) {
            return false;
        }
    }

    return $default;
};

$parseCorsNonNegativeIntEnv = static function (string $key, int $default): int {
    $value = env($key, null);
    if (is_bool($value) || !is_scalar($value)) {
        return max(0, $default);
    }
    if (is_int($value)) {
        return $value >= 0 ? $value : max(0, $default);
    }
    if (!is_string($value)) {
        return max(0, $default);
    }
    $trimmed = trim($value);
    if ($trimmed === '' || !preg_match('/^(0|[1-9]\d*)$/', $trimmed)) {
        return max(0, $default);
    }
    $parsed = filter_var($trimmed, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    return $parsed === false ? max(0, $default) : (int) $parsed;
};

// 跨域资源共享（CORS）安全配置
return [
    // 允许跨域的 Origin 白名单，例如 ['https://app.example.com']；默认空数组（拒绝任意跨站读取）
    // 如需公开无凭证跨域可显式配置 ['*']，此时将严格禁止下发 Access-Control-Allow-Credentials
    'allowed_origins'   => $parseCorsListEnv('cors.allowed_origins', []),
    // 是否允许携带凭证（仅在命中显式具体域名白名单时生效，与 '*' 互斥）
    'allow_credentials' => $parseCorsBoolEnv('cors.allow_credentials', false),
    // 预检请求缓存时间（秒）
    'max_age'           => $parseCorsNonNegativeIntEnv('cors.max_age', 3600),
    // 允许的 HTTP 方法
    'allowed_methods'   => $parseCorsListEnv('cors.allowed_methods', ['GET', 'POST', 'PATCH', 'PUT', 'DELETE', 'OPTIONS']),
    // 允许的请求头（浏览器要求预检显式允许 Authorization）
    'allowed_headers'   => $parseCorsListEnv('cors.allowed_headers', ['Authorization', 'Content-Type', 'X-Requested-With', 'Accept', 'Origin']),
    // 允许浏览器 JS 读取的额外响应头
    'exposed_headers'   => $parseCorsListEnv('cors.exposed_headers', []),
];
