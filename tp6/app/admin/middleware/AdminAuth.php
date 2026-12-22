<?php

namespace app\admin\middleware;

use think\facade\Config;
use think\facade\View;
use think\Request;
use think\Response;

use app\admin\model\AdminUserModel;
use app\admin\service\AdminUserService;
use app\admin\service\RbacService;
use app\admin\service\RoleService;

/**
 * 管理后台用户登录、权限检测
 *
 * 注意：使用该中间件前，请确保session中间件 \think\middleware\SessionInit::class 已启用且先于此中间件启用
 *
 * @package app\admin\middleware
 */
class AdminAuth
{
    /**
     * 处理请求
     * 校验流程： 登录验证 => 用户禁用状态检测 => 菜单权限验证
     *
     * @param  \think\Request  $request
     * @param  \Closure  $next
     *
     * @return Response
     */
    public function handle($request, \Closure $next)
    {
        // 是否需要登录判定
        $noNeedLogin = $request->noNeedLogin ?? []; // controller 设置忽略需登录验证
        if ($this->_checkActionMatch($request->action(), $noNeedLogin)) {
            // 不需要验证登录
            return $next($request);
        } else {
            // 登录验证
            $adminUserService = AdminUserService::getInstance();
            $userId = (int) $adminUserService->isLogin();
            if ($userId <= 0) {
                return $this->_handleUnlogin($request);
            }

            $userInfo = $adminUserService->getRealtimeUserInfoById($userId);
            if (empty($userInfo)) {
                $adminUserService->logout();
                return $this->_handleUnlogin($request);
            }

            // 账号是否处于启用状态
            if ((int) ($userInfo['status'] ?? AdminUserModel::STATUS_DISABLE) !== AdminUserModel::STATUS_ENABLE) {
                return $this->_handleDisabled($request, '账号已被禁用');
            }

            // 角色是否处于启用状态（禁用角色禁止继续访问含免权限接口在内的任何后台入口）
            if (!(new RoleService())->isRoleEnabled($userInfo['role_id'] ?? 0)) {
                return $this->_handleDisabled($request, '角色已被禁用');
            }

            // 权限检测
            $noNeedPermission = $request->noNeedPermission ?? []; // controller 设置忽略需菜单权限验证
            // 该方法是否需要权限检测
            if ($this->_checkActionMatch($request->action(), $noNeedPermission)) {
                // 不需要检测
                return $next($request);
            } else {
                // 菜单验证
                $hasPermission = $this->hasAccessPermission($userInfo['role_id'], $request);
                if (!$hasPermission) {
                    return $this->_handleNoPermiassion($request);
                }
            }
        }

        return $next($request);
    }

    /**
     * 检测控制器的方法是否匹配
     *
     * @param $action
     * @param $arr
     *
     * @return bool
     */
    public function _checkActionMatch($action, array $arr)
    {
        if (empty($arr)) {
            return false;
        }

        $arr = array_map('strtolower', $arr);
        // 是否存在, * 为忽略全部
        if (in_array(strtolower($action), $arr) || in_array('*', $arr)) {
            return true;
        }

        // 没找到匹配
        return false;
    }

    // 账号或角色已被禁用
    private function _handleDisabled(Request $request, string $message = '账号已被禁用')
    {
        // 退出账户
        AdminUserService::getInstance()->logout();
        if ($request->isAjax()) {
            return json(createReturn(false, null, $message, 403));
        } else {
            $file = 'common/403';
            $template_file = app_path(Config::get('view.view_dir_name')) . $file . '.' . Config::get('view.view_suffix');
            if (!file_exists($template_file)) {
                // 默认使用admin模块样式
                $template_file = base_path() . 'admin' . DIRECTORY_SEPARATOR . Config::get('view.view_dir_name') . DIRECTORY_SEPARATOR . $file . '.' . Config::get('view.view_suffix');
            }
            return response(View::fetch($template_file, ['title' => $message]));
        }
    }

    // 处理未登录情况
    private function _handleUnlogin(Request $request)
    {
        if ($request->isAjax()) {
            return json(createReturn(false, null, '请登录账号', 401));
        } else {
            $file = 'common/401';
            $template_file = app_path(Config::get('view.view_dir_name')) . $file . '.' . Config::get('view.view_suffix');
            if (!file_exists($template_file)) {
                // 默认使用admin模块样式
                $template_file = base_path() . 'admin' . DIRECTORY_SEPARATOR . Config::get('view.view_dir_name') . DIRECTORY_SEPARATOR . $file . '.' . Config::get('view.view_suffix');
            }
            return response(View::fetch($template_file));
        }
    }

    /**
     * 权限检测
     *
     * @param  int|string  $roleId   已通过账号状态检查的管理员角色 ID
     * @param  Request     $request  当前请求对象
     *
     * @return bool
     */
    private function hasAccessPermission($roleId, Request $request): bool
    {
        $app = trim((string) app('http')->getName());
        $controller = trim((string) $request->controller());
        $action = trim((string) $request->action());

        if ($app === '' || $controller === '' || $action === '') {
            return false;
        }

        $rbacService = new RbacService();
        $res = $rbacService->enableRoleAccess($roleId, $app, $controller, $action);
        return !empty($res['status']);
    }

    // 无权限情况
    private function _handleNoPermiassion(Request $request)
    {
        if ($request->isAjax()) {
            return json(createReturn(false, null, '无权限', 403));
        } else {
            $file = 'common/403';
            $template_file = app_path(Config::get('view.view_dir_name')) . $file . '.' . Config::get('view.view_suffix');
            if (!file_exists($template_file)) {
                // 默认使用admin模块样式
                $template_file = base_path() . 'admin' . DIRECTORY_SEPARATOR . Config::get('view.view_dir_name') . DIRECTORY_SEPARATOR . $file . '.' . Config::get('view.view_suffix');
            }
            return response(View::fetch($template_file));
        }
    }
}
