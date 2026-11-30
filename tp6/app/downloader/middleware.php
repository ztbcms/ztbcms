<?php

use app\admin\service\ModuleService;
use think\Request;

return [
    static function (Request $request, Closure $next) {
        if (!(new ModuleService())->isInstall('downloader')) {
            abort(404, '下载中心未安装');
        }

        return $next($request);
    },
];
