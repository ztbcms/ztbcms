<?php
/**
 * User: jayinton
 */

namespace app\admin\controller;

use think\Request;

use app\admin\service\AdminConfigService;
use app\admin\service\ConfigFieldService;

/**
 * 系统设置
 * Class Config
 */
class Config extends AdminController
{
    /**
     * 基础站点设置白名单字段
     */
    private const BASE_CONFIG_FIELDS = [
        'sitename',
        'siteurl',
        'siteemail',
        'sitekeywords',
        'siteinfo',
        'checkcode_type',
    ];

    /**
     * 基础设置页面与只读详情查询（仅限 GET）
     *
     * @param  Request  $request
     *
     * @return \think\response\Json|\think\response\View
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    public function index(Request $request)
    {
        if (!self::isStrictHttpMethod('GET', $request)) {
            return self::returnMethodNotAllowedJson('GET');
        }

        if ($request->get('_action') === 'getDetail') {
            $adminConfigService = new AdminConfigService();
            $_config = $adminConfigService->getConfig(null, false)['data'];
            $config = [];
            foreach (self::BASE_CONFIG_FIELDS as $key) {
                $config[$key] = $_config[$key] ?? '';
            }
            return self::makeJsonReturn(true, $config);
        }

        return view('index');
    }

    /**
     * 保存基础站点设置（独立写操作 POST 接口）
     *
     * @param  Request  $request
     *
     * @return \think\response\Json
     */
    public function save(Request $request)
    {
        if (!self::isStrictHttpMethod('POST', $request)) {
            return self::returnMethodNotAllowedJson('POST');
        }

        $data = [];
        foreach (self::BASE_CONFIG_FIELDS as $field) {
            $data[$field] = $request->post($field);
        }
        $adminConfigService = new AdminConfigService();
        $res = $adminConfigService->updateConfig($data);
        return json($res);
    }

    /**
     * 拓展配置页面与只读详情查询（仅限 GET）
     *
     * @param  Request  $request
     *
     * @return \think\response\Json|\think\response\View
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    public function extend(Request $request)
    {
        if (!self::isStrictHttpMethod('GET', $request)) {
            return self::returnMethodNotAllowedJson('GET');
        }

        if ($request->get('_action') === 'getDetail') {
            $adminConfigService = new AdminConfigService();
            $configFieldService = new ConfigFieldService();
            $configFieldList = $configFieldService->getConfigFielList()['data'];
            $config = $adminConfigService->getConfig(null, false)['data'];
            $configMap = [];
            foreach ($configFieldList as $item) {
                $configMap[$item['fieldname']] = $config[$item['fieldname']] ?? '';
            }
            return self::makeJsonReturn(true, [
                'configFieldList' => $configFieldList,
                'configMap'       => $configMap,
            ]);
        }

        return view('extend');
    }

    /**
     * 保存拓展配置值（独立写操作 POST 接口）
     *
     * @param  Request  $request
     *
     * @return \think\response\Json
     */
    public function saveExtend(Request $request)
    {
        if (!self::isStrictHttpMethod('POST', $request)) {
            return self::returnMethodNotAllowedJson('POST');
        }

        $adminConfigService = new AdminConfigService();
        $configFieldService = new ConfigFieldService();
        $configFieldList = $configFieldService->getConfigFielList()['data'];
        $postData = $request->post();
        $data = [];
        foreach ($configFieldList as $item) {
            if (is_array($postData) && isset($postData[$item['fieldname']])) {
                $data[$item['fieldname']] = $postData[$item['fieldname']];
            }
        }
        $res = $adminConfigService->updateConfig($data);
        return json($res);
    }

    /**
     * 添加/更新拓展配置字段
     *
     * @param  Request  $request
     *
     * @return \think\response\Json|\think\response\View
     * @throws \think\db\exception\DbException
     */
    public function editExtend(Request $request)
    {
        $configFieldService = new ConfigFieldService();
        if (self::isStrictHttpMethod('POST', $request)) {
            $data = [
                'fid'       => $request->post('fid'),
                'fieldname' => $request->post('fieldname'),
                'type'      => $request->post('type'),
                'setting'   => $request->post('setting'),
            ];
            $res = $configFieldService->addOrUpdateConfigField($data);
            return json($res);
        }
        if (!self::isStrictHttpMethod('GET', $request)) {
            return self::returnMethodNotAllowedJson('GET, POST');
        }

        $fid = $request->get('fid');
        $configField = null;
        if ($fid !== null && $fid !== '') {
            $fieldRes = $configFieldService->getConfigField($fid);
            if (empty($fieldRes['status']) || !is_array($fieldRes['data'])) {
                if ($request->isAjax()) {
                    return json(self::createReturn(false, null, '扩展配置项不存在', 404), 404);
                }
                return response('扩展配置项不存在', 404);
            }
            $configField = $fieldRes['data'];
            if (!isset($configField['setting']) || !is_array($configField['setting'])) {
                $configField['setting'] = [];
            }
            foreach (['title', 'tips'] as $textKey) {
                $textVal = $configField['setting'][$textKey] ?? '';
                $configField['setting'][$textKey] = is_scalar($textVal) && !is_bool($textVal) ? (string) $textVal : '';
            }
            $optionList = $configField['setting']['option'] ?? [];
            $option = [];
            if (is_array($optionList)) {
                foreach ($optionList as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $optionTitle = isset($item['title']) && is_scalar($item['title']) ? (string) $item['title'] : '';
                    $optionValue = isset($item['value']) && is_scalar($item['value']) ? (string) $item['value'] : '';
                    $option[] = $optionTitle . '|' . $optionValue;
                }
            }
            $configField['setting']['option'] = implode("\n", $option);
        }
        return view('editExtend', [
            'configField' => $configField,
        ]);
    }

    /**
     * 删除拓展字段
     *
     * @param  Request  $request
     *
     * @return \think\response\Json
     * @throws \think\db\exception\DbException
     */
    public function doDeleteExtendField(Request $request)
    {
        if (!self::isStrictHttpMethod('POST', $request)) {
            return self::returnMethodNotAllowedJson('POST');
        }
        $configFieldService = new ConfigFieldService();
        $fid = $request->post('fid');
        $res = $configFieldService->deleteConfigField($fid);
        return json($res);
    }
}
