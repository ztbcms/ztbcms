<?php
// +----------------------------------------------------------------------
// | 会话设置
// +----------------------------------------------------------------------

return (static function (): array {
    $readNonEmptyString = static function (string $key, ?string $default = null): ?string {
        $value = env($key);
        if (!is_string($value)) {
            return $default;
        }
        $trimmed = trim($value);
        return $trimmed !== '' ? $trimmed : $default;
    };

    $type = strtolower($readNonEmptyString('session.type', 'cache'));
    if (!in_array($type, ['cache', 'file'], true)) {
        $type = 'cache';
    }

    $store = $readNonEmptyString('session.store');
    if ($store !== null && strtolower($store) === 'null') {
        $store = null;
    }

    // 限制最大有效期（1 年且不溢出平台时间戳，规避 Cookie 溢出及 File Cache 12 位头部截断错位）
    $expire = 604800;
    $maxExpire = min(31536000, PHP_INT_MAX - time());
    $rawExpire = env('session.expire');
    if (is_int($rawExpire) || is_string($rawExpire)) {
        $validatedExpire = filter_var(
            is_string($rawExpire) ? trim($rawExpire) : $rawExpire,
            FILTER_VALIDATE_INT,
            [
                'options' => [
                    'min_range' => 1,
                    'max_range' => $maxExpire,
                ],
            ]
        );
        if ($validatedExpire !== false) {
            $expire = $validatedExpire;
        }
    }

    $prefix = $readNonEmptyString('session.prefix', 'SID_');
    if ($type === 'file' && preg_match('#[/\\\\]|\.\.#', $prefix) === 1) {
        $prefix = 'SID_';
    }

    return [
        // session name
        'name'           => $readNonEmptyString('session.name', 'SID'),
        // SESSION_ID的提交变量,解决flash上传跨域
        'var_session_id' => '',
        // 驱动方式：仅支持 cache / file；单节点文件模式需独立目录与自动过期回收时可设为 file
        'type'           => $type,
        // 存储连接标识（当 type=cache 时有效）：留空跟随 cache.default，多节点/并发场景可独立设为 redis
        'store'          => $store,
        // 过期时间（秒），默认 7 天（范围 1 ~ 31536000）
        'expire'         => $expire,
        // 前缀（type=file 时作为独立子目录名）
        'prefix'         => $prefix,
        // 文件存储目录（仅 type=file 时有效，留空默认 runtime/session/；内置 GC 会递归清理该目录下超期文件，禁止与业务缓存共用）
        'path'           => $readNonEmptyString('session.path', ''),
    ];
})();
