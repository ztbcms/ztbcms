<?php
/**
 * User: jayinton
 * Date: 2020/9/18
 */

namespace app\admin\controller;


use app\admin\model\MenuModel;
use app\admin\model\RoleModel;
use app\admin\service\AccessService;
use app\admin\service\AdminUserService;

class AdminApi extends AdminController
{
    public $noNeedPermission = ['getPermissionInfo', 'getAdminUserInfo'];

    /**
     * 获取后台权限信息
     * - 显示的权限菜单
     * - 所有权限列表
     */
    public function getPermissionInfo()
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        $operatorRoleId = AdminUserService::getInstance()->getRealtimeOperatorRoleId();
        if ($operatorRoleId <= 0) {
            return self::makeJsonReturn(false, null, '当前登录用户无权限操作');
        }

        $menuModel = new MenuModel();
        $menuList = $menuModel->getAdminUserMenuTree($operatorRoleId);
        $accessService = new AccessService();
        $role_access_list = $accessService->getAccessListByRoleId($operatorRoleId)['data'];
        $ret = [
            'menuList' => $menuList,
            'roleAccessList' => $role_access_list
        ];
        return self::makeJsonReturn(true, $ret);
    }

    /**
     * 获取后台管理员信息
     */
    public function getAdminUserInfo()
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        $adminUserService = AdminUserService::getInstance();
        $sessionUserInfo = session(AdminUserService::KEY_USER_INFO);
        $userId = is_array($sessionUserInfo) ? (int) ($sessionUserInfo['id'] ?? 0) : 0;
        if ($userId <= 0) {
            $userId = (int) $adminUserService->isLogin();
        }
        $adminUser = $userId > 0 ? $adminUserService->getRealtimeUserInfoById($userId) : null;
        if (!empty($adminUser)) {
            $role = RoleModel::where(['id' => $adminUser['role_id']])->find();
            $adminUser['role_name'] = $role['name'] ?? '';
            return self::makeJsonReturn(true, $adminUser);
        }

        return self::makeJsonReturn(true, []);
    }


}
