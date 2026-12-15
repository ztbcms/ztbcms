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

    $type = $readNonEmptyString('session.type', 'cache');

    $store = $readNonEmptyString('session.store');
    if ($store !== null && strtolower($store) === 'null') {
        $store = null;
    }

    $expire = 604800;
    $rawExpire = env('session.expire');
    if ((is_int($rawExpire) || is_string($rawExpire)) && !is_bool($rawExpire)) {
        $validatedExpire = filter_var(
            is_string($rawExpire) ? trim($rawExpire) : $rawExpire,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if ($validatedExpire !== false) {
            $expire = $validatedExpire;
        }
    }

    $prefix = $readNonEmptyString('session.prefix', 'SID_');
    if (strtolower($type) === 'file' && preg_match('#[/\\\\]|\.\.#', $prefix) === 1) {
        $prefix = 'SID_';
    }

    return [
        // session name
        'name'           => $readNonEmptyString('session.name', 'SID'),
        // SESSION_ID的提交变量,解决flash上传跨域
        'var_session_id' => '',
        // 驱动方式：默认 cache；单节点文件模式需独立目录与自动过期回收时可设为 file
        'type'           => $type,
        // 存储连接标识（当 type=cache 时有效）：留空跟随 cache.default，多节点/并发场景可独立设为 redis
        'store'          => $store,
        // 过期时间（秒），默认 7 天
        'expire'         => $expire,
        // 前缀（type=file 时作为独立子目录名）
        'prefix'         => $prefix,
        // 文件存储目录（仅 type=file 时有效，留空默认使用 runtime/session/）
        'path'           => $readNonEmptyString('session.path', ''),
    ];
})();
