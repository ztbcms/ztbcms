<?php

use think\exception\HttpException;

return [
    static function ($request, Closure $next) {
        throw new HttpException(404, '页面不存在');
    },
];
