<?php
/**
 * Author: cycle_3
 */

namespace app\downloader\controller;

use think\Request;

use app\admin\controller\AdminController;
use app\common\libs\helper\PaginationHelper;
use app\downloader\model\DownloaderModel;
use app\downloader\service\DownloaderService;

/**
 * 下载中心面板控制器
 */
class Panel extends AdminController
{
    /** 单次查询允许传入的最大 downloader_ids 数量 */
    private const MAX_FILTER_IDS = 100;

    /**
     * 下载中心页面与列表查询（仅限 GET；写操作已拆分为独立 POST 接口）
     *
     * @param Request $request
     *
     * @return \think\response\Json|\think\response\View
     * @throws \think\db\exception\DbException
     */
    public function index(Request $request)
    {
        if (!self::isStrictHttpMethod('GET', $request)) {
            return self::returnMethodNotAllowedJson('GET');
        }

        if ($request->get('_action') === 'list') {
            $rawIds = $request->get('downloader_ids');
            $idsRes = self::parseDownloaderIds($rawIds);
            if (empty($idsRes['status'])) {
                return json($idsRes);
            }

            $DownloaderModel = new DownloaderModel();
            $where = [];
            $downloaderIds = $idsRes['data'];
            if (!empty($downloaderIds)) {
                $where[] = ['downloader_id', 'in', $downloaderIds];
            } else {
                $where[] = ['downloader_id', '=', -1];
            }

            $limit = PaginationHelper::normalizeLimit($request->get('limit', 10), 10);
            $page = PaginationHelper::normalizePage($request->get('page', 1), 1);

            $list = $DownloaderModel
                ->where($where)
                ->append(['downloader_state_name'])
                ->order('create_time desc')
                ->paginate([
                    'list_rows' => $limit,
                    'page'      => $page,
                ]);
            return json(self::createReturn(true, $list));
        }

        return view();
    }

    /**
     * 创建下载任务（独立写操作 POST 接口）
     *
     * @param Request $request
     *
     * @return \think\response\Json
     */
    public function submit(Request $request)
    {
        if (!self::isStrictHttpMethod('POST', $request)) {
            return self::returnMethodNotAllowedJson('POST');
        }

        $rawUrl = $request->post('url', '');
        if (!is_scalar($rawUrl) || is_bool($rawUrl)) {
            return self::makeJsonReturn(false, null, '参数异常：url 格式错误');
        }

        $res = DownloaderService::createDownloaderTask(trim((string) $rawUrl));
        return json($res);
    }

    /**
     * 执行下载任务（独立写操作 POST 接口）
     *
     * @param Request $request
     *
     * @return \think\response\Json
     */
    public function implement(Request $request)
    {
        if (!self::isStrictHttpMethod('POST', $request)) {
            return self::returnMethodNotAllowedJson('POST');
        }

        $downloaderId = self::parsePositiveInt($request->post('downloader_id'));
        if ($downloaderId === null) {
            return self::makeJsonReturn(false, null, '参数异常：downloader_id 必须为正整数');
        }

        $res = DownloaderService::implementDownloaderTask($downloaderId);
        return json($res);
    }

    /**
     * 重试下载任务（独立写操作 POST 接口）
     *
     * @param Request $request
     *
     * @return \think\response\Json
     */
    public function retry(Request $request)
    {
        if (!self::isStrictHttpMethod('POST', $request)) {
            return self::returnMethodNotAllowedJson('POST');
        }

        $downloaderId = self::parsePositiveInt($request->post('downloader_id'));
        if ($downloaderId === null) {
            return self::makeJsonReturn(false, null, '参数异常：downloader_id 必须为正整数');
        }

        $res = DownloaderService::retryDownloaderTask($downloaderId);
        return json($res);
    }

    /**
     * 删除下载任务（独立写操作 POST 接口）
     *
     * @param Request $request
     *
     * @return \think\response\Json
     */
    public function delete(Request $request)
    {
        if (!self::isStrictHttpMethod('POST', $request)) {
            return self::returnMethodNotAllowedJson('POST');
        }

        $downloaderId = self::parsePositiveInt($request->post('downloader_id'));
        if ($downloaderId === null) {
            return self::makeJsonReturn(false, null, '参数异常：downloader_id 必须为正整数');
        }

        $DownloaderModel = new DownloaderModel();
        $record = $DownloaderModel->where('downloader_id', '=', $downloaderId)->findOrEmpty();
        if ($record->isEmpty()) {
            return self::makeJsonReturn(false, null, '找不到下载任务');
        }
        $record->delete();
        return json(self::createReturn(true, '', '操作成功'));
    }

    /**
     * 校验并规范化 downloader_ids 参数（空值返回空数组，非空时必须为正整数数组且不超过上限）
     *
     * @param mixed $rawIds 原始输入
     *
     * @return array
     */
    public static function parseDownloaderIds($rawIds): array
    {
        if ($rawIds === null || $rawIds === '' || $rawIds === []) {
            return self::createReturn(true, [], 'ok');
        }
        if (!is_array($rawIds)) {
            return self::createReturn(false, null, '参数异常：downloader_ids 必须为正整数数组');
        }
        if (count($rawIds) > self::MAX_FILTER_IDS) {
            return self::createReturn(false, null, '参数异常：downloader_ids 数量不能超过 ' . self::MAX_FILTER_IDS);
        }

        $normalized = [];
        foreach ($rawIds as $item) {
            $id = self::parsePositiveInt($item);
            if ($id === null) {
                return self::createReturn(false, null, '参数异常：downloader_ids 必须为正整数数组');
            }
            $normalized[$id] = $id;
        }

        return self::createReturn(true, array_values($normalized), 'ok');
    }

    /**
     * 解析严格正整数
     *
     * @param mixed $value 原始输入
     *
     * @return int|null
     */
    private static function parsePositiveInt($value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value)) {
            $trimmed = trim($value);
            if (preg_match('/^[1-9]\d*$/D', $trimmed) !== 1) {
                return null;
            }
            $filtered = filter_var($trimmed, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            return $filtered !== false ? (int) $filtered : null;
        }
        return null;
    }
}
