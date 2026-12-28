<?php
/**
 * Author: cycle_3
 */

namespace app\downloader\controller;

use think\Request;

use app\admin\controller\AdminController;
use app\common\libs\helper\PaginationHelper;
use app\common\libs\helper\SqlHelper;
use app\downloader\model\DownloaderModel;
use app\downloader\service\DownloaderService;

/**
 * 下载记录控制器
 */
class Log extends AdminController
{
    /**
     * 下载记录页面与列表查询（仅限 GET；写操作已拆分为独立 POST 接口）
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
            $DownloaderModel = new DownloaderModel();
            $where = [];

            $rawKeywords = $request->get('keywords', '');
            $keywords = (is_scalar($rawKeywords) && !is_bool($rawKeywords)) ? trim((string) $rawKeywords) : '';
            if ($keywords !== '') {
                $where[] = ['downloader_url|downloader_result|file_name', 'like', '%' . SqlHelper::escapeLike($keywords) . '%'];
            }

            $rawState = $request->get('downloader_state', 0);
            $downloaderState = (is_scalar($rawState) && !is_bool($rawState)) ? intval($rawState) : 0;
            if ($downloaderState !== 0) {
                $where[] = ['downloader_state', '=', $downloaderState];
            }

            $limit = PaginationHelper::normalizeLimit($request->get('limit', 20), 20);
            $page = PaginationHelper::normalizePage($request->get('page', 1), 1);

            $list = $DownloaderModel
                ->where($where)
                ->append(['downloader_state_name', 'process_start_date', 'process_end_date'])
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
