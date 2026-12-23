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
     * 模块安装时进行菜单注册（顶层调用启用事务，保证子菜单失败时整体原子回滚）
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

        $rootParentId = (int) $parentid;
        $defaultMenuParentid = null;
        $startedTrans = false;
        if ($rootParentId === 0) {
            Db::startTrans();
            $startedTrans = true;
        }
        try {
            $res = $this->installModuleMenuNodes($data, $config, $rootParentId, $defaultMenuParentid);
            if ($startedTrans) {
                if (!empty($res['status'])) {
                    Db::commit();
                } else {
                    Db::rollback();
                }
            }
            return $res;
        } catch (\Throwable $e) {
            if ($startedTrans) {
                Db::rollback();
            }
            return BaseService::createReturn(false, null, 'Menu 安装异常：' . $e->getMessage());
        }
    }

    /**
     * 惰性查询系统默认“模块”父菜单 ID（与 ModuleMenuSynchronizer::findDefaultParentMenu() 口径一致）
     *
     * @return int|null 找到唯一匹配项返回其 ID；缺失或重名歧义返回 null
     */
    private function findDefaultModuleParentId(): ?int
    {
        $menus = Db::name('menu')
            ->whereRaw('LOWER(`app`) = ?', ['admin'])
            ->whereRaw('LOWER(`controller`) = ?', ['module'])
            ->whereRaw('LOWER(`action`) = ?', ['index'])
            ->where('type', '=', self::TYPE_MENU)
            ->order('id', 'ASC')
            ->select()
            ->toArray();
        if (count($menus) !== 1) {
            return null;
        }
        return (int) $menus[0]['id'];
    }

    /**
     * 递归写入模块菜单节点
     *
     * @param array    $data                菜单节点列表
     * @param array    $config              模块配置
     * @param int      $parentid            调用方指定的父菜单 ID（0 表示顶层按节点配置解析）
     * @param int|null $defaultMenuParentid 惰性缓存的系统默认“模块”父菜单 ID
     * @return array
     */
    private function installModuleMenuNodes(array $data, array $config, int $parentid, ?int &$defaultMenuParentid): array
    {
        foreach ($data as $index => $rs) {
            if (!is_array($rs)) {
                return BaseService::createReturn(false, null, '菜单信息配置有误，节点必须为数组');
            }
            if (!isset($rs['name']) || !is_scalar($rs['name']) || trim((string) $rs['name']) === '') {
                return BaseService::createReturn(false, null, '菜单信息配置有误，name 不能为空');
            }
            if (empty($rs['route']) || !is_string($rs['route'])) {
                return BaseService::createReturn(false, null, '菜单信息配置有误，route 不能为空');
            }
            $route = $this->menuRoute($rs['route']);
            if ($route === null) {
                return BaseService::createReturn(false, null, '菜单路由配置有误：' . $rs['route']);
            }
            if ($parentid > 0) {
                $pid = $parentid;
            } elseif (!isset($rs['parentid'])) {
                if ($defaultMenuParentid === null) {
                    $defaultMenuParentid = $this->findDefaultModuleParentId();
                    if ($defaultMenuParentid === null) {
                        return BaseService::createReturn(false, null, '无法唯一定位系统“模块”父菜单 admin/Module/index');
                    }
                }
                $pid = $defaultMenuParentid;
            } elseif (is_int($rs['parentid']) && $rs['parentid'] >= 0) {
                $pid = $rs['parentid'];
            } elseif (is_string($rs['parentid']) && ctype_digit($rs['parentid'])) {
                $pid = (int) $rs['parentid'];
            } else {
                return BaseService::createReturn(false, null, '菜单 parentid 配置有误');
            }
            $newData = array_merge(array(
                'name' => trim((string) $rs['name']),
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
                if (!is_array($rs['child'])) {
                    return BaseService::createReturn(false, null, '子菜单 child 必须为数组');
                }
                $childRes = $this->installModuleMenuNodes($rs['child'], $config, (int) $newId, $defaultMenuParentid);
                if (empty($childRes['status'])) {
                    return $childRes;
                }
            }
        }
        return BaseService::createReturn(true, null, '安装菜单完成');
    }

    /**
     * 把模块安装时，Menu.php中配置的route进行转换并严格校验 3 段均非空
     * @param string $route
     * @return array|null
     */
    private function menuRoute($route): ?array
    {
        $parts = explode('/', trim($route));
        if (count($parts) === 2) {
            array_unshift($parts, $parts[0]);
        }
        if (count($parts) !== 3) {
            return null;
        }
        $app = trim($parts[0]);
        $controller = trim($parts[1]);
        $action = trim($parts[2]);
        if ($app === '' || $controller === '' || $action === '') {
            return null;
        }
        return [
            'app' => $app,
            'controller' => $controller,
            'action' => $action,
        ];
    }
}
