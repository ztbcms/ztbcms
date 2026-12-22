<?php
/**
 * Author: Cycle3
 */

namespace app\admin\service;

use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Session;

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
     * 严格解析正整数菜单 ID
     *
     * @param mixed $id
     * @return int
     */
    private static function parsePositiveMenuId($id): int
    {
        if (is_bool($id) || !is_scalar($id)) {
            return 0;
        }
        if (is_int($id)) {
            return $id > 0 ? $id : 0;
        }
        if (!is_string($id)) {
            return 0;
        }
        $trimmed = trim($id);
        if ($trimmed === '' || !preg_match('/^[1-9]\d*$/', $trimmed)) {
            return 0;
        }
        $parsed = filter_var($trimmed, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $parsed === false ? 0 : (int) $parsed;
    }

    /**
     * 严格解析非负整数父级菜单 ID（非法值返回 null）
     *
     * @param mixed $parentId
     * @return int|null
     */
    private static function parseNonNegativeParentId($parentId): ?int
    {
        if ($parentId === null || $parentId === '') {
            return 0;
        }
        if (is_bool($parentId) || !is_scalar($parentId)) {
            return null;
        }
        if (is_int($parentId)) {
            return $parentId >= 0 ? $parentId : null;
        }
        if (!is_string($parentId)) {
            return null;
        }
        $trimmed = trim($parentId);
        if ($trimmed === '' || !preg_match('/^(0|[1-9]\d*)$/', $trimmed)) {
            return null;
        }
        $parsed = filter_var($trimmed, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        return $parsed === false ? null : (int) $parsed;
    }

    /**
     * 计算菜单在 access 表中对应的唯一权限路由三元组（与 RbacService::authorizeRoleAccess 保持完全一致）
     *
     * @param array $menu
     * @return array{app: string, controller: string, action: string}
     */
    private static function buildAccessIdentity(array $menu): array
    {
        $app = (string) ($menu['app'] ?? '');
        $controller = (string) ($menu['controller'] ?? '');
        $action = (string) ($menu['action'] ?? '');
        $id = (int) ($menu['id'] ?? 0);
        if ((int) ($menu['type'] ?? MenuModel::TYPE_PERMISSION_MENU) === MenuModel::TYPE_MENU) {
            $controller .= $id;
            $action .= $id;
        }

        return [
            'app'        => $app,
            'controller' => $controller,
            'action'     => $action,
        ];
    }

    /**
     * 判断除指定菜单 ID 外，是否还有其他菜单映射到相同的 access 权限三元组
     *
     * @param array{app: string, controller: string, action: string} $identity
     * @param int                                                     $excludeMenuId
     * @return bool
     */
    private static function hasOtherMenuWithAccessIdentity(array $identity, int $excludeMenuId): bool
    {
        $allMenus = Db::name('menu')
            ->where('id', '<>', $excludeMenuId)
            ->field('id,app,controller,action,type')
            ->select()
            ->all();

        foreach ($allMenus as $other) {
            $otherId = self::buildAccessIdentity($other);
            if (
                strcasecmp($otherId['app'], $identity['app']) === 0
                && strcasecmp($otherId['controller'], $identity['controller']) === 0
                && strcasecmp($otherId['action'], $identity['action']) === 0
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * 校验父级菜单存在性并检测成环（禁止指向自身或后代节点）
     *
     * @param int $parentId 目标父级 ID
     * @param int $menuId   当前编辑菜单 ID（新增时为 0）
     * @return string|null 错误消息，通过返回 null
     */
    private static function validateParentAndCycle(int $parentId, int $menuId = 0): ?string
    {
        if ($parentId === 0) {
            return null;
        }
        if ($menuId > 0 && $parentId === $menuId) {
            return '父级菜单不能为自身或子菜单';
        }

        $allMenus = Db::name('menu')->field('id,parentid')->select()->all();
        $parentMap = [];
        foreach ($allMenus as $row) {
            $parentMap[(int) $row['id']] = (int) ($row['parentid'] ?? 0);
        }

        if (!array_key_exists($parentId, $parentMap)) {
            return '父级菜单不存在';
        }

        if ($menuId > 0) {
            $cursor = $parentId;
            $visited = [];
            while ($cursor > 0) {
                if ($cursor === $menuId) {
                    return '父级菜单不能为自身或子菜单';
                }
                if (isset($visited[$cursor])) {
                    // 存量父链本身已成环，直接拒绝挂入以免扩大环路
                    return '父级菜单层级异常，存在循环引用';
                }
                $visited[$cursor] = true;
                $cursor = $parentMap[$cursor] ?? 0;
            }
        }

        return null;
    }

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
     * @param mixed $id
     * @return array
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    static function getDetails($id = 0)
    {
        $menuId = self::parsePositiveMenuId($id);
        if ($menuId <= 0) {
            return self::createReturn(false, null, '菜单不存在');
        }

        $MenuModel = new MenuModel();
        $info = $MenuModel->where('id', $menuId)->find();
        if (empty($info)) {
            return self::createReturn(false, null, '菜单不存在');
        }

        $info['parentid'] = (string) $info['parentid'];
        $info['status'] = (string) $info['status'];
        $info['type'] = (string) $info['type'];
        return self::createReturn(true, $info);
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
     * 删除菜单详情（事务内同步清理孤立 access 权限记录并刷新 RBAC 缓存）
     *
     * @param mixed $id
     * @return array
     */
    static function doDelete($id)
    {
        $menuId = self::parsePositiveMenuId($id);
        if ($menuId <= 0) {
            return self::createReturn(false, '', '菜单不存在！');
        }

        $businessError = null;
        try {
            Db::transaction(static function () use ($menuId, &$businessError): void {
                $menu = Db::name('menu')->where('id', $menuId)->findOrEmpty();
                if (empty($menu)) {
                    $businessError = '菜单不存在！';
                    throw new \RuntimeException($businessError);
                }

                $count = Db::name('menu')->where('parentid', $menuId)->count();
                if ($count > 0) {
                    $businessError = '该菜单下还有子菜单，无法删除！';
                    throw new \RuntimeException($businessError);
                }

                $deleted = Db::name('menu')->where('id', $menuId)->delete();
                if ($deleted < 1) {
                    throw new \RuntimeException('删除失败！');
                }

                $accessIdentity = self::buildAccessIdentity($menu);
                if (!self::hasOtherMenuWithAccessIdentity($accessIdentity, $menuId)) {
                    Db::name('access')
                        ->whereRaw(
                            'LOWER(app) = ? AND LOWER(controller) = ? AND LOWER(action) = ?',
                            [
                                strtolower($accessIdentity['app']),
                                strtolower($accessIdentity['controller']),
                                strtolower($accessIdentity['action']),
                            ]
                        )
                        ->delete();
                }
            });
        } catch (\Throwable $e) {
            return self::createReturn(false, '', $businessError ?? '删除失败！');
        }

        Cache::tag(RbacService::CacheTagName)->clear();
        return self::createReturn(true, '', '删除菜单成功！');
    }

    /**
     * 添加或者编辑菜单（排除 listorder 字段，校验 parentid 存在性与防成环，事务同步 access 表并清理 RBAC 缓存）
     *
     * @param array    $posts
     * @param int|null $operatorRoleId 操作者角色 ID（控制器入口传入；变更权限路由/类型仅允许超级管理员）
     * @return array
     */
    static function addEditDetails($posts = [], $operatorRoleId = null)
    {
        if (!is_array($posts)) {
            return self::createReturn(false, '', '参数异常');
        }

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

        $hasId = array_key_exists('id', $posts) && $posts['id'] !== null && $posts['id'] !== '' && $posts['id'] !== 0 && $posts['id'] !== '0';
        $menuId = 0;
        if ($hasId) {
            $menuId = self::parsePositiveMenuId($posts['id']);
            if ($menuId <= 0) {
                return self::createReturn(false, '', '参数异常');
            }
        }

        $hasParentId = array_key_exists('parentid', $posts);
        $parentId = 0;
        if ($hasParentId) {
            $parsedParentId = self::parseNonNegativeParentId($posts['parentid']);
            if ($parsedParentId === null) {
                return self::createReturn(false, '', '父级菜单参数异常');
            }
            $parentId = $parsedParentId;
            $posts['parentid'] = $parentId;
        }

        try {
            validate(Menu::class)->check($posts);
        } catch (ValidateException $e) {
            return self::createReturn(false, '', $e->getError());
        }

        if (array_key_exists('icon', $posts) && $posts['icon'] === null) {
            $posts['icon'] = '';
        }

        $businessError = null;
        try {
            Db::transaction(static function () use ($posts, $hasId, $menuId, $hasParentId, $parentId, $operatorRoleId, &$businessError): void {
                if ($hasId) {
                    $originMenu = Db::name('menu')->where('id', $menuId)->findOrEmpty();
                    if (empty($originMenu)) {
                        $businessError = '菜单不存在';
                        throw new \RuntimeException($businessError);
                    }

                    $targetParentId = $hasParentId ? $parentId : (int) ($originMenu['parentid'] ?? 0);
                    $cycleError = self::validateParentAndCycle($targetParentId, $menuId);
                    if ($cycleError !== null) {
                        $businessError = $cycleError;
                        throw new \RuntimeException($cycleError);
                    }

                    $updateData = $posts;
                    unset($updateData['id']);

                    // 对比归一化后的权限路由三元组及原始路由/菜单类型，防止仅大小写变化触发误删，同时拦阻非超管修改路由或类型
                    $updatedMenu = array_merge($originMenu, $updateData, ['id' => $menuId]);
                    $oldIdentity = self::buildAccessIdentity($originMenu);
                    $newIdentity = self::buildAccessIdentity($updatedMenu);
                    $identityChanged = strcasecmp($oldIdentity['app'], $newIdentity['app']) !== 0
                        || strcasecmp($oldIdentity['controller'], $newIdentity['controller']) !== 0
                        || strcasecmp($oldIdentity['action'], $newIdentity['action']) !== 0;
                    $typeChanged = (int) ($originMenu['type'] ?? MenuModel::TYPE_PERMISSION_MENU)
                        !== (int) ($updatedMenu['type'] ?? MenuModel::TYPE_PERMISSION_MENU);
                    $rawRouteChanged = strcasecmp((string) ($originMenu['app'] ?? ''), (string) ($updatedMenu['app'] ?? '')) !== 0
                        || strcasecmp((string) ($originMenu['controller'] ?? ''), (string) ($updatedMenu['controller'] ?? '')) !== 0
                        || strcasecmp((string) ($originMenu['action'] ?? ''), (string) ($updatedMenu['action'] ?? '')) !== 0;

                    if ($identityChanged || $typeChanged || $rawRouteChanged) {
                        $effectiveRoleId = $operatorRoleId;
                        if ($effectiveRoleId === null) {
                            $adminUserService = AdminUserService::getInstance();
                            if ($adminUserService->isLogin() > 0 || Session::has(AdminUserService::KEY_USER_INFO)) {
                                $effectiveRoleId = $adminUserService->getRealtimeOperatorRoleId();
                            }
                        }
                        if ($effectiveRoleId !== null && (int) $effectiveRoleId !== RoleModel::SUPER_ADMIN_ROLE_ID) {
                            $businessError = '仅超级管理员可修改菜单路由或类型';
                            throw new \RuntimeException($businessError);
                        }
                    }

                    $menuModel = new MenuModel();
                    $saveRes = $menuModel->where('id', $menuId)->save($updateData);
                    if ($saveRes === false) {
                        throw new \RuntimeException('操作失败');
                    }

                    if ($identityChanged) {
                        self::syncAccessOnMenuRouteChange($oldIdentity, $newIdentity, $menuId);
                    }
                } else {
                    $cycleError = self::validateParentAndCycle($parentId, 0);
                    if ($cycleError !== null) {
                        $businessError = $cycleError;
                        throw new \RuntimeException($cycleError);
                    }

                    $insertData = $posts;
                    unset($insertData['id']);
                    $created = MenuModel::create($insertData);
                    if (!$created) {
                        throw new \RuntimeException('操作失败');
                    }
                }
            });
        } catch (\Throwable $e) {
            return self::createReturn(false, '', $businessError ?? '操作失败');
        }

        Cache::tag(RbacService::CacheTagName)->clear();
        return self::createReturn(true, '', '操作成功');
    }

    /**
     * 菜单路由或类型变更时，同步更新 access 权限记录并按角色严格去重（归并为单条）
     *
     * @param array{app: string, controller: string, action: string} $oldIdentity
     * @param array{app: string, controller: string, action: string} $newIdentity
     * @param int                                                     $menuId
     * @return void
     */
    private static function syncAccessOnMenuRouteChange(array $oldIdentity, array $newIdentity, int $menuId): void
    {
        $oldBind = [
            strtolower($oldIdentity['app']),
            strtolower($oldIdentity['controller']),
            strtolower($oldIdentity['action']),
        ];
        $newBind = [
            strtolower($newIdentity['app']),
            strtolower($newIdentity['controller']),
            strtolower($newIdentity['action']),
        ];

        $oldRows = Db::name('access')
            ->whereRaw('LOWER(app) = ? AND LOWER(controller) = ? AND LOWER(action) = ?', $oldBind)
            ->select()
            ->all();

        if (empty($oldRows)) {
            return;
        }

        $sharedByOtherMenu = self::hasOtherMenuWithAccessIdentity($oldIdentity, $menuId);
        $roleIds = array_values(array_unique(array_map('intval', array_column($oldRows, 'role_id'))));

        foreach ($roleIds as $roleId) {
            if (!$sharedByOtherMenu) {
                // 无其他菜单共用旧路由：清理该角色下全部旧记录（含历史重复行），随后按需写入单一新路由记录
                Db::name('access')
                    ->where('role_id', $roleId)
                    ->whereRaw('LOWER(app) = ? AND LOWER(controller) = ? AND LOWER(action) = ?', $oldBind)
                    ->delete();
            }

            $existingNewCount = (int) Db::name('access')
                ->where('role_id', $roleId)
                ->whereRaw('LOWER(app) = ? AND LOWER(controller) = ? AND LOWER(action) = ?', $newBind)
                ->count();

            if ($existingNewCount > 1) {
                // 目标路由已存在多条历史重复授权：先全部清理再写入单条权威记录实现严格去重
                Db::name('access')
                    ->where('role_id', $roleId)
                    ->whereRaw('LOWER(app) = ? AND LOWER(controller) = ? AND LOWER(action) = ?', $newBind)
                    ->delete();
                $existingNewCount = 0;
            }

            if ($existingNewCount === 0) {
                Db::name('access')->insert([
                    'role_id'    => $roleId,
                    'app'        => $newIdentity['app'],
                    'controller' => $newIdentity['controller'],
                    'action'     => $newIdentity['action'],
                    'status'     => 1,
                ]);
            }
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
