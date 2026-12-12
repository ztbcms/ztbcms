<?php

namespace app\common\middleware;

use app\admin\middleware\AdminAuth as AdminAuthMiddleware;

/**
 * 管理后台用户登录、权限检测中间件（旧命名空间薄兼容类）
 *
 * 实际实现已迁至 \app\admin\middleware\AdminAuth。
 * 保留本兼容类用于过渡期兼容既有第三方模块，计划在下一主版本（v5.0）移除。
 *
 * @deprecated 请改用 \app\admin\middleware\AdminAuth
 * @package app\common\middleware
 */
class AdminAuth extends AdminAuthMiddleware
{
}
