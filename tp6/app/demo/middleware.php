<?php

use think\exception\HttpException;

return [
    static function ($request, Closure $next) {
        if (!demo_enabled()) {
            throw new HttpException(404, '页面不存在');
        }
        return $next($request);
    },
];
