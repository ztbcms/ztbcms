<?php
/**
 * User: jayinton
 */

namespace app\admin\service;

use think\facade\Db;

use app\common\service\BaseService;

class ConfigFieldService extends BaseService
{
    /**
     * 安全反序列化扩展字段 setting 配置（禁止实例化任何类，损坏或非法数据降级为空数组）
     *
     * @param mixed $raw 数据库中存储的序列化字符串
     * @return array
     */
    public static function decodeSetting($raw): array
    {
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = @unserialize($raw, ['allowed_classes' => false]);
        if (!is_array($decoded)) {
            return [];
        }

        return self::sanitizeSettingArray($decoded);
    }

    /**
     * 清理反序列化后的 setting 结构，剔除任何 __PHP_Incomplete_Class 等非安全对象值
     *
     * @param array $data
     * @return array
     */
    private static function sanitizeSettingArray(array $data): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $clean[$key] = self::sanitizeSettingArray($value);
            } elseif (is_scalar($value) || $value === null) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    /**
     * 解析并归一化表单提交的 setting 字段（兼容缺失 option、\r\n 换行及非数组异常入参）
     *
     * @param mixed $rawSetting
     * @return array
     */
    private function normalizeInputSetting($rawSetting): array
    {
        $setting = is_array($rawSetting) ? $rawSetting : [];
        $title = isset($setting['title']) && is_scalar($setting['title']) && !is_bool($setting['title']) ? trim((string) $setting['title']) : '';
        $tips = isset($setting['tips']) && is_scalar($setting['tips']) && !is_bool($setting['tips']) ? (string) $setting['tips'] : '';

        $settingList = [];
        $rawOption = $setting['option'] ?? '';
        if (is_string($rawOption) && $rawOption !== '') {
            $normalizedOption = str_replace(["\r\n", "\r"], "\n", $rawOption);
            foreach (explode("\n", $normalizedOption) as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $split = explode('|', $line);
                if (count($split) === 2) {
                    $settingList[] = [
                        'title' => $split[0],
                        'value' => $split[1],
                    ];
                }
            }
        } elseif (is_array($rawOption)) {
            foreach ($rawOption as $item) {
                if (!is_array($item)) {
                    continue;
                }
                if (isset($item['title'], $item['value']) && is_scalar($item['title']) && is_scalar($item['value'])) {
                    $settingList[] = [
                        'title' => (string) $item['title'],
                        'value' => (string) $item['value'],
                    ];
                }
            }
        }

        return [
            'title'  => $title,
            'tips'   => $tips,
            'option' => $settingList,
        ];
    }

    /**
     * 严格解析正整数 fid（拒绝数组、布尔及非纯数字）
     *
     * @param mixed $fid
     * @return int
     */
    private function parsePositiveFid($fid): int
    {
        if (is_bool($fid) || !is_scalar($fid)) {
            return 0;
        }
        if (is_int($fid)) {
            return $fid > 0 ? $fid : 0;
        }
        if (!is_string($fid)) {
            return 0;
        }
        $trimmed = trim($fid);
        if ($trimmed === '' || !preg_match('/^[1-9]\d*$/', $trimmed)) {
            return 0;
        }
        $parsed = filter_var($trimmed, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $parsed === false ? 0 : (int) $parsed;
    }

    /**
     * 获取拓展字段列表
     *
     * @return array
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    public function getConfigFielList()
    {
        $lists = Db::name('config_field')->select()->toArray();
        foreach ($lists as &$item) {
            $item['setting'] = self::decodeSetting($item['setting'] ?? '');
        }
        unset($item);

        return self::createReturn(true, $lists);
    }

    /**
     * 添加或更新拓展配置项（统一在数据库事务内同步更新 config_field 与 config 两表）
     *
     * @param mixed $configField
     *
     * @return array
     */
    public function addOrUpdateConfigField($configField)
    {
        if (!is_array($configField)) {
            return self::createReturn(false, null, '参数格式错误');
        }

        $fieldname = isset($configField['fieldname']) && is_scalar($configField['fieldname']) && !is_bool($configField['fieldname'])
            ? trim((string) $configField['fieldname'])
            : '';
        $type = isset($configField['type']) && is_scalar($configField['type']) && !is_bool($configField['type'])
            ? trim((string) $configField['type'])
            : '';
        if ($fieldname === '' || $type === '') {
            return self::createReturn(false, null, '键名和类型不能为空');
        }

        $normalizedSetting = $this->normalizeInputSetting($configField['setting'] ?? []);
        $serializedSetting = serialize($normalizedSetting);
        $title = $normalizedSetting['title'];

        $hasFid = array_key_exists('fid', $configField) && $configField['fid'] !== null && $configField['fid'] !== '';
        if ($hasFid) {
            $fid = $this->parsePositiveFid($configField['fid']);
            if ($fid <= 0) {
                return self::createReturn(false, null, '找不到信息');
            }

            // 更新
            $originConfig = Db::name('config_field')->where('fid', $fid)->findOrEmpty();
            if (empty($originConfig)) {
                return self::createReturn(false, null, '找不到信息');
            }
            if ($fieldname !== (string) $originConfig['fieldname'] && $this->isFieldnameOccupied($fieldname)) {
                return self::createReturn(false, null, '键名已被占用');
            }

            try {
                Db::transaction(static function () use ($fid, $fieldname, $type, $serializedSetting, $originConfig, $title): void {
                    $u1 = Db::name('config_field')->where('fid', $fid)->update([
                        'fieldname' => $fieldname,
                        'type'      => $type,
                        'setting'   => $serializedSetting,
                    ]);
                    if ($u1 === false) {
                        throw new \RuntimeException('更新扩展配置字段失败');
                    }

                    // 配置字段同步调整
                    $u2 = Db::name('config')->where('varname', $originConfig['fieldname'])->update([
                        'varname' => $fieldname,
                        'info'    => $title,
                    ]);
                    if ($u2 === false) {
                        throw new \RuntimeException('同步更新配置表失败');
                    }
                });
            } catch (\Throwable $e) {
                return self::createReturn(false, null, '操作失败');
            }

            AdminConfigService::getInstance()->clearConfigCache();
            return self::createReturn(true, null, '操作完成');
        }

        // 新增：检测键名是否已被占用
        if ($this->isFieldnameOccupied($fieldname)) {
            return self::createReturn(false, null, '键名已被占用');
        }

        try {
            Db::transaction(static function () use ($fieldname, $type, $serializedSetting, $title): void {
                $res1 = Db::name('config_field')->insert([
                    'fieldname'  => $fieldname,
                    'type'       => $type,
                    'setting'    => $serializedSetting,
                    'createtime' => time(),
                ]);
                $res2 = Db::name('config')->insert([
                    'varname' => $fieldname,
                    'info'    => $title,
                    'groupid' => 2,
                    'value'   => '',
                ]);
                if (!$res1 || !$res2) {
                    throw new \RuntimeException('写入扩展配置失败');
                }
            });
        } catch (\Throwable $e) {
            return self::createReturn(false, null, '操作失败');
        }

        AdminConfigService::getInstance()->clearConfigCache();
        return self::createReturn(true, null, '操作完成');
    }

    /**
     * 检查配置键名是否已被占用
     *
     * @param string $fieldname 配置键名
     * @return bool
     */
    private function isFieldnameOccupied(string $fieldname): bool
    {
        $res = Db::name('config_field')->where('fieldname', $fieldname)->findOrEmpty();
        if (!empty($res)) {
            return true;
        }
        $res = Db::name('config')->where('varname', $fieldname)->findOrEmpty();
        return !empty($res);
    }

    /**
     * 获取配置字段
     *
     * @param mixed $fid
     *
     * @return array
     */
    public function getConfigField($fid)
    {
        $normalizedFid = $this->parsePositiveFid($fid);
        if ($normalizedFid <= 0) {
            return self::createReturn(false, null, '该扩展配置项不存在');
        }

        $configField = Db::name('config_field')->where('fid', $normalizedFid)->findOrEmpty();
        if (!empty($configField)) {
            $configField['setting'] = self::decodeSetting($configField['setting'] ?? '');
            return self::createReturn(true, $configField);
        }

        return self::createReturn(false, null, '该扩展配置项不存在');
    }

    /**
     * 删除拓展配置字段（事务内同步删除 config_field 与 config，失败或回滚时返回 status=false）
     *
     * @param mixed $fid
     *
     * @return array
     */
    public function deleteConfigField($fid)
    {
        if ($fid === null || $fid === '' || $fid === 0 || $fid === '0') {
            return self::createReturn(false, null, '请指定需要删除的扩展配置项');
        }

        $normalizedFid = $this->parsePositiveFid($fid);
        if ($normalizedFid <= 0) {
            return self::createReturn(false, null, '该扩展配置项不存在');
        }

        // 扩展字段详情
        $configRes = $this->getConfigField($normalizedFid);
        $config = $configRes['data'] ?? null;
        if (empty($config) || !is_array($config)) {
            return self::createReturn(false, null, '该扩展配置项不存在');
        }

        try {
            Db::transaction(static function () use ($normalizedFid, $config): void {
                $res1 = Db::name('config_field')->where('fid', $normalizedFid)->delete();
                $res2 = Db::name('config')->where('varname', $config['fieldname'])->delete();
                if (!$res1 || !$res2) {
                    throw new \RuntimeException('删除扩展配置失败');
                }
            });
        } catch (\Throwable $e) {
            return self::createReturn(false, null, '操作失败');
        }

        AdminConfigService::getInstance()->clearConfigCache();
        return self::createReturn(true, null, '操作完成');
    }
}
