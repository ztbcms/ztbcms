<?php

namespace app\common\service;

/**
 * 首页、安装向导及 CLI 共用的只读安装状态。
 */
class InstallState
{
    public const ENV_INSTALL_MARKER = '### ZTBCMS_INSTALL_START ###';
    public const ENV_INSTALL_END_MARKER = '### ZTBCMS_INSTALL_END ###';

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
     * 检查是否通过进程环境变量注入了非空 DATABASE_DATABASE（兼容容器/K8s 部署）
     * 不回退读取 .env 文件中的 database.database，避免复制 .env.example 后误关闭全新安装向导
     *
     * @return bool
     */
    public static function hasEnvDatabaseConfig(): bool
    {
        $dbName = self::readProcessEnv('DATABASE_DATABASE');
        return $dbName !== null && trim($dbName) !== '';
    }

    /**
     * 判断系统是否已安装
     * 优先级：
     * 1. 物理 install.lock 或 .env 安装区块标记 -> 已安装（不可被开关覆盖）
     * 2. ZTBCMS_INSTALLED 显式为 true -> 已安装
     * 3. ZTBCMS_ALLOW_INSTALL 显式为 true 或 ZTBCMS_INSTALLED 显式为 false -> 未安装
     * 4. 进程环境变量注入了非空 DATABASE_DATABASE -> 默认视为已安装
     * 5. 其他 -> 未安装
     *
     * @return bool
     */
    public static function isInstalled(): bool
    {
        if (self::hasInstallLock() || self::hasInstallEnvBlock()) {
            return true;
        }

        $explicitInstalled = self::parseEnvBool(self::readProcessEnv('ZTBCMS_INSTALLED'));
        if ($explicitInstalled === true) {
            return true;
        }

        $allowInstall = self::parseEnvBool(self::readProcessEnv('ZTBCMS_ALLOW_INSTALL'));
        if ($allowInstall === true || $explicitInstalled === false) {
            return false;
        }

        return self::hasEnvDatabaseConfig();
    }

    /**
     * 仅以进程级环境变量 getenv() 为权威来源
     * 避免 putenv() 清除或置空变量后误读过期的 $_ENV/$_SERVER 或 ThinkPHP Env 缓存残留
     *
     * @param string $envKey 系统环境变量名
     * @return string|null
     */
    protected static function readProcessEnv(string $envKey): ?string
    {
        $sysVal = getenv($envKey);
        if ($sysVal === false) {
            return null;
        }

        return (string) $sysVal;
    }

    /**
     * 解析环境变量布尔值（仅识别 true/1/yes/on 与 false/0/no/off，其余返回 null）
     *
     * @param string|null $value 原始环境变量值
     * @return bool|null
     */
    protected static function parseEnvBool(?string $value): ?bool
    {
        if ($value === null) {
            return null;
        }
        $normalized = strtolower(trim($value));
        if ($normalized === '') {
            return null;
        }
        if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }

        return null;
    }
}
