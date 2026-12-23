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
use think\facade\Log;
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
        $installer = new ModuleInstaller($moduleName);
        $res = $installer->run();
        $this->recordModuleAuditLog($moduleName, '安装模块', $res);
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
        $moduleService = new ModuleService();
        $checkRes = $moduleService->checkUninstallAllowed($rawModule);
        if (!$checkRes['status']) {
            return json($checkRes);
        }
        $moduleName = $checkRes['data']['module'];
        $uninstaller = new ModuleUninstaller($moduleName);
        $res = $uninstaller->run();
        $this->recordModuleAuditLog($moduleName, '卸载模块', $res);
        return json($res);
    }

    /**
     * 后置记录模块装卸审计日志（记录真实成败且不覆盖主流程返回值）
     *
     * @param string $moduleName 模块名
     * @param string $actionText 操作描述（安装模块 / 卸载模块）
     * @param array  $result     装卸执行结果
     * @return void
     */
    private function recordModuleAuditLog(string $moduleName, string $actionText, array $result): void
    {
        $ok = !empty($result['status']);
        $content = $ok
            ? "{$actionText} {$moduleName} 成功"
            : "{$actionText} {$moduleName} 失败：" . mb_substr((string) ($result['msg'] ?? ''), 0, 180, 'UTF-8');
        try {
            UserOperateLogService::addUserOperateLog([
                'source_type' => 'admin_module',
                'source'      => $moduleName,
                'content'     => mb_substr($content, 0, 255, 'UTF-8'),
            ]);
        } catch (\Throwable $e) {
            try {
                Log::warning(
                    '模块操作审计日志写入失败 module={module} action={action} error={error}',
                    [
                        'module' => $moduleName,
                        'action' => $actionText,
                        'error'  => preg_replace('/[\r\n]+/', ' ', $e->getMessage()),
                    ]
                );
            } catch (\Throwable $ignore) {
                // 忽略日志通道异常
            }
        }
    }

}
