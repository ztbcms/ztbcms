<?php

use think\migration\Migrator;

/**
 * 将计划任务执行日志表与调度日志表的时间戳字段调整为无符号整型以支持 2038 年后时间戳
 */
class WidenCronLogTimestampsUnsigned extends Migrator
{
    /**
     * 将 cron_log 与 cron_scheduling_log 的 start_time/end_time 升级为 INT(10) UNSIGNED NOT NULL
     *
     * @return void
     */
    public function up()
    {
        $targets = [
            'cron_log' => [
                'start_time' => '开始时间',
                'end_time' => '结束时间',
            ],
            'cron_scheduling_log' => [
                'start_time' => '开始时间',
                'end_time' => '结束时间',
            ],
        ];

        foreach ($targets as $tableName => $columns) {
            if (!$this->hasTable($tableName)) {
                continue;
            }
            $table = $this->table($tableName);
            foreach ($columns as $column => $comment) {
                if ($table->hasColumn($column)) {
                    $table->changeColumn($column, 'integer', [
                        'limit' => 10,
                        'signed' => false,
                        'null' => false,
                        'comment' => $comment,
                    ]);
                }
            }
            $table->update();
        }
    }

    /**
     * 回滚 cron_log 与 cron_scheduling_log 的 start_time/end_time 为有符号 INT(11) NOT NULL
     *
     * @return void
     */
    public function down()
    {
        $targets = [
            'cron_log' => [
                'start_time' => '开始时间',
                'end_time' => '结束时间',
            ],
            'cron_scheduling_log' => [
                'start_time' => '开始时间',
                'end_time' => '结束时间',
            ],
        ];

        foreach ($targets as $tableName => $columns) {
            if (!$this->hasTable($tableName)) {
                continue;
            }
            $table = $this->table($tableName);
            foreach ($columns as $column => $comment) {
                if ($table->hasColumn($column)) {
                    $table->changeColumn($column, 'integer', [
                        'limit' => 11,
                        'signed' => true,
                        'null' => false,
                        'comment' => $comment,
                    ]);
                }
            }
            $table->update();
        }
    }
}
