<?php
/**
 * User: jayinton
 * Date: 2020/10/9
 */

namespace app\admin\controller;


use app\admin\libs\module\ModuleInstaller;
use app\admin\libs\module\ModuleUninstaller;
use app\admin\service\ModuleService;
use app\admin\service\UserOperateLogService;
use app\common\libs\helper\PaginationHelper;
use think\facade\Db;
use think\facade\Request;

/**
 * 模块
 *
 * @package app\admin\controller
 */
class Module extends AdminController
{
    /**
     * 模块列表
     */
    public function index()
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        $action = Request::get('_action', '', 'trim');
        if ($action === 'getModuleList') {
            return $this->_getModuleList();
        }
        return view('index');
    }

    /**
     * 获取模块列表
     *
     * @return \think\response\Json
     */
    private function _getModuleList()
    {
        $page = PaginationHelper::normalizePage(input('page', 1));
        $limit = PaginationHelper::normalizeLimit(input('limit', 15), 15);

        $service = new ModuleService();
        $moduleList = $service->getLocalModuleList()['data'];
        //数量
        $total_items = count($moduleList);
        //把一个数组分割为新的数组块
        $dirs_arr = array_chunk($moduleList, $limit, true);
        //根据分页取到对应的模块列表数据
        $list = $dirs_arr[$page - 1] ?? [];
        return self::makeJsonReturn(true, [
            'page'        => $page,
            'limit'       => $limit,
            'total_items' => $total_items,
            'total_pages' => ceil($total_items / $limit),
            'items'       => $list,
        ]);
    }

    /**
     * 模块安装页面
     */
    public function install()
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        $rawModule = Request::get('module', '');
        $action = Request::get('_action', '', 'trim');
        if ($action === 'getDetail') {
            try {
                $module = ModuleService::assertValidModuleName($rawModule);
            } catch (\InvalidArgumentException $e) {
                return self::makeJsonReturn(false, null, $e->getMessage());
            }
            $moduleService = new ModuleService();
            $res = $moduleService->getModuleInfo($module);
            return json($res);
        }

        return view('install');
    }

    /**
     * 安装模块
     *
     * @return \think\response\Json
     */
    public function doInstallModule()
    {
        if (!self::isStrictHttpMethod('POST')) {
            return self::returnMethodNotAllowedJson('POST');
        }
        $rawModule = Request::post('module', '');
        try {
            $moduleName = ModuleService::assertValidModuleName($rawModule);
        } catch (\InvalidArgumentException $e) {
            return self::makeJsonReturn(false, null, $e->getMessage());
        }
        UserOperateLogService::addUserOperateLog([
            'source_type' => 'admin_module',
            'source'      => $moduleName,
            'content'     => '安装模块 '.$moduleName
        ]);
        $installer = new ModuleInstaller($moduleName);
        $res = $installer->run();
        return json($res);
    }

    /**
     * 卸载模块
     *
     * @return \think\response\Json
     */
    public function doUninstallModule()
    {
        if (!self::isStrictHttpMethod('POST')) {
            return self::returnMethodNotAllowedJson('POST');
        }
        $rawModule = Request::post('module', '');
        try {
            $moduleName = ModuleService::assertValidModuleName($rawModule);
        } catch (\InvalidArgumentException $e) {
            return self::makeJsonReturn(false, null, $e->getMessage());
        }
        if (ModuleService::isSystemModule($moduleName)) {
            return self::makeJsonReturn(false, null, "核心系统模块 {$moduleName} 禁止卸载");
        }
        UserOperateLogService::addUserOperateLog([
            'source_type' => 'admin_module',
            'source'      => $moduleName,
            'content'     => '卸载模块 '.$moduleName
        ]);
        $uninstaller = new ModuleUninstaller($moduleName);
        $res = $uninstaller->run();
        return json($res);
    }

}
