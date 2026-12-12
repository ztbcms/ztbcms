<?php
/**
 * Author: Cycle3
 */

namespace app\admin\service;

use think\exception\ValidateException;
use think\facade\Db;

use app\admin\model\MenuModel;
use app\admin\model\RoleModel;
use app\admin\validate\Menu;
use app\common\libs\helper\TreeHelper;
use app\common\service\BaseService;

/**
 * 菜单管理
 * Class MenuService
 * @package app\admin\service
 */
class MenuService extends BaseService
{

    /**
     * 获取菜单列表
     * @return array
     */
    static function getMenuList()
    {
        $MenuModel = new MenuModel();
        $menu = $MenuModel->order(array("listorder" => "ASC"))->select()->toArray();
        $menu = TreeHelper::arrayToTreeList($menu, 0, [
            'parentKey' => 'parentid',
        ]);
        return self::createReturn(true, $menu, '获取成功');
    }

    /**
     * 获取详情
     * @param $id
     * @return array|mixed|\think\Model|null
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    static function getDetails($id = 0){
        $MenuModel = new MenuModel();
        $info = $MenuModel->where('id', $id)->find();
        $info['parentid'] = (string)$info['parentid'];
        $info['status'] = (string)$info['status'];
        $info['type'] = (string)$info['type'];
        return self::createReturn(true,$info);
    }

    /**
     * 更新菜单排序
     *
     * @param mixed $id        菜单 ID（1~65535）
     * @param mixed $listorder 排序值（0~65535）
     * @return array
     */
    static function updateSort($id, $listorder): array
    {
        $idStr = is_int($id) || is_string($id) ? trim((string) $id) : '';
        $orderStr = is_int($listorder) || is_string($listorder) ? trim((string) $listorder) : '';
        if ($idStr === '' || strlen($idStr) > 5 || !preg_match('/^[1-9]\d*$/', $idStr)) {
            return self::createReturn(false, null, '参数异常');
        }
        if ($orderStr === '' || strlen($orderStr) > 5 || !preg_match('/^\d+$/', $orderStr)) {
            return self::createReturn(false, null, '参数异常');
        }

        $menuId = (int) $idStr;
        $sortValue = (int) $orderStr;
        if ($menuId < 1 || $menuId > 65535 || $sortValue < 0 || $sortValue > 65535) {
            return self::createReturn(false, null, '参数异常');
        }

        $menuModel = new MenuModel();
        $exists = $menuModel->where('id', $menuId)->findOrEmpty();
        if ($exists->isEmpty()) {
            return self::createReturn(false, null, '菜单不存在');
        }

        $res = $menuModel->where('id', $menuId)->save(['listorder' => $sortValue]);
        if ($res === false) {
            return self::createReturn(false, null, '更新失败');
        }

        return self::createReturn(true, null, '更新成功');
    }

    /**
     * 删除菜单详情
     * @param $id
     * @return array
     */
    static function doDelete($id)
    {
        $MenuModel = new MenuModel();
        $count = $MenuModel->where(array("parentid" => $id))->count();
        if ($count > 0) {
            return self::createReturn(false, '', '该菜单下还有子菜单，无法删除！');
        }
        if ($MenuModel->where(['id' => $id])->delete() !== false) {
            return self::createReturn(true, '', '删除菜单成功！');
        } else {
            return self::createReturn(false, '', '删除失败！');
        }
    }

    /**
     * 添加或者编辑菜单（排除 listorder 字段，排序统一走独立 updateSort 接口）
     * @param  array  $posts
     * @return array
     */
    static function addEditDetails($posts = []){
        $MenuModel = new MenuModel();

        $allowedFields = ['id', 'parentid', 'name', 'app', 'controller', 'action', 'parameter', 'status', 'type', 'remark', 'icon'];
        $filtered = [];
        foreach ($allowedFields as $field) {
            if (array_key_exists($field, $posts)) {
                $filtered[$field] = $posts[$field];
            }
        }
        $posts = $filtered;

        if (array_key_exists('icon', $posts) && is_string($posts['icon'])) {
            // 仅剥离首尾普通空格，保留控制字符交由验证器拦截
            $posts['icon'] = trim($posts['icon'], ' ');
        }

        try {
            validate(Menu::class)->check($posts);
            if (array_key_exists('icon', $posts) && $posts['icon'] === null) {
                $posts['icon'] = '';
            }
            if (!empty($posts['id'])) {
                $menuId = (int) $posts['id'];
                unset($posts['id']);
                //编辑菜单
                if ($MenuModel->where('id', $menuId)->save($posts) !== false) {
                    return self::createReturn(true,'','操作成功');
                } else {
                    return self::createReturn(false,'',$MenuModel->getError());
                }
            } else {
                unset($posts['id']);
                //添加菜单
                if($MenuModel->create($posts)) {
                    return self::createReturn(true,'','操作成功');
                } else {
                    return self::createReturn(false,'',$MenuModel->getError());
                }
            }
        } catch (ValidateException $e) {
            // 验证失败 输出错误信息
            return self::createReturn(false,'',$e->getError());
        }
    }

    /**
     * 获取角色的权限菜单
     *
     * @param int|string $role_id 角色 ID
     *
     * @return array
     */
    static function getMenuByRole($role_id)
    {
        $menuList = Db::name('menu')->order('listorder ASC,id ASC')->select()->all();
        if ($menuList === [] || (int) $role_id === RoleModel::SUPER_ADMIN_ROLE_ID) {
            return self::createReturn(true, $menuList);
        }

        $rbacService = new RbacService();
        $accessList = $rbacService->getRoleAccessList($role_id)['data'];
        $allowedMenus = [];
        foreach ($menuList as $menu) {
            $controller = $menu['controller'];
            $action = $menu['action'];
            if ($menu['type'] == MenuModel::TYPE_MENU) {
                $controller .= $menu['id'];
                $action .= $menu['id'];
            }
            if ($rbacService->hasExactAccess($accessList, $menu['app'], $controller, $action)) {
                $allowedMenus[] = $menu;
            }
        }
        return self::createReturn(true, $allowedMenus);
    }
}
