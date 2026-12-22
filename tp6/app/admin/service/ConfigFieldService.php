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
     * setting 反序列化清洗最大递归深度（防止自引用/过深嵌套导致栈溢出）
     */
    private const MAX_SETTING_DEPTH = 5;

    /**
     * setting 反序列化清洗最大遍历节点数（远超 MySQL TEXT 列最大合法选项容量，兼顾大型配置与防引用图放大）
     */
    private const MAX_SETTING_NODES = 50000;

    /**
     * 安全反序列化扩展字段 setting 配置（禁止实例化任何类，限制递归深度与节点数，并归一化 title/tips 类型）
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

        $nodeCount = 0;
        $overflow = false;
        $clean = self::sanitizeSettingArray($decoded, 0, $nodeCount, $overflow);
        if ($overflow) {
            return [];
        }

        if (array_key_exists('title', $clean)) {
            $clean['title'] = is_scalar($clean['title']) && !is_bool($clean['title']) ? (string) $clean['title'] : '';
        }
        if (array_key_exists('tips', $clean)) {
            $clean['tips'] = is_scalar($clean['tips']) && !is_bool($clean['tips']) ? (string) $clean['tips'] : '';
        }

        return $clean;
    }

    /**
     * 有界清理反序列化后的 setting 结构，剔除 __PHP_Incomplete_Class 等非安全对象并防御循环引用/过深嵌套
     *
     * @param array $data
     * @param int   $depth
     * @param int   $nodeCount
     * @param bool  $overflow
     * @return array
     */
    private static function sanitizeSettingArray(array $data, int $depth, int &$nodeCount, bool &$overflow): array
    {
        if ($depth > self::MAX_SETTING_DEPTH) {
            $overflow = true;
            return [];
        }

        $clean = [];
        foreach ($data as $key => $value) {
            $nodeCount++;
            if ($nodeCount > self::MAX_SETTING_NODES) {
                $overflow = true;
                return [];
            }

            if (is_array($value)) {
                $sub = self::sanitizeSettingArray($value, $depth + 1, $nodeCount, $overflow);
                if ($overflow) {
                    return [];
                }
                $clean[$key] = $sub;
            } elseif (is_scalar($value) || $value === null) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    /**
     * 解析并归一化表单提交的 setting 字段（兼容缺失 setting/option、\r\n 换行及非数组异常入参）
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
                if (
                    isset($item['title'], $item['value'])
                    && is_scalar($item['title']) && !is_bool($item['title'])
                    && is_scalar($item['value']) && !is_bool($item['value'])
                ) {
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
     * 添加或更新拓展配置项（在数据库事务内原子校验并同步更新 config_field 与 config 两表）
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

            $businessError = null;
            try {
                Db::transaction(function () use ($fid, $fieldname, $type, $serializedSetting, $title, &$businessError): void {
                    $originConfig = Db::name('config_field')->where('fid', $fid)->findOrEmpty();
                    if (empty($originConfig)) {
                        $businessError = '找不到信息';
                        throw new \RuntimeException($businessError);
                    }
                    $originFieldname = (string) ($originConfig['fieldname'] ?? '');
                    if ($fieldname !== $originFieldname && $this->isFieldnameOccupied($fieldname)) {
                        $businessError = '键名已被占用';
                        throw new \RuntimeException($businessError);
                    }

                    // 校验关联 config 记录存在，避免因关联行缺失导致静默 0 行更新与两表脱节
                    $originConfigRow = Db::name('config')->where('varname', $originFieldname)->findOrEmpty();
                    if (empty($originConfigRow)) {
                        throw new \RuntimeException('关联配置记录不存在');
                    }

                    $isRenaming = $fieldname !== $originFieldname;
                    $fieldUpdateQuery = Db::name('config_field')->where('fid', $fid);
                    if ($isRenaming) {
                        // 重命名采用 CAS 乐观条件校验，防止并发重命名导致两表键名脱节
                        $fieldUpdateQuery->where('fieldname', $originFieldname);
                    }
                    $u1 = $fieldUpdateQuery->update([
                        'fieldname' => $fieldname,
                        'type'      => $type,
                        'setting'   => $serializedSetting,
                    ]);
                    if ($isRenaming && $u1 < 1) {
                        throw new \RuntimeException('扩展配置键名已发生并发变更');
                    }

                    $u2 = Db::name('config')->where('varname', $originFieldname)->update([
                        'varname' => $fieldname,
                        'info'    => $title,
                    ]);
                    if ($isRenaming && $u2 < 1) {
                        throw new \RuntimeException('同步更新配置表键名失败');
                    }
                });
            } catch (\Throwable $e) {
                return self::createReturn(false, null, $businessError ?? '操作失败');
            }

            AdminConfigService::getInstance()->clearConfigCache();
            return self::createReturn(true, null, '操作完成');
        }

        $businessError = null;
        try {
            Db::transaction(function () use ($fieldname, $type, $serializedSetting, $title, &$businessError): void {
                if ($this->isFieldnameOccupied($fieldname)) {
                    $businessError = '键名已被占用';
                    throw new \RuntimeException($businessError);
                }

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
            return self::createReturn(false, null, $businessError ?? '操作失败');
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

        $businessError = null;
        try {
            Db::transaction(static function () use ($normalizedFid, &$businessError): void {
                $config = Db::name('config_field')->where('fid', $normalizedFid)->findOrEmpty();
                if (empty($config) || !is_array($config)) {
                    $businessError = '该扩展配置项不存在';
                    throw new \RuntimeException($businessError);
                }

                $res1 = Db::name('config_field')->where('fid', $normalizedFid)->delete();
                $res2 = Db::name('config')->where('varname', $config['fieldname'])->delete();
                if (!$res1 || !$res2) {
                    throw new \RuntimeException('删除扩展配置失败');
                }
            });
        } catch (\Throwable $e) {
            return self::createReturn(false, null, $businessError ?? '操作失败');
        }

        AdminConfigService::getInstance()->clearConfigCache();
        return self::createReturn(true, null, '操作完成');
    }
}
