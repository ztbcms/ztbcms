<?php

namespace app\common\model\cron;


use think\Model;
use app\common\service\cron\CronService;

class CronConfigModel extends Model
{
    protected $name = 'cron_config';

    protected $pk = 'key';

    //是否启用计划任务
    const KEY_ENABLE_CRON = 'enable_cron';
    //密钥
    const KEY_ENABLE_SECRET_KEY = 'secret_key';
    //是否启用
    const ENABLE_YES = 1;
    const ENABLE_NO = 0;

    /**
     * 获取定时任务的状态
     * @return array
     */
    public function getCronStatus()
    {
        $cronConfig = $this->column('value', 'key');
        $cronStatus = $this->_getCronExecuteStatus();
        $secretKey = (string) ($cronConfig[CronConfigModel::KEY_ENABLE_SECRET_KEY] ?? '');
        $cronEntryUrl = CronService::isBlankSecretKey($secretKey)
            ? ''
            : api_url('/api/cron/run', ['cron_secret_key' => $secretKey]);
        return [
            'cron_config' => $cronConfig,
            'cron_status' => $cronStatus,
            'cron_entry_url' => $cronEntryUrl,
        ];
    }

    /**
     * 获取任务进行的状态
     * @return array
     */
    public function _getCronExecuteStatus()
    {
        $cron_execute_status = [
            'current_exec_amount' => 0, //正在执行任务数量
            'current_exec_cron' => [],//正在执行任务列表
        ];

        $CronLogModel = new CronLogModel();
        $CronModel = new CronModel();

        $cronIds = $CronLogModel
            ->where('result', CronLogModel::RESULT_PROCESSING)
            ->order('id', 'ASC')
            ->column('cron_id');

        // 正在执行任务列表（按 cron_id 去重并过滤已删除的孤儿任务日志）
        $exec_cron_list = [];
        $exec_cron_map = [];
        if (!empty($cronIds)) {
            $uniqueIds = array_values(array_unique(array_map('intval', $cronIds)));
            $crons = $CronModel->whereIn('cron_id', $uniqueIds)->select();
            $cronById = [];
            foreach ($crons as $cron) {
                $cronById[(int) $cron->cron_id] = $cron;
            }
            foreach ($uniqueIds as $cronId) {
                if (isset($cronById[$cronId]) && empty($exec_cron_map[$cronId])) {
                    $cron = $cronById[$cronId];
                    $exec_cron_map[$cronId] = true;
                    $exec_cron_list[] = [
                        'cron_id' => $cron->cron_id,
                        'subject' => $cron->subject,
                        'cron_file' => $cron->cron_file,
                    ];
                }
            }
        }
        $cron_execute_status['current_exec_amount'] = count($exec_cron_list);
        $cron_execute_status['current_exec_cron'] = $exec_cron_list;
        return $cron_execute_status;
    }
}
