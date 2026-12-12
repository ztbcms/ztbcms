<?php
/**
 * User: jayinton
 * Date: 2020/9/19
 */

namespace app\admin\controller;

use app\admin\service\AdminMessageService;
use app\admin\service\AdminUserService;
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
     * 渲染个人消息列表页面（只读 GET；列表查询与已读变更分别复用独立接口）
     *
     * @param string $title 页面标题
     * @param array $filters 列表筛选条件
     * @param string $description 页面说明
     * @return mixed
     */
    private function handleMessagePage(string $title, array $filters = [], string $description = '')
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        return View::fetch('index', [
            'messageTitle' => $title,
            'messageDescription' => $description,
            'messageListUrl' => api_url('/admin/AdminMessage/getAdminMsgList'),
            'readMsgUrl' => api_url('/admin/AdminMessage/readMsg'),
            'readMsgAllUrl' => api_url('/admin/AdminMessage/readMsgAll'),
            'messageQuery' => array_merge(['page' => 1, 'limit' => 20], $filters),
        ]);
    }

    /**
     * 所有通知
     */
    public function index()
    {
        return $this->handleMessagePage('所有通知');
    }

    /**
     * 未读通知
     */
    public function noRead()
    {
        return $this->handleMessagePage('未读通知', ['read_status' => 0]);
    }

    /**
     * 系统通知
     */
    public function system()
    {
        return $this->handleMessagePage('系统通知', ['type' => 'system'], "* 系统通知类型 type 为 'system'");
    }


    /**
     * 获取消息列表
     */
    public function getAdminMsgList()
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        $page = Request::get('page', 1);
        $limit = Request::get('limit', 15);
        // 默认接收者（仅限当前登录用户）
        $userInfo = AdminUserService::getInstance()->getInfo();
        if (empty($userInfo['id'])) {
            return json(self::createReturn(false, null, '当前登录用户无权限操作'));
        }
        $where[] = ['receiver', '=', $userInfo['id']];

        // 阅读状态 0 未读 1 已读
        $read_status = Request::get('read_status', '');
        if ($read_status !== '' && is_scalar($read_status)) {
            $where[] = ['read_status', '=', $read_status];
        }

        // 消息类型
        $type = Request::get('type', '');
        if ($type !== '' && is_scalar($type)) {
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
        if (!self::isStrictHttpMethod('POST')) {
            return self::returnMethodNotAllowedJson('POST');
        }
        // 更新状态为 已读
        $ids = Request::post('ids', []);
        if (!is_array($ids)) {
            $ids = [$ids];
        }
        $ids = array_values(array_filter($ids, static function ($id) {
            return is_scalar($id) && trim((string) $id) !== '';
        }));
        if (empty($ids)) {
            return self::makeJsonReturn(true, null, '操作完成');
        }
        $userInfo = AdminUserService::getInstance()->getInfo();
        if (empty($userInfo['id'])) {
            return json(self::createReturn(false, null, '当前登录用户无权限操作'));
        }
        $res = AdminMessageService::readAdminMessage($ids, $userInfo['id']);
        return json($res);
    }

    /**
     * 阅读所有消息
     */
    public function readMsgAll()
    {
        if (!self::isStrictHttpMethod('POST')) {
            return self::returnMethodNotAllowedJson('POST');
        }
        // 消息类型（仅接受未传或字符串，防止显式 null/数组等非法参数静默回退为空串扩大已读范围）
        $post = Request::post();
        $type = '';
        if (is_array($post) && array_key_exists('type', $post)) {
            if (!is_string($post['type'])) {
                return self::returnErrorJson('消息类型参数格式错误');
            }
            $type = trim($post['type']);
        }
        $userInfo = AdminUserService::getInstance()->getInfo();
        if (empty($userInfo['id'])) {
            return json(self::createReturn(false, null, '当前登录用户无权限操作'));
        }
        $res = AdminMessageService::readAllAdminMessage($userInfo['id'], $type);
        return json($res);
    }

    /**
     * 发送后台消息页面
     */
    public function sendMessage()
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        return View::fetch('sendMessage');
    }

    /**
     * 提交创建后台消息
     *
     * @return \think\response\Json
     */
    public function createMessage()
    {
        if (!self::isStrictHttpMethod('POST')) {
            return self::returnMethodNotAllowedJson('POST');
        }
        $title = $this->readPostString('title');
        $content = $this->readPostString('content');
        $receiver = $this->readPostString('receiver');
        $sender = $this->readPostString('sender', 'system');
        $senderType = $this->readPostString('sender_type', 'system');
        $target = $this->readPostString('target', '');
        $targetType = $this->readPostString('target_type', 'system');
        $receiverType = $this->readPostString('receiver_type', 'admin_user_id');
        $type = $this->readPostString('type', '');

        if ($title === '' || $content === '' || $receiver === '') {
            return json(self::createReturn(false, null, '消息标题、内容和接收者不能为空'));
        }

        $res = AdminMessageService::createMessage(
            $title,
            $content,
            $receiver,
            $sender,
            $senderType,
            $target,
            $targetType,
            $receiverType,
            $type
        );
        if (!$res) {
            return json(self::createReturn(false, '', '发送失败'));
        }
        return json(self::createReturn(true, '', '发送成功'));
    }

    /**
     * 安全读取 POST 字符串字段
     *
     * @param string $key 字段名
     * @param string $default 默认值
     * @return string
     */
    private function readPostString(string $key, string $default = ''): string
    {
        $value = Request::post($key, $default);
        if (!is_scalar($value)) {
            return $default;
        }
        return trim((string) $value);
    }
}
