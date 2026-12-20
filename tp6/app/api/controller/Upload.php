<?php

declare(strict_types=1);

namespace app\api\controller;

use think\facade\Event;
use think\response\Json;

use app\common\model\upload\AttachmentModel;
use app\common\service\upload\UploadService;

/**
 * 持上传专用 JWT 的公共上传接口。
 */
class Upload extends BaseApi
{
    protected $jwtScene = 'upload';
    protected $jwtPurpose = 'upload';

    /**
     * 安全读取字符串请求参数（拒绝数组/对象导致 strict_types 下 TypeError）
     *
     * @param string $name    参数名
     * @param string $default 默认值
     * @return string
     */
    protected function readStringParam(string $name, string $default = ''): string
    {
        $value = request()->param($name, $default);
        if (!is_scalar($value)) {
            return $default;
        }
        return (string) $value;
    }

    /**
     * 安全读取整型请求参数
     *
     * @param string $name    参数名
     * @param int    $default 默认值
     * @return int
     */
    protected function readIntParam(string $name, int $default = 0): int
    {
        $value = request()->param($name, $default);
        if (!is_scalar($value) || !is_numeric($value)) {
            return $default;
        }
        return intval($value);
    }

    /**
     * 构造上传服务实例（便于测试子类覆写以隔离外部云存储网络调用）
     *
     * @param string $driver 存储驱动名称
     * @return UploadService
     */
    protected function createUploadService(string $driver): UploadService
    {
        return new UploadService($driver);
    }

    /**
     * 根据直传凭证计算票据有效期（秒）
     *
     * @param array $credential 直传凭证数据
     * @return int
     */
    protected function resolveTicketTtl(array $credential): int
    {
        $ttl = UploadService::DIRECT_UPLOAD_TICKET_DEFAULT_TTL;
        if (!empty($credential['expireTime']) && is_numeric($credential['expireTime'])) {
            $ttl = intval($credential['expireTime']) - time();
        } elseif (!empty($credential['expiration']) && is_string($credential['expiration'])) {
            $ts = strtotime($credential['expiration']);
            if ($ts !== false) {
                $ttl = $ts - time();
            }
        }

        if ($ttl < 60) {
            return 60;
        }
        return min($ttl, 7200);
    }

    /**
     * 获取前台上传配置
     * 前端可通过此接口获取允许的文件后缀和大小限制
     *
     * @return Json
     */
    function getUploadConfig(): Json
    {
        $config = UploadService::getUploadConfig();
        return json(self::createReturn(true, $config));
    }

    /**
     * 统一上传接口（自动判断文件类型）
     *
     * @return Json
     */
    function upload(): Json
    {
        $driverParam = trim($this->readStringParam('driver', ''));
        $resolvedDriver = UploadService::resolveDriverName($driverParam);
        if ($resolvedDriver === null) {
            return json(self::createReturn(false, null, '不支持的存储驱动'));
        }

        $uploadService = $this->createUploadService($resolvedDriver);

        // 设置私有读
        $isPrivate = $this->readIntParam('is_private', 0);
        $uploadService->isPrivate = $isPrivate === 1;

        // 从 JWT 中获取用户信息
        $authorization = request()->authorization ?? [];
        $userId = intval($authorization['uid'] ?? 0);
        $userType = trim((string) ($authorization['user_type'] ?? 'user')) ?: 'user';

        $attachmentModel = $uploadService->uploadAny(0, $userId, $userType);
        if (!$attachmentModel) {
            return json(self::createReturn(false, null, $uploadService->getError()));
        }

        $attachmentModelResult = AttachmentModel::where('aid', $attachmentModel->aid)
            ->visible(['aid', 'filename', 'module', 'fileurl', 'filethumb'])
            ->find();

        return json(self::createReturn(true, $attachmentModelResult));
    }

    /**
     * 本地直传（仅上传不保存附件记录，并签发一次性服务端直传票据）
     *
     * @return Json
     */
    function uploadLocalDirect(): Json
    {
        $isPrivate = $this->readIntParam('is_private', 0);
        $module = trim($this->readStringParam('module', ''));
        if ($module !== '' && !UploadService::isAllowedModule($module)) {
            $module = '';
        }

        $authorization = request()->authorization ?? [];
        $userId = intval($authorization['uid'] ?? 0);
        $userType = trim((string) ($authorization['user_type'] ?? 'user'));
        if ($userId <= 0 || $userType === '') {
            return json(self::createReturn(false, null, '未获取到有效上传身份'));
        }

        $uploadService = $this->createUploadService(AttachmentModel::DRIVER_LOCAL);
        $uploadService->setIsPrivate($isPrivate === 1);

        $result = $uploadService->uploadDirectOnly($userId, $userType, $module);
        if (!$result) {
            return json(self::createReturn(false, null, $uploadService->getError()));
        }

        try {
            $result['upload_ticket'] = UploadService::issueDirectUploadTicket(
                $userId,
                $userType,
                (string) ($result['driver'] ?? AttachmentModel::DRIVER_LOCAL),
                (string) ($result['filepath'] ?? ''),
                (string) ($result['module'] ?? '')
            );
        } catch (\Throwable $e) {
            return json(self::createReturn(false, null, '签发直传票据失败'));
        }

        return json(self::createReturn(true, $result));
    }

    /**
     * 获取直传凭证
     * 用于客户端直传到云存储（阿里云 OSS、七牛云等）或本地直传
     *
     * @return Json
     */
    function getDirectUploadCredential(): Json
    {
        $filename = trim($this->readStringParam('filename', ''));
        if ($filename === '') {
            return json(self::createReturn(false, null, '参数不完整'));
        }

        $fileext = UploadService::normalizeFileExt('', $filename);
        if ($fileext === '') {
            return json(self::createReturn(false, null, '无法识别文件后缀'));
        }
        $authorization = request()->authorization ?? [];
        $userId = intval($authorization['uid'] ?? 0);
        $userType = trim((string) ($authorization['user_type'] ?? 'user'));
        if (!UploadService::isAllowedExtensionForUserType($fileext, $userType ?: 'user')) {
            return json(self::createReturn(false, null, '不支持上传该文件格式'));
        }
        if ($userId <= 0 || $userType === '') {
            return json(self::createReturn(false, null, '未获取到有效上传身份'));
        }

        $moduleParam = trim($this->readStringParam('module', ''));
        $module = UploadService::isAllowedModule($moduleParam)
            ? $moduleParam
            : UploadService::inferModuleByExt($fileext);

        $driverParam = trim($this->readStringParam('driver', ''));
        $resolvedDriver = UploadService::resolveDriverName($driverParam);
        if ($resolvedDriver === null) {
            return json(self::createReturn(false, null, '不支持的存储驱动'));
        }

        $uploadService = $this->createUploadService($resolvedDriver);

        if (!$uploadService->supportsDirectUpload()) {
            return json(self::createReturn(false, null, '当前存储驱动不支持直传'));
        }

        $credential = $uploadService->getUploadCredential($module, $filename, $fileext);
        if (empty($credential)) {
            return json(self::createReturn(false, null, '获取直传凭证失败'));
        }

        // 云存储驱动在凭证阶段已签发固定 object_key，立即绑定一次性服务端直传票据
        $objectKey = isset($credential['object_key']) && is_string($credential['object_key'])
            ? $credential['object_key']
            : '';
        if ($objectKey !== '') {
            if (!UploadService::isValidObjectPath($objectKey)) {
                return json(self::createReturn(false, null, '获取直传凭证失败'));
            }
            try {
                $credential['upload_ticket'] = UploadService::issueDirectUploadTicket(
                    $userId,
                    $userType,
                    $resolvedDriver,
                    $objectKey,
                    $module,
                    $this->resolveTicketTtl($credential)
                );
            } catch (\Throwable $e) {
                return json(self::createReturn(false, null, '签发直传票据失败'));
            }
        }

        return json(self::createReturn(true, $credential));
    }

    /**
     * 直传完成后记录附件信息
     * 客户端直传成功后调用此接口保存附件记录（强制校验并单次消费 upload_ticket）
     *
     * @return Json
     */
    function saveDirectUploadRecord(): Json
    {
        $filepath = $this->readStringParam('filepath', '');
        $filename = trim($this->readStringParam('filename', ''));
        $filesize = max(0, $this->readIntParam('filesize', 0));
        $uploadTicket = trim($this->readStringParam('upload_ticket', ''));
        $driverParam = trim($this->readStringParam('driver', ''));
        $moduleParam = trim($this->readStringParam('module', ''));
        $isPrivate = $this->readIntParam('is_private', 0);
        $groupId = max(0, $this->readIntParam('group_id', 0));

        if ($filepath === '' || $filename === '') {
            return json(self::createReturn(false, null, '参数不完整'));
        }

        if (!UploadService::isValidObjectPath($filepath)) {
            return json(self::createReturn(false, null, '文件路径非法'));
        }

        $fileext = UploadService::normalizeFileExt('', $filepath);
        if ($fileext === '') {
            $fileext = UploadService::normalizeFileExt('', $filename);
        }
        if ($fileext === '') {
            return json(self::createReturn(false, null, '无法识别文件后缀'));
        }

        $authorization = request()->authorization ?? [];
        $userId = intval($authorization['uid'] ?? 0);
        $userType = trim((string) ($authorization['user_type'] ?? 'user'));

        $nameExt = UploadService::normalizeFileExt('', $filename);
        if (!UploadService::isAllowedExtensionForUserType($fileext, $userType ?: 'user')
            || ($nameExt !== '' && !UploadService::isAllowedExtensionForUserType($nameExt, $userType ?: 'user'))
        ) {
            return json(self::createReturn(false, null, '不支持上传该文件格式'));
        }

        if ($userId <= 0 || $userType === '') {
            return json(self::createReturn(false, null, '未获取到有效上传身份'));
        }

        if ($driverParam !== '' && !UploadService::isSupportedDriver($driverParam)) {
            return json(self::createReturn(false, null, '不支持的存储驱动'));
        }

        if ($moduleParam !== '' && !UploadService::isAllowedModule($moduleParam)) {
            return json(self::createReturn(false, null, '非法的上传模块'));
        }

        if ($uploadTicket === '') {
            return json(self::createReturn(false, null, '缺少直传票据'));
        }

        // 先读取票据并校验归属，未通过时绝不删除票据（防止他人试探导致合法票据失效）
        $ticketPayload = UploadService::inspectDirectUploadTicket($uploadTicket);
        if ($ticketPayload === null) {
            return json(self::createReturn(false, null, '上传凭证无效或已过期'));
        }

        $resolvedDriver = $driverParam !== ''
            ? $driverParam
            : trim((string) ($ticketPayload['driver'] ?? ''));
        if (!UploadService::isSupportedDriver($resolvedDriver)) {
            return json(self::createReturn(false, null, '不支持的存储驱动'));
        }

        $module = $moduleParam !== ''
            ? $moduleParam
            : trim((string) ($ticketPayload['module'] ?? ''));
        if (!UploadService::isAllowedModule($module)) {
            return json(self::createReturn(false, null, '非法的上传模块'));
        }

        if (!UploadService::verifyDirectUploadTicketPayload(
            $ticketPayload,
            $userId,
            $userType,
            $resolvedDriver,
            $filepath,
            $module
        )) {
            return json(self::createReturn(false, null, '上传凭证校验失败'));
        }

        // 防止跨用户碰撞同一存储路径
        $existingAny = AttachmentModel::where('driver', $resolvedDriver)
            ->where('filepath', $filepath)
            ->find();
        if (!empty($existingAny)
            && ((int) $existingAny->user_id !== $userId || (string) $existingAny->user_type !== $userType)
        ) {
            return json(self::createReturn(false, null, '无权操作该文件'));
        }

        // 核验对象在目标存储中真实存在后再消费票据并签发访问链接
        $uploadService = $this->createUploadService($resolvedDriver);
        if (!$uploadService->fileExists($filepath)) {
            return json(self::createReturn(false, null, '上传文件不存在，请重新上传'));
        }

        // 单次消费票据，防止重放与并发重复入库
        $consumedPayload = UploadService::consumeDirectUploadTicket($uploadTicket);
        if ($consumedPayload === null
            || !UploadService::verifyDirectUploadTicketPayload(
                $consumedPayload,
                $userId,
                $userType,
                $resolvedDriver,
                $filepath,
                $module
            )
        ) {
            return json(self::createReturn(false, null, '上传凭证无效或已过期'));
        }

        $fileurl = $uploadService->getFileUrl($filepath, $isPrivate === 1);

        if (!empty($existingAny)) {
            return json(self::createReturn(true, [
                'aid' => $existingAny->aid,
                'filename' => $existingAny->filename,
                'fileurl' => $existingAny->fileurl,
                'filethumb' => $existingAny->filethumb,
            ]));
        }

        $attachmentModel = new AttachmentModel();
        $attachmentModel->user_id = $userId;
        $attachmentModel->user_type = $userType;
        $attachmentModel->group_id = $groupId;
        $attachmentModel->module = $module;
        $attachmentModel->filename = $filename;
        $attachmentModel->filepath = $filepath;
        $attachmentModel->fileurl = $fileurl;
        $attachmentModel->filesize = $filesize;
        $attachmentModel->fileext = $fileext;
        $attachmentModel->is_private = $isPrivate === 1;
        $attachmentModel->create_time = time();
        $attachmentModel->update_time = time();
        $attachmentModel->upload_ip = request()->ip();
        $attachmentModel->hash = md5($filepath);

        // 设置缩略图
        $filethumbArray = UploadService::FILE_THUMB_ARRAY;
        if ($module == AttachmentModel::MODULE_IMAGE) {
            $attachmentModel->filethumb = $filepath;
        } elseif ($module == AttachmentModel::MODULE_VIDEO) {
            $attachmentModel->filethumb = $filethumbArray['video'];
        } else {
            $attachmentModel->filethumb = $filethumbArray[$fileext] ?? $filethumbArray['file'];
        }

        // 设置经白名单及票据双重校验的存储驱动
        $attachmentModel->driver = $resolvedDriver;

        if (!$attachmentModel->save()) {
            return json(self::createReturn(false, null, '保存记录失败'));
        }

        Event::trigger('UploadRecorded', [
            'aid' => $attachmentModel->aid,
            'user_id' => intval($attachmentModel->user_id),
            'user_type' => (string) $attachmentModel->user_type,
            'driver' => (string) $attachmentModel->driver,
            'module' => (string) $attachmentModel->module,
            'filepath' => (string) $attachmentModel->filepath,
            'fileurl' => (string) $attachmentModel->fileurl,
            'is_private' => intval($attachmentModel->is_private),
            'upload_time' => intval($attachmentModel->create_time),
        ]);

        return json(self::createReturn(true, [
            'aid' => $attachmentModel->aid,
            'filename' => $attachmentModel->filename,
            'fileurl' => $attachmentModel->fileurl,
            'filethumb' => $attachmentModel->filethumb,
        ]));
    }
}
