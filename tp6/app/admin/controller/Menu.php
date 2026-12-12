<?php
/**
 * User: Cycle3
 * Date: 2020/9/23
 * Time: 10:01
 */

namespace app\admin\controller;

use think\facade\Request;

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
        if (!Request::isGet()) {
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
        if (!Request::isGet()) {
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
        if (!Request::isPost()) {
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
        if (Request::isPost()) {
            $data = input('post.');
            return json(MenuService::addEditDetails($data));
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
        if (Request::isGet() && $_action == 'getDetail') {
            $id = Request::param('id', '', 'trim');
            $res = MenuService::getDetails($id);
            return json($res);
        }
        if (Request::isPost()) {
            $data = input('post.');
            return json(MenuService::addEditDetails($data));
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
        if (!Request::isPost()) {
            return self::returnMethodNotAllowedJson('POST');
        }
        $id = Request::post('id', '', 'trim');
        return json(MenuService::doDelete($id));
    }
}
