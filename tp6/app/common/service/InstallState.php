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
     * 检查是否通过环境变量注入了非空数据库名称（兼容容器/K8s 部署）
     *
     * @return bool
     */
    public static function hasEnvDatabaseConfig(): bool
    {
        $dbName = self::readEnvValue('DATABASE_DATABASE', 'database.database');
        return $dbName !== null && trim($dbName) !== '';
    }

    /**
     * 判断系统是否已安装
     * 优先级：
     * 1. 物理 install.lock 或 .env 安装区块标记 -> 已安装（不可被开关覆盖）
     * 2. ZTBCMS_INSTALLED 显式为 true -> 已安装
     * 3. ZTBCMS_ALLOW_INSTALL 显式为 true 或 ZTBCMS_INSTALLED 显式为 false -> 未安装
     * 4. 环境变量注入了非空 DATABASE_DATABASE -> 默认视为已安装
     * 5. 其他 -> 未安装
     *
     * @return bool
     */
    public static function isInstalled(): bool
    {
        if (self::hasInstallLock() || self::hasInstallEnvBlock()) {
            return true;
        }

        $explicitInstalled = self::parseEnvBool(self::readEnvValue('ZTBCMS_INSTALLED', 'ztbcms_installed'));
        if ($explicitInstalled === true) {
            return true;
        }

        $allowInstall = self::parseEnvBool(self::readEnvValue('ZTBCMS_ALLOW_INSTALL', 'ztbcms_allow_install'));
        if ($allowInstall === true || $explicitInstalled === false) {
            return false;
        }

        return self::hasEnvDatabaseConfig();
    }

    /**
     * 安全读取环境变量（优先使用 getenv，避免 putenv 置空/清除后误读旧的 $_ENV/$_SERVER 残留）
     *
     * @param string $envKey       系统环境变量名（如 DATABASE_DATABASE）
     * @param string $frameworkKey ThinkPHP Env 点分键名（如 database.database）
     * @return string|null
     */
    protected static function readEnvValue(string $envKey, string $frameworkKey): ?string
    {
        $sysVal = getenv($envKey);
        if ($sysVal !== false) {
            return (string) $sysVal;
        }

        if (array_key_exists($envKey, $_ENV)) {
            return (string) $_ENV[$envKey];
        }

        if (array_key_exists($envKey, $_SERVER)) {
            return (string) $_SERVER[$envKey];
        }

        if (function_exists('app')) {
            try {
                $app = app();
                if ($app !== null && isset($app->env)) {
                    $val = $app->env->get($frameworkKey, null);
                    if ($val !== null) {
                        if (is_bool($val)) {
                            return $val ? 'true' : 'false';
                        }
                        return (string) $val;
                    }
                }
            } catch (\Throwable $e) {
            }
        }

        return null;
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
