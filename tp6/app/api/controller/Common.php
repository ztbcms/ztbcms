<?php
/**
 * Author: Jayin Taung <tonjayin@gmail.com>
 */

namespace app\api\controller;

use think\Request;

class Common extends BaseApi
{
    /**
     * 登录信息
     * @return \think\response\Json
     */
    function authInfo(Request $request)
    {
        return self::makeJsonReturn(!!$request->authorization, $request->authorization);
    }
}
