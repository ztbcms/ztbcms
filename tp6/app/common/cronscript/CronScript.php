<?php

namespace app\common\cronscript;

use app\common\service\BaseService;

/**
 * 计划任务基类
 *
 * @package app\common\cronscript
 */
abstract class CronScript
{
    /** 限定脚本仅在指定模块安装后可用。 */
    public const REQUIRED_MODULE = '';

    /**
     * 执行任务回调
     *
     * @param  string  $cronId
     *
     * @return array 返回格式请参考 self::createReturn
     */
    abstract public function run($cronId);

    /**
     * 统一返回的结构
     *
     * @param  bool             $status
     * @param  mixed            $data
     * @param  string           $msg
     * @param  string|int|null  $code
     *
     * @return array
     */
    public static function createReturn($status, $data = [], $msg = '', $code = null)
    {
        return BaseService::createReturn($status, $data, $msg, $code);
    }
}
