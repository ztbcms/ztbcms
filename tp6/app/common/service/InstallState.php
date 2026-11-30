<?php

namespace app\common\service;

/**
 * 首页、安装向导及 CLI 共用的只读安装状态。
 */
class InstallState
{
    public const ENV_INSTALL_MARKER = '### ZTBCMS_INSTALL_START ###';

    /**
     * 检查是否存在安装锁文件
     *
     * @return bool
     */
    public static function hasInstallLock(): bool
    {
        return is_file(install_lock_path());
    }

    /**
     * 检查 .env 中是否已包含安装器生成的配置区块
     *
     * @return bool
     */
    public static function hasInstallEnvBlock(): bool
    {
        $envPath = root_path() . '.env';
        if (!is_file($envPath) || !is_readable($envPath)) {
            return false;
        }

        $content = file_get_contents($envPath);
        return is_string($content) && strpos($content, self::ENV_INSTALL_MARKER) !== false;
    }

    /**
     * 判断系统是否已安装（锁文件或 .env 安装配置任一存在即视为已安装）
     *
     * @return bool
     */
    public static function isInstalled(): bool
    {
        return self::hasInstallLock() || self::hasInstallEnvBlock();
    }
}
