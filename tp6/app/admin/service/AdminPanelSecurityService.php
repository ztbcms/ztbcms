<?php

namespace app\admin\service;

use think\facade\Config;
use think\facade\Session;

use app\common\service\BaseService;

/**
 * 后台面板安全码校验与会话授权管理服务
 *
 * @package app\admin\service
 */
class AdminPanelSecurityService extends BaseService
{
    /**
     * 安全码通过校验后写入会话的摘要键名（绑定当前配置安全码哈希，配置变更即自动失效）
     */
    const SESSION_KEY = '_admin_panel_security_code_hash';

    /**
     * @var static|null
     */
    private static $instance = null;

    /**
     * 获取服务单例
     *
     * @return static
     */
    public static function getInstance()
    {
        if (static::$instance === null) {
            static::$instance = new static();
        }
        return static::$instance;
    }

    /**
     * 获取当前配置的后台面板安全码（严格保留 "0" 等非空字符串）
     *
     * @return string 未启用或非法类型返回空字符串
     */
    public function getConfiguredSecurityCode(): string
    {
        $configured = Config::get('admin.admin_panel_security_code', '');
        if (is_string($configured)) {
            return $configured;
        }
        if (is_int($configured)) {
            return (string) $configured;
        }

        return '';
    }

    /**
     * 当前是否启用了后台面板安全码保护
     *
     * @return bool
     */
    public function isEnabled(): bool
    {
        return $this->getConfiguredSecurityCode() !== '';
    }

    /**
     * 使用常量时间严格校验调用方提供的安全码
     *
     * @param mixed $providedCode 调用方传入的安全码
     * @return bool
     */
    public function verifyProvidedCode($providedCode): bool
    {
        $configured = $this->getConfiguredSecurityCode();
        if ($configured === '') {
            return true;
        }
        if (!is_string($providedCode) || $providedCode === '') {
            return false;
        }

        return hash_equals($configured, $providedCode);
    }

    /**
     * 为当前会话签发绑定当前安全码摘要的通行标记
     *
     * @return void
     */
    public function grantSessionAccess(): void
    {
        $configured = $this->getConfiguredSecurityCode();
        if ($configured === '') {
            return;
        }
        Session::set(self::SESSION_KEY, $this->buildCodeDigest($configured));
    }

    /**
     * 撤销当前会话的安全码通行标记
     *
     * @return void
     */
    public function revokeSessionAccess(): void
    {
        Session::delete(self::SESSION_KEY);
    }

    /**
     * 校验当前会话是否已持有与当前安全码配置一致的通行标记
     *
     * @return bool
     */
    public function hasValidSessionAccess(): bool
    {
        $configured = $this->getConfiguredSecurityCode();
        if ($configured === '') {
            return true;
        }
        $stored = Session::get(self::SESSION_KEY);
        if (!is_string($stored) || $stored === '') {
            return false;
        }

        return hash_equals($this->buildCodeDigest($configured), $stored);
    }

    /**
     * 判断当前请求是否已通过安全码核验（会话已授权或本次请求显式携带匹配安全码）
     *
     * @param mixed $providedCode 请求显式透传的安全码（可选）
     * @return bool
     */
    public function isRequestAuthorized($providedCode = null): bool
    {
        if (!$this->isEnabled()) {
            return true;
        }
        if ($this->hasValidSessionAccess()) {
            return true;
        }

        return $providedCode !== null && $this->verifyProvidedCode($providedCode);
    }

    /**
     * 计算安全码摘要（用于会话绑定，避免在会话中明文留存安全码）
     *
     * @param string $code
     * @return string
     */
    protected function buildCodeDigest(string $code): string
    {
        return hash('sha256', 'ztbcms:admin_panel_security_code:' . $code);
    }
}
