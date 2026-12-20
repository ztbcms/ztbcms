<?php

/**
 * User: zhlhuang
 */

namespace app\admin\controller\upload;

use think\facade\Db;
use think\facade\View;
use think\Request;

use app\admin\controller\AdminController;
use app\common\libs\helper\PaginationHelper;
use app\common\model\upload\AttachmentGroupModel;
use app\common\model\upload\AttachmentModel;

/**
 * 上传面板
 *
 * @package app\admin\controller\upload
 */
class Panel extends AdminController
{
    /**
     * 仅放行上传面板页面渲染及只读列表/分组查询接口；所有附件与分组写操作均受 RBAC 权限控制
     *
     * @var array
     */
    public $noNeedPermission = [
        'index',
        'getFilesByGroupIdList',
        'getGalleryGroup',
    ];

    /** 分组名称最大字符长度 */
    private const MAX_GROUP_NAME_LENGTH = 100;

    /**
     * 统一上传面板入口
     *
     * @param Request $request
     * @return string
     */
    function index(Request $request)
    {
        $module = $this->normalizeModule(
            $this->parseScalarString($request->get('module', AttachmentModel::MODULE_IMAGE), AttachmentModel::MODULE_IMAGE)
        );
        $isPrivate = $this->parseNonNegativeInt($request->param('is_private', 0)) === 1 ? 1 : 0;

        $panelTitleMap = [
            AttachmentModel::MODULE_IMAGE => '图片上传',
            AttachmentModel::MODULE_VIDEO => '视频上传',
            AttachmentModel::MODULE_FILE => '文件上传',
        ];
        $acceptMap = [
            AttachmentModel::MODULE_IMAGE => 'image/*',
            AttachmentModel::MODULE_VIDEO => 'video/*',
            AttachmentModel::MODULE_FILE => '.xls,.doc,.ppt,.xlsx,.docx,.pptx,.pdf',
        ];
        $callbackMap = [
            AttachmentModel::MODULE_IMAGE => 'ZTBCMS_UPLOAD_IMAGE',
            AttachmentModel::MODULE_VIDEO => 'ZTBCMS_UPLOAD_VIDEO',
            AttachmentModel::MODULE_FILE => 'ZTBCMS_UPLOAD_FILE',
        ];
        $maxUploadMap = [
            AttachmentModel::MODULE_IMAGE => 99,
            AttachmentModel::MODULE_VIDEO => 99,
            AttachmentModel::MODULE_FILE => 10,
        ];

        return View::fetch('index', [
            'module' => $module,
            'groupType' => $module,
            'isPrivate' => $isPrivate,
            'panelTitle' => $panelTitleMap[$module] ?? $panelTitleMap[AttachmentModel::MODULE_IMAGE],
            'accept' => $acceptMap[$module] ?? $acceptMap[AttachmentModel::MODULE_IMAGE],
            'callbackDefault' => $callbackMap[$module] ?? $callbackMap[AttachmentModel::MODULE_IMAGE],
            'maxUpload' => $maxUploadMap[$module] ?? $maxUploadMap[AttachmentModel::MODULE_IMAGE],
        ]);
    }

    /**
     * 归一化模块类型
     *
     * @param string $module
     * @return string
     */
    private function normalizeModule(string $module): string
    {
        $module = strtolower(trim($module));
        $allowModules = [
            AttachmentModel::MODULE_IMAGE,
            AttachmentModel::MODULE_VIDEO,
            AttachmentModel::MODULE_FILE,
        ];

        return in_array($module, $allowModules, true) ? $module : AttachmentModel::MODULE_IMAGE;
    }

    /**
     * 安全读取标量字符串参数
     *
     * @param mixed  $value   原始入参
     * @param string $default 默认值
     * @return string
     */
    private function parseScalarString($value, string $default = ''): string
    {
        if (!is_scalar($value) || is_bool($value)) {
            return $default;
        }
        return (string) $value;
    }

    /**
     * 严格解析正整数参数（拒绝 0、负数、浮点、数组、布尔及非纯数字字符串）
     *
     * @param mixed $value 原始入参
     * @return int|null
     */
    private function parsePositiveInt($value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && preg_match('/^\d+$/D', trim($value)) === 1) {
            $parsed = (int) trim($value);
            return $parsed > 0 ? $parsed : null;
        }
        return null;
    }

    /**
     * 严格解析非负整数参数（允许 0 及正整数）
     *
     * @param mixed $value 原始入参
     * @return int|null
     */
    private function parseNonNegativeInt($value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (is_string($value) && preg_match('/^\d+$/D', trim($value)) === 1) {
            $parsed = (int) trim($value);
            return $parsed >= 0 ? $parsed : null;
        }
        return null;
    }

    /**
     * 从客户端提交的 files 数组中提取并严格校验正整数 aid 列表
     *
     * @param mixed $files 客户端提交的文件列表
     * @return int[]|null
     */
    private function extractPositiveAids($files): ?array
    {
        if (!is_array($files) || empty($files)) {
            return null;
        }
        $aids = [];
        foreach ($files as $file) {
            if (!is_array($file) || !array_key_exists('aid', $file)) {
                return null;
            }
            $aid = $this->parsePositiveInt($file['aid']);
            if ($aid === null) {
                return null;
            }
            $aids[$aid] = $aid;
        }
        return empty($aids) ? null : array_values($aids);
    }

    /**
     * 严格校验非空分组名称
     *
     * @param mixed $value 原始分组名称
     * @return string|null
     */
    private function parseGroupName($value): ?string
    {
        if (!is_scalar($value) || is_bool($value)) {
            return null;
        }
        $name = trim((string) $value);
        if ($name === '') {
            return null;
        }
        $len = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
        if ($len > self::MAX_GROUP_NAME_LENGTH) {
            return null;
        }
        return $name;
    }

    /**
     * 删除后台附件（软删除，强制限定 user_type = admin）
     *
     * @param Request $request
     *
     * @return array|\think\response\Json
     * @throws \Exception
     */
    function deleteFiles(Request $request)
    {
        if (!self::isStrictHttpMethod('POST', $request)) {
            return self::returnMethodNotAllowedJson('POST');
        }
        $aids = $this->extractPositiveAids($request->post('files'));
        if ($aids === null) {
            return self::createReturn(false, [], '请选择有效的附件');
        }

        $now = time();
        $affected = AttachmentModel::where('aid', 'in', $aids)
            ->where('user_type', AttachmentModel::USER_TYPE_ADMIN)
            ->update([
                'delete_time' => $now,
                'update_time' => $now,
            ]);
        if ($affected > 0) {
            return self::createReturn(true, [], '删除成功');
        }

        return self::createReturn(false, [], '未找到可删除的后台附件');
    }

    /**
     * 移动后台附件分组（强制限定 user_type = admin）
     *
     * @param Request $request
     *
     * @return array|\think\response\Json
     * @throws \Exception
     */
    function moveGalleryGroup(Request $request)
    {
        if (!self::isStrictHttpMethod('POST', $request)) {
            return self::returnMethodNotAllowedJson('POST');
        }
        $aids = $this->extractPositiveAids($request->post('files'));
        if ($aids === null) {
            return self::createReturn(false, [], '请选择有效的附件');
        }
        $groupId = $this->parseNonNegativeInt($request->post('group_id', ''));
        if ($groupId === null) {
            return self::createReturn(false, [], '请选择有效的目标分组');
        }
        if ($groupId > 0) {
            $targetGroup = AttachmentGroupModel::where('group_id', $groupId)->findOrEmpty();
            if ($targetGroup->isEmpty()) {
                return self::createReturn(false, [], '目标分组不存在');
            }
        }

        $targetAids = AttachmentModel::where('aid', 'in', $aids)
            ->where('user_type', AttachmentModel::USER_TYPE_ADMIN)
            ->column('aid');
        if (empty($targetAids)) {
            return self::createReturn(false, [], '未找到可移动的后台附件');
        }

        AttachmentModel::where('aid', 'in', $targetAids)
            ->where('user_type', AttachmentModel::USER_TYPE_ADMIN)
            ->update([
                'group_id' => $groupId,
                'update_time' => time(),
            ]);

        return self::createReturn(true, [], '移动成功');
    }

    /**
     * 资源列表
     *
     * @param Request $request
     *
     * @return array
     * @throws \think\db\exception\DbException
     */
    function getFilesByGroupIdList(Request $request)
    {
        $module = $this->normalizeModule(
            $this->parseScalarString($request->get('module', AttachmentModel::MODULE_IMAGE), AttachmentModel::MODULE_IMAGE)
        );
        $where[] = ['module', '=', $module];
        $where[] = ['user_type', '=', AttachmentModel::USER_TYPE_ADMIN];

        $groupIdRaw = $request->get('group_id', 'all');
        $groupIdStr = $this->parseScalarString($groupIdRaw, '');
        if ($groupIdStr !== 'all') {
            $parsedGroupId = $this->parseNonNegativeInt($groupIdRaw);
            if ($parsedGroupId === null) {
                return self::createReturn(false, [], '分组参数非法');
            }
            $where[] = ['group_id', '=', $parsedGroupId];
        }

        $limit = PaginationHelper::normalizeLimit($request->get('limit', 10), 10);
        $page = PaginationHelper::normalizePage($request->get('page', 1), 1);
        $file_list = AttachmentModel::where($where)
            ->visible(['aid', 'filename', 'filepath', 'fileurl', 'filethumb', 'filesize', 'create_time'])
            ->order('aid', 'DESC')
            ->paginate([
                'list_rows' => $limit,
                'page' => $page,
            ]);

        $setting = compact('module');

        return self::createReturn(true, compact('file_list', 'setting'), 'ok');
    }

    /**
     * 删除附件分组（事务内同步重置归属后台附件的 group_id = 0）
     *
     * @param Request $request
     *
     * @return array|\think\response\Json
     */
    function delGalleryGroup(Request $request)
    {
        if (!self::isStrictHttpMethod('POST', $request)) {
            return self::returnMethodNotAllowedJson('POST');
        }
        $groupId = $this->parsePositiveInt($request->post('group_id', ''));
        if ($groupId === null) {
            return self::createReturn(false, [], '分组参数非法');
        }
        $attachmentGroupModel = AttachmentGroupModel::where('group_id', $groupId)
            ->findOrEmpty();
        if ($attachmentGroupModel->isEmpty()) {
            return self::createReturn(false, [], '未找到相应记录');
        }

        Db::startTrans();
        try {
            if (!$attachmentGroupModel->delete()) {
                Db::rollback();
                return self::createReturn(false, [], '数据未删除');
            }
            AttachmentModel::where('group_id', $groupId)
                ->where('user_type', AttachmentModel::USER_TYPE_ADMIN)
                ->update([
                    'group_id' => 0,
                    'update_time' => time(),
                ]);
            Db::commit();
            return self::createReturn(true, [], '删除成功');
        } catch (\Throwable $e) {
            Db::rollback();
            return self::createReturn(false, [], '删除失败');
        }
    }

    /**
     * 编辑附件分组
     *
     * @param Request $request
     *
     * @return array|\think\response\Json
     */
    function editGalleryGroup(Request $request)
    {
        if (!self::isStrictHttpMethod('POST', $request)) {
            return self::returnMethodNotAllowedJson('POST');
        }
        $groupId = $this->parsePositiveInt($request->post('group_id', ''));
        if ($groupId === null) {
            return self::createReturn(false, [], '分组参数非法');
        }
        $groupName = $this->parseGroupName($request->post('group_name', ''));
        if ($groupName === null) {
            return self::createReturn(false, [], '分组名称不能为空且长度不能超过' . self::MAX_GROUP_NAME_LENGTH . '个字符');
        }

        $attachmentGroupModel = AttachmentGroupModel::where('group_id', $groupId)
            ->findOrEmpty();
        if ($attachmentGroupModel->isEmpty()) {
            return self::createReturn(false, [], '未找到相应记录');
        }

        $attachmentGroupModel->group_name = $groupName;
        if ($attachmentGroupModel->save()) {
            return self::createReturn(true, [], '更新成功');
        }

        return self::createReturn(false, [], '数据未更新');
    }

    /**
     * 新增附件分组
     *
     * @param Request $request
     *
     * @return array|\think\response\Json
     */
    function addGalleryGroup(Request $request)
    {
        if (!self::isStrictHttpMethod('POST', $request)) {
            return self::returnMethodNotAllowedJson('POST');
        }
        $groupName = $this->parseGroupName($request->post('group_name', ''));
        if ($groupName === null) {
            return self::createReturn(false, [], '分组名称不能为空且长度不能超过' . self::MAX_GROUP_NAME_LENGTH . '个字符');
        }
        $groupType = $this->normalizeModule(
            $this->parseScalarString($request->post('group_type', AttachmentGroupModel::TYPE_IMAGE), AttachmentGroupModel::TYPE_IMAGE)
        );

        $attachmentGroupModel = new AttachmentGroupModel();
        $attachmentGroupModel->group_name = $groupName;
        $attachmentGroupModel->group_type = $groupType;
        if ($attachmentGroupModel->save()) {
            return self::createReturn(true, [], '创建成功');
        }

        return self::createReturn(false, [], '创建失败');
    }

    /**
     * 获取文件分组
     *
     * @param Request $request
     *
     * @return array
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     * @throws \think\db\exception\DataNotFoundException
     */
    function getGalleryGroup(Request $request)
    {
        // 分组类型，默认是图片
        $groupType = $this->normalizeModule(
            $this->parseScalarString($request->get('group_type', AttachmentGroupModel::TYPE_IMAGE), AttachmentGroupModel::TYPE_IMAGE)
        );
        $lists = AttachmentGroupModel::where('group_type', $groupType)
            ->field(['group_id', 'group_name'])
            ->order('sort', 'DESC')
            ->select();

        return self::createReturn(true, $lists, 'ok');
    }
}
