<?php

namespace app\admin\controller\upload;


use think\facade\View;
use think\Request;
use app\admin\controller\AdminController;
use app\admin\service\AdminUserService;
use app\common\libs\helper\PaginationHelper;
use app\common\libs\helper\SqlHelper;
use app\common\model\ConfigModel;
use app\common\model\upload\AttachmentModel;
use app\common\service\BaseService;
use app\common\service\ConfigService;
use app\common\service\jwt\JwtService;
use app\common\service\upload\UploadService;

class Upload extends AdminController
{
    /**
     * 上传凭证默认有效期（秒）
     */
    const UPLOAD_TOKEN_TTL = 300;

    /**
     * 无需菜单鉴权的方法（需后台登录，供上传面板获取当前管理员上传凭证）
     * @var array
     */
    public $noNeedPermission = ['getUploadToken'];

    /**
     * 获取上传用的临时 JWT Token
     * 用于后台管理员上传文件时的身份识别
     *
     * @return \think\response\Json
     */
    function getUploadToken()
    {
        // 仅从服务端登录态获取当前管理员身份，忽略任何请求参数输入
        $adminUserService = AdminUserService::getInstance();
        $adminInfo = $adminUserService->getInfo();
        $userId = intval($adminInfo['id'] ?? 0);

        if (empty($adminInfo) || $userId <= 0) {
            return self::returnErrorJson('未登录');
        }

        $ttl = intval(config('jwt.scene.upload.ttl', self::UPLOAD_TOKEN_TTL));
        if ($ttl <= 0) {
            $ttl = self::UPLOAD_TOKEN_TTL;
        }
        $expireTime = time() + $ttl;

        // 使用独立 upload 场景签发短期上传专用 JWT Token
        $jwtService = new JwtService('upload');
        $payload = [
            'uid' => $userId,
            'user_type' => AttachmentModel::USER_TYPE_ADMIN,
            'purpose' => 'upload',
            'exp' => $expireTime,
        ];

        $token = $jwtService->createToken($payload);

        return self::returnSuccessJson([
            'token' => $token,
            'expire_time' => $expireTime,
            'ttl' => $ttl,
        ]);
    }

    /**
     * 上传设置允许读写的配置白名单字段
     */
    private const SETTING_FIELDS = [
        'attachment_driver',
        'attachment_local_domain',
        // 阿里云 OSS
        'attachment_aliyun_key_id',
        'attachment_aliyun_key_secret',
        'attachment_aliyun_endpoint',
        'attachment_aliyun_bucket',
        'attachment_aliyun_sts_role_arn',
        'attachment_aliyun_is_direct',
        'attachment_aliyun_privilege',
        'attachment_aliyun_expire_time',
        // 七牛云
        'attachment_qiniu_access_key',
        'attachment_qiniu_secret_key',
        'attachment_qiniu_bucket',
        'attachment_qiniu_domain',
        'attachment_qiniu_privilege',
        'attachment_qiniu_expire_time',
        // 直传路径模板
        'attachment_direct_file_dir_template',
        // 通用配置
        'uploadmaxsize',
        'uploadallowext',
        'qtuploadmaxsize',
        'qtuploadallowext',
        'fileexclude',
        'watermarkenable',
        'watermarkminwidth',
        'watermarkminheight',
        'watermarkimg',
        'watermarkpct',
        'watermarkquality',
        'watermarkpos',
    ];

    /**
     * 上传设置页面与只读详情查询（仅限 GET）
     *
     * @param Request $request
     * @return string|\think\response\Json
     */
    function setting(Request $request)
    {
        if (!self::isStrictHttpMethod('GET', $request)) {
            return self::returnMethodNotAllowedJson('GET');
        }
        if ($request->isAjax()) {
            $config = (new ConfigModel)->whereIn('varname', self::SETTING_FIELDS)
                ->column('value', 'varname');

            return self::returnSuccessJson(compact('config'));
        }

        return View::fetch('setting');
    }

    /**
     * 保存上传设置（独立写操作 POST 接口）
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function saveSetting(Request $request)
    {
        if (!self::isStrictHttpMethod('POST', $request)) {
            return self::returnMethodNotAllowedJson('POST');
        }

        $rawPost = $request->post();
        if (!is_array($rawPost)) {
            return self::returnErrorJson('参数异常');
        }

        $postData = [];
        foreach (self::SETTING_FIELDS as $field) {
            if (!array_key_exists($field, $rawPost)) {
                continue;
            }
            $value = $rawPost[$field];
            if ($value === null || (!is_string($value) && !is_int($value) && !is_float($value))) {
                return self::returnErrorJson('参数格式非法: ' . $field);
            }
            $postData[$field] = is_string($value) ? trim($value) : (string) $value;
        }
        if (empty($postData)) {
            return self::returnErrorJson('请提供有效的上传配置参数');
        }

        if (isset($postData['attachment_driver']) && $postData['attachment_driver'] !== ''
            && !in_array($postData['attachment_driver'], ['Local', 'Aliyun', 'Qiniu'], true)
        ) {
            return self::returnErrorJson('不支持的存储方式');
        }
        foreach (['attachment_aliyun_is_direct', 'watermarkenable'] as $switchField) {
            if (isset($postData[$switchField]) && $postData[$switchField] !== ''
                && !in_array($postData[$switchField], ['0', '1'], true)
            ) {
                return self::returnErrorJson('开关参数非法: ' . $switchField);
            }
        }
        foreach (['attachment_aliyun_privilege', 'attachment_qiniu_privilege'] as $privField) {
            if (isset($postData[$privField]) && $postData[$privField] !== ''
                && !in_array($postData[$privField], ['1', '2'], true)
            ) {
                return self::returnErrorJson('读写权限参数非法: ' . $privField);
            }
        }
        if (isset($postData['watermarkpos']) && $postData['watermarkpos'] !== ''
            && (!ctype_digit($postData['watermarkpos']) || (int) $postData['watermarkpos'] < 0 || (int) $postData['watermarkpos'] > 9)
        ) {
            return self::returnErrorJson('水印位置参数非法');
        }
        foreach (['watermarkpct', 'watermarkquality'] as $percentField) {
            if (isset($postData[$percentField]) && $postData[$percentField] !== ''
                && (!ctype_digit($postData[$percentField]) || (int) $postData[$percentField] < 0 || (int) $postData[$percentField] > 100)
            ) {
                return self::returnErrorJson('水印数值参数非法: ' . $percentField);
            }
        }
        foreach (['uploadmaxsize', 'qtuploadmaxsize'] as $sizeField) {
            if (array_key_exists($sizeField, $postData)
                && ($postData[$sizeField] === '' || !ctype_digit($postData[$sizeField]))
            ) {
                return self::returnErrorJson('上传大小参数非法: ' . $sizeField);
            }
        }
        foreach ([
            'attachment_aliyun_expire_time',
            'attachment_qiniu_expire_time',
            'watermarkminwidth',
            'watermarkminheight',
        ] as $nonNegField) {
            if (isset($postData[$nonNegField]) && $postData[$nonNegField] !== ''
                && !ctype_digit($postData[$nonNegField])
            ) {
                return self::returnErrorJson('数值参数非法: ' . $nonNegField);
            }
        }

        if (isset($postData['uploadallowext'])) {
            $postData['uploadallowext'] = UploadService::sanitizeAllowExtString($postData['uploadallowext']);
        }
        if (isset($postData['qtuploadallowext'])) {
            $postData['qtuploadallowext'] = UploadService::sanitizeAllowExtString($postData['qtuploadallowext']);
        }

        $configService = ConfigService::getInstance();
        return $configService->updateConfig($postData) ? self::returnSuccessJson() : self::returnErrorJson('操作失败');
    }

    /**
     * 附件管理页面与只读列表查询（仅限 GET；删除分别走独立 POST 接口 deleteAttachment / batchDeleteAttachments）
     *
     * @param Request $request
     * @return \think\response\Json|\think\response\View
     */
    function attachments(Request $request)
    {
        if (!self::isStrictHttpMethod('GET', $request)) {
            return self::returnMethodNotAllowedJson('GET');
        }

        $action = trim((string) $request->get('_action', ''));
        if ($action === 'getList') {
            $where = [];
            $tab = $request->get('tab', 0);
            if (!empty($tab)) {
                if ($tab == 1) {
                    $where[] = ['module', '=', AttachmentModel::MODULE_IMAGE];
                }
                if ($tab == 2) {
                    $where['module'] = AttachmentModel::MODULE_VIDEO;
                }
                if ($tab == 3) {
                    $where[] = ['module', '=', AttachmentModel::MODULE_FILE];
                }
            }
            $filename = $request->get('filename', '');
            if (!empty($filename) && is_scalar($filename)) {
                $where[] = ['filename', 'like', '%' . SqlHelper::escapeLike((string) $filename) . '%'];
            }
            $createTime = $request->get('create_time/a', []);
            if (is_array($createTime) && count($createTime) === 2 && !empty($createTime[0]) && !empty($createTime[1])) {
                $where[] = ['create_time', 'between', [strtotime($createTime[0]), strtotime($createTime[1]) + 24 * 60 * 60 - 1]];
            }
            $page = PaginationHelper::normalizePage($request->get('page', 1));
            $limit = PaginationHelper::normalizeLimit($request->get('limit', 15), 15);
            $items = AttachmentModel::where($where)
                ->page($page)
                ->limit($limit)
                ->order('aid desc')
                ->select();
            foreach ($items as &$item) {
                $item['filesize'] = round($item['filesize'] / 1000);
            }
            $total = AttachmentModel::where($where)
                ->count();
            $res = BaseService::createReturnList(true, $items, $page, $limit, $total, ceil($total / $limit));

            return json($res);
        }

        return view();
    }

    /**
     * 删除单个附件（独立写操作 POST 接口）
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function deleteAttachment(Request $request)
    {
        if (!self::isStrictHttpMethod('POST', $request)) {
            return self::returnMethodNotAllowedJson('POST');
        }

        $rawAid = $request->post('aid', null);
        $aid = 0;
        if (is_int($rawAid) && $rawAid > 0) {
            $aid = $rawAid;
        } elseif (is_string($rawAid)) {
            $trimmed = trim($rawAid);
            if ($trimmed !== '' && ctype_digit($trimmed) && (int) $trimmed > 0) {
                $aid = (int) $trimmed;
            }
        }
        if ($aid <= 0) {
            return self::makeJsonReturn(false, null, '参数异常');
        }

        $attachment = AttachmentModel::where('aid', $aid)
            ->find();
        if (empty($attachment)) {
            return self::makeJsonReturn(false, null, '附件不存在或已删除');
        }
        if ($attachment->filepath) {
            $uploadService = new UploadService($attachment->driver ?: '');
            $uploadService->deleteFile($attachment->filepath);
        }
        $attachment->delete();

        return self::makeJsonReturn(true, null, '操作完成');
    }

    /**
     * 批量删除附件（独立写操作 POST 接口）
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function batchDeleteAttachments(Request $request)
    {
        if (!self::isStrictHttpMethod('POST', $request)) {
            return self::returnMethodNotAllowedJson('POST');
        }

        $rawPost = $request->post();
        $rawAids = is_array($rawPost) ? ($rawPost['aids'] ?? null) : null;
        if (!is_array($rawAids) || empty($rawAids)) {
            return self::makeJsonReturn(false, null, '请选择附件');
        }
        $aidList = [];
        foreach ($rawAids as $item) {
            if (is_int($item) && $item > 0) {
                $aidList[] = $item;
            } elseif (is_string($item)) {
                $trimmed = trim($item);
                if ($trimmed === '' || !ctype_digit($trimmed) || (int) $trimmed <= 0) {
                    return self::makeJsonReturn(false, null, '请选择有效附件');
                }
                $aidList[] = (int) $trimmed;
            } else {
                return self::makeJsonReturn(false, null, '请选择有效附件');
            }
        }
        $aidList = array_values(array_unique($aidList));

        $attachments = AttachmentModel::where('aid', 'in', $aidList)
            ->select();
        foreach ($attachments as $attachment) {
            if ($attachment->filepath) {
                $uploadService = new UploadService($attachment->driver ?: '');
                $uploadService->deleteFile($attachment->filepath);
            }
        }
        $attachments->delete();

        return self::makeJsonReturn(true, null, '操作完成');
    }
}
