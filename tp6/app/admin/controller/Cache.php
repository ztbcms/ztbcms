<?php

namespace app\admin\controller;

use think\facade\App;
use think\facade\Request;
use think\facade\View;

use app\admin\service\AdminConfigService;
use app\common\libs\helper\FileHelper;

/**
 * 后台缓存管理
 *
 * @package app\admin\controller
 */
class Cache extends AdminController
{
    /**
     * 显示缓存管理页面（仅限严格 GET）
     *
     * @return mixed
     */
    public function cache()
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        if (Request::has('type', 'get')) {
            return self::returnMethodNotAllowedJson('POST');
        }

        return View::fetch('cache');
    }

    /**
     * 执行缓存或运行日志清理（仅限严格 POST，独立 RBAC 写权限节点）
     *
     * @return \think\response\Json
     */
    public function clear()
    {
        if (!self::isStrictHttpMethod('POST')) {
            return self::returnMethodNotAllowedJson('POST');
        }

        set_time_limit(0);
        $rawType = Request::post('type', '');
        $type = is_string($rawType) ? trim($rawType) : '';
        if ($type === 'site') {
            // 清除后台配置缓存
            AdminConfigService::getInstance()->clearConfigCache();
            // 清除公共文件缓存
            $this->clearDirectory($this->getRuntimeRootPath() . 'cache');
            return json(self::createReturn(true, '', '清除成功'));
        } elseif ($type === 'template') {
            // 清除所有应用的模板编译缓存
            $this->clearApplicationRuntimeDirectories('temp');
            return json(self::createReturn(true, '', '清除成功'));
        } elseif ($type === 'logs') {
            // 清除公共日志及所有应用日志
            $this->clearDirectory($this->getRuntimeRootPath() . 'log');
            $this->clearApplicationRuntimeDirectories('log');
            return json(self::createReturn(true, '', '清除成功'));
        }

        return self::returnErrorJson('参数异常');
    }

    /**
     * 获取公共运行时目录
     *
     * @return string
     */
    protected function getRuntimeRootPath(): string
    {
        return App::getRootPath() . 'runtime' . DIRECTORY_SEPARATOR;
    }

    /**
     * 清除所有应用下指定名称的运行时目录
     *
     * @param string $directoryName 目录名称
     * @return void
     */
    private function clearApplicationRuntimeDirectories(string $directoryName): void
    {
        $separators = DIRECTORY_SEPARATOR === '\\' ? "/\\" : '/';
        $runtimeRoot = rtrim($this->getRuntimeRootPath(), $separators);
        $realRuntimeRoot = realpath($runtimeRoot);
        if ($runtimeRoot === '' || $realRuntimeRoot === false) {
            return;
        }

        $paths = glob(
            $runtimeRoot . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . $directoryName,
            GLOB_ONLYDIR
        ) ?: [];

        foreach ($paths as $path) {
            $normalizedPath = FileHelper::normalizeDirectoryPath($path);
            if ($normalizedPath === null) {
                continue;
            }
            $appDir = dirname($normalizedPath);
            if (is_link($appDir) || is_link($normalizedPath)) {
                continue;
            }
            $realPath = realpath($normalizedPath);
            if ($realPath === false || strpos($realPath, $realRuntimeRoot . DIRECTORY_SEPARATOR) !== 0) {
                continue;
            }
            $this->clearDirectory($normalizedPath);
        }
    }

    /**
     * 清除指定目录内的所有文件和子目录（禁止符号链接及越界出 runtime 根目录）
     *
     * @param string $path 目录路径
     * @return void
     */
    private function clearDirectory(string $path): void
    {
        $normalizedPath = FileHelper::normalizeDirectoryPath($path);
        if ($normalizedPath === null || is_link($normalizedPath) || !is_dir($normalizedPath)) {
            return;
        }

        $separators = DIRECTORY_SEPARATOR === '\\' ? "/\\" : '/';
        $runtimeRoot = rtrim($this->getRuntimeRootPath(), $separators);
        $realRuntimeRoot = realpath($runtimeRoot);
        $realPath = realpath($normalizedPath);
        if ($realRuntimeRoot === false || $realPath === false || strpos($realPath, $realRuntimeRoot . DIRECTORY_SEPARATOR) !== 0) {
            return;
        }

        (new FileHelper())->deldir($normalizedPath);
    }
}
