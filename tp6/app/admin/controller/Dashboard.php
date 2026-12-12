<?php
/**
 * User: jayinton
 * Date: 2020/9/18
 */

namespace app\admin\controller;

use think\facade\View;

/**
 * 仪表盘
 * Class Dashboard
 *
 * @package app\admin\controller
 */
class Dashboard extends AdminController
{
    public $noNeedPermission = ['index'];

    /**
     * 框架页
     * @return string
     */
    public function index()
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        return View::fetch('index');
    }
}
