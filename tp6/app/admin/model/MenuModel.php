<?php
/**
 * Author: jayinton
 */

namespace app\admin\model;

use app\admin\service\MenuService;
use app\common\libs\helper\TreeHelper;
use app\common\service\BaseService;
use think\facade\Db;
use think\Model;

class MenuModel extends Model
{
    protected $name = 'menu';

    // 菜单类型
    // 无权限菜单
    const TYPE_MENU = 0;
    // 权限菜单
    const TYPE_PERMISSION_MENU = 1;

    // 展示菜单状态
    // 不展示
    const STATUS_UNSHOW = 0;
    // 展示
    const STATUS_SHOW = 1;

    // 菜单图标类名白名单正则（匹配 iconfont 与 Element UI 图标名，使用 D 修饰符防止末尾换行绕过）
    const ICON_PATTERN = '/^[A-Za-z0-9_-]+$/D';
    // 菜单图标最大长度
    const ICON_MAX_LENGTH = 100;

    /**
     * 校验菜单图标类名是否合法（允许为空）
     *
     * @param mixed $icon 图标值
     * @return bool
     */
    public static function isValidIcon($icon): bool
    {
        if ($icon === null || $icon === '') {
            return true;
        }
        if (!is_string($icon)) {
            return false;
        }
        return strlen($icon) <= self::ICON_MAX_LENGTH && preg_match(self::ICON_PATTERN, $icon) === 1;
    }

    /**
     * 清洗菜单图标类名，非法值返回空字符串
     *
     * @param mixed $icon 图标值
     * @return string
     */
    public static function sanitizeIcon($icon): string
    {
        if (!is_string($icon)) {
            return '';
        }
        $icon = trim($icon, ' ');
        if ($icon !== '' && self::isValidIcon($icon)) {
            return $icon;
        }
        return '';
    }

    /**
     * 获取后台管理员的菜单
     *
     * @param int|string $role_id 角色ID
     *
     * @return array
     */
    function getAdminUserMenuTree($role_id){
        //获取角色的所有权限菜单
        $menuList = MenuService::getMenuByRole($role_id)['data'];

        $list = [];
        $showDemo = demo_enabled();
        // 数据格式化
        foreach ($menuList as $a) {
            // 筛选不展示的权限菜单
            if ($a['status'] == MenuModel::STATUS_UNSHOW || (!$showDemo && $a['app'] === 'demo')) {
                continue;
            }
            $id = $a['id'];
            $name = $a['app'];
            $controller = $a['controller'];
            $action = $a['action'];
            $url = build_url("/{$name}/{$controller}/{$action}", ["menuid" => $id], '', true);
            //附带参数
            if (!empty($a['parameter'])) {
                if (strpos($url, '?') !== false) {
                    $url .= '&'.$a['parameter'];
                } else {
                    $url .= '?'.$a['parameter'];
                }
            }
            $array = array(
                "_tree_id" => $id,
                "icon" => self::sanitizeIcon($a['icon'] ?? ''),
                "id" => $id . $name,
                "pid" => $a['parentid'],
                "name" => $a['name'],
                "url" => $url,
                "path" => "/{$id}{$name}/{$controller}/{$action}",
            );

            $list [] = $array;
        }

        $menuTree = TreeHelper::arrayToTree($list, 0, [
            'idKey' => '_tree_id',
            'parentKey' => 'pid',
            'childrenKey' => 'items',
            'maxLevel' => 3 //后台管理界面只支持三层，超出的不层级的不显示
        ]);
        return $this->removeInternalTreeId($menuTree);
    }

    /**
     * 移除菜单树内部节点ID
     *
     * @param array $menuList 菜单树
     * @return array
     */
    private function removeInternalTreeId(array $menuList)
    {
        foreach ($menuList as &$menu) {
            unset($menu['_tree_id']);
            if (!empty($menu['items'])) {
                $menu['items'] = $this->removeInternalTreeId($menu['items']);
            }
        }
        unset($menu);
        return $menuList;
    }

    /**
     * 模块安装时进行菜单注册
     * @param array $data 菜单数据
     * @param array $config 模块配置
     * @param int $parentid 父菜单ID
     * @return array
     */
    function installModuleMenu(array $data, array $config, $parentid = 0)
    {
        if (empty($data) || !is_array($data)) {
            return BaseService::createReturn(false, null, '没有数据');
        }

        if (empty($config)) {
            return BaseService::createReturn(false, null, '模块配置信息为空');
        }
        //默认安装时父级ID
        $localMenu = Db::name('menu')->where([['app', '=', 'Admin'], ['controller', '=', 'Module'], ['action', '=', 'local']])->findOrEmpty();
        $defaultMenuParentid = $localMenu && isset($localMenu['id']) ? $localMenu['id'] : 42;
        foreach ($data as $index => $rs) {
            if (empty($rs['route'])) {
                return BaseService::createReturn(false, null, '菜单信息配置有误，route 不能为空');
            }
            $route = $this->menuRoute($rs['route']);
            $pid = $parentid ?: ((is_null($rs['parentid']) || !isset($rs['parentid'])) ? (int)$defaultMenuParentid : $rs['parentid']);
            $newData = array_merge(array(
                'name' => $rs['name'],
                'parentid' => $pid,
                'type' => isset($rs['type']) ? $rs['type'] : 1,
                'status' => isset($rs['status']) ? $rs['status'] : 0,
                'remark' => $rs['remark'] ?? '',
                'listorder' => isset($rs['listorder']) ? $rs['listorder'] : 0,
                'parameter' => isset($rs['parameter']) ? $rs['parameter'] : '',
                'icon' => self::sanitizeIcon($rs['icon'] ?? ''),
            ), $route);
            $newId = Db::name('menu')->insertGetId($newData);
            if (!$newId) {
                return BaseService::createReturn(false, null, 'Menu 安装异常，请检查菜单配置');
            }
            //是否有子菜单
            if (!empty($rs['child'])) {
                $this->installModuleMenu($rs['child'], $config, $newId);
            }
        }
        return BaseService::createReturn(true, null, '安装菜单完成');
    }

    /**
     * 把模块安装时，Menu.php中配置的route进行转换
     * @param $route
     * @return array
     */
    private function menuRoute($route)
    {
        $route = explode('/', $route, 3);
        if (count($route) < 3) {
            array_unshift($route, $route[0]);
        }
        $data = array(
            'app' => $route[0],
            'controller' => $route[1],
            'action' => $route[2],
        );
        return $data;
    }
}
