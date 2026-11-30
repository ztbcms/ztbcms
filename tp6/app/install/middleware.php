<?php

use think\exception\HttpException;
use app\common\service\InstallState;

return [
    static function ($request, Closure $next) {
        if (InstallState::isInstalled()) {
            throw new HttpException(404, '安装向导已关闭');
        }
        return $next($request);
    },
];
