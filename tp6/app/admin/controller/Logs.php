<?php

namespace app\admin\controller;

use think\Request;

use app\admin\model\LoginlogModel;
use app\admin\model\OperationlogModel;
use app\admin\service\AdminConfigService;
use app\admin\service\AdminLogService;
use app\admin\service\UserOperateLogService;
use app\common\libs\helper\PaginationHelper;
use app\common\libs\helper\SqlHelper;
use app\common\service\BaseService;

/**
 * 日志管理
 * Class Logs
 *
 * @package app\admin\controller
 */
class Logs extends AdminController
{
    /**
     * 登录日志
     *
     * @param  Request  $request
     *
     * @return \think\response\Json|\think\response\View
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    public function loginLogList(Request $request)
    {
        $action = input('_action', '', 'trim');
        if ($action == 'getList') {
            $where = [];
            $username = input('username', '', 'trim');
            if (!empty($username)) {
                $where[] = ['username', 'like', '%' . SqlHelper::escapeLike($username) . '%'];
            }
            $start_time = input('start_time', '', 'trim');
            $end_time = input('end_time', '', 'trim');
            if (!empty($start_time) && !empty($end_time)) {
                $logintime = [strtotime($start_time), strtotime($end_time . ' 23:59:59')];
                $where[] = ['logintime', 'between', $logintime];
            }
            $loginip = input('loginip', '', 'trim');
            if (!empty($loginip)) {
                $where[] = ['loginip', 'like', '%' . SqlHelper::escapeLike($loginip) . '%'];
            }
            $status = input('status', '', 'trim');
            if ($status != '') {
                $where[] = ['status', '=', $status];
            }
            $sort_time = input('sort_time', '', 'trim');
            $order = ['id' => 'desc'];
            if (!empty($sort_time)) {
                $order = ['logintime' => $sort_time == 'desc' ? 'desc' : 'asc'];
            }
            $page = PaginationHelper::normalizePage(input('page', 1));
            $limit = PaginationHelper::normalizeLimit(input('limit', 20));
            $LoginlogModel = new LoginlogModel();
            $items = $LoginlogModel->where($where)->withoutField('password')->order($order)->page($page)->limit($limit)->select();
            $total_items = $LoginlogModel->where($where)->count();
            $total_page = ceil($total_items / $limit);
            return json(BaseService::createReturnList(true, $items, $page, $limit, $total_items, $total_page));
        }
        return view('loginLogList');
    }

    /**
     * 删除登录日志
     *
     * @return \think\response\Json
     */
    public function deleteLoginLog()
    {
        if (!self::isStrictHttpMethod('POST')) {
            return self::returnMethodNotAllowedJson('POST');
        }
        $day = AdminLogService::resolveRetentionDaysFromParams(request()->param(false));
        if ($day === null) {
            return self::returnErrorJson(AdminLogService::getRetentionDaysErrorMessage());
        }

        $LoginlogModel = new LoginlogModel();
        if (!$LoginlogModel->deleteLoginLog($day)) {
            return self::returnErrorJson(AdminLogService::getRetentionDaysErrorMessage());
        }

        return json(self::createReturn(true, '', '删除成功'));
    }

    /**
     * 获取后台操作日志页面与列表（仅限只读 GET）
     *
     * @param  Request  $request
     *
     * @return \think\response\Json|\think\response\View
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    public function adminOperationLogList(Request $request)
    {
        if (!self::isStrictHttpMethod('GET', $request)) {
            return self::returnMethodNotAllowedJson('GET');
        }

        $action = trim((string) $request->get('_action', ''));
        if ($action === 'getList') {
            $where = [];
            $uid = trim((string) $request->get('uid', ''));
            if ($uid !== '') {
                $where[] = ['uid', '=', $uid];
            }
            $start_time = trim((string) $request->get('start_time', ''));
            $end_time = trim((string) $request->get('end_time', ''));
            if ($start_time !== '' && $end_time !== '') {
                $where[] = ['time', 'between', [strtotime($start_time), strtotime($end_time . ' 23:59:59')]];
            }
            $ip = trim((string) $request->get('ip', ''));
            if ($ip !== '') {
                $where[] = ['ip', 'like', '%' . SqlHelper::escapeLike($ip) . '%'];
            }
            $status = trim((string) $request->get('status', ''));
            if ($status !== '') {
                $where[] = ['status', '=', (int) $status];
            }
            $page = PaginationHelper::normalizePage($request->get('page', 1));
            $limit = PaginationHelper::normalizeLimit($request->get('limit', 20));
            $sort_time = trim((string) $request->get('sort_time', ''));
            $order = ['id' => 'desc'];
            if ($sort_time !== '') {
                $order = ['time' => $sort_time === 'desc' ? 'desc' : 'asc'];
            }
            $OperationlogModel = new OperationlogModel();
            $items = $OperationlogModel->where($where)->order($order)->page($page)->limit($limit)->select();
            foreach ($items as $key => $item) {
                $items[$key]['url'] = OperationlogModel::sanitizeUrl((string) ($item['url'] ?? ''));
                $items[$key]['params'] = OperationlogModel::sanitizeParamsString((string) ($item['params'] ?? ''));
                $items[$key]['response'] = OperationlogModel::sanitizeResponseContent((string) ($item['response'] ?? ''));
            }
            $total_items = $OperationlogModel->where($where)->count();
            $total_page = ceil($total_items / $limit);
            return json(BaseService::createReturnList(true, $items, $page, $limit, $total_items, $total_page));
        }

        return view('adminOperationLogList');
    }

    /**
     * 更新后台操作日志开关配置（独立写操作 POST 接口）
     *
     * @param  Request  $request
     *
     * @return \think\response\Json
     */
    public function updateOperationConfig(Request $request)
    {
        if (!self::isStrictHttpMethod('POST', $request)) {
            return self::returnMethodNotAllowedJson('POST');
        }

        $rawSwitch = $request->post('admin_operation_switch', '');
        if (!is_string($rawSwitch) && !is_int($rawSwitch)) {
            return self::returnErrorJson('参数异常');
        }
        $switch = trim((string) $rawSwitch);
        if ($switch !== '0' && $switch !== '1') {
            return self::returnErrorJson('参数异常');
        }

        $res = AdminConfigService::getInstance()->updateConfig(['admin_operation_switch' => $switch]);
        return json($res);
    }

    /**
     * 删除后台操作日志
     *
     * @return \think\response\Json
     */
    public function deleteAdminOperationLog()
    {
        if (!self::isStrictHttpMethod('POST')) {
            return self::returnMethodNotAllowedJson('POST');
        }
        $day = AdminLogService::resolveRetentionDaysFromParams(request()->param(false));
        if ($day === null) {
            return self::returnErrorJson(AdminLogService::getRetentionDaysErrorMessage());
        }

        $OperationlogModel = new OperationlogModel();
        if (!$OperationlogModel->deleteOperationLog($day)) {
            return self::returnErrorJson(AdminLogService::getRetentionDaysErrorMessage());
        }

        return json(self::createReturn(true, '', '删除成功'));
    }

    /**
     * 用户操作日志列表（仅限只读 GET）
     *
     * @return \think\response\Json|\think\response\View
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    public function userOperateLog()
    {
        if (!self::isStrictHttpMethod('GET')) {
            return self::returnMethodNotAllowedJson('GET');
        }
        $request = request();
        $actionRaw = $request->get('_action', '');
        $_action = is_scalar($actionRaw) ? trim((string) $actionRaw) : '';
        if ($_action === 'getList') {
            $where = [];
            $userIdRaw = $request->get('user_id', '');
            $user_id = is_scalar($userIdRaw) ? trim((string) $userIdRaw) : '';
            if ($user_id !== '') {
                $where[] = ['user_id', '=', $user_id];
            }
            $userNameRaw = $request->get('user_name', '');
            $user_name = is_scalar($userNameRaw) ? trim((string) $userNameRaw) : '';
            if ($user_name !== '') {
                $where[] = ['user_name', 'like', '%' . SqlHelper::escapeLike($user_name) . '%'];
            }
            $startTimeRaw = $request->get('start_time', '');
            $endTimeRaw = $request->get('end_time', '');
            $start_time = is_scalar($startTimeRaw) ? trim((string) $startTimeRaw) : '';
            $end_time = is_scalar($endTimeRaw) ? trim((string) $endTimeRaw) : '';
            $time = [];
            if ($start_time !== '' && $end_time !== '') {
                $startTs = strtotime($start_time);
                $endTs = strtotime($end_time);
                if ($startTs !== false && $endTs !== false) {
                    $time = [$startTs, $endTs + 24 * 60 * 60 - 1];
                }
            }
            $ipRaw = $request->get('ip', '');
            $ip = is_scalar($ipRaw) ? trim((string) $ipRaw) : '';
            if ($ip !== '') {
                $where[] = ['ip', 'like', '%' . SqlHelper::escapeLike($ip) . '%'];
            }
            $sourceTypeRaw = $request->get('source_type', '');
            $source_type = is_scalar($sourceTypeRaw) ? trim((string) $sourceTypeRaw) : '';
            if ($source_type !== '') {
                $where[] = ['source_type', 'like', '%' . SqlHelper::escapeLike($source_type) . '%'];
            }
            $sourceRaw = $request->get('source', '');
            $source = is_scalar($sourceRaw) ? trim((string) $sourceRaw) : '';
            if ($source !== '') {
                $where[] = ['source', '=', $source];
            }
            $page = PaginationHelper::normalizePage($request->get('page', 1));
            $limit = PaginationHelper::normalizeLimit($request->get('limit', 20));
            $sortTimeRaw = $request->get('sort_time', '');
            $sort_time = is_scalar($sortTimeRaw) ? trim((string) $sortTimeRaw) : '';
            $order = ['id' => 'desc'];
            if ($sort_time !== '') {
                $order = ['create_time' => $sort_time === 'desc' ? 'desc' : 'asc'];
            }
            $res = UserOperateLogService::getUserOperateLogList($where, $order, $page, $limit, $time);
            return json($res);
        }
        return view('userOperateLog');
    }

    /**
     * 后台操作日志开关设置页面（仅限 GET）
     *
     * @param  Request  $request
     *
     * @return \think\response\Json|\think\response\View
     */
    public function setOperationLog(Request $request)
    {
        if (!self::isStrictHttpMethod('GET', $request)) {
            return self::returnMethodNotAllowedJson('GET');
        }
        $switch = (int) AdminConfigService::getInstance()->getConfig('admin_operation_switch', false)['data'];
        return view('setOperationRecord')->assign('switch', $switch);
    }
}
