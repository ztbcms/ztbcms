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
use app\common\libs\helper\PaginationHelper;
use app\common\libs\helper\TreeHelper;
use app\common\service\BaseService;

/**
 * 管理员
 */
class AdminManager extends AdminController
{
    public $noNeedPermission = ['changePassword', 'getManagerList'];

    /**
     * 用户基本信息（本人自助修改）
     */
    public function myBasicsInfo()
    {
        $userInfo = AdminUserService::getInstance()->getInfo();
        if (self::isStrictHttpMethod('POST')) {
            if (empty($userInfo['id'])) {
                return json(self::createReturn(false, null, '当前登录用户无权限操作'));
            }
            // 编辑我的基本资料
            $user_data = [
                'nickname' => $this->readPostScalar('nickname'),
                'email'    => $this->readPostScalar('email'),
                'remark'   => $this->readPostScalar('remark'),
            ];
            $adminManagerService = new AdminManagerService();
            $res = $adminManagerService->updateBasicInfo($userInfo['id'], $user_data);
            return json($res);
        }
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET, POST');
        }
        return view(
            'myBasicsInfo', ['user' => $userInfo]
        );
    }

    /**
     * 编辑密码（本人自助修改）
     */
    public function changePassword()
    {
        $userInfo = AdminUserService::getInstance()->getInfo();
        if (self::isStrictHttpMethod('POST')) {
            if (empty($userInfo['id'])) {
                return json(self::createReturn(false, null, '当前登录用户无权限操作'));
            }
            $oldPass = $this->readPostScalar('password');
            $newPass = $this->readPostScalar('new_password');
            $new_pwdconfirm = $this->readPostScalar('new_pwdconfirm');

            if (empty($oldPass)) {
                return json(self::createReturn(false, null, '请输入旧密码'));
            }

            if (empty($newPass)) {
                return json(self::createReturn(false, null, '请输入新密码'));
            }

            if ($newPass !== $new_pwdconfirm) {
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
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET, POST');
        }
        return view('changePassword', ['user' => $userInfo]);
    }

    /**
     * 管理员列表
     */
    public function index()
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        $role_id = Request::get('role_id', '');
        $role_id = is_scalar($role_id) ? trim((string) $role_id) : '';
        return view('index', [
            'role_id' => $role_id
        ]);
    }

    /**
     * 新增管理员页面
     *
     * @return \think\response\Json|\think\response\View
     */
    public function managerAdd()
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        return view('managerAddOrEdit', [
            'id' => '',
        ]);
    }

    /**
     * 提交新增管理员
     *
     * @return Json
     */
    public function createManager()
    {
        if (!self::isStrictHttpMethod('POST')) {
            return self::returnMethodNotAllowedJson('POST');
        }
        $data = Request::post();
        // 强制剔除 id，防止借新增权限越权修改既有管理员
        unset($data['id']);

        $username = $this->readPostScalar('username');
        $nickname = $this->readPostScalar('nickname');
        $roleId = $this->readPostScalar('role_id');
        $email = $this->readPostScalar('email');
        $password = $this->readPostScalar('password', false);
        $pwdconfirm = $this->readPostScalar('pwdconfirm', false);

        if ($username === '') {
            return json(self::createReturn(false, null, '用户名不能为空'));
        }
        if ($nickname === '') {
            return json(self::createReturn(false, null, '呢称不能为空'));
        }
        if ($roleId === '' || !ctype_digit($roleId) || (int) $roleId <= 0) {
            return json(self::createReturn(false, null, '角色不能为空'));
        }
        if ($email === '') {
            return json(self::createReturn(false, null, '邮箱不能为空'));
        }
        if (empty($password) || $password !== $pwdconfirm) {
            return json(self::createReturn(false, null, '密码不一致'));
        }

        $data['username'] = $username;
        $data['nickname'] = $nickname;
        $data['role_id'] = (int) $roleId;
        $data['email'] = $email;
        $data['password'] = $password;
        $data['pwdconfirm'] = $pwdconfirm;

        $adminManagerService = new AdminManagerService();
        $res = $adminManagerService->addOrEditAdminManager($data);
        return json($res);
    }

    /**
     * 编辑管理员页面
     *
     * @return \think\response\Json|\think\response\View
     */
    public function managerEdit()
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        $id = $this->parsePositiveIntId(Request::get('id', null));
        if ($id <= 0) {
            return self::returnErrorJson('请指定要编辑的管理员');
        }
        return view('managerAddOrEdit', [
            'id' => (string) $id
        ]);
    }

    /**
     * 获取管理员详情
     *
     * @return Json
     */
    public function managerDetail()
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        $id = $this->parsePositiveIntId(Request::get('id', null));
        if ($id <= 0) {
            return json(self::createReturn(false, null, '该管理员不存在'));
        }

        $AdminUserModel = new AdminUserModel();
        $res = $AdminUserModel->where(['id' => $id])->withoutField('create_time,update_time,verify,password')->find();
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

            $res['status'] = (string) $res['status'];
            return json(self::createReturn(true, $res));
        }
        return json(self::createReturn(false, null, '该管理员不存在'));
    }

    /**
     * 提交编辑管理员
     *
     * @return Json
     */
    public function updateManager()
    {
        if (!self::isStrictHttpMethod('POST')) {
            return self::returnMethodNotAllowedJson('POST');
        }
        $id = $this->parsePositiveIntId(Request::post('id', null));
        if ($id <= 0) {
            return json(self::createReturn(false, null, '请指定要编辑的管理员'));
        }

        $data = Request::post();
        $username = $this->readPostScalar('username');
        $nickname = $this->readPostScalar('nickname');
        $roleId = $this->readPostScalar('role_id');
        $email = $this->readPostScalar('email');
        $password = $this->readPostScalar('password', false);
        $pwdconfirm = $this->readPostScalar('pwdconfirm', false);

        if ($username === '') {
            return json(self::createReturn(false, null, '用户名不能为空'));
        }
        if ($nickname === '') {
            return json(self::createReturn(false, null, '呢称不能为空'));
        }
        if ($roleId === '' || !ctype_digit($roleId) || (int) $roleId <= 0) {
            return json(self::createReturn(false, null, '角色不能为空'));
        }
        if ($email === '') {
            return json(self::createReturn(false, null, '邮箱不能为空'));
        }
        if ($password !== '') {
            if (empty($password) || $password !== $pwdconfirm) {
                return json(self::createReturn(false, null, '密码不一致'));
            }
        }

        $data['id'] = $id;
        $data['username'] = $username;
        $data['nickname'] = $nickname;
        $data['role_id'] = (int) $roleId;
        $data['email'] = $email;
        $data['password'] = $password;
        $data['pwdconfirm'] = $pwdconfirm;

        $adminManagerService = new AdminManagerService();
        $res = $adminManagerService->addOrEditAdminManager($data);
        return json($res);
    }

    /**
     * 获取当前管理员可管理的成员，显式传入 page 时返回分页数据。
     *
     * @return Json
     */
    public function getManagerList()
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        $operatorRoleId = AdminUserService::getInstance()->getRealtimeOperatorRoleId();
        if ($operatorRoleId <= 0) {
            return json(self::createReturn(false, null, '当前登录用户无权限操作'));
        }

        $roleService = new RoleService();
        $where = [];
        $roleId = Request::get('role_id', 0);
        // 指定角色时，需要判断权限
        if (!empty($roleId) && $operatorRoleId !== RoleModel::SUPER_ADMIN_ROLE_ID) {
            // 角色层级权限判断
            $result = $roleService->compareRoleLevel($operatorRoleId, $roleId)['data'];
            if ($result <= 0) {
                return json(self::createReturn(false, null, '当前登录用户无权限操作'));
            }
        }
        if (empty($roleId)) {
            // 没有指定角色，则获取当前登录用户角色的旗下角色
            $roleList = $roleService->getRoleList()['data'];
            $childRoles = TreeHelper::getSonNodeFromArray($roleList, $operatorRoleId, ['parentKey' => 'parentid']);
            $childRoleIds = array_column($childRoles, 'id');
            // 超管可以管理全部管理员，包括其他管理角色
            if ($operatorRoleId === RoleModel::SUPER_ADMIN_ROLE_ID) {
                $childRoleIds[] = $operatorRoleId;
            }
            $where[] = ['u.role_id', 'in', $childRoleIds];
        } else {
            // 指定
            $where[] = ['u.role_id', '=', $roleId];
        }

        $query = (new AdminUserModel())->alias('u')->where($where);
        $paginated = Request::has('page', 'get');
        if ($paginated) {
            $page = PaginationHelper::normalizePage(Request::get('page'));
            $limit = PaginationHelper::normalizeLimit(Request::get('limit'));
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
     * 管理员删除
     *
     * @return Json
     */
    public function managerDelete()
    {
        if (!self::isStrictHttpMethod('POST')) {
            return self::returnMethodNotAllowedJson('POST');
        }
        $id = $this->parsePositiveIntId(Request::post('id', null));
        if ($id <= 0) {
            return json(self::createReturn(false, null, '该管理员不存在'));
        }
        $userInfo = AdminUserService::getInstance()->getRealtimeOperatorInfo();
        if ($id === (int) ($userInfo['id'] ?? 0)) {
            return json(self::createReturn(false, [], '不能删除自己'));
        }

        $adminManagerService = new AdminManagerService();
        $res = $adminManagerService->deleteAdminManager($id);
        return json($res);
    }

    /**
     * 严格解析正整数 ID，拒绝数组、布尔值、浮点数、零及负数
     *
     * @param mixed $raw 原始输入
     * @return int 合法正整数 ID，非法时返回 0
     */
    private function parsePositiveIntId($raw): int
    {
        if (is_int($raw)) {
            return $raw > 0 ? $raw : 0;
        }
        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed !== '' && ctype_digit($trimmed) && (int) $trimmed > 0) {
                return (int) $trimmed;
            }
        }
        return 0;
    }

    /**
     * 安全读取 POST 标量字段
     *
     * @param string $key  字段名
     * @param bool   $trim 是否裁剪首尾空白
     * @return string
     */
    private function readPostScalar(string $key, bool $trim = true): string
    {
        $value = Request::post($key, '');
        if (!is_scalar($value)) {
            return '';
        }
        $str = (string) $value;
        return $trim ? trim($str) : $str;
    }
}
