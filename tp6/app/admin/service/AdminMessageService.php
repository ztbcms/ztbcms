<?php
/**
 * User: jayinton
 * Date: 2020/9/19
 */

namespace app\admin\service;

use app\admin\model\AdminMessageModel;
use app\common\libs\helper\PaginationHelper;
use app\common\service\BaseService;
use think\facade\Db;

/**
 * 后台消息
 * Class AdminMessageService
 *
 * @package app\admin\service
 */
class AdminMessageService extends BaseService
{

    /**
     * 根据ID获取后台消息
     *
     * @param $id
     *
     * @return array
     */
    static function getAdminMessageById($id)
    {
        return Db::name('admin_message')->where('id', $id)->findOrEmpty();
    }


    /**
     * 获取后台消息列表
     * @param array $where
     * @param string $order
     * @param int $page
     * @param int $limit
     *
     * @return array
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    static function getAdminMessageList($where = [], $order = '', $page = 1, $limit = 20)
    {
        $page = PaginationHelper::normalizePage($page);
        $limit = PaginationHelper::normalizeLimit($limit);
        if (empty($order)) {
            $order = 'id DESC';
        }
        $items = AdminMessageModel::where($where)->order($order)->page($page)->limit($limit)->select();
        $total_items = AdminMessageModel::where($where)->count();
        $total_page = ceil($total_items / $limit);

        return self::createReturnList(true, $items, $page, $limit, $total_items, $total_page);
    }


    /**
     *
     * 创建消息
     *
     * @param string $title 消息标题
     * @param string $content 消息内容
     * @param string $receiver 接收者
     * @param string $sender 发送者
     * @param string $sender_type 发送者类型
     * @param string $target 消息来源
     * @param string $target_type 消息来源类型
     * @param string $receiver_type 接收者类型
     * @param string $type 消息类型
     *
     * @return int|string
     */
    static function createMessage($title, $content, $receiver, $sender = "system", $sender_type = "system", $target = "system", $target_type = "system", $receiver_type = "admin_user_id", $type = "")
    {
        $data = [
            'title'         => $title,
            'content'       => $content,
            'sender'        => $sender,
            'sender_type'   => $sender_type,
            'target'        => $target,
            'target_type'   => $target_type,
            'receiver'      => $receiver,
            'receiver_type' => $receiver_type,
            'type'          => $type,
            'create_time'   => time()
        ];
        return Db::name('admin_message')->insert($data);
    }

    /**
     *
     * 创建系统消息 （群发到每一个管理员）
     *
     * @param string $title 消息标题
     * @param string $content 消息内容
     * @param string $sender 发送者
     * @param string $sender_type 发送者类型
     * @param string $target 消息源
     * @param string $target_type 消息源类型
     * @param string $receiver_type 接收者类型
     *
     * @return array
     */
    static function createSystemMessage($title, $content, $sender = "system", $sender_type = "system", $target = "system", $target_type = "system", $receiver_type = "admin_user_id")
    {
        return self::broadcastMessage(
            $title,
            $content,
            $sender,
            $sender_type,
            $target,
            $target_type,
            $receiver_type,
            AdminMessageModel::SYSTEM_TYPE
        );
    }

    /**
     * 群发消息
     *
     * @param string $title 消息标题
     * @param string $content 消息内容
     * @param string $sender 发送者
     * @param string $sender_type 发送者类型
     * @param string $target 消息源
     * @param string $target_type 消息源类型
     * @param string $receiver_type 接收者类型
     *
     * @return array
     */
    static function createGroupMessage($title, $content, $sender = "system", $sender_type = "system", $target = "system", $target_type = "system", $receiver_type = "admin_user_id")
    {
        return self::broadcastMessage($title, $content, $sender, $sender_type, $target, $target_type, $receiver_type);
    }

    /**
     * 为每位启用的管理员批量写入一条消息。
     *
     * @param string $title 消息标题
     * @param string $content 消息内容
     * @param string $sender 发送者
     * @param string $senderType 发送者类型
     * @param string $target 消息源
     * @param string $targetType 消息源类型
     * @param string $receiverType 接收者类型
     * @param string|null $type 消息类型，null 时使用数据库默认值
     * @return array
     * @throws \think\db\exception\DbException
     */
    private static function broadcastMessage($title, $content, $sender, $senderType, $target, $targetType, $receiverType, ?string $type = null): array
    {
        $adminIds = Db::name('user')->where('status', 1)->column('id');
        if (!$adminIds) {
            return self::createReturn(false, null, '操作失败');
        }

        $message = [
            'title'         => $title,
            'content'       => $content,
            'sender'        => $sender,
            'sender_type'   => $senderType,
            'target'        => $target,
            'target_type'   => $targetType,
            'receiver_type' => $receiverType,
            'create_time'   => time(),
        ];
        if ($type !== null) {
            $message['type'] = $type;
        }

        $rows = [];
        foreach ($adminIds as $adminId) {
            $rows[] = $message + ['receiver' => $adminId];
        }
        Db::name('admin_message')->insertAll($rows);

        return self::createReturn(true, null, '操作成功');
    }

    /**
     * 更新后台消息中心
     * @param $id
     * @param array $data
     * @return array
     * @throws \think\db\exception\DbException
     */
    static function updateAdminMessage($id, $data = [])
    {
        $res = Db::name('admin_message')->where('id', $id)->update($data);
        if ($res) {
            return self::createReturn(true, null, '操作成功');
        }
        return self::createReturn(false, null, '操作失败');
    }

    /**
     * 阅读消息（支持批量）
     * @param array $ids
     * @param $receiver
     * @return array
     * @throws \think\db\exception\DbException
     */
    static function readAdminMessage(array $ids, $receiver)
    {
        $_ids = join(',', $ids);
        $res = Db::name('admin_message')->where([
            ['id', 'in', $_ids],
            ['receiver', '=', $receiver],
        ])->update([
            'read_status' => AdminMessageModel::READ_STATUS_READED,
            'read_time'   => time()
        ]);
        if ($res) {
            return self::createReturn(true, null, '操作成功');
        }
        return self::createReturn(false, null, '操作失败');
    }

    /**
     * 已读所有
     * @param $receiver
     * @param string $type
     * @return array
     * @throws \think\db\exception\DbException
     */
    static function readAllAdminMessage($receiver, $type = '')
    {
        $where = [
            ['receiver', '=', $receiver],
            ['read_status', '=', AdminMessageModel::READ_STATUS_UNREAD]
        ];
        if ($type !== '' && $type !== null) {
            $where [] = ['type', '=', $type];
        }
        $res = Db::name('admin_message')->where($where)->update([
            'read_status' => AdminMessageModel::READ_STATUS_READED,
            'read_time'   => time()
        ]);
        if ($res) {
            return self::createReturn(true, null, '操作成功');
        }
        return self::createReturn(false, null, '操作失败');
    }


    /**
     * 删除消息
     *
     * @param $id
     *
     * @return array
     * @throws \think\db\exception\DbException
     */
    static function deleteAdminMessageById($id)
    {
        Db::name('admin_message')->where('id', $id)->delete();
        return self::createReturn(true, null, '操作成功');
    }
}
