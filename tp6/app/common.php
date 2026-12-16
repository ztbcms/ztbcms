<?php
// 应用公共文件

if (!function_exists('build_url')) {
    /**
     * 构建路由
     *
     * @param  string  $string
     * @param  array  $vars
     * @param  bool  $suffix
     * @param  bool  $domain
     *
     * @return string
     */
    function build_url($string, array $vars = [], $suffix = false, $domain = true)
    {
        if (strpos($string, '/') === 0) {
            return url($string, $vars, $suffix, $domain)->build();
        }
        return url('/'.$string, $vars, $suffix, $domain)->build();
    }
}

if (!function_exists('api_url')) {
    /**
     * 快捷生成API路由
     *
     * @param  string  $string  路由如：/a/b/c
     * @param  array  $vars
     *
     * @return string
     */
    function api_url($string, array $vars = [])
    {
        return build_url($string, $vars, false, true);
    }
}

if (!function_exists('createReturn')) {

    /**
     * 统一返回的格式
     *
     * @param  bool             $status
     * @param  mixed            $data  返回的内容
     * @param  string           $msg   提示的文案
     * @param  string|int|null  $code  状态值
     *
     * @return array
     */
    function createReturn($status, $data = [], $msg = '', $code = null)
    {
        return \app\common\service\BaseService::createReturn($status, $data, $msg, $code);
    }
}

if (!function_exists('cacheKey')) {
    /**
     * 生成cache key
     * @param  object  $obj 调用对象
     * @param  string  $method 调用方法
     * @param  array  $params 调用参数
     *
     * @return false|string
     */
    function cacheKey(object $obj, $method = '', $params = [])
    {
        $arr = [];
        $arr [] = get_class($obj);
        $arr [] = $method;
        foreach ($params as $key => $val) {
            $arr [] = $key.'='.$val;
        }
        return hash('md5', join(',', $arr));
    }
}

if (!function_exists('generateToken')) {
    /**
     * 生成token
     * @param string $salt 随机参数，用于分布式项目并发生成token
     *
     * @return false|string
     */
    function generateToken($salt = '')
    {
        return hash('sha256', $salt . microtime(true));
    }
}

if (!function_exists('generateUniqueId')) {
    /**
     * 生成唯一ID
     * 测试：50个进程随机生成100w个ID 不重复
     *
     * @return false|string
     */
    function generateUniqueId()
    {
        return md5(uniqid(getmypid(), true));
    }
}

if (!function_exists('now_ms')) {
    /**
     * 获取当前毫秒时间（Millisecond） 1s=1000ms
     *
     * @deprecated 计划于 v5.0 移除，请直接使用 (int) floor(microtime(true) * 1000) 或 hrtime(true)
     *
     * @return int
     */
    function now_ms()
    {
        list($usec, $sec) = explode(' ', microtime());
        return intval(($sec + $usec) * 1000);
    }
}

if (!function_exists('now_us')) {
    /**
     * 获取当前微秒时间（Microsecond） 1s=1000000us
     *
     * @deprecated 计划于 v5.0 移除，请直接使用 (int) floor(microtime(true) * 1000000) 或 hrtime(true)
     *
     * @return int
     */
    function now_us()
    {
        list($usec, $sec) = explode(' ', microtime());
        return intval(($sec + $usec) * 1000000);
    }
}

if (!function_exists('install_lock_path')) {
    /**
     * 安装锁文件路径
     *
     * @return string
     */
    function install_lock_path()
    {
        return root_path('app/install') . DIRECTORY_SEPARATOR . 'install.lock';
    }
}

if (!function_exists('demo_enabled')) {
    /**
     * 演示模块仅在调试环境显式启用。
     *
     * @return bool
     */
    function demo_enabled(): bool
    {
        return app()->isDebug() && filter_var(env('demo_enabled', false), FILTER_VALIDATE_BOOLEAN);
    }
}
