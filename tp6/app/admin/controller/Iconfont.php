<?php
/**
 * Author: jayinton
 */

namespace app\admin\controller;



/**
 * iconfont 字体
 *
 * @package app\admin\controller
 */
class Iconfont extends AdminController
{
    public $noNeedPermission = ['index'];

    // 字体列表页
    public function index()
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        return view('index');
    }
}