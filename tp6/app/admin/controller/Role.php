<?php
/**
 * Author: Jayin
 */

namespace app\admin\controller;


use app\admin\model\MenuModel;
use app\admin\model\RoleModel;
use app\admin\service\AdminUserService;
use app\admin\service\MenuService;
use app\admin\service\RbacService;
use app\admin\service\RoleService;
use app\common\libs\helper\TreeHelper;
use think\facade\Request;

/**
 * 角色权限
 *
 * @package app\admin\controller
 */
class Role extends AdminController
{
    public $noNeedPermission = ['getRoleList', 'getAuthorizeList'];

    /**
     * 角色列表
     */
    public function index()
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        $action = Request::get('_action', '', 'trim');
        if ($action === 'getList') {
            return $this->getRoleList();
        }
        return view('index');
    }

    /**
     * 新增角色页面
     */
    public function roleAdd()
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        return view('roleAddOrEdit', [
            'id' => '',
            'is_superior' => true,
        ]);
    }

    /**
     * 提交新增角色
     *
     * @return \think\response\Json
     */
    public function createRole()
    {
        if (!self::isStrictHttpMethod('POST')) {
            return self::returnMethodNotAllowedJson('POST');
        }
        return $this->saveRoleData(false);
    }

    /**
     * 编辑角色页面
     */
    public function roleEdit()
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        $id = Request::get('id', 0, 'intval');
        $operatorRoleId = AdminUserService::getInstance()->getRealtimeOperatorRoleId();
        $is_superior = $operatorRoleId === RoleModel::SUPER_ADMIN_ROLE_ID;

        return view('roleAddOrEdit', [
            'id' => $id > 0 ? (string) $id : '',
            'is_superior' => $is_superior,
        ]);
    }

    /**
     * 获取角色详情
     *
     * @return \think\response\Json
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    public function roleDetail()
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        $rawId = Request::get('id', '');
        $id = is_scalar($rawId) ? trim((string) $rawId) : '';
        if ($id === '' || !ctype_digit($id) || (int) $id <= 0) {
            return self::makeJsonReturn(false, null, '当前登录用户无权限操作');
        }
        $operatorRoleId = AdminUserService::getInstance()->getRealtimeOperatorRoleId();
        $check = (new RoleService())->canManageRole($operatorRoleId, (int) $id, false);
        if (!$check['status']) {
            return self::makeJsonReturn(false, null, $check['msg']);
        }

        $RoleModel = new RoleModel();
        $info = $RoleModel->where(['id' => (int) $id])->find();
        return self::makeJsonReturn(true, $info);
    }

    /**
     * 提交编辑角色
     *
     * @return \think\response\Json
     */
    public function updateRole()
    {
        if (!self::isStrictHttpMethod('POST')) {
            return self::returnMethodNotAllowedJson('POST');
        }
        return $this->saveRoleData(true);
    }

    /**
     * 获取角色列表
     *
     * 如果是超级管理员，显示所有角色。如果非超级管理员，只显示下级角色
     *
     * @return \think\response\Json
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    public function getRoleList()
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        $operatorRoleId = AdminUserService::getInstance()->getRealtimeOperatorRoleId();
        if ($operatorRoleId <= 0) {
            return json(self::createReturn(false, null, '当前登录用户无权限操作'));
        }
        $status = Request::get('status', null);
        $where = [];
        if ($status !== null && $status !== '' && is_scalar($status)) {
            $where[] = ['status', '=', $status];
        }
        $RoleModel = new RoleModel();
        $list = $RoleModel->where($where)->select()->toArray();
        //如果是超级管理员，显示所有角色。如果非超级管理员，只显示下级角色
        if ($operatorRoleId === RoleModel::SUPER_ADMIN_ROLE_ID) {
            $list = TreeHelper::arrayToTreeList($list, 0, [
                'parentKey' => 'parentid'
            ]);
        } else {
            $list = TreeHelper::arrayToTreeList($list, $operatorRoleId, [
                'parentKey' => 'parentid'
            ]);
        }
        return json(self::createReturn(true, $list));
    }

    /**
     * 校验并保存角色数据（新增与编辑分离）
     *
     * @param bool $isEdit true=编辑，false=新增
     * @return \think\response\Json
     */
    private function saveRoleData(bool $isEdit)
    {
        $id = '';
        if ($isEdit) {
            $rawId = Request::post('id', '');
            $id = is_scalar($rawId) ? trim((string) $rawId) : '';
            if ($id === '' || !ctype_digit($id) || (int) $id <= 0) {
                return json(self::createReturn(false, null, '请指定要编辑的角色'));
            }
            if ((int) $id === RoleModel::SUPER_ADMIN_ROLE_ID) {
                return json(self::createReturn(false, [], '超级管理员角色不能被修改'));
            }
        }

        $rawName = Request::post('name', '');
        $rawRemark = Request::post('remark', '');
        $rawStatus = Request::post('status', '1');
        $rawParentId = Request::post('parentid', '0');

        $name = is_scalar($rawName) ? trim((string) $rawName) : '';
        $remark = is_scalar($rawRemark) ? trim((string) $rawRemark) : '';
        $status = is_scalar($rawStatus) ? trim((string) $rawStatus) : '1';
        $parentid = is_scalar($rawParentId) ? trim((string) $rawParentId) : '0';

        if (empty($name)) {
            return json(self::createReturn(false, null, '请填写角色名称'));
        }
        $operatorRoleId = AdminUserService::getInstance()->getRealtimeOperatorRoleId();
        if (empty($parentid)) {
            // 非超管时，上级角色默认是当前登录角色
            if ($operatorRoleId !== RoleModel::SUPER_ADMIN_ROLE_ID) {
                $parentid = $operatorRoleId;
            }
        }
        $data = [
            'id'       => $id,
            'name'     => $name,
            'remark'   => $remark,
            'status'   => $status,
            'parentid' => $parentid,
        ];

        $roleService = new RoleService();
        $res = $roleService->addOrEditRole($data);

        return json($res);
    }

    /**
     * 删除角色
     */
    public function roleDelete()
    {
        if (!self::isStrictHttpMethod('POST')) {
            return self::returnMethodNotAllowedJson('POST');
        }
        $rawId = Request::post('id', '');
        $id = is_scalar($rawId) ? trim((string) $rawId) : '';
        $operatorRoleId = AdminUserService::getInstance()->getRealtimeOperatorRoleId();
        if ($operatorRoleId > 0 && (int) $id === $operatorRoleId) {
            return json(self::createReturn(false, null, '您不能删除自己使用的角色'));
        }
        $roleService = new RoleService();
        $res = $roleService->deleteRole($id);
        return json($res);
    }

    /**
     * 权限设置页面
     */
    public function authorize()
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        $id = Request::get('id', 0, 'intval');
        return view('authorize', [
            'id' => $id
        ]);
    }

    /**
     * 保存角色授权
     *
     * @return \think\response\Json
     */
    public function saveAuthorize()
    {
        if (!self::isStrictHttpMethod('POST')) {
            return self::returnMethodNotAllowedJson('POST');
        }
        $rawMenuId = Request::post('menuid', '');
        $rawRoleId = Request::post('roleid', '');
        $roleid = is_scalar($rawRoleId) ? trim((string) $rawRoleId) : '';

        if ($roleid === '' || !ctype_digit($roleid) || (int) $roleid <= 0) {
            return json(self::createReturn(false, '', '需要授权的角色不存在！'));
        }

        // 严格解析并校验菜单 ID（仅支持连续索引一维 int/string 数组或逗号分隔正整数字符串，兼容首尾空分隔符，拒绝浮点数/关联数组/中间空项）
        $menuIdList = [];
        if (is_array($rawMenuId)) {
            if (!empty($rawMenuId) && array_keys($rawMenuId) !== range(0, count($rawMenuId) - 1)) {
                return json(self::createReturn(false, '', '菜单权限参数格式错误'));
            }
            foreach ($rawMenuId as $item) {
                if (!is_int($item) && !is_string($item)) {
                    return json(self::createReturn(false, '', '菜单权限参数格式错误'));
                }
                $token = trim((string) $item);
                if ($token === '' || !ctype_digit($token) || (int) $token <= 0) {
                    return json(self::createReturn(false, '', '菜单权限参数格式错误'));
                }
                $menuIdList[] = (int) $token;
            }
        } elseif (is_int($rawMenuId) || is_string($rawMenuId)) {
            $trimmed = trim((string) $rawMenuId, " \t\n\r\0\x0B,");
            if ($trimmed !== '') {
                foreach (explode(',', $trimmed) as $part) {
                    $token = trim($part);
                    if ($token === '' || !ctype_digit($token) || (int) $token <= 0) {
                        return json(self::createReturn(false, '', '菜单权限参数格式错误'));
                    }
                    $menuIdList[] = (int) $token;
                }
            }
        } else {
            return json(self::createReturn(false, '', '菜单权限参数格式错误'));
        }

        $menuIdList = array_values(array_unique($menuIdList));
        if (empty($menuIdList)) {
            return json(self::createReturn(false, '', '请选择授权菜单'));
        }

        $rbacService = new RbacService();
        $res = $rbacService->authorizeRoleAccess((int) $roleid, $menuIdList);
        return json($res);
    }

    /**
     * 获取角色权限列表
     */
    public function getAuthorizeList()
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        //角色ID
        $role_id = Request::get('id', 0, 'intval');
        $operatorRoleId = AdminUserService::getInstance()->getRealtimeOperatorRoleId();
        $check = (new RoleService())->canManageRole($operatorRoleId, $role_id, false);
        if (!$check['status']) {
            return json(self::createReturn(false, null, $check['msg']));
        }
        $roleModel = new RoleModel();
        //获取登录管理员的授权信息
        $select_menu_ids = []; // 选中权限
        $select_menu_paretids = []; // 选中的菜单项
        //获取当前登录用户角色的所有权限菜单
        $loginUsermenuList = MenuService::getMenuByRole($operatorRoleId)['data'];
        // 菜单排序，父类菜单靠前
        $loginUsermenuList = TreeHelper::arrayToTreeList($loginUsermenuList, 0, [
            'parentKey' => 'parentid'
        ]);
        $rbacService = new RbacService();
        $configuredAccessMap = $rbacService->getConfiguredRoleAccessMap($role_id)['data'];
        $list = [];
        // 数据格式化
        foreach ($loginUsermenuList as $a) {
            $array = [
                'label'    => $a['name'],
                'id'       => $a['id'],
                'parentid' => $a['parentid'],
                'type'     => $a['type'],
                'status'   => $a['status'],
            ];
            $list [] = $array;
            // 从父类菜单项开始检测权限，由上至下匹配已落库的授权配置（兼容禁用角色回显）
            if($a['type'] == MenuModel::TYPE_MENU){
                //如果是菜单项
                $controller = $a['controller'].$a['id'];
                $action = $a['action'].$a['id'];
            } else {
                $controller = $a['controller'];
                $action = $a['action'];
            }
            if ($rbacService->hasExactAccess($configuredAccessMap, $a['app'], $controller, $action)) {
                if($a['type'] == MenuModel::TYPE_MENU){
                    $select_menu_paretids [] = $a['id'];
                } else {
                    if(in_array($a['parentid'], $select_menu_paretids) || $a['parentid'] == 0){
                        $select_menu_ids [] = $a['id'];
                    }
                }
            }
        }

        $menuList = TreeHelper::arrayToTree($list, 0, [
            'parentKey'   => 'parentid',
            'childrenKey' => 'children',
        ]);

        $role_info = $roleModel->where('id', $role_id)->findOrEmpty();
        $res['list'] = $menuList;
        $res['role_id'] = $role_id;
        $res['my_role_id'] = $operatorRoleId;
        $res['name'] = $role_info['name'];
        $res['select_menu_id'] = $select_menu_ids;
        return json(self::createReturn(true, $res));
    }

}
