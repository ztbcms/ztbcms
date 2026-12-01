<?php

use think\App;
use think\db\exception\DbException;
use think\facade\Config;
use think\facade\Db;
use app\admin\service\AdminMessageService;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = new App(dirname(__DIR__));
$app->initialize();

Config::set([
    'default' => 'broadcast_test',
    'connections' => [
        'broadcast_test' => [
            'type' => 'sqlite',
            'database' => ':memory:',
            'trigger_sql' => true,
        ],
    ],
], 'database');

/**
 * 验证群发行为。
 *
 * @param bool $condition 是否符合预期
 * @param string $message 失败信息
 * @return void
 */
function assertAdminMessageBroadcast(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

Db::execute('CREATE TABLE user (id INTEGER PRIMARY KEY, status INTEGER NOT NULL)');
Db::execute("CREATE TABLE admin_message (
    id INTEGER PRIMARY KEY,
    title TEXT NOT NULL,
    content TEXT NOT NULL,
    sender TEXT NOT NULL,
    sender_type TEXT NOT NULL,
    target TEXT NOT NULL,
    target_type TEXT NOT NULL,
    receiver TEXT NOT NULL,
    receiver_type TEXT NOT NULL,
    type TEXT NOT NULL DEFAULT '',
    create_time INTEGER NOT NULL
)");
Db::execute('INSERT INTO user (id, status) VALUES (1, 1), (2, 1), (3, 0)');

$queries = [];
Db::listen(function ($sql) use (&$queries) {
    $queries[] = $sql;
});

foreach (['createSystemMessage' => 'system', 'createGroupMessage' => ''] as $method => $type) {
    $queries = [];
    $result = AdminMessageService::$method('标题', '消息正文', '发送者', 'admin', '来源', 'test', 'admin_user_id');
    assertAdminMessageBroadcast(
        $result === ['status' => true, 'code' => 200, 'data' => null, 'msg' => '操作成功'],
        $method . ' 应保留成功响应'
    );
    assertAdminMessageBroadcast(
        count(preg_grep('/^SELECT .*FROM `user`/i', $queries)) === 1
            && count(preg_grep('/^INSERT /i', $queries)) === 1,
        '应只查询接收人和批量写入'
    );

    $messages = Db::name('admin_message')->order('id')->select()->toArray();
    assertAdminMessageBroadcast(array_column($messages, 'receiver') === ['1', '2'], '只应向启用的管理员发送');
    foreach ($messages as $message) {
        assertAdminMessageBroadcast(
            $message['type'] === $type && $message['title'] === '标题' && $message['content'] === '消息正文'
                && $message['sender'] === '发送者' && $message['sender_type'] === 'admin'
                && $message['target'] === '来源' && $message['target_type'] === 'test'
                && $message['receiver_type'] === 'admin_user_id' && $message['create_time'] > 0,
            $method . ' 应保留消息字段和类型'
        );
    }
    Db::execute('DELETE FROM admin_message');
}

Db::execute("CREATE TRIGGER reject_broadcast BEFORE INSERT ON admin_message
    WHEN NEW.receiver = '2' BEGIN SELECT RAISE(ABORT, 'test failure'); END");
try {
    AdminMessageService::createGroupMessage('标题', '消息正文');
    throw new RuntimeException('批量写入失败应报告数据库异常');
} catch (DbException $exception) {
    assertAdminMessageBroadcast(Db::name('admin_message')->count() === 0, '单条批量 INSERT 失败时不应留下部分消息');
}

Db::execute('UPDATE user SET status = 0 WHERE id = 2');
assertAdminMessageBroadcast(
    AdminMessageService::createSystemMessage('标题', '消息正文')['status'] && Db::name('admin_message')->count() === 1,
    '只有一名启用管理员时应写入一条'
);
Db::execute('UPDATE user SET status = 0');
foreach (['createSystemMessage', 'createGroupMessage'] as $method) {
    $queries = [];
    $result = AdminMessageService::$method('标题', '消息正文');
    assertAdminMessageBroadcast(
        $result === ['status' => false, 'code' => 400, 'data' => null, 'msg' => '操作失败'] && count($queries) === 1,
        '没有启用管理员时应返回原有失败响应且不写入'
    );
}

echo "admin_message_broadcast_test passed\n";
