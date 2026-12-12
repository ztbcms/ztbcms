<?php
/**
 * User: jayinton
 * Date: 2020/9/18
 */

namespace app\admin\controller;


use app\admin\model\AdminUserModel;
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
        $userInfo = AdminUserService::getInstance()->getInfo();
        $adminUser = AdminUserModel::where(['id' => $userInfo['id']])->withoutField('password,verify')->findOrEmpty();
        if (!$adminUser->isEmpty()) {
            // 保持与原数据库直接查询一致，不将 create_time/update_time 格式化为日期字符串
            $adminUser->setDateFormat(false);
            $role = RoleModel::where(['id' => $adminUser['role_id']])->find();
            $adminUser['role_name'] = $role['name'] ?? '';
        }

        return self::makeJsonReturn(true, $adminUser->toArray());
    }


}
