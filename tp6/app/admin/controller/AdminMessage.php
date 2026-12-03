<?php
/**
 * User: jayinton
 * Date: 2020/9/19
 */

namespace app\admin\controller;

use app\admin\service\AdminMessageService;
use app\admin\service\AdminUserService;
use app\common\controller\AdminController;
use think\facade\Request;
use think\facade\View;

/**
 * 后台消息
 *
 * @package app\admin\controller
 */
class AdminMessage extends AdminController
{
    public $noNeedPermission = ['getAdminMsgList', 'readMsg', 'readMsgAll'];

    /**
     * 处理消息页面请求与动作分发
     *
     * @param string $entry 当前权限入口
     * @param string $title 页面标题
     * @param array $filters 列表筛选条件
     * @param string $description 页面说明
     * @return mixed
     */
    private function handleMessagePage(string $entry, string $title, array $filters = [], string $description = '')
    {
        $_action = input('_action', '', 'trim');
        if ($_action == 'getAdminMsgList') {
            // 获取消息列表
            return $this->getAdminMsgList();
        } else if ($_action == 'readMsg') {
            // 阅读通知
            return $this->readMsg();
        } else if ($_action == 'readMsgAll') {
            // 阅读所有消息
            return $this->readMsgAll();
        }
        return View::fetch('index', [
            'messageTitle' => $title,
            'messageDescription' => $description,
            'messageUrl' => api_url('/admin/AdminMessage/' . $entry),
            'messageQuery' => array_merge(['page' => 1, 'limit' => 20], $filters),
        ]);
    }

    /**
     * 所有通知
     */
    public function index()
    {
        return $this->handleMessagePage(__FUNCTION__, '所有通知');
    }

    /**
     * 未读通知
     */
    public function noRead()
    {
        return $this->handleMessagePage(__FUNCTION__, '未读通知', ['read_status' => 0]);
    }

    /**
     * 系统通知
     */
    public function system()
    {
        return $this->handleMessagePage(__FUNCTION__, '系统通知', ['type' => 'system'], "* 系统通知类型 type 为 'system'");
    }


    /**
     * 获取消息列表
     */
    public function getAdminMsgList()
    {
        $page = input('page', 1);
        $limit = input('limit', 15);
        // 默认接收者
        $userInfo = AdminUserService::getInstance()->getInfo();
        $where[] = ['receiver', '=', $userInfo['id']];

        // 阅读状态 0 未读 1 已读
        $read_status = input('read_status', '');
        if ($read_status !== '') {
            $where[] = ['read_status', '=', $read_status];
        }

        // 消息类型
        $type = input('type', '');
        if ($type) {
            $where[] = ['type', '=', $type];
        }

        $order = 'id DESC';
        $res = AdminMessageService::getAdminMessageList($where, $order, $page, $limit);
        return json($res);
    }

    /**
     * 阅读消息
     */
    public function readMsg()
    {
        if (!Request::isPost()) {
            return self::returnMethodNotAllowedJson();
        }
        // 更新状态为 已读
        $ids = Request::post('ids', []);
        if (!is_array($ids)) {
            $ids = [$ids];
        }
        if (empty($ids)) {
            return self::makeJsonReturn(true, null, '操作完成');
        }
        $userInfo = AdminUserService::getInstance()->getInfo();
        $res = AdminMessageService::readAdminMessage($ids, $userInfo['id']);
        return json($res);
    }

    /**
     * 阅读所有消息
     */
    public function readMsgAll()
    {
        if (!Request::isPost()) {
            return self::returnMethodNotAllowedJson();
        }
        // 消息类型
        $type = Request::post('type', '');
        $userInfo = AdminUserService::getInstance()->getInfo();
        $res = AdminMessageService::readAllAdminMessage($userInfo['id'], $type);
        return json($res);
    }

    /**
     * 创建后台消息
     */
    public function sendMessage()
    {
        $action = input('_action', '', 'trim');
        if ($action == 'createMessage') {
            if (!Request::isPost()) {
                return self::returnMethodNotAllowedJson();
            }
            $post = Request::post();
            AdminMessageService::createMessage(
                $post['title'], $post['content'],
                $post['receiver'], $post['sender'],
                $post['sender_type'], $post['target'],
                $post['target_type'], $post['receiver_type'], $post['type']
            );
            return json(self::createReturn(true, '', '发送成功'));
        }
        return View::fetch('sendMessage');
    }
}
