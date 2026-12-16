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

        $cronId = $request->post('cron_id', '');
        $loopType = $request->post('form.loop_type');
        $loopData = $request->post('loop_data');
        $cronFile = CronService::normalizeCronClass((string) $request->post('form.cron_file', ''));
        if (!CronService::isValidCronClass($cronFile, true)) {
            return json(self::createReturn(false, [], '非法的计划任务脚本类'));
        }
        //通过循环的类型和参数，获取下次执行时间和统一循环格式。
        $loopRes = CronModel::getLoopData($loopType, $loopData);
        if (!is_array($loopRes)) {
            return json(self::createReturn(false, [], '循环执行时间参数非法'));
        }
        list($nextTime, $loopDaytime) = $loopRes;
        $cronModel = CronModel::where('cron_id', $cronId)->findOrEmpty();
        $isNew = $cronModel->isEmpty();
        $cronModel->type = $request->post('form.type');
        $cronModel->subject = $request->post('form.subject');
        $cronModel->loop_type = $request->post('form.loop_type');
        $cronModel->cron_file = $cronFile;
        $cronModel->isopen = $request->post('form.isopen');
        $cronModel->loop_daytime = $loopDaytime;
        $cronModel->next_time = $nextTime;
        if ($isNew) {
            // 新增：设置创建时间
            $cronModel->created_time = time();
            $cronModel->modified_time = 0;
        } else {
            // 编辑：保留原创建时间，更新修改时间
            $cronModel->modified_time = time();
        }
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
        $rawSecretKey = $request->post('secret_key', '');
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
