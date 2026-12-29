<?php
/**
 * User: jayinton
 * Date: 2020/9/22
 */

namespace app\admin\service;

use think\facade\App;
use think\facade\Session;
use think\Request;

use app\admin\model\AdminUserModel;
use app\admin\model\LoginlogModel;
use app\admin\model\RoleModel;
use app\common\libs\helper\ClientIpHelper;
use app\common\libs\helper\PasswordHelper;
use app\common\libs\helper\StringHelper;
use app\common\service\BaseService;

/**
 * 后台管理员服务
 * Class AdminUserService
 *
 * @package app\admin\service
 */
class AdminUserService extends BaseService
{
    //存储后台用户id的Key
    const KEY_USER_ID = 'admin_user_id';
    //存储后台用户信息的Key
    const KEY_USER_INFO = 'admin_user_info';

    //当前登录会员详细信息
    private static $userInfo = array();

    /**
     * 连接后台用户服务
     * @staticvar \Admin\Service\Cache $systemHandier
     *
     * @return AdminUserService
     */
    static public function getInstance()
    {
        static $handier = null;
        if (empty($handier)) {
            $handier = new AdminUserService();
        }
        return $handier;
    }

    /**
     * 获取当前登录用户资料
     *
     * @return array|null
     */
    public function getInfo()
    {
        $sessionUserInfo = session(self::KEY_USER_INFO);
        if (empty($sessionUserInfo) || !is_array($sessionUserInfo)) {
            self::$userInfo = [];
            return null;
        }

        if (!empty($sessionUserInfo['id'])) {
            try {
                $freshData = $this->fetchUserRecordById((int) $sessionUserInfo['id']);
                if ($freshData !== null) {
                    $sessionUserInfo = $this->syncSessionUserInfo($sessionUserInfo, $freshData);
                } else {
                    $sessionUserInfo['role_id'] = 0;
                    $sessionUserInfo['status'] = AdminUserModel::STATUS_DISABLE;
                    session(self::KEY_USER_INFO, $sessionUserInfo);
                }
            } catch (\Throwable $e) {
                // 兼容未初始化用户表的轻量测试场景
            }
        }

        self::$userInfo = $sessionUserInfo;
        return !empty(self::$userInfo) ? self::$userInfo : null;
    }

    /**
     * 清理当前 HTTP 请求内的管理员资料快照缓存
     *
     * @param int|null $userId 指定管理员 ID；为 null 时清空当前请求全部管理员快照
     * @return void
     */
    public function clearRuntimeUserCache(?int $userId = null): void
    {
        $request = $this->getRuntimeCacheRequest();
        if ($request === null) {
            return;
        }
        $cache = $request->adminUserRuntimeCache ?? null;
        if (!is_array($cache)) {
            return;
        }
        if ($userId === null) {
            $request->adminUserRuntimeCache = [];
            return;
        }
        unset($cache[$userId]);
        $request->adminUserRuntimeCache = $cache;
    }

    /**
     * 获取当前请求级缓存宿主（仅 HTTP 请求启用，CLI 任务始终直查数据库）
     *
     * @return Request|null
     */
    private function getRuntimeCacheRequest(): ?Request
    {
        if (App::runningInConsole() || !App::has('request')) {
            return null;
        }
        $request = App::get('request');
        return $request instanceof Request ? $request : null;
    }

    /**
     * 按管理员 ID 读取数据库记录，并在同一 HTTP 请求生命周期内复用快照（不缓存异常，保持 fail-closed）
     *
     * @param int $userId 管理员 ID
     * @return array|null
     */
    private function fetchUserRecordById(int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }

        $request = $this->getRuntimeCacheRequest();
        if ($request !== null) {
            $cache = $request->adminUserRuntimeCache ?? null;
            if (is_array($cache) && array_key_exists($userId, $cache)) {
                return $cache[$userId];
            }
        }

        $freshUser = (new AdminUserModel())
            ->where('id', $userId)
            ->withoutField('password,verify')
            ->findOrEmpty();
        if ($freshUser->isEmpty()) {
            $freshData = null;
        } else {
            // 保持与数据库原始字段一致，避免 auto_timestamp 将 create_time/update_time 转为日期字符串
            $freshUser->setDateFormat(false);
            $freshData = $freshUser->toArray();
        }

        if ($request !== null) {
            $cache = $request->adminUserRuntimeCache ?? null;
            $cache = is_array($cache) ? $cache : [];
            $cache[$userId] = $freshData;
            $request->adminUserRuntimeCache = $cache;
        }

        return $freshData;
    }

    /**
     * 按管理员 ID 从数据库实时获取最新资料（不捕获数据库异常，确保 fail-closed）
     *
     * @param int $userId 管理员 ID
     *
     * @return array|null
     */
    public function getRealtimeUserInfoById(int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }

        $freshData = $this->fetchUserRecordById($userId);
        if ($freshData === null) {
            return null;
        }

        $currentLoginId = $this->isLogin();
        $sessionUserInfo = session(self::KEY_USER_INFO);
        $matchesCurrentSession = ($currentLoginId > 0 && $currentLoginId === $userId)
            || ($currentLoginId === 0 && is_array($sessionUserInfo) && (int) ($sessionUserInfo['id'] ?? 0) === $userId);

        if ($matchesCurrentSession
            && (int) ($freshData['status'] ?? AdminUserModel::STATUS_DISABLE) === AdminUserModel::STATUS_ENABLE
        ) {
            $baseSession = (is_array($sessionUserInfo) && (int) ($sessionUserInfo['id'] ?? 0) === $userId)
                ? $sessionUserInfo
                : [];
            $this->syncSessionUserInfo($baseSession, $freshData);
        }

        return $freshData;
    }

    /**
     * 严格解析正整数用户 ID（拒绝布尔、数组、非纯数字及溢出值）
     *
     * @param mixed $userId
     * @return int
     */
    private function parsePositiveUserId($userId): int
    {
        if (is_bool($userId) || !is_scalar($userId)) {
            return 0;
        }
        if (is_int($userId)) {
            return $userId > 0 ? $userId : 0;
        }
        if (!is_string($userId)) {
            return 0;
        }
        $trimmed = trim($userId);
        if ($trimmed === '' || !preg_match('/^[1-9]\d*$/', $trimmed)) {
            return 0;
        }
        $parsed = filter_var($trimmed, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $parsed === false ? 0 : (int) $parsed;
    }

    /**
     * 从数据库获取当前操作者的实时有效信息（校验存在性与启用状态）
     *
     * @param array|null $operatorUser 指定操作者数组，默认从当前登录会话获取；显式传入时绝不修改当前会话缓存
     *
     * @return array|null
     */
    public function getRealtimeOperatorInfo(?array $operatorUser = null): ?array
    {
        $isExplicitOperator = $operatorUser !== null;
        if ($isExplicitOperator) {
            $userId = $this->parsePositiveUserId($operatorUser['id'] ?? null);
        } else {
            $currentLoginId = $this->isLogin();
            if ($currentLoginId > 0) {
                $userId = $currentLoginId;
            } else {
                $sessionInfo = session(self::KEY_USER_INFO);
                $userId = is_array($sessionInfo) ? $this->parsePositiveUserId($sessionInfo['id'] ?? null) : 0;
            }
        }
        if ($userId <= 0) {
            return null;
        }

        $freshData = $this->fetchUserRecordById($userId);
        if ($freshData === null) {
            return null;
        }

        if ((int) ($freshData['status'] ?? AdminUserModel::STATUS_DISABLE) !== AdminUserModel::STATUS_ENABLE
            || !(new RoleService())->isRoleEnabled($freshData['role_id'] ?? 0)
        ) {
            return null;
        }

        if (!$isExplicitOperator) {
            $currentLoginId = $this->isLogin();
            $sessionInfo = session(self::KEY_USER_INFO);
            $matchesCurrentSession = ($currentLoginId > 0 && $currentLoginId === $userId)
                || ($currentLoginId === 0 && is_array($sessionInfo) && (int) ($sessionInfo['id'] ?? 0) === $userId);
            if ($matchesCurrentSession) {
                $baseSession = (is_array($sessionInfo) && (int) ($sessionInfo['id'] ?? 0) === $userId)
                    ? $sessionInfo
                    : [];
                $this->syncSessionUserInfo($baseSession, $freshData);
            }
        }

        return $freshData;
    }

    /**
     * 从数据库获取当前操作者的实时有效角色ID
     *
     * @param array|null $operatorUser 指定操作者数组，默认从当前登录会话获取
     *
     * @return int
     */
    public function getRealtimeOperatorRoleId(?array $operatorUser = null): int
    {
        $operator = $this->getRealtimeOperatorInfo($operatorUser);
        return (int) ($operator['role_id'] ?? 0);
    }

    /**
     * 将数据库最新管理员字段同步回 Session 与静态缓存
     *
     * @param array $sessionUserInfo 原会话信息
     * @param array $freshData       数据库最新管理员记录
     *
     * @return array
     */
    private function syncSessionUserInfo(array $sessionUserInfo, array $freshData): array
    {
        $merged = array_merge($sessionUserInfo, [
            'id'       => $freshData['id'],
            'username' => $freshData['username'] ?? ($sessionUserInfo['username'] ?? ''),
            'nickname' => $freshData['nickname'] ?? ($sessionUserInfo['nickname'] ?? ''),
            'email'    => $freshData['email'] ?? ($sessionUserInfo['email'] ?? ''),
            'role_id'  => $freshData['role_id'],
            'info'     => $freshData['info'] ?? ($sessionUserInfo['info'] ?? ''),
            'avatar'   => $freshData['avatar'] ?? ($sessionUserInfo['avatar'] ?? ''),
            'phone'    => $freshData['phone'] ?? ($sessionUserInfo['phone'] ?? ''),
            'status'   => $freshData['status'] ?? AdminUserModel::STATUS_DISABLE,
            'remark'   => $freshData['remark'] ?? ($sessionUserInfo['remark'] ?? ''),
        ]);
        session(self::KEY_USER_INFO, $merged);
        self::$userInfo = $merged;

        return $merged;
    }

    /**
     * 检验用户是否已经登录
     *
     * @return int 当前登录管理员 ID，未登录时返回 0
     */
    public function isLogin()
    {
        $userId = session(self::KEY_USER_ID);
        return is_int($userId) && $userId > 0 ? $userId : 0;
    }

    //登录后台
    public function login($identifier, $password)
    {
        if (!is_string($identifier) || $identifier === '' || !is_string($password) || $password === '') {
            return false;
        }
        //验证
        $res = $this->checkUserPassword($identifier, $password);
        if(!$res['status']){
            //记录登录日志
            $this->record($identifier, 0);
            return false;
        }
        $userInfo = $res['data'];
        if ((int) ($userInfo['status'] ?? AdminUserModel::STATUS_DISABLE) !== AdminUserModel::STATUS_ENABLE
            || !(new RoleService())->isRoleEnabled($userInfo['role_id'] ?? 0)
        ) {
            // 账号或所属角色未启用，记录登录失败日志并拒绝登录
            $this->record($identifier, 0);
            return false;
        }
        //记录登录日志
        $this->record($identifier, 1);
        //注册登录状态
        $this->registerLogin($userInfo);
        return true;
    }

    /**
     * 校验用户名+密码（强制要求非空字符串密码并使用常量时间 hash_equals 比对）
     * @param string $username 用户名
     * @param string $password 密码（必填非空字符串）
     *
     * @return array
     */
    public function checkUserPassword($username, $password = '')
    {
        if (!is_string($username) || $username === '') {
            return self::createReturn(false, null, '用户名不能为空');
        }
        $adminUserModel = new AdminUserModel();
        $userInfo = $adminUserModel->where('username', '=', $username)->findOrEmpty();
        if ($userInfo->isEmpty()) {
            return self::createReturn(false, null, '用户未注册');
        }
        // 强制校验非空字符串密码并使用常量时间严格比对，杜绝空串/'0'跳过及 0e 宽松比较风险
        $storedHash = is_string($userInfo['password'] ?? null) ? $userInfo['password'] : '';
        $verifySalt = is_string($userInfo['verify'] ?? null) ? $userInfo['verify'] : '';
        if (!is_string($password) || $password === '' || $storedHash === '') {
            return self::createReturn(false, null, '密码不正确');
        }
        $computedHash = (string) PasswordHelper::hashPassword($password, $verifySalt);
        if (!hash_equals($storedHash, $computedHash)) {
            return self::createReturn(false, null, '密码不正确');
        }
        $info = $userInfo->toArray();
        return self::createReturn(true, [
            'id'       => $info['id'],
            'username' => $info['username'],
            'nickname' => $info['nickname'],
            'email'    => $info['email'],
            'role_id'  => $info['role_id'],
            'info'     => $info['info'] ?? '',
            'avatar'   => $info['avatar'],
            'phone'    => $info['phone'],
            'status'   => $info['status'],
            'remark'   => $info['remark'],
        ], '登录成功');
    }

    /**
     * 检查当前用户是否超级管理员
     *
     * @return boolean
     */
    public function isAdministrator()
    {
        try {
            $userInfo = $this->getRealtimeOperatorInfo();
        } catch (\Throwable $e) {
            return false;
        }
        if (!empty($userInfo)
            && (int) ($userInfo['status'] ?? AdminUserModel::STATUS_DISABLE) === AdminUserModel::STATUS_ENABLE
            && (int) $userInfo['role_id'] === RoleModel::SUPER_ADMIN_ROLE_ID
        ) {
            return true;
        }
        return false;
    }

    /**
     * 注销登录状态
     *
     * @return boolean
     */
    public function logout()
    {
        self::$userInfo = [];
        $this->clearRuntimeUserCache();
        Session::destroy();
        return true;
    }

    /**
     * 记录登录日志
     *
     * @param  string|int  $identifier  登录方式，uid,username
     * @param  int|mixed   $status      登录状态（兼容旧版三参数签名时为第三参数）
     */
    private function record($identifier, $status = 0)
    {
        if (func_num_args() >= 3) {
            $status = func_get_arg(2);
        }
        //登录日志
        $loginLogModel = new LoginlogModel();
        $loginLogModel->addLoginLog([
            "username" => $identifier,
            "status"   => (int) $status,
            "info"     => is_int($identifier) ? '用户ID登录' : '用户名登录',
        ]);
    }

    /**
     * 注册用户登录状态
     *
     * @param  array $userInfo 用户信息
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    private function registerLogin(array $userInfo)
    {
        // 重新生成 Session ID 并清空登录前会话数据，防范会话固定攻击
        Session::regenerate(true);
        Session::clear();
        self::$userInfo = $userInfo;

        // 管理员 ID 保存在服务端 Session 中。
        session(self::KEY_USER_ID, (int) $userInfo['id']);
        session(self::KEY_USER_INFO, $userInfo);

        //更新状态
        $adminUserModel = new AdminUserModel();
        $adminUserModel->where('id', $userInfo['id'])->update([
            'last_login_time' => time(),
            'last_login_ip'   => ClientIpHelper::getClientIp(),
        ]);
        $this->clearRuntimeUserCache((int) $userInfo['id']);
    }

    /**
     * 获取后台用户信息
     * @param int|string|null $user_id
     *
     * @return array
     */
    function getAdminUserInfoById($user_id)
    {
        $normalizedId = $this->parsePositiveUserId($user_id);
        if ($normalizedId <= 0) {
            return self::createReturn(false, null, '找不到信息');
        }

        $userData = $this->fetchUserRecordById($normalizedId);
        if ($userData !== null) {
            return self::createReturn(true, $userData);
        }

        return self::createReturn(false, null, '找不到信息');
    }

    /**
     * 登录用户是否有权限
     * @param $app
     * @param $controller
     * @param $action
     *
     * @return mixed
     */
    function hasPermission($app, $controller, $action)
    {
        $sessionUserInfo = session(self::KEY_USER_INFO);
        if (empty($sessionUserInfo) || !is_array($sessionUserInfo) || empty($sessionUserInfo['id'])) {
            return false;
        }
        $userId = (int) $sessionUserInfo['id'];
        if ($userId <= 0) {
            return false;
        }
        $userInfo = $this->getRealtimeUserInfoById($userId);
        if (empty($userInfo)
            || (int) ($userInfo['status'] ?? AdminUserModel::STATUS_DISABLE) !== AdminUserModel::STATUS_ENABLE
            || empty($userInfo['role_id'])
            || !(new RoleService())->isRoleEnabled($userInfo['role_id'])
        ) {
            return false;
        }
        $rbacService = new RbacService();
        return $rbacService->enableRoleAccess($userInfo['role_id'], $app, $controller, $action)['status'];
    }

    /**
     * 修改密码
     *
     * @param $user_id int|string 用户ID
     * @param $newPassword string 新密码
     * @param  string|null  $password 旧密码
     *
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    function changePassword($user_id, $newPassword, $password = null)
    {
        if (!is_string($newPassword) || $newPassword === '') {
            return self::createReturn(false, null, '新密码不能为空');
        }
        //获取会员信息
        $adminUserModel = new AdminUserModel();
        $res = $this->getAdminUserInfoById($user_id);
        if(!$res['status']){
            return self::createReturn(false, null, '该用户不存在');
        }
        $userInfo = $res['data'];
        // 旧密码校验, 旧密码为null时不作校验
        if($password !== null && !$this->checkUserPassword($userInfo['username'], $password)['status']){
            return self::createReturn(false, null, '旧密码错误');
        }
        $verify = StringHelper::genRandomString(6);
        $res = $adminUserModel->where('id', $userInfo['id'])->save([
            'password' => PasswordHelper::hashPassword($newPassword, $verify),
            'verify' => $verify
        ]);
        if ($res) {
            $this->clearRuntimeUserCache((int) $userInfo['id']);
            return self::createReturn(true, null, '密码修改成功');
        }
        return self::createReturn(false, null, '更新密码异常');
    }


}
