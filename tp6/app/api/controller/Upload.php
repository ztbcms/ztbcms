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
     * 严格读取字符串请求参数（仅参数键缺失时使用默认值；显式 null/数组/对象/布尔置 $valid=false）
     *
     * @param string $name    参数名
     * @param string $default 默认值
     * @param bool   $valid   输出校验结果
     * @return string
     */
    protected function readStrictStringParam(string $name, string $default = '', bool &$valid = true): string
    {
        $params = request()->param(false);
        if (!is_array($params) || !array_key_exists($name, $params)) {
            return $default;
        }
        $value = $params[$name];
        if (!is_string($value) && !is_int($value)) {
            $valid = false;
            return '';
        }
        return (string) $value;
    }

    /**
     * 严格读取整型请求参数（仅参数键缺失时使用默认值；仅接受 int 或十进制整数字符串，拒绝 null/float/bool/空白）
     *
     * @param string $name    参数名
     * @param int    $default 默认值
     * @param bool   $valid   输出校验结果
     * @return int
     */
    protected function readStrictIntParam(string $name, int $default = 0, bool &$valid = true): int
    {
        $params = request()->param(false);
        if (!is_array($params) || !array_key_exists($name, $params)) {
            return $default;
        }
        $value = $params[$name];
        if (is_int($value)) {
            return $value;
        }
        if (!is_string($value)) {
            $valid = false;
            return 0;
        }
        $trimmed = trim($value);
        if ($trimmed === '' || preg_match('/^-?\d+$/', $trimmed) !== 1) {
            $valid = false;
            return 0;
        }
        $parsed = filter_var($trimmed, FILTER_VALIDATE_INT);
        if ($parsed === false) {
            $valid = false;
            return 0;
        }
        return $parsed;
    }

    /**
     * 安全归一化 JWT 上传身份
     *
     * 要求 uid 必须存在且为严格正整数（支持 int 或纯数字字符串）；
     * user_type 仅在键缺失时使用默认值，显式 null/空白/非字符串一律判定非法。
     *
     * @param string $defaultUserType 默认用户类型
     * @return array{uid: int, user_type: string}|null 格式非法时返回 null
     */
    protected function extractAuthIdentity(string $defaultUserType = ''): ?array
    {
        $authorization = request()->authorization ?? [];
        if (!is_array($authorization) || !array_key_exists('uid', $authorization)) {
            return null;
        }

        $rawUid = $authorization['uid'];
        if (is_int($rawUid)) {
            $userId = $rawUid;
        } elseif (is_string($rawUid)) {
            if ($rawUid === '' || preg_match('/^[1-9]\d*\z/', $rawUid) !== 1) {
                return null;
            }
            $parsedUid = filter_var($rawUid, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($parsedUid === false) {
                return null;
            }
            $userId = $parsedUid;
        } else {
            return null;
        }

        if ($userId <= 0) {
            return null;
        }

        $userType = $defaultUserType;
        if (array_key_exists('user_type', $authorization)) {
            $rawUserType = $authorization['user_type'];
            if (!is_string($rawUserType)) {
                return null;
            }
            $trimmedUserType = trim($rawUserType);
            if ($trimmedUserType === '') {
                return null;
            }
            $userType = $trimmedUserType;
        }

        return [
            'uid' => $userId,
            'user_type' => $userType,
        ];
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
    public function getUploadConfig(): Json
    {
        $config = UploadService::getUploadConfig();
        return json(self::createReturn(true, $config));
    }

    /**
     * 统一上传接口（自动判断文件类型）
     *
     * @return Json
     */
    public function upload(): Json
    {
        $valid = true;
        $driverParam = trim($this->readStrictStringParam('driver', '', $valid));
        $isPrivate = $this->readStrictIntParam('is_private', 0, $valid);
        if (!$valid) {
            return json(self::createReturn(false, null, '参数格式错误', 400));
        }

        $resolvedDriver = UploadService::resolveDriverName($driverParam);
        if ($resolvedDriver === null) {
            return json(self::createReturn(false, null, '不支持的存储驱动'));
        }

        // 从 JWT 中安全归一化用户信息
        $identity = $this->extractAuthIdentity('user');
        if ($identity === null) {
            return json(self::createReturn(false, null, '身份凭证格式错误', 400));
        }
        $userId = $identity['uid'];
        $userType = $identity['user_type'];

        $uploadService = $this->createUploadService($resolvedDriver);

        // 设置私有读
        $uploadService->isPrivate = $isPrivate === 1;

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
    public function uploadLocalDirect(): Json
    {
        $valid = true;
        $isPrivate = $this->readStrictIntParam('is_private', 0, $valid);
        $module = trim($this->readStrictStringParam('module', '', $valid));
        if (!$valid) {
            return json(self::createReturn(false, null, '参数格式错误', 400));
        }
        if ($module !== '' && !UploadService::isAllowedModule($module)) {
            $module = '';
        }

        $identity = $this->extractAuthIdentity('user');
        if ($identity === null) {
            return json(self::createReturn(false, null, '身份凭证格式错误', 400));
        }
        $userId = $identity['uid'];
        $userType = $identity['user_type'];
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
    public function getDirectUploadCredential(): Json
    {
        $valid = true;
        $filename = trim($this->readStrictStringParam('filename', '', $valid));
        $moduleParam = trim($this->readStrictStringParam('module', '', $valid));
        $driverParam = trim($this->readStrictStringParam('driver', '', $valid));
        if (!$valid) {
            return json(self::createReturn(false, null, '参数格式错误', 400));
        }
        if ($filename === '') {
            return json(self::createReturn(false, null, '参数不完整'));
        }

        $fileext = UploadService::normalizeFileExt('', $filename);
        if ($fileext === '') {
            return json(self::createReturn(false, null, '无法识别文件后缀'));
        }
        $identity = $this->extractAuthIdentity('user');
        if ($identity === null) {
            return json(self::createReturn(false, null, '身份凭证格式错误', 400));
        }
        $userId = $identity['uid'];
        $userType = $identity['user_type'];
        if (!UploadService::isAllowedExtensionForUserType($fileext, $userType ?: 'user')) {
            return json(self::createReturn(false, null, '不支持上传该文件格式'));
        }
        if ($userId <= 0 || $userType === '') {
            return json(self::createReturn(false, null, '未获取到有效上传身份'));
        }

        $module = UploadService::isAllowedModule($moduleParam)
            ? $moduleParam
            : UploadService::inferModuleByExt($fileext);

        $resolvedDriver = UploadService::resolveDriverName($driverParam);
        if ($resolvedDriver === null) {
            return json(self::createReturn(false, null, '不支持的存储驱动'));
        }

        $uploadService = $this->createUploadService($resolvedDriver);

        if (!$uploadService->supportsDirectUpload()) {
            return json(self::createReturn(false, null, '当前存储驱动不支持直传'));
        }

        $maxFileSize = UploadService::resolveMaxFileSizeBytes($userType);
        $credential = $uploadService->getUploadCredential($module, $filename, $fileext, $maxFileSize);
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
    public function saveDirectUploadRecord(): Json
    {
        $valid = true;
        $filepath = $this->readStrictStringParam('filepath', '', $valid);
        $filename = trim($this->readStrictStringParam('filename', '', $valid));
        $filesize = max(0, $this->readStrictIntParam('filesize', 0, $valid));
        $uploadTicket = trim($this->readStrictStringParam('upload_ticket', '', $valid));
        $driverParam = trim($this->readStrictStringParam('driver', '', $valid));
        $moduleParam = trim($this->readStrictStringParam('module', '', $valid));
        $isPrivate = $this->readStrictIntParam('is_private', 0, $valid);
        $groupId = max(0, $this->readStrictIntParam('group_id', 0, $valid));
        if (!$valid) {
            return json(self::createReturn(false, null, '参数格式错误', 400));
        }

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

        $identity = $this->extractAuthIdentity('user');
        if ($identity === null) {
            return json(self::createReturn(false, null, '身份凭证格式错误', 400));
        }
        $userId = $identity['uid'];
        $userType = $identity['user_type'];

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

        // 核验对象在目标存储中真实存在与真实大小后，再消费票据并签发访问链接
        $uploadService = $this->createUploadService($resolvedDriver);
        if (!$uploadService->fileExists($filepath)) {
            return json(self::createReturn(false, null, '上传文件不存在，请重新上传'));
        }

        $actualSize = $uploadService->getFileSize($filepath);
        if ($actualSize === null || $actualSize < 0) {
            return json(self::createReturn(false, null, '无法获取文件信息，请重试'));
        }

        $maxFileSize = UploadService::resolveMaxFileSizeBytes($userType);
        if ($actualSize > $maxFileSize) {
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
            if (empty($existingAny)) {
                $uploadService->deleteFile($filepath);
            }
            return json(self::createReturn(false, null, '文件大小不能超过' . round($maxFileSize / 1024 / 1024, 1) . 'MB'));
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
        $attachmentModel->filesize = $actualSize;
        $attachmentModel->fileext = $fileext;
        $attachmentModel->is_private = $isPrivate === 1;
        $attachmentModel->create_time = time();
        $attachmentModel->update_time = time();
        $attachmentModel->upload_ip = request()->ip();
        $attachmentModel->hash = md5($filepath);

        // 设置缩略图（与 UploadService::uploadAny() 保持一致）
        $attachmentModel->filethumb = UploadService::resolveFileThumb($module, $fileext, $fileurl);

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
