<?php
/**
 * Author: jayinton
 */

namespace app\admin\service;

use think\exception\InvalidArgumentException;
use think\facade\Db;

use app\admin\model\RoleModel;
use app\common\service\BaseService;

/**
 * 角色权限管理
 *
 * @package app\admin\service
 */
class AccessService extends BaseService
{
    /**
     * 根据角色ID获取全部权限列表
     *
     * @param $role_id
     *
     * @return array
     */
    function getAccessListByRoleId($role_id)
    {
        //检查角色
        $roleinfo = Db::name('role')->where('id', $role_id)->findOrEmpty();
        if (empty($roleinfo)) {
            throw new InvalidArgumentException('找不到角色');
        }
        if ((int) $role_id === RoleModel::SUPER_ADMIN_ROLE_ID) {
            //超级管理员返回全部
            $accessList = [
                [
                    'app'        => '%',
                    'controller' => '%',
                    'action'     => '%',
                ]
            ];
        } elseif ((int) ($roleinfo['status'] ?? RoleModel::STATUS_NO) !== RoleModel::STATUS_YES) {
            // 禁用角色不具备任何权限
            $accessList = [];
        } else {
            //该角色全部权限
            $accessList = Db::name('access')->where('role_id', 'IN', [$role_id])
                ->field('app,controller,action')->select()->all();
        }


        return self::createReturn(true, $accessList);
    }

    /**
     * 获取角色在数据库中实际配置的原始授权记录（仅用于后台授权管理回显，不用于运行时鉴权）
     *
     * @param int|string $role_id 角色ID
     * @return array
     */
    public function getConfiguredAccessListByRoleId($role_id): array
    {
        $roleinfo = Db::name('role')->where('id', $role_id)->findOrEmpty();
        if (empty($roleinfo)) {
            throw new InvalidArgumentException('找不到角色');
        }
        if ((int) $role_id === RoleModel::SUPER_ADMIN_ROLE_ID) {
            $accessList = [
                [
                    'app'        => '%',
                    'controller' => '%',
                    'action'     => '%',
                ]
            ];
        } else {
            $accessList = Db::name('access')->where('role_id', 'IN', [$role_id])
                ->field('app,controller,action')->select()->all();
        }

        return self::createReturn(true, $accessList);
    }
}
