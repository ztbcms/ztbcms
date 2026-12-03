<?php

use think\migration\Migrator;

/**
 * 将计划任务执行日志表的 cron_id 字段调整为无符号整型，以与计划任务主表保持一致
 */
class WidenCronLogCronIdUnsigned extends Migrator
{
    /**
     * 将 cron_log.cron_id 升级为 INT(10) UNSIGNED NOT NULL
     *
     * @return void
     */
    public function up()
    {
        if (!$this->hasTable('cron_log')) {
            return;
        }
        $table = $this->table('cron_log');
        if (!$table->hasColumn('cron_id')) {
            return;
        }
        $table->changeColumn('cron_id', 'integer', [
            'limit' => 10,
            'signed' => false,
            'null' => false,
            'comment' => '计划任务ID',
        ])->update();
    }

    /**
     * 回滚 cron_log.cron_id 为有符号 INT(11) NOT NULL
     *
     * @return void
     */
    public function down()
    {
        if (!$this->hasTable('cron_log')) {
            return;
        }
        $table = $this->table('cron_log');
        if (!$table->hasColumn('cron_id')) {
            return;
        }
        $table->changeColumn('cron_id', 'integer', [
            'limit' => 11,
            'signed' => true,
            'null' => false,
            'comment' => '计划任务ID',
        ])->update();
    }
}
