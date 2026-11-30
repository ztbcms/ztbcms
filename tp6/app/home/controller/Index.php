<?php

namespace app\home\controller;

use app\BaseController;
use app\common\model\ConfigModel;
use app\common\service\InstallState;
use think\facade\Log;

class Index extends BaseController
{
    /**
     * 首页
     *
     * @return \think\response\View
     */
    public function index()
    {
        if (!filter_var(env('home_welcome_enabled', true), FILTER_VALIDATE_BOOLEAN)) {
            abort(404, '页面不存在');
        }

        $installed = InstallState::isInstalled();
        $enableInstall = !$installed && is_dir(base_path('install'));

        $config = [];
        try {
            $config = ConfigModel::getConfigs();
        } catch (\Throwable $e) {
            // 未安装时数据库不可用属于预期情况，已安装时才记录
            if ($installed) {
                Log::warning('home 首页读取站点配置失败：' . $e->getMessage());
            }
        }
        $site_config = [
            'sitename' => $config['sitename'] ?? 'ZTBCMS',
            'siteinfo' => $config['siteinfo'] ?? '高性能、模块化应用开发框架',
        ];
        return view('index', [
            'enable_install' => $enableInstall, // 是否允许安装框架
            'site_config'    => $site_config,
        ]);
    }
}
