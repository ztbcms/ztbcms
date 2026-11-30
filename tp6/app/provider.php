<?php
use app\admin\service\ModuleLifecycleService;
use app\common\contract\ModuleLifecycle;
use app\ExceptionHandle;
use app\Request;

// 容器Provider定义文件
return [
    ModuleLifecycle::class => ModuleLifecycleService::class,
    'think\Request'          => Request::class,
    'think\exception\Handle' => ExceptionHandle::class,
];
