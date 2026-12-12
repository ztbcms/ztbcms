<?php

namespace app\common\controller;

use app\admin\controller\AdminController as AdminBaseController;

/**
 * 管理后台基础控制器（旧命名空间薄兼容类）
 *
 * 实际实现已迁至 \app\admin\controller\AdminController。
 * 保留本兼容类用于过渡期兼容既有第三方模块，计划在下一主版本（v5.0）移除。
 *
 * @deprecated 请改用 \app\admin\controller\AdminController
 * @package app\common\controller
 */
class AdminController extends AdminBaseController
{
}
