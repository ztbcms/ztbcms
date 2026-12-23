<?php

declare(strict_types=1);

use app\common\model\cron\CronModel;
use app\common\model\kv\KvModel;
use app\common\model\upload\AttachmentGroupModel;
use think\App;
use think\facade\Config;
use think\facade\Db;

require dirname(__DIR__) . '/vendor/autoload.php';

error_reporting(E_ALL);

set_error_handler(
    function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

function assertPk(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

function assertPkSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            sprintf(
                '断言失败: %s | 预期: %s | 实际: %s',
                $message,
                var_export($expected, true),
                var_export($actual, true)
            )
        );
    }
}

$exitCode = 0;

try {
    $app = new App(dirname(__DIR__));
    $app->initialize();

    Config::set([
        'default'         => 'model_pk_test',
        'auto_timestamp'  => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections'     => [
            'model_pk_test' => [
                'type'          => 'sqlite',
                'database'      => ':memory:',
                'prefix'        => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Db::execute('CREATE TABLE cron (
        cron_id INTEGER PRIMARY KEY AUTOINCREMENT,
        type INTEGER NOT NULL DEFAULT 0,
        subject VARCHAR(50) NOT NULL DEFAULT "",
        loop_type VARCHAR(10) NOT NULL DEFAULT "",
        loop_daytime VARCHAR(50) NOT NULL DEFAULT "",
        cron_file VARCHAR(512) NOT NULL DEFAULT "",
        isopen INTEGER NOT NULL DEFAULT 1,
        created_time INTEGER NOT NULL DEFAULT 0,
        modified_time INTEGER NOT NULL DEFAULT 0,
        next_time INTEGER NOT NULL DEFAULT 0,
        data TEXT
    )');

    Db::execute('CREATE TABLE attachment_group (
        group_id INTEGER PRIMARY KEY AUTOINCREMENT,
        pid INTEGER NOT NULL DEFAULT 0,
        group_type VARCHAR(255) NOT NULL DEFAULT "",
        group_name VARCHAR(255) NOT NULL DEFAULT "",
        sort INTEGER NOT NULL DEFAULT 0,
        delete_time INTEGER NOT NULL DEFAULT 0,
        create_time INTEGER NOT NULL DEFAULT 0,
        update_time INTEGER NOT NULL DEFAULT 0
    )');

    Db::execute('CREATE TABLE kv (
        `key` VARCHAR(255) PRIMARY KEY,
        value TEXT NOT NULL,
        create_time INTEGER NOT NULL DEFAULT 0,
        update_time INTEGER NOT NULL DEFAULT 0
    )');

    // 1. CronModel 主键 cron_id 语义验证
    $cronProto = new CronModel();
    assertPkSame('cron_id', $cronProto->getPk(), 'CronModel::$pk 必须为 cron_id');

    $cron1 = new CronModel();
    assertPkSame(true, $cron1->save(['subject' => 'task-1', 'cron_file' => 'JobA', 'isopen' => 1]), 'CronModel 新增 task-1 应成功');
    $cron1Id = (int) $cron1->cron_id;
    assertPk($cron1Id > 0, 'CronModel 新增保存后应回填自增 cron_id');

    $cron2 = new CronModel();
    assertPkSame(true, $cron2->save(['subject' => 'task-2', 'cron_file' => 'JobB', 'isopen' => 1]), 'CronModel 新增 task-2 应成功');
    $cron2Id = (int) $cron2->cron_id;
    assertPk($cron2Id > $cron1Id, 'CronModel 第二条自增主键应递增');

    $foundCron = CronModel::find($cron1Id);
    assertPk($foundCron instanceof CronModel && $foundCron->subject === 'task-1', 'CronModel::find(cron_id) 应查到对应记录');

    $cronList = CronModel::whereIn('cron_id', [$cron1Id, $cron2Id])->order('cron_id', 'asc')->select();
    assertPkSame(2, count($cronList), '应查出 2 条 CronModel 记录');
    $cronList[0]->subject = 'task-1-updated';
    assertPkSame(true, $cronList[0]->save(), '批量查询后单行 save() 应成功');
    assertPkSame('task-1-updated', CronModel::find($cron1Id)->subject, '目标行应被更新');
    assertPkSame('task-2', CronModel::find($cron2Id)->subject, '同批其他 CronModel 行绝不可被误改');

    assertPkSame(true, $cronList[0]->delete(), '批量查询后单行 delete() 应成功');
    assertPkSame(null, CronModel::find($cron1Id), '目标 CronModel 行应被删除');
    assertPk(CronModel::find($cron2Id) instanceof CronModel, '同批其他 CronModel 行绝不可被误删');

    assertPkSame(true, CronModel::destroy($cron2Id), 'CronModel::destroy(cron_id) 应成功');
    assertPkSame(0, (int) CronModel::count(), 'destroy 后 cron 表应为空');

    // 2. AttachmentGroupModel 主键 group_id 语义验证
    $groupProto = new AttachmentGroupModel();
    assertPkSame('group_id', $groupProto->getPk(), 'AttachmentGroupModel::$pk 必须为 group_id');

    $g1 = new AttachmentGroupModel();
    assertPkSame(true, $g1->save(['group_type' => 'image', 'group_name' => 'grp-1']), 'AttachmentGroupModel 新增 grp-1 应成功');
    $g1Id = (int) $g1->group_id;
    assertPk($g1Id > 0, 'AttachmentGroupModel 新增保存后应回填 group_id');

    $g2 = new AttachmentGroupModel();
    assertPkSame(true, $g2->save(['group_type' => 'image', 'group_name' => 'grp-2']), 'AttachmentGroupModel 新增 grp-2 应成功');
    $g2Id = (int) $g2->group_id;
    assertPk($g2Id > $g1Id, 'AttachmentGroupModel 第二条自增主键应递增');

    $foundGroup = AttachmentGroupModel::find($g1Id);
    assertPk($foundGroup instanceof AttachmentGroupModel && $foundGroup->group_name === 'grp-1', 'AttachmentGroupModel::find(group_id) 应成功');

    $gList = AttachmentGroupModel::whereIn('group_id', [$g1Id, $g2Id])->order('group_id', 'asc')->select();
    $gList[0]->group_name = 'grp-1-updated';
    assertPkSame(true, $gList[0]->save(), '批量查询后单行更新分组应成功');
    assertPkSame('grp-1-updated', AttachmentGroupModel::find($g1Id)->group_name, '目标分组应更新');
    assertPkSame('grp-2', AttachmentGroupModel::find($g2Id)->group_name, '同批其他分组绝不可被误改');

    assertPkSame(true, $gList[0]->delete(), '批量查询后软删除单行分组应成功');
    assertPkSame(null, AttachmentGroupModel::find($g1Id), '软删除后 find 不应返回目标分组');
    assertPk(AttachmentGroupModel::find($g2Id) instanceof AttachmentGroupModel, '同批其他分组绝不可被误删');

    assertPkSame(true, AttachmentGroupModel::destroy($g2Id), 'AttachmentGroupModel::destroy(group_id) 应成功');
    assertPkSame(0, (int) AttachmentGroupModel::count(), 'destroy 后未软删分组应为 0');

    // 3. KvModel 主键 key 语义验证
    $kvProto = new KvModel();
    assertPkSame('key', $kvProto->getPk(), 'KvModel::$pk 必须为 key');

    $kv1 = new KvModel();
    assertPkSame(true, $kv1->save(['key' => 'alpha', 'value' => 'v1']), 'KvModel 新增 alpha 应成功');
    assertPkSame('alpha', $kv1->key, 'KvModel 保存后字符串主键 key 不得被覆盖');

    $kv2 = new KvModel();
    assertPkSame(true, $kv2->save(['key' => 'beta', 'value' => 'v2']), 'KvModel 新增 beta 应成功');

    $foundKv = KvModel::find('alpha');
    assertPk($foundKv instanceof KvModel && $foundKv->value === 'v1', 'KvModel::find(key) 应查到对应记录');

    $kvList = KvModel::whereIn('key', ['alpha', 'beta'])->order('key', 'asc')->select();
    $kvList[0]->value = 'v1-updated';
    assertPkSame(true, $kvList[0]->save(), '批量查询后单行 KvModel save() 应成功');
    assertPkSame('v1-updated', KvModel::find('alpha')->value, '目标 KvModel 行应被更新');
    assertPkSame('v2', KvModel::find('beta')->value, '同批其他 KvModel 行绝不可被误改');

    assertPkSame(true, $kvList[0]->delete(), '批量查询后单行 KvModel delete() 应成功');
    assertPkSame(null, KvModel::find('alpha'), '目标 KvModel 行应被删除');
    assertPk(KvModel::find('beta') instanceof KvModel, '同批其他 KvModel 行绝不可被误删');

    assertPkSame(true, KvModel::destroy('beta'), 'KvModel::destroy(key) 应成功');
    assertPkSame(0, (int) KvModel::count(), 'destroy 后 kv 表应为空');

    echo "ALL TESTS PASSED: model_primary_key_semantics_test\n";
} catch (\Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    restore_error_handler();
}

exit($exitCode);
