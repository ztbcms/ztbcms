<?php

use think\facade\Route;

Route::get('upload/config', 'Upload/getUploadConfig')->completeMatch();
Route::post('upload/file', 'Upload/upload')->completeMatch();
Route::post('upload/local-direct', 'Upload/uploadLocalDirect')->completeMatch();
Route::get('upload/credential', 'Upload/getDirectUploadCredential')->completeMatch();
Route::post('upload/record', 'Upload/saveDirectUploadRecord')->completeMatch();

// 阻止未匹配的上传请求回退到自动控制器分发。
Route::any('upload/<path>', function () {
    abort(404, '上传接口不存在');
})->pattern(['path' => '.+']);
