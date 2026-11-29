<?php
/**
 * Author: jayinton
 */

// 系统配置

//引入cms数据库配置
$cmsDataConfig = require config_path()."dataconfig.php";

return [
    /* Cookie设置 */
    "cookie_prefix"      => $cmsDataConfig['COOKIE_PREFIX'] ?? '', //Cookie前缀

    /* 数据缓存设置 */
    'data_chache_prefix' => $cmsDataConfig['DATA_CACHE_PREFIX'] ?? '', // 缓存前缀
];


