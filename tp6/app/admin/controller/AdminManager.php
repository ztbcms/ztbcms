<?php

/**
 * author: Jayin <tonjayin@gmail.com>
 */

namespace app\admin\controller;

use think\facade\Request;
use think\response\Json;
use app\admin\model\AdminUserModel;
use app\admin\model\RoleModel;
use app\admin\service\AdminManagerService;
use app\admin\service\AdminUserService;
use app\admin\service\RoleService;
use app\common\controller\AdminController;
use app\common\libs\helper\PaginationHelper;
use app\common\libs\helper\TreeHelper;
use app\common\service\BaseService;

/**
 * 管理员
 */
class AdminManager extends AdminController
{
    public $noNeedPermission = ['editMyBasicsInfo', 'changePassword', 'getManagerList'];

    /**
     * 用户基本信息
     */
    function myBasicsInfo()
    {
        $userInfo = AdminUserService::getInstance()->getInfo();
        if (Request::isPost()) {
            // 编辑我的基本资料
            $user_data = array(
                'nickname' => Request::param('nickname'),
                'email'    => Request::param('email'),
                'remark'   => Request::param('remark'),
            );
            $adminManagerService = new AdminManagerService();
            $res = $adminManagerService->updateBasicInfo($userInfo['id'], $user_data);
            return json($res);
        }
        return view(
            'myBasicsInfo', ['user' => $userInfo]
        );
    }

    /**
     * 编辑密码
     */
    function changePassword()
    {
        $userInfo = AdminUserService::getInstance()->getInfo();
        if (Request::isPost()) {
            $oldPass = Request::param('password', '', 'trim');
            $newPass = Request::param('new_password', '', 'trim');
            $new_pwdconfirm = Request::param('new_pwdconfirm', '', 'trim');

            if (empty($oldPass)) {
                return json(self::createReturn(false, null, '请输入旧密码'));
            }

            if ($newPass != $new_pwdconfirm) {
                return json(self::createReturn(false, null, '两次密码不相同'));
            }

            $adminUserService = new AdminUserService();
            $res = $adminUserService->changePassword($userInfo['id'], $newPass, $oldPass);
            if ($res['status']) {
                //退出登录
                $adminUserService->logout();
                return json(self::createReturn(true, [
                    'rediret_url' => api_url("/admin/Login/index") //跳转链接
                ], '密码已经更新，请重新登录'));
            } else {
                return json(self::createReturn(false, null, $res['msg']));
            }
        }
        return view('changePassword', ['user' => $userInfo]);
    }

    /**
     * 管理员列表
     */
    function index()
    {
        $role_id = Request::param('role_id');
        return view('index', [
            'role_id' => $role_id
        ]);
    }

    /**
     * 新增
     * @return \think\response\Json|\think\response\View
     */
    function managerAdd()
    {
        if (Request::isPost()) {
            $data = Request::post();
            if(!isset($data['username']) || empty($data['username'])){
                return json(self::createReturn(false, null, '用户名不能为空'));
            }
            if(!isset($data['nickname']) || empty($data['nickname'])){
                return json(self::createReturn(false, null, '呢称不能为空'));
            }
            if(!isset($data['role_id']) || empty($data['role_id'])){
                return json(self::createReturn(false, null, '角色不能为空'));
            }
            if(!isset($data['email']) || empty($data['email'])){
                return json(self::createReturn(false, null, '邮箱不能为空'));
            }
            if (empty($data['password']) || $data['password'] !== $data['pwdconfirm']) {
                return json(self::createReturn(false, null, '密码不一致'));
            }
            $adminManagerService = new AdminManagerService();
            $res = $adminManagerService->addOrEditAdminManager($data);
            return json($res);
        }
        return view('managerAddOrEdit');
    }

    /**
     * 编辑
     * @return \think\response\Json|\think\response\View
     */
    function managerEdit()
    {
        if (Request::isGet()) {
            // 获取详情
            if (Request::get('_action') === 'getDetail') {
                return $this->getDetail();
            }
        }
        if (Request::isPost()) {
            $data = Request::post();
            if(!isset($data['username']) || empty($data['username'])){
                return json(self::createReturn(false, null, '用户名不能为空'));
            }
            if(!isset($data['nickname']) || empty($data['nickname'])){
                return json(self::createReturn(false, null, '呢称不能为空'));
            }
            if(!isset($data['role_id']) || empty($data['role_id'])){
                return json(self::createReturn(false, null, '角色不能为空'));
            }
            if(!isset($data['email']) || empty($data['email'])){
                return json(self::createReturn(false, null, '邮箱不能为空'));
            }
            if (!empty($data['password'])) {
                if ($data['password'] !== $data['pwdconfirm']) {
                    return json(self::createReturn(false, null, '密码不一致'));
                }
            }
            $adminManagerService = new AdminManagerService();
            $res = $adminManagerService->addOrEditAdminManager($data);
            return json($res);
        }
        $id = Request::param('id');
        return view('managerAddOrEdit', [
            'id' => $id
        ]);
    }

    /**
     * 获取当前管理员可管理的成员，显式传入 page 时返回分页数据。
     *
     * @return Json
     */
    function getManagerList()
    {
        $roleService = new RoleService();
        $where = [];
        $roleId = Request::param('role_id', 0);
        $userInfo = AdminUserService::getInstance()->getInfo();
        // 指定角色时，需要判断权限
        if (!empty($roleId) && (int) $userInfo['role_id'] !== RoleModel::SUPER_ADMIN_ROLE_ID) {
            // 角色层级权限判断
            $result = $roleService->compareRoleLevel($userInfo['role_id'], $roleId)['data'];
            if ($result <= 0) {
                return json(self::createReturn(true, null, '当前登录用户无权限操作'));
            }
        }
        if (empty($roleId)) {
            // 没有指定角色，则获取当前登录用户角色的旗下角色
            $roleList = $roleService->getRoleList()['data'];
            $childRoles = TreeHelper::getSonNodeFromArray($roleList, $userInfo['role_id'], ['parentKey' => 'parentid']);
            $childRoleIds = array_column($childRoles, 'id');
            // 超管可以管理全部管理员，包括其他管理角色
            if ((int) $userInfo['role_id'] === RoleModel::SUPER_ADMIN_ROLE_ID) {
                $childRoleIds[] = $userInfo['role_id'];
            }
            $where[] = ['u.role_id', 'in', $childRoleIds];
        } else {
            // 指定
            $where[] = ['u.role_id', '=', $roleId];
        }

        $query = (new AdminUserModel())->alias('u')->where($where);
        $paginated = Request::has('page');
        if ($paginated) {
            $page = PaginationHelper::normalizePage(Request::param('page'));
            $limit = PaginationHelper::normalizeLimit(Request::param('limit'));
            $total = (clone $query)->count();
            $totalPages = (int) ceil($total / $limit);
            $page = min($page, max(1, $totalPages));
            $query->page($page, $limit);
        }

        $fields = [
            'u.id', 'u.avatar', 'u.create_time', 'u.email', 'u.last_login_ip', 'u.last_login_time',
            'u.nickname', 'u.phone', 'u.role_id', 'u.status', 'u.update_time', 'u.username',
            'r.name AS role_name',
        ];
        $list = $query->leftJoin('role r', 'r.id = u.role_id')
            ->field($fields)->order('u.id', 'desc')->select();
        foreach ($list as $user) {
            if ($user['last_login_time']) {
                $user['last_login_time'] = date('Y-m-d H:i:s', $user['last_login_time']);
            }
        }

        if ($paginated) {
            return json(BaseService::createReturnList(true, $list, $page, $limit, $total, $totalPages));
        }

        return json(self::createReturn(true, $list));
    }

    /**
     * 获取管理员详情
     */
    private function getDetail()
    {
        $AdminUserModel = new AdminUserModel();
        $id = Request::param('id');
        $where['id'] = $id;
        $res = $AdminUserModel->where($where)->withoutField('create_time,update_time,verify,password')->find();
        if ($res) {
            $operatorRoleId = AdminUserService::getInstance()->getRealtimeOperatorRoleId();
            $roleCheck = (new RoleService())->canManageRole(
                $operatorRoleId,
                $res['role_id'],
                $operatorRoleId === RoleModel::SUPER_ADMIN_ROLE_ID
            );
            if (!$roleCheck['status']) {
                return json(self::createReturn(false, null, $roleCheck['msg']));
            }

            $res['status'] = (string)$res['status'];
            return json(self::createReturn(true, $res));
        } else {
            return json(self::createReturn(false, null, '该管理员不存在'));
        }
    }

    //管理员删除
    function managerDelete()
    {
        if (!Request::isPost()) {
            return self::returnMethodNotAllowedJson();
        }
        $id = Request::post('id', '', 'trim');
        $userInfo = AdminUserService::getInstance()->getRealtimeOperatorInfo();
        if ($id == ($userInfo['id'] ?? 0)) {
            return json(self::createReturn(false, [], '不能删除自己'));
        }

        $adminManagerService = new AdminManagerService();
        $res = $adminManagerService->deleteAdminManager($id);
        return json($res);
    }
}
