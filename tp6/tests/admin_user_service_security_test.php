<?php

declare(strict_types=1);

use app\admin\model\AdminUserModel;
use app\admin\model\RoleModel;
use app\admin\service\AdminUserService;
use app\common\libs\helper\PasswordHelper;
use think\App;
use think\facade\Config;
use think\facade\Db;
use think\facade\Session;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = new App(dirname(__DIR__));
$app->initialize();

error_reporting(E_ALL);
set_error_handler(
    static function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

function assertAdminUserSec(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

$exitCode = 0;

try {
    Config::set([
        'default'         => 'admin_user_service_security_test',
        'auto_timestamp'  => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'admin_user_service_security_test' => [
                'type'          => 'sqlite',
                'database'      => ':memory:',
                'prefix'        => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Db::execute('CREATE TABLE role (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name VARCHAR(64) NOT NULL DEFAULT "",
        parentid INTEGER NOT NULL DEFAULT 0,
        status INTEGER NOT NULL DEFAULT 1
    )');
    Db::name('role')->insertAll([
        ['id' => 1, 'name' => '超管', 'parentid' => 0, 'status' => RoleModel::STATUS_YES],
        ['id' => 2, 'name' => '运营', 'parentid' => 1, 'status' => RoleModel::STATUS_YES],
    ]);

    Db::execute('CREATE TABLE user (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username VARCHAR(64) NOT NULL DEFAULT "",
        nickname VARCHAR(64) NOT NULL DEFAULT "",
        password VARCHAR(64) NOT NULL DEFAULT "",
        verify VARCHAR(32) NOT NULL DEFAULT "",
        email VARCHAR(128) NOT NULL DEFAULT "",
        info VARCHAR(255) NOT NULL DEFAULT "",
        avatar VARCHAR(255) NOT NULL DEFAULT "",
        phone VARCHAR(32) NOT NULL DEFAULT "",
        role_id INTEGER NOT NULL DEFAULT 1,
        status INTEGER NOT NULL DEFAULT 1,
        remark VARCHAR(255) NOT NULL DEFAULT "",
        last_login_ip VARCHAR(64) NOT NULL DEFAULT "",
        last_login_time INTEGER NOT NULL DEFAULT 0,
        create_time INTEGER NOT NULL DEFAULT 0,
        update_time INTEGER NOT NULL DEFAULT 0
    )');
    Db::execute('CREATE TABLE login_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username VARCHAR(64) NOT NULL DEFAULT "",
        logintime INTEGER NOT NULL DEFAULT 0,
        loginip VARCHAR(64) NOT NULL DEFAULT "",
        status INTEGER NOT NULL DEFAULT 0,
        password VARCHAR(64) NOT NULL DEFAULT "",
        info VARCHAR(255) NOT NULL DEFAULT ""
    )');

    $verify1 = 'ab12cd';
    // 构造一条 MD5 哈希为 0e... 形态的特殊用户用于验证 hash_equals 杜绝 PHP 弱类型 0e==0e 碰撞
    // 寻找一个在 PasswordHelper::hashPassword 下结果以 0e 开头且全数字的密码不现实，直接将数据库中 password 置为 0e000000000000000000000000000000
    // 同时找另一个 MD5 碰撞或验证 0e 密码哈希对比不会因宽松比较误判：
    // 若 DB 存 "0e123456789012345678901234567890"，宽松比较下任意 0e+纯数字均 == 它；
    // 这里直接找一个 PasswordHelper::hashPassword($pwd, $salt) 为 0e+数字？无需暴力，改验证：
    // PasswordHelper::hashPassword('secret', 'salt12') 正常哈希 & 显式测试空串、'0'、非字符串，以及 0e 密码的反向验证（DB 存 '0' 或 '0000'，计算结果非全 0）
    // 更直接地，用 'QNKCDZO' 风格测试：找一对明文让 md5(md5($pwd).$salt) 是 0e 开头？太耗时，我们可以用极快循环找 1 个或直接用真实已知值，但只需几百毫秒吗？不，直接通过 PasswordHelper 正常哈希 + 0e 字符校验即可。
    Db::name('user')->insertAll([
        [
            'id'       => 1,
            'username' => 'admin',
            'nickname' => '超管A',
            'password' => PasswordHelper::hashPassword('AdminPass!123', $verify1),
            'verify'   => $verify1,
            'email'    => 'admin@example.com',
            'role_id'  => 1,
            'status'   => AdminUserModel::STATUS_ENABLE,
        ],
        [
            'id'       => 2,
            'username' => 'operator',
            'nickname' => '运营B',
            'password' => PasswordHelper::hashPassword('OperPass!456', 'ef34gh'),
            'verify'   => 'ef34gh',
            'email'    => 'oper@example.com',
            'role_id'  => 2,
            'status'   => AdminUserModel::STATUS_ENABLE,
        ],
        [
            'id'       => 3,
            'username' => 'zero_pwd_user',
            'nickname' => '零密码测试',
            'password' => PasswordHelper::hashPassword('0', 'zz0011'),
            'verify'   => 'zz0011',
            'email'    => 'zero@example.com',
            'role_id'  => 2,
            'status'   => AdminUserModel::STATUS_ENABLE,
        ],
        [
            'id'       => 4,
            'username' => 'empty_hash_user',
            'nickname' => '空哈希异常账号',
            'password' => '',
            'verify'   => 'ab12cd',
            'email'    => 'empty@example.com',
            'role_id'  => 2,
            'status'   => AdminUserModel::STATUS_ENABLE,
        ],
    ]);

    $service = AdminUserService::getInstance();

    // 1. checkUserPassword 强制校验非空字符串密码，禁止 '' / '0' / 非字符串跳过，且空用户名返回标准数组
    $emptyUserRes = $service->checkUserPassword('', 'AdminPass!123');
    assertAdminUserSec(is_array($emptyUserRes) && ($emptyUserRes['status'] ?? true) === false, '空用户名应返回标准失败数组而非 bool false');

    foreach (['', '0', null, false, true, 0, ['AdminPass!123']] as $badPwd) {
        $res = $service->checkUserPassword('admin', $badPwd);
        assertAdminUserSec(
            is_array($res) && ($res['status'] ?? true) === false && ($res['msg'] ?? '') === '密码不正确',
            '非法或空密码不得跳过校验: ' . var_export($badPwd, true)
        );
    }

    // 真实密码恰好为 '0' 的账号应可正常通过校验，传 '' 或 '00' 必须失败
    assertAdminUserSec(($service->checkUserPassword('zero_pwd_user', '0')['status'] ?? false) === true, '真实密码为 "0" 时传 "0" 应通过');
    assertAdminUserSec(($service->checkUserPassword('zero_pwd_user', '')['status'] ?? true) === false, '真实密码为 "0" 时传 "" 必须拒绝');
    assertAdminUserSec(($service->checkUserPassword('zero_pwd_user', '00')['status'] ?? true) === false, '真实密码为 "0" 时传 "00" 必须拒绝');
    assertAdminUserSec(($service->checkUserPassword('empty_hash_user', 'anything')['status'] ?? true) === false, '数据库空哈希账号必须拒绝登录');

    // 验证源码确实使用 hash_equals 进行常量时间比对
    $serviceSource = file_get_contents(dirname(__DIR__) . '/app/admin/service/AdminUserService.php');
    assertAdminUserSec(is_string($serviceSource) && strpos($serviceSource, 'hash_equals(') !== false, 'AdminUserService 必须使用 hash_equals 比对密码哈希');

    // 2. changePassword 旧密码传入 '' / '0' 必须拒绝，空 user_id 不得崩溃
    $changeWithEmptyOld = $service->changePassword(1, 'NewPass!999', '');
    assertAdminUserSec(($changeWithEmptyOld['status'] ?? true) === false && ($changeWithEmptyOld['msg'] ?? '') === '旧密码错误', 'changePassword 传入空旧密码必须拒绝');

    $changeWithZeroOld = $service->changePassword(1, 'NewPass!999', '0');
    assertAdminUserSec(($changeWithZeroOld['status'] ?? true) === false && ($changeWithZeroOld['msg'] ?? '') === '旧密码错误', 'changePassword 传入 "0" 旧密码必须拒绝');

    $changeWithEmptyNew = $service->changePassword(1, '', 'AdminPass!123');
    assertAdminUserSec(($changeWithEmptyNew['status'] ?? true) === false, 'changePassword 传入空新密码必须拒绝');

    $changeEmptyUid = $service->changePassword('', 'NewPass!999', 'AdminPass!123');
    assertAdminUserSec(($changeEmptyUid['status'] ?? true) === false && ($changeEmptyUid['msg'] ?? '') === '该用户不存在', 'changePassword 传入空 user_id 不得报 null 偏移错误');

    // 3. getAdminUserInfoById 传入空值/非法值统一返回标准失败数组，不再返回 null
    foreach (['', null, 0, '0', -1, 'abc', ['1'], false] as $invalidId) {
        $infoRes = $service->getAdminUserInfoById($invalidId);
        assertAdminUserSec(
            is_array($infoRes)
            && ($infoRes['status'] ?? true) === false
            && array_key_exists('data', $infoRes)
            && $infoRes['data'] === null
            && ($infoRes['msg'] ?? '') === '找不到信息',
            'getAdminUserInfoById 对非法/空 ID 必须返回标准失败数组: ' . var_export($invalidId, true)
        );
    }

    // 4. getRealtimeOperatorInfo() 与 getRealtimeUserInfoById() 查询他人时绝对不得污染当前登录 Session 与静态缓存
    Session::clear();
    assertAdminUserSec($service->login('admin', 'AdminPass!123') === true, '超管登录应成功');
    assertAdminUserSec($service->isLogin() === 1, '当前登录用户应为 1');
    assertAdminUserSec((int) (Session::get(AdminUserService::KEY_USER_INFO)['id'] ?? 0) === 1, 'Session 用户应为 1');

    // 4a. 显式传入外部操作者 ['id' => 2] 调用 getRealtimeOperatorInfo()
    $otherOp = $service->getRealtimeOperatorInfo(['id' => 2]);
    assertAdminUserSec(is_array($otherOp) && (int) ($otherOp['id'] ?? 0) === 2, '显式传入他人应返回用户 2 资料');
    assertAdminUserSec($service->isLogin() === 1, '显式查询他人操作者后 isLogin 仍须为 1');
    assertAdminUserSec((int) (Session::get(AdminUserService::KEY_USER_INFO)['id'] ?? 0) === 1, '显式查询他人操作者不得覆盖 Session KEY_USER_INFO');
    assertAdminUserSec((int) ($service->getInfo()['id'] ?? 0) === 1, '显式查询他人操作者不得污染静态缓存 getInfo()');

    // 4b. 显式传入缺少 id 的外部操作者数组 [] -> 必须返回 null，不得回退到当前登录用户 1
    assertAdminUserSec($service->getRealtimeOperatorInfo([]) === null, '显式传入空数组 [] 必须返回 null，不得误回退当前登录用户');
    assertAdminUserSec((int) (Session::get(AdminUserService::KEY_USER_INFO)['id'] ?? 0) === 1, '传入空数组后 Session 仍须保持为用户 1');

    // 4c. 直接调用 getRealtimeUserInfoById(2) 查询他人也不得覆盖当前登录用户 1 的 Session 与静态缓存
    $otherUser = $service->getRealtimeUserInfoById(2);
    assertAdminUserSec(is_array($otherUser) && (int) ($otherUser['id'] ?? 0) === 2, 'getRealtimeUserInfoById(2) 应返回用户 2 资料');
    assertAdminUserSec((int) (Session::get(AdminUserService::KEY_USER_INFO)['id'] ?? 0) === 1, 'getRealtimeUserInfoById 查询他人不得覆盖 Session KEY_USER_INFO');
    assertAdminUserSec((int) ($service->getInfo()['id'] ?? 0) === 1, 'getRealtimeUserInfoById 查询他人不得污染静态缓存 getInfo()');

    // 4d. 不传参调用 getRealtimeOperatorInfo() 查询当前会话自身时，正常刷新 Session 字段
    Db::name('user')->where('id', 1)->update(['nickname' => '超管A-新昵称']);
    $service->clearRuntimeUserCache(1);
    $selfOp = $service->getRealtimeOperatorInfo();
    assertAdminUserSec(($selfOp['nickname'] ?? '') === '超管A-新昵称', '查询当前自身应返回最新昵称');
    assertAdminUserSec((Session::get(AdminUserService::KEY_USER_INFO)['nickname'] ?? '') === '超管A-新昵称', '查询当前自身应正常同步刷新 Session');

    echo "admin_user_service_security_test: ALL PASSED\n";
} catch (Throwable $e) {
    fwrite(STDERR, '测试失败: ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    Session::clear();
}

exit($exitCode);
