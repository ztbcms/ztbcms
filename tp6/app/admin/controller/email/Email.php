<?php
/**
 * Author: jayinton
 */

namespace app\admin\controller\email;


use app\admin\service\AdminConfigService;
use app\admin\controller\AdminController;
use app\common\libs\helper\PaginationHelper;
use app\common\libs\helper\SqlHelper;
use app\common\model\email\EmailSendLogModel;
use app\common\service\email\EmailService;
use think\Request;

class Email extends AdminController
{
    /**
     * 邮件配置白名单字段
     */
    private const MAIL_CONFIG_FIELDS = [
        'mail_server',
        'mail_port',
        'mail_from',
        'mail_fname',
        'mail_auth',
        'mail_user',
        'mail_password',
    ];

    /**
     * 邮件配置页面与只读详情查询（仅限 GET；保存走独立 POST 接口 saveConfig）
     *
     * @param  Request  $request
     *
     * @return \think\response\Json|\think\response\View
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    function config(Request $request)
    {
        if (!self::isStrictHttpMethod('GET', $request)) {
            return self::returnMethodNotAllowedJson('GET');
        }

        if ($request->get('_action') === 'getDetail') {
            $adminConfigService = new AdminConfigService();
            $_config = $adminConfigService->getConfig(null, false)['data'];
            $config = [];
            foreach (self::MAIL_CONFIG_FIELDS as $key) {
                $config[$key] = $_config[$key] ?? '';
            }
            return self::makeJsonReturn(true, $config);
        }

        return view('config');
    }

    /**
     * 保存邮件配置（独立写操作 POST 接口）
     *
     * @param  Request  $request
     *
     * @return \think\response\Json
     * @throws \Throwable
     */
    public function saveConfig(Request $request)
    {
        if (!self::isStrictHttpMethod('POST', $request)) {
            return self::returnMethodNotAllowedJson('POST');
        }

        $rawPost = $request->post();
        if (!is_array($rawPost)) {
            return self::returnErrorJson('参数异常');
        }

        $data = [];
        foreach (self::MAIL_CONFIG_FIELDS as $field) {
            if (!array_key_exists($field, $rawPost)) {
                continue;
            }
            $value = $rawPost[$field];
            if ($field === 'mail_password') {
                if (!is_string($value)) {
                    return self::returnErrorJson('参数格式非法');
                }
                // 密码原样保留（允许合法首尾空格），不执行 trim
                $data[$field] = $value;
                continue;
            }
            if ($value === null || !is_scalar($value)) {
                return self::returnErrorJson('参数格式非法');
            }
            $data[$field] = is_string($value) ? trim($value) : (string) $value;
        }
        if (empty($data)) {
            return self::returnErrorJson('请提供有效的邮件配置参数');
        }

        if (isset($data['mail_port']) && $data['mail_port'] !== '') {
            if (!ctype_digit($data['mail_port']) || (int) $data['mail_port'] < 1 || (int) $data['mail_port'] > 65535) {
                return self::returnErrorJson('邮件发送端口非法');
            }
        }
        if (isset($data['mail_auth']) && $data['mail_auth'] !== '' && !in_array($data['mail_auth'], ['0', '1'], true)) {
            return self::returnErrorJson('密码验证开关参数非法');
        }
        if (isset($data['mail_from']) && $data['mail_from'] !== '' && filter_var($data['mail_from'], FILTER_VALIDATE_EMAIL) === false) {
            return self::returnErrorJson('发件人地址格式非法');
        }

        $adminConfigService = new AdminConfigService();
        $res = $adminConfigService->updateConfig($data);
        return json($res);
    }

    /**
     * 发送日志
     *
     * @return \think\response\Json|\think\response\View
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    function sendLog()
    {
        $action = input('_action');
        if (\think\facade\Request::isGet() && $action == 'getList') {
            $where = [];
            $to_email = input('to_email', '', 'trim');
            if (!empty($to_email)) {
                $where[] = ['to_email', 'like', '%'.SqlHelper::escapeLike($to_email).'%'];
            }
            $from_email = input('from_email', '', 'trim');
            if (!empty($from_email)) {
                $where[] = ['from_email', 'like', '%'.SqlHelper::escapeLike($from_email).'%'];
            }
            $startTime = input('start_time/s', '', 'trim');
            $endTime = input('end_time/s', '', 'trim');
            if ($startTime !== '' && $endTime !== '') {
                $startTimestamp = $this->parseSendLogTime($startTime);
                $endTimestamp = $this->parseSendLogTime($endTime);
                if ($startTimestamp === null || $endTimestamp === null || $startTimestamp > $endTimestamp) {
                    return self::returnErrorJson('发送时间范围无效');
                }
                $where[] = ['send_time', 'between', [$startTimestamp, $endTimestamp]];
            }

            $status = input('status', '', 'trim');
            if ($status != '') {
                $where[] = ['status', '=', $status];
            }

            $page = PaginationHelper::normalizePage(input('page', 1));
            $limit = PaginationHelper::normalizeLimit(input('limit', 10), 10);

            $logModel = new EmailSendLogModel();
            $items = $logModel->where($where)->order(['id' => 'desc'])->page($page)->limit($limit)->select();

            $total_items = $logModel->where($where)->count();
            $total_pages = ceil($total_items / $limit);

            $data = [
                'items'       => $items,
                'page'        => intval($page),
                'limit'       => intval($limit),
                'total_items' => intval($total_items),
                'total_pages' => intval($total_pages),
            ];
            return self::makeJsonReturn(true, $data);
        }
        return view('sendLog');
    }

    /**
     * 解析日期选择器的本地时间或调用方传入的 Unix 秒。
     *
     * @param string $value
     * @return int|null
     */
    private function parseSendLogTime(string $value): ?int
    {
        if (ctype_digit($value)) {
            return (int) $value;
        }

        $timestamp = strtotime($value);
        if ($timestamp === false || date('Y-m-d H:i:s', $timestamp) !== $value) {
            return null;
        }

        return $timestamp;
    }

    /**
     * 发送邮件页面（仅限 GET；发送走独立 POST 接口 doSendEmail）
     *
     * @param  Request  $request
     *
     * @return \think\response\Json|\think\response\View
     */
    function sendEmail(Request $request)
    {
        if (!self::isStrictHttpMethod('GET', $request)) {
            return self::returnMethodNotAllowedJson('GET');
        }
        return view('sendEmail');
    }

    /**
     * 执行发送邮件（独立写操作 POST 接口）
     *
     * @param  Request  $request
     *
     * @return \think\response\Json
     */
    public function doSendEmail(Request $request)
    {
        if (!self::isStrictHttpMethod('POST', $request)) {
            return self::returnMethodNotAllowedJson('POST');
        }
        $rawPost = $request->post();
        if (!is_array($rawPost)) {
            return self::returnErrorJson('参数异常');
        }
        $rawTo = $rawPost['to_email'] ?? null;
        $rawSubject = $rawPost['subject'] ?? null;
        $rawContent = $rawPost['content'] ?? null;
        if (!is_string($rawTo) || !is_string($rawSubject) || !is_string($rawContent)) {
            return self::returnErrorJson('参数异常');
        }
        $to_email = trim($rawTo);
        $subject = trim($rawSubject);
        $content = trim($rawContent);
        if ($to_email === '' || mb_strlen($to_email, 'UTF-8') > 64 || filter_var($to_email, FILTER_VALIDATE_EMAIL) === false) {
            return self::returnErrorJson('接收邮箱格式非法或长度超限');
        }
        if ($subject === '' || mb_strlen($subject, 'UTF-8') > 256) {
            return self::returnErrorJson('邮件标题不能为空且长度不超过 256 字符');
        }
        if ($content === '' || strlen($content) > 65535) {
            return self::returnErrorJson('邮件内容不能为空且长度不超过 65535 字节');
        }
        return json(EmailService::send($to_email, $subject, $content));
    }

}
