<?php
/**
 * User: Cycle3
 * Date: 2020/9/23
 * Time: 10:01
 */

namespace app\admin\controller;

use think\facade\Request;

use app\admin\service\AdminUserService;
use app\admin\service\MenuService;

/**
 * 菜单
 *
 * @package app\admin\controller
 */
class Menu extends AdminController
{
    /**
     * 菜单管理页面（仅限只读 GET）
     *
     * @return \think\response\Json|\think\response\View
     */
    public function index()
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        return view();
    }

    /**
     * 菜单列表数据查询（独立只读 GET 接口）
     *
     * @return \think\response\Json
     */
    public function menuList()
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        return json(MenuService::getMenuList());
    }

    /**
     * 更新菜单排序（独立写操作 POST 接口）
     *
     * @return \think\response\Json
     */
    public function updateSort()
    {
        if (!self::isStrictHttpMethod('POST')) {
            return self::returnMethodNotAllowedJson('POST');
        }
        $id = Request::post('id');
        $listorder = Request::post('listorder', '');
        return json(MenuService::updateSort($id, $listorder));
    }

    /**
     * 添加菜单
     *
     * @return \think\response\Json|\think\response\View
     */
    public function menuAdd()
    {
        if (self::isStrictHttpMethod('POST')) {
            $data = input('post.');
            // 禁止新增接口通过传入已有 id 进入更新分支，且禁止借新增篡改排序
            unset($data['id'], $data['listorder']);
            return json(MenuService::addEditDetails($data));
        }
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('POST');
        }
        return view('menuAddOrEdit');
    }

    /**
     * 编辑菜单
     *
     * @return \think\response\Json|\think\response\View
     */
    public function menuEdit()
    {
        $_action = input('_action');
        if (self::isStrictHttpMethod('GET') && $_action == 'getDetail') {
            $id = Request::param('id', '', 'trim');
            $res = MenuService::getDetails($id);
            return json($res);
        }
        if (self::isStrictHttpMethod('POST')) {
            $data = input('post.');
            $idStr = isset($data['id']) && (is_int($data['id']) || is_string($data['id'])) ? trim((string) $data['id']) : '';
            if ($idStr === '' || strlen($idStr) > 5 || !preg_match('/^[1-9]\d*$/', $idStr) || (int) $idStr > 65535) {
                return json(self::createReturn(false, null, '参数异常'));
            }
            // 编辑接口不允许覆盖排序值，排序统一经由独立 updateSort 权限节点
            unset($data['listorder']);
            $operatorRoleId = AdminUserService::getInstance()->getRealtimeOperatorRoleId();
            return json(MenuService::addEditDetails($data, $operatorRoleId));
        }
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('POST');
        }
        return view('menuAddOrEdit');
    }

    /**
     * 菜单删除
     *
     * @return \think\response\Json
     */
    public function menuDelete()
    {
        if (!self::isStrictHttpMethod('POST')) {
            return self::returnMethodNotAllowedJson('POST');
        }
        $id = Request::post('id', '', 'trim');
        return json(MenuService::doDelete($id));
    }
}
