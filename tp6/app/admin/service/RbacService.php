<?php
/**
 * User: jayinton
 */

namespace app\admin\service;

use think\exception\InvalidArgumentException;
use think\facade\Cache;

use app\admin\model\AccessModel;
use app\admin\model\AdminUserModel;
use app\admin\model\MenuModel;
use app\admin\model\RoleModel;
use app\common\service\BaseService;

/**
 * 角色权限服务
 *
 * @package app\admin\service
 */
class RbacService extends BaseService
{
    /**
     * 缓存Tag名称
     */
    const CacheTagName = 'Rbac';

    /**
     * 获取角色的访问列表
     *
     * @param  int|string  $role_id  角色ID
     *
     * @return array
     */
    function getRoleAccessList($role_id)
    {
        if (empty($role_id)) {
            throw new InvalidArgumentException('请指定角色');
        }
        $cache_key = 'RbacService_getRoleAccessList_rold_id_'.$role_id;
        $cache_data = Cache::get($cache_key);
        if ($this->isValidRoleAccessCache($cache_data)) {
            return self::createReturn(true, $cache_data);
        }
        //查询出该角色拥有的全部权限列表
        $accessService = new AccessService();
        $access = $accessService->getAccessListByRoleId($role_id)['data'];
        $accessList = [];
        foreach ($access as $acc) {
            $app = strtolower($acc['app']);
            $controller = strtolower($acc['controller']);
            $action = strtolower($acc['action']);
            $accessList[$app][$controller][$action] = $action;
        }
        Cache::tag(self::CacheTagName)->set($cache_key, $accessList);
        return self::createReturn(true, $accessList);
    }

    /**
     * 获取角色已落库的授权映射表（仅用于授权配置页回显，不读写运行时鉴权缓存）
     *
     * @param int|string $role_id 角色ID
     * @return array
     */
    public function getConfiguredRoleAccessMap($role_id): array
    {
        if (empty($role_id)) {
            throw new InvalidArgumentException('请指定角色');
        }
        $accessService = new AccessService();
        $access = $accessService->getConfiguredAccessListByRoleId($role_id)['data'];
        $accessList = [];
        foreach ($access as $acc) {
            $app = strtolower($acc['app']);
            $controller = strtolower($acc['controller']);
            $action = strtolower($acc['action']);
            $accessList[$app][$controller][$action] = $action;
        }

        return self::createReturn(true, $accessList);
    }

    /**
     * 校验角色权限缓存结构是否有效（允许空权限数组 []，拒绝非数组、空中间层或键值不一致的损坏结构）
     *
     * @param mixed $cacheData 缓存读取结果
     * @return bool
     */
    private function isValidRoleAccessCache($cacheData): bool
    {
        if (!is_array($cacheData)) {
            return false;
        }
        foreach ($cacheData as $appKey => $controllers) {
            if (!is_array($controllers) || $controllers === []) {
                return false;
            }
            $appStr = (string) $appKey;
            if (strtolower($appStr) !== $appStr) {
                return false;
            }
            foreach ($controllers as $controllerKey => $actions) {
                if (!is_array($actions) || $actions === []) {
                    return false;
                }
                $controllerStr = (string) $controllerKey;
                if (strtolower($controllerStr) !== $controllerStr) {
                    return false;
                }
                foreach ($actions as $actionKey => $actionValue) {
                    if (!is_string($actionValue) || (string) $actionKey !== $actionValue || strtolower($actionValue) !== $actionValue) {
                        return false;
                    }
                }
            }
        }
        return true;
    }

    /**
     * 检测用户是否可以访问权限菜单
     *
     * @param $user_id
     * @param $app
     * @param $controller
     * @param $action
     *
     * @return array|null
     */
    function enableUserAccess($user_id, $app, $controller, $action)
    {
        $res = AdminUserService::getInstance()->getAdminUserInfoById($user_id);
        if (!$res['status']) {
            return $res;
        }
        $userInfo = $res['data'];
        if ((int) ($userInfo['status'] ?? AdminUserModel::STATUS_DISABLE) !== AdminUserModel::STATUS_ENABLE) {
            return self::createReturn(false, null, '账号已被禁用');
        }
        if (!(new RoleService())->isRoleEnabled($userInfo['role_id'] ?? 0)) {
            return self::createReturn(false, null, '角色已被禁用');
        }
        return $this->enableRoleAccess($userInfo['role_id'], $app, $controller, $action);
    }

    /**
     * 检查权限列表中是否有完全匹配的应用、控制器和操作。
     *
     * @param array $accessList 按应用、控制器和操作索引的权限列表
     * @param string $app 应用
     * @param string $controller 控制器
     * @param string $action 操作
     * @return bool
     */
    public function hasExactAccess(array $accessList, $app, $controller, $action): bool
    {
        return isset($accessList[strtolower($app)][strtolower($controller)][strtolower($action)]);
    }

    /**
     * 检测角色是否可以访问权限菜单
     *
     * @param $role_id
     * @param $app
     * @param $controller
     * @param $action
     * @param  bool  $ignore_unlimit_check 忽略不限制 % 的检测，默认false
     *
     * @return array
     */
    function enableRoleAccess($role_id, $app, $controller, $action, $ignore_unlimit_check = false)
    {
        // 超级管理员
        if ((int) $role_id === RoleModel::SUPER_ADMIN_ROLE_ID) {
            return self::createReturn(true, null, '权限检验通过');
        }
        $accessList = $this->getRoleAccessList($role_id)['data'];
        // 忽略不限制检验
        if ($ignore_unlimit_check) {
            if ($this->hasExactAccess($accessList, $app, $controller, $action)) {
                return self::createReturn(true, null, '权限检验通过');
            }
            return self::createReturn(false, null, '无权限');
        }
        $app = strtolower($app);
        $controller = strtolower($controller);
        $action = strtolower($action);
        // app
        if (isset($accessList['%'])) {
            return self::createReturn(true, null, '权限检验通过');
        }
        if (!isset($accessList[$app])) {
            return self::createReturn(false, null, '无权限');
        }
        // controller+action
        if (isset($accessList[$app]['%'])) {
            return self::createReturn(true, null, '权限检验通过');
        }
        $controllers = explode('.', $controller);
        $c = [];

        // 计算可能得controller模式，如 a.b.c 、a.b.%、a.%.%
        foreach ($controllers as $i => $v) {
            $c [] = $v;
            $pass_controller = trim(join('.', $c).'.'.trim(str_repeat('%.', count($controllers) - ($i + 1)), '.'), '.');

            //action 为 % 的情况下可以直接通过
            if (isset($accessList[$app][$pass_controller]) &&
                (
                    isset($accessList[$app][$pass_controller][$action]) ||
                    isset($accessList[$app][$pass_controller]['%'])
                )
            ) {
                return self::createReturn(true, null, '权限检验通过');
            }
        }
        return self::createReturn(false, null, '无权限');
    }


    /**
     * 授权角色权限(菜单)
     *
     * @param  int|string  $role_id          角色ID
     * @param  array       $menuIdList       菜单Id列表
     * @param  int|null    $operator_role_id 操作者角色ID，默认取当前登录用户角色
     *
     * @return array
     */
    function authorizeRoleAccess($role_id, $menuIdList = [], $operator_role_id = null)
    {
        if (is_array($menuIdList)) {
            $menuIdList = array_values(array_unique(array_filter(array_map('intval', $menuIdList), function ($id) {
                return $id > 0;
            })));
        }

        //被选中的菜单项
        if (empty($menuIdList)) {
            throw new InvalidArgumentException('请选择授权菜单');
        }
        if (empty($role_id)) {
            throw new InvalidArgumentException('请选择授权角色');
        }

        if ($operator_role_id === null) {
            $operator_role_id = AdminUserService::getInstance()->getRealtimeOperatorRoleId();
        }
        if ((int) $role_id === RoleModel::SUPER_ADMIN_ROLE_ID) {
            return self::createReturn(false, null, '超级管理员角色无需授权');
        }
        $roleService = new RoleService();
        $manageCheck = $roleService->canManageRole($operator_role_id, $role_id, false);
        if (!$manageCheck['status']) {
            return $manageCheck;
        }

        //取得菜单数据
        $menuModel = new MenuModel();
        $menuList = $menuModel->where('id', 'in', $menuIdList)->select()->toArray();
        if (count($menuList) !== count($menuIdList)) {
            return self::createReturn(false, null, '包含无效的授权菜单');
        }
        if ((int) $operator_role_id !== RoleModel::SUPER_ADMIN_ROLE_ID) {
            $operatorMenus = MenuService::getMenuByRole($operator_role_id)['data'] ?? [];
            $allowedMenuIds = array_map('intval', array_column($operatorMenus, 'id'));
            if (!empty(array_diff($menuIdList, $allowedMenuIds))) {
                return self::createReturn(false, null, '不能授予超出当前角色权限范围的菜单');
            }
        }

        $accessList = [];
        //检测数据合法性
        foreach ($menuList as $menu) {
            $info = [
                'app'        => $menu['app'],
                'controller' => $menu['controller'],
                'action'     => $menu['action'],
                'role_id'    => $role_id,
                'status'     => 1
            ];
            //菜单项
            if (intval($menu['type']) === 0) {
                $info['controller'] = $info['controller'].$menu['id'];
                $info['action'] = $info['action'].$menu['id'];
            }
            $accessList[] = $info;
        }
        $accessModel = new AccessModel();
        $accessModel->startTrans();
        //删除旧的权限
        $accessModel->where("role_id", '=', $role_id)->delete();
        $res = $accessModel->insertAll($accessList);
        if (!$res) {
            $accessModel->rollback();
            return self::createReturn(false, null, '授权异常');
        }

        $accessModel->commit();
        Cache::tag(self::CacheTagName)->clear();
        return self::createReturn(true, null, '授权成功');
    }

}
