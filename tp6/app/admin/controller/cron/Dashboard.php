<?php

namespace app\admin\controller\cron;

use app\admin\controller\AdminController;
use app\common\model\cron\CronConfigModel;
use app\common\model\cron\CronLogModel;
use app\common\model\cron\CronModel;
use app\common\model\cron\CronSchedulingLogModel;
use app\common\libs\helper\PaginationHelper;
use app\common\service\cron\CronService;
use think\facade\View;
use think\Request;

class Dashboard extends AdminController
{

    function cronLog(Request $request)
    {
        if ($request->isGet() && $request->get('_action') == 'getList') {
            $page = PaginationHelper::normalizePage($request->get('page', 1));
            $limit = PaginationHelper::normalizeLimit($request->get('limit', 15), 15);
            $cronId = $request->get('cron_id', '');
            $datetime = $request->get('datetime', '');
            $userTime = $request->get('user_time', '');
            $where = [];
            if ($cronId) {
                $where[] = ['cron_id', '=', $cronId];
            }
            if (!empty($datetime)) {
                $_start_time = strtotime($datetime[0]);
                $_end_time = strtotime($datetime[1] . '23:59:59');
                $where[] = ['start_time', 'between', [$_start_time, $_end_time]];
            }
            if ($userTime) {
                $where[] = ['use_time', '>', $userTime];
            }
            $lists = CronLogModel::where($where)->order('id', 'DESC')->with('cronFile')->page($page)->limit($limit)->select()->toArray();
            $lists = array_map(function ($item) {
                $useTime = floatval($item['use_time'] ?? 0);
                $item['throughput'] = $useTime > 0 ? round(1000 / $useTime, 1) : 0.0;
                return $item;
            }, $lists);
            $total = CronLogModel::where($where)->count();
            $ret = [
                'items'       => $lists,
                'page'        => intval($page),
                'limit'       => intval($limit),
                'total_items' => intval($total),
                'total_pages' => intval(ceil($total / $limit)),
            ];
            return json(self::createReturn(true, $ret));
        }
        $corns = CronModel::column('cron_file', 'cron_id');
        return View::fetch('cronLog', ['corns' => $corns]);
    }

    // 调度日志
    function schedulingLog(Request $request)
    {
        if ($request->isGet() && $request->get('_action') == 'getList') {
            $page = PaginationHelper::normalizePage($request->get('page', 1));
            $limit = PaginationHelper::normalizeLimit($request->get('limit', 15), 15);
            $datetime = $request->get('datetime', '');
            $userTime = $request->get('user_time', '');
            $where = [];
            if ($datetime) {
                $_start_time = strtotime($datetime[0]);
                $_end_time = strtotime($datetime[1] . '23:59:59');
                $where[] = ['start_time', 'between', [$_start_time, $_end_time]];
            }
            if ($userTime) {
                $where[] = ['use_time', '>', $userTime];
            }
            $lists = CronSchedulingLogModel::where($where)->order('id', 'DESC')->page($page)->limit($limit)->select()->toArray();
            $total = CronSchedulingLogModel::where($where)->count();
            $ret = [
                'items'       => $lists,
                'page'        => intval($page),
                'limit'       => intval($limit),
                'total_items' => intval($total),
                'total_pages' => intval(ceil($total / $limit)),
            ];
            return json(self::createReturn(true, $ret));
        }
        return View::fetch('schedulingLog');
    }

    function runAction(Request $request)
    {
        if (!self::isStrictHttpMethod('POST', $request)) {
            return self::returnMethodNotAllowedJson('POST');
        }
        set_time_limit(0);
        ignore_user_abort(true);
        $cronId = $request->post('cron_id');
        $cron = CronModel::where('cron_id', $cronId)->findOrEmpty();
        if ($cron->isEmpty()) {
            return self::createReturn(false, [], '找不到计划任务ID：' . $cronId);
        }
        try {
            $res = $cron->runAction();
            if ($res['status']) {
                return self::createReturn(true, [], '执行成功');
            }
            return self::createReturn(false, null, '执行失败');
        } catch (\Throwable $e) {
            return self::createReturn(false, null, '执行异常：' . $e->getMessage());
        }
    }

    /**
     * 删除计划任务
     *
     * @param  Request  $request
     *
     * @return array
     */
    function deleteCron(Request $request)
    {
        if (!self::isStrictHttpMethod('POST', $request)) {
            return self::returnMethodNotAllowedJson('POST');
        }
        $cronId = $request->post('cron_id');
        $cron = CronModel::where('cron_id', $cronId)->findOrEmpty();
        if (!$cron->isEmpty() && $cron->delete()) {
            return self::createReturn(true, [''], '删除成功');
        } else {
            return self::createReturn(false, [], '删除失败');
        }
    }

    private function getCronDetail(Request $request)
    {
        $cronId = $request->get('cron_id');
        $cron = CronModel::where('cron_id', $cronId)->findOrEmpty();
        if (!$cron->isEmpty()) {
            //整理loopData
            $loopDaytime = $cron->loop_daytime;
            list($day, $hour, $minute) = explode('-', $loopDaytime);
            if ($cron->loop_type == 'now') {
                $loopData = [
                    'now_time' => (int) $day + (int) $hour + (int) $minute,
                    'now_type' => $day ? 'day' : ($hour ? 'hour' : 'minute'),
                ];
            } else {
                $loopData = [
                    $cron->loop_type.'_day'    => (int) $day,
                    $cron->loop_type.'_hour'   => (int) $hour,
                    $cron->loop_type.'_minute' => (int) $minute,
                ];
            }

            return self::createReturn(true, ['cron' => $cron, 'loop_data' => $loopData], 'ok');
        } else {
            return self::createReturn(false, [], '获取失败');
        }
    }

    /**
     * 新增、编辑计划任务页面与只读详情查询（仅限 GET；保存走独立 POST 接口 submitCron）
     *
     * @param  Request  $request
     *
     * @return array|string|\think\response\Json
     */
    function addOrEditCron(Request $request)
    {
        if (!self::isStrictHttpMethod('GET', $request)) {
            return self::returnMethodNotAllowedJson('GET');
        }
        $_action = trim((string) $request->get('_action', ''));
        if ($_action === 'getCronDetail') {
            return $this->getCronDetail($request);
        }

        return View::fetch('addOrEditCron', [
            'cronFileList' => CronService::getAllowedCronFiles()
        ]);
    }

    /**
     * 保存新增或编辑的计划任务（独立写操作 POST 接口）
     *
     * @param  Request  $request
     *
     * @return \think\response\Json
     */
    public function submitCron(Request $request)
    {
        if (!self::isStrictHttpMethod('POST', $request)) {
            return self::returnMethodNotAllowedJson('POST');
        }

        $rawPost = $request->post();
        if (!is_array($rawPost)) {
            return json(self::createReturn(false, [], '参数异常'));
        }

        $rawCronId = $rawPost['cron_id'] ?? '';
        $isNew = true;
        $cronId = 0;
        if ($rawCronId !== '' && $rawCronId !== null && $rawCronId !== 0 && $rawCronId !== '0') {
            if (is_int($rawCronId) && $rawCronId > 0) {
                $cronId = $rawCronId;
                $isNew = false;
            } elseif (is_string($rawCronId)) {
                $trimmedId = trim($rawCronId);
                if ($trimmedId !== '' && $trimmedId !== '0') {
                    if (!ctype_digit($trimmedId) || (int) $trimmedId <= 0) {
                        return json(self::createReturn(false, [], '计划任务 ID 非法'));
                    }
                    $cronId = (int) $trimmedId;
                    $isNew = false;
                }
            } else {
                return json(self::createReturn(false, [], '计划任务 ID 非法'));
            }
        }

        $form = $rawPost['form'] ?? null;
        if (!is_array($form)) {
            return json(self::createReturn(false, [], '任务表单参数缺失'));
        }

        $rawSubject = $form['subject'] ?? null;
        if (!is_string($rawSubject)) {
            return json(self::createReturn(false, [], '任务标题格式非法'));
        }
        $subject = trim($rawSubject);
        if ($subject === '' || mb_strlen($subject, 'UTF-8') > 50) {
            return json(self::createReturn(false, [], '任务标题不能为空且长度不超过 50 字符'));
        }

        $rawType = $form['type'] ?? 0;
        if (is_int($rawType) && $rawType >= 0 && $rawType <= 127) {
            $type = $rawType;
        } elseif (is_string($rawType) && ctype_digit(trim($rawType)) && (int) trim($rawType) <= 127) {
            $type = (int) trim($rawType);
        } else {
            return json(self::createReturn(false, [], '任务类型参数非法'));
        }

        $rawIsOpen = $form['isopen'] ?? null;
        if (is_int($rawIsOpen) && ($rawIsOpen === 0 || $rawIsOpen === 1)) {
            $isOpen = $rawIsOpen;
        } elseif (is_string($rawIsOpen) && in_array(trim($rawIsOpen), ['0', '1'], true)) {
            $isOpen = (int) trim($rawIsOpen);
        } else {
            return json(self::createReturn(false, [], '开启状态参数非法'));
        }

        $rawCronFile = $form['cron_file'] ?? null;
        if (!is_string($rawCronFile)) {
            return json(self::createReturn(false, [], '非法的计划任务脚本类'));
        }
        $cronFile = CronService::normalizeCronClass($rawCronFile);
        if (!CronService::isValidCronClass($cronFile, true)) {
            return json(self::createReturn(false, [], '非法的计划任务脚本类'));
        }

        $loopType = $form['loop_type'] ?? null;
        if (!is_string($loopType)) {
            return json(self::createReturn(false, [], '循环执行时间参数非法'));
        }
        $loopData = $rawPost['loop_data'] ?? null;
        //通过循环的类型和参数，获取下次执行时间和统一循环格式。
        $loopRes = CronModel::getLoopData($loopType, $loopData);
        if (!is_array($loopRes)) {
            return json(self::createReturn(false, [], '循环执行时间参数非法'));
        }
        list($nextTime, $loopDaytime) = $loopRes;

        if ($isNew) {
            $cronModel = new CronModel();
            $cronModel->created_time = time();
            $cronModel->modified_time = 0;
        } else {
            $cronModel = CronModel::where('cron_id', $cronId)->findOrEmpty();
            if ($cronModel->isEmpty()) {
                return json(self::createReturn(false, [], '计划任务不存在'));
            }
            $cronModel->modified_time = time();
        }
        $cronModel->type = $type;
        $cronModel->subject = $subject;
        $cronModel->loop_type = $loopType;
        $cronModel->cron_file = $cronFile;
        $cronModel->isopen = $isOpen;
        $cronModel->loop_daytime = $loopDaytime;
        $cronModel->next_time = $nextTime;

        if ($cronModel->save()) {
            return json(self::createReturn(true, [], '操作成功'));
        }
        return json(self::createReturn(false, [], '操作失败'));
    }

    private function getCronList()
    {
        $lists = CronModel::order('cron_id', 'DESC')->paginate(20);
        foreach ($lists as $key => $value) {
            $value->loop_time_text = CronModel::getLoopText($value->loop_type, $value->loop_daytime);
        }
        return self::createReturn(true, $lists, 'ok');
    }

    // 任务列表（仅限只读 GET；执行/删除分别走独立 POST 接口 runAction / deleteCron 并受对应 RBAC 节点约束）
    function cron(Request $request)
    {
        if (!self::isStrictHttpMethod('GET', $request)) {
            return self::returnMethodNotAllowedJson('GET');
        }
        $_action = $request->get('_action', '');
        if ($_action == 'getCronList') {
            //获取计划任务列表
            return $this->getCronList();
        }
        return View::fetch('cron');
    }

    /**
     * 计划任务概况页与状态查询（仅限只读 GET；启停与密钥更新分别走独立 POST 接口 setCronEnable / setCronSecretKey）
     *
     * @param  Request  $request
     *
     * @return array|string|\think\response\Json
     */
    function index(Request $request)
    {
        if (!self::isStrictHttpMethod('GET', $request)) {
            return self::returnMethodNotAllowedJson('GET');
        }
        $_action = trim((string) $request->get('_action', ''));
        if ($_action === 'getCronStatus') {
            //获取定时任务状态
            return $this->getCronStatus();
        }

        return View::fetch('index');
    }

    /**
     * 开启或关闭计划任务总开关（独立写操作 POST 接口）
     *
     * @param  Request  $request
     *
     * @return \think\response\Json
     */
    public function setCronEnable(Request $request)
    {
        if (!self::isStrictHttpMethod('POST', $request)) {
            return self::returnMethodNotAllowedJson('POST');
        }
        $rawEnable = $request->post('enable', null);
        if (!is_int($rawEnable) && !is_string($rawEnable)) {
            return json(self::createReturn(false, null, '参数异常'));
        }
        $enable = trim((string) $rawEnable);
        if ($enable !== '0' && $enable !== '1') {
            return json(self::createReturn(false, null, '参数异常'));
        }
        $res = CronConfigModel::where('key', CronConfigModel::KEY_ENABLE_CRON)->update([
            'value' => $enable
        ]);
        return json(self::createReturn(true, $res, '更新成功'));
    }

    /**
     * 设置计划任务 Web 调度密钥（独立写操作 POST 接口）
     *
     * @param  Request  $request
     *
     * @return \think\response\Json
     */
    public function setCronSecretKey(Request $request)
    {
        if (!self::isStrictHttpMethod('POST', $request)) {
            return self::returnMethodNotAllowedJson('POST');
        }
        $rawPost = $request->post();
        if (!is_array($rawPost) || !array_key_exists('secret_key', $rawPost)) {
            return json(self::createReturn(false, null, '缺少密钥参数'));
        }
        $rawSecretKey = $rawPost['secret_key'];
        if (!is_string($rawSecretKey)) {
            return json(self::createReturn(false, null, '密钥格式非法'));
        }
        $secretKey = CronService::trimSecretKey($rawSecretKey);
        $exists = CronConfigModel::where('key', CronConfigModel::KEY_ENABLE_SECRET_KEY)->findOrEmpty();
        if ($exists->isEmpty()) {
            try {
                $res = CronConfigModel::create([
                    'key' => CronConfigModel::KEY_ENABLE_SECRET_KEY,
                    'value' => $secretKey,
                    'title' => '私钥',
                    'descrption' => 'Web调度密钥，留空则禁用Web调度',
                ]);
            } catch (\Throwable $e) {
                $existing = CronConfigModel::where('key', CronConfigModel::KEY_ENABLE_SECRET_KEY)->findOrEmpty();
                if ($existing->isEmpty()) {
                    throw $e;
                }
                $res = CronConfigModel::where('key', CronConfigModel::KEY_ENABLE_SECRET_KEY)->update([
                    'value' => $secretKey,
                ]);
            }
        } else {
            $res = CronConfigModel::where('key', CronConfigModel::KEY_ENABLE_SECRET_KEY)->update([
                'value' => $secretKey,
            ]);
        }
        return json(self::createReturn(true, $res, '更新成功'));
    }

    private function getCronStatus()
    {
        $CronConfigModel = new CronConfigModel();
        return self::createReturn(true, $CronConfigModel->getCronStatus());
    }
}
