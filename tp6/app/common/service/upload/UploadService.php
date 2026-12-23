<?php

/**
 * 上传服务
 */

namespace app\common\service\upload;

use think\exception\ValidateException;
use think\facade\Cache;

use app\common\libs\upload\AliyunDriver;
use app\common\libs\upload\LocalDriver;
use app\common\libs\upload\QiniuDriver;
use app\common\libs\upload\UploadDriver;
use app\common\model\ConfigModel;
use app\common\model\upload\AttachmentModel;
use app\common\service\BaseService;

class UploadService extends BaseService
{
    public bool $isPrivate = false;

    protected UploadDriver $driver;
    protected string $driverName = 'Local';  // 当前使用的驱动名称

    public const ALLOWED_DRIVERS = [
        AttachmentModel::DRIVER_LOCAL,
        AttachmentModel::DRIVER_ALIYUN,
        AttachmentModel::DRIVER_QINIU,
    ];

    public const ALLOWED_MODULES = [
        AttachmentModel::MODULE_IMAGE,
        AttachmentModel::MODULE_VIDEO,
        AttachmentModel::MODULE_FILE,
    ];

    public const DEFAULT_MAX_FILE_SIZE_KB = 10240;

    public const DIRECT_UPLOAD_TICKET_PREFIX = 'direct_upload_ticket:';
    public const DIRECT_UPLOAD_TICKET_DEFAULT_TTL = 3600;

    private array $uploadDrivers = [
        'Local' => LocalDriver::class,
        'Aliyun' => AliyunDriver::class,
        'Qiniu' => QiniuDriver::class,
    ];

    const FILE_THUMB_ARRAY = [
        'pdf' => '/statics/admin/upload/pdf.png',
        'ppt' => '/statics/admin/upload/ppt.png',
        'pptx' => '/statics/admin/upload/ppt.png',
        'doc' => '/statics/admin/upload/doc.png',
        'docx' => '/statics/admin/upload/doc.png',
        'xls' => '/statics/admin/upload/xls.png',
        'xlsx' => '/statics/admin/upload/xls.png',
        'file' => '/statics/admin/upload/file.png',
        'video' => '/statics/admin/upload/video.png'
    ];

    public function __construct(string $driver = '')
    {
        $config = ConfigModel::getConfigs();
        $candidate = $driver ?: ($config['attachment_driver'] ?? AttachmentModel::DRIVER_LOCAL);
        if (!isset($this->uploadDrivers[$candidate])) {
            $candidate = AttachmentModel::DRIVER_LOCAL;
        }
        $this->driverName = $candidate;
        $driverClass = $this->uploadDrivers[$this->driverName];
        $this->driver = new $driverClass($config);
    }

    /**
     * 获取当前生效的存储驱动名称
     *
     * @return string
     */
    public function getDriverName(): string
    {
        return $this->driverName;
    }

    /**
     * 校验存储驱动名称是否在白名单内
     *
     * @param string $driver 驱动名称
     * @return bool
     */
    public static function isSupportedDriver(string $driver): bool
    {
        return in_array($driver, self::ALLOWED_DRIVERS, true);
    }

    /**
     * 解析并校验目标存储驱动名称；非法驱动返回 null
     *
     * @param string $driver 请求传入的驱动名称，留空则读取系统默认配置
     * @return string|null
     */
    public static function resolveDriverName(string $driver = ''): ?string
    {
        $trimmed = trim($driver);
        if ($trimmed !== '') {
            return self::isSupportedDriver($trimmed) ? $trimmed : null;
        }

        $config = ConfigModel::getConfigs();
        $configured = trim((string) ($config['attachment_driver'] ?? AttachmentModel::DRIVER_LOCAL));
        if ($configured === '') {
            $configured = AttachmentModel::DRIVER_LOCAL;
        }

        return self::isSupportedDriver($configured) ? $configured : null;
    }

    /**
     * 校验上传模块是否在白名单内
     *
     * @param string $module 上传模块
     * @return bool
     */
    public static function isAllowedModule(string $module): bool
    {
        return in_array($module, self::ALLOWED_MODULES, true);
    }

    /**
     * 校验对象存储路径是否合法（拒绝路径遍历、前导/尾部斜杠、反斜杠、控制字符及非法字符）
     *
     * @param string $filepath 对象路径
     * @return bool
     */
    public static function isValidObjectPath(string $filepath): bool
    {
        if ($filepath === '' || strlen($filepath) > 512) {
            return false;
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $filepath) === 1) {
            return false;
        }
        if (strpos($filepath, '\\') !== false || strpos($filepath, '//') !== false) {
            return false;
        }
        if ($filepath[0] === '/' || substr($filepath, -1) === '/') {
            return false;
        }
        if (strpos($filepath, '..') !== false) {
            return false;
        }
        if (preg_match('/^[A-Za-z0-9_\/.\-]+$/', $filepath) !== 1) {
            return false;
        }

        $segments = explode('/', $filepath);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    /**
     * 校验直传票据格式
     *
     * @param string $ticket 直传票据
     * @return bool
     */
    public static function isValidDirectUploadTicketFormat(string $ticket): bool
    {
        return preg_match('/^[a-f0-9]{64}$/', $ticket) === 1;
    }

    /**
     * 签发一次性服务端直传票据，将上传归属与对象元数据绑定在服务端缓存中
     *
     * @param int    $userId   上传者 ID
     * @param string $userType 上传者类型（admin / user）
     * @param string $driver   存储驱动名称
     * @param string $filepath 服务端签发的对象路径
     * @param string $module   上传模块（image / video / file）
     * @param int    $ttl      有效期（秒）
     * @return string 一次性直传票据
     */
    public static function issueDirectUploadTicket(
        int $userId,
        string $userType,
        string $driver,
        string $filepath,
        string $module,
        int $ttl = self::DIRECT_UPLOAD_TICKET_DEFAULT_TTL
    ): string {
        $userType = trim($userType);
        if ($userId <= 0 || $userType === '') {
            throw new \InvalidArgumentException('直传票据缺少有效上传身份');
        }
        if (!self::isSupportedDriver($driver)) {
            throw new \InvalidArgumentException('不支持的存储驱动');
        }
        if (!self::isValidObjectPath($filepath)) {
            throw new \InvalidArgumentException('非法的对象路径');
        }
        if (!self::isAllowedModule($module)) {
            throw new \InvalidArgumentException('非法的上传模块');
        }

        $effectiveTtl = $ttl > 0 ? min($ttl, 7200) : self::DIRECT_UPLOAD_TICKET_DEFAULT_TTL;
        $ticket = bin2hex(random_bytes(32));
        $payload = [
            'user_id'   => $userId,
            'user_type' => $userType,
            'driver'    => $driver,
            'filepath'  => $filepath,
            'module'    => $module,
            'issued_at' => time(),
        ];

        $saved = Cache::set(self::DIRECT_UPLOAD_TICKET_PREFIX . $ticket, $payload, $effectiveTtl);
        if (!$saved) {
            throw new \RuntimeException('签发直传票据失败');
        }

        return $ticket;
    }

    /**
     * 读取直传票据内容（不消费）
     *
     * @param string $ticket 直传票据
     * @return array|null
     */
    public static function inspectDirectUploadTicket(string $ticket): ?array
    {
        if (!self::isValidDirectUploadTicketFormat($ticket)) {
            return null;
        }
        $payload = Cache::get(self::DIRECT_UPLOAD_TICKET_PREFIX . $ticket);
        return is_array($payload) ? $payload : null;
    }

    /**
     * 单次原子消费直传票据（先读取载荷，再以底层 delete 返回值作为唯一消费权判定）
     *
     * ThinkPHP 默认 Cache::pull() 为 get + delete 两步且忽略 delete 返回值，高并发下存在重复消费窗口；
     * File 驱动的 unlink() 与 Redis 驱动的 DEL 命令在并发下仅对成功删除的那一个调用返回 true，
     * 据此确保同一票据仅允许单个请求取得消费权。
     *
     * @param string $ticket 直传票据
     * @return array|null
     */
    public static function consumeDirectUploadTicket(string $ticket): ?array
    {
        if (!self::isValidDirectUploadTicketFormat($ticket)) {
            return null;
        }
        $cacheKey = self::DIRECT_UPLOAD_TICKET_PREFIX . $ticket;
        $payload = Cache::get($cacheKey);
        if (!is_array($payload)) {
            return null;
        }

        try {
            $deleted = @Cache::delete($cacheKey);
        } catch (\Throwable $e) {
            $deleted = false;
        }

        if ($deleted !== true) {
            return null;
        }

        return $payload;
    }

    /**
     * 校验直传票据载荷是否与当前用户和请求元数据完全一致
     *
     * @param array  $payload  服务端缓存票据载荷
     * @param int    $userId   当前认证用户 ID
     * @param string $userType 当前认证用户类型
     * @param string $driver   存储驱动名称
     * @param string $filepath 对象路径
     * @param string $module   上传模块
     * @return bool
     */
    public static function verifyDirectUploadTicketPayload(
        array $payload,
        int $userId,
        string $userType,
        string $driver,
        string $filepath,
        string $module
    ): bool {
        if ($userId <= 0 || trim($userType) === '') {
            return false;
        }
        if (!isset($payload['user_id'], $payload['user_type'], $payload['driver'], $payload['filepath'], $payload['module'])) {
            return false;
        }

        return (int) $payload['user_id'] === $userId
            && (string) $payload['user_type'] === $userType
            && (string) $payload['driver'] === $driver
            && (string) $payload['filepath'] === $filepath
            && (string) $payload['module'] === $module;
    }

    // 图片后缀（禁止 SVG 以防范存储型 XSS）
    const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'ico'];
    // 禁止上传的危险脚本/主动内容扩展名
    const BLOCKED_EXTENSIONS = ['svg', 'svgz', 'html', 'htm', 'xhtml', 'shtml', 'xml', 'xsl', 'xslt', 'js', 'mjs', 'php', 'phtml', 'phar', 'asp', 'aspx', 'jsp'];
    // 视频后缀
    const VIDEO_EXTENSIONS = ['mp4', 'avi', 'mov', 'wmv', 'flv', 'mkv', 'webm', 'm4v', '3gp'];

    /**
     * 根据上传模块、扩展名与文件访问 URL 解析统一缩略图地址
     *
     * 图片统一返回完整 $fileurl，视频与普通文件返回内置图标路径，
     * 消除服务端直传与客户端直传记录保存间的语义分裂。
     *
     * @param string $module  上传模块（image / video / file）
     * @param string $fileext 文件扩展名
     * @param string $fileurl 完整文件访问 URL
     * @return string
     */
    public static function resolveFileThumb(string $module, string $fileext, string $fileurl): string
    {
        if ($module === AttachmentModel::MODULE_IMAGE) {
            return $fileurl;
        }
        if ($module === AttachmentModel::MODULE_VIDEO) {
            return self::FILE_THUMB_ARRAY['video'];
        }
        $normalizedExt = self::normalizeFileExt($fileext);
        return self::FILE_THUMB_ARRAY[$normalizedExt] ?? self::FILE_THUMB_ARRAY['file'];
    }

    /**
     * 统一上传文件（自动判断类型）
     * @return AttachmentModel|false
     */
    public function uploadAny(int $groupId = 0, int $userId = 0, string $userType = '')
    {
        try {
            $file = request()->file('file');
            throw_if(!$file, new \Exception('未选择文件或文件过大'));

            $fileext = self::normalizeFileExt($file->getOriginalExtension());
            $module = self::inferModuleByExt($fileext);

            $attachmentModel = new AttachmentModel();
            $attachmentModel->user_type = $userType;
            $attachmentModel->user_id = $userId;
            $attachmentModel->group_id = $groupId;
            $attachmentModel->module = $module;

            if (!$this->upload($attachmentModel)) {
                return false;
            }

            // 自动设置缩略图
            $attachmentModel->filethumb = self::resolveFileThumb(
                $module,
                $fileext,
                (string) $attachmentModel->getData('fileurl')
            );

            $attachmentModel->save();

            return $attachmentModel;
        } catch (\Exception $exception) {
            $this->setError($exception->getMessage());
            return false;
        }
    }

    /**
     * 仅上传文件（不保存附件记录）
     * @return array|false
     */
    public function uploadDirectOnly(int $userId = 0, string $userType = '', string $module = '')
    {
        try {
            $file = request()->file('file');
            throw_if(!$file, new \Exception('未选择文件或文件过大'));

            $fileext = self::normalizeFileExt($file->getOriginalExtension());
            if (empty($fileext)) {
                throw new \Exception('无法识别文件后缀');
            }

            $module = trim($module);
            if ($module === '' || !self::isAllowedModule($module)) {
                $module = self::inferModuleByExt($fileext);
            }

            $attachmentModel = new AttachmentModel();
            $attachmentModel->user_type = $userType;
            $attachmentModel->user_id = $userId;
            $attachmentModel->group_id = 0;
            $attachmentModel->module = $module;

            if (!$this->upload($attachmentModel)) {
                return false;
            }

            return [
                'driver' => $attachmentModel->driver,
                'module' => $attachmentModel->module,
                'filename' => $attachmentModel->filename,
                'filesize' => intval($attachmentModel->filesize),
                'fileext' => $attachmentModel->fileext,
                'filepath' => $attachmentModel->filepath,
                'fileurl' => $attachmentModel->fileurl,
                'is_private' => intval($attachmentModel->is_private),
            ];
        } catch (\Exception $exception) {
            $this->setError($exception->getMessage());
            return false;
        }
    }

    /**
     * 获取前台上传配置
     * @return array
     */
    public static function getUploadConfig(): array
    {
        $config = ConfigModel::getConfigs();
        $maxSize = intdiv(self::resolveMaxFileSizeBytes(AttachmentModel::USER_TYPE_USER), 1024); // KB
        $allowExtStr = $config['qtuploadallowext'] ?? 'jpg|png|gif';
        $allowExt = self::filterAllowedExtensions(explode('|', $allowExtStr));

        return [
            'max_size' => $maxSize,
            'max_size_bytes' => $maxSize * 1024,
            'allow_ext' => $allowExt,
            'allow_ext_str' => join('|', $allowExt),
        ];
    }

    /**
     * 解析指定用户类型的单文件大小上限（字节），配置缺失或非法时回退默认值
     *
     * @param string $userType 用户类型（admin / user）
     * @return int
     */
    public static function resolveMaxFileSizeBytes(string $userType): int
    {
        $config = ConfigModel::getConfigs();
        $key = $userType === AttachmentModel::USER_TYPE_ADMIN ? 'uploadmaxsize' : 'qtuploadmaxsize';
        $value = $config[$key] ?? null;

        $sizeKb = null;
        if (is_int($value)) {
            $sizeKb = $value;
        } elseif (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed !== '' && ctype_digit($trimmed)) {
                $normalized = ltrim($trimmed, '0');
                if ($normalized !== '') {
                    $parsed = filter_var($normalized, FILTER_VALIDATE_INT);
                    if (is_int($parsed)) {
                        $sizeKb = $parsed;
                    }
                }
            }
        }

        if (is_int($sizeKb) && $sizeKb > 0 && $sizeKb <= intdiv(PHP_INT_MAX, 1024)) {
            return $sizeKb * 1024;
        }

        return self::DEFAULT_MAX_FILE_SIZE_KB * 1024;
    }

    /**
     * 判断文件后缀是否属于禁止上传的危险类型或包含非法字符
     */
    public static function isBlockedExtension(string $fileext): bool
    {
        $normalized = self::normalizeFileExt($fileext);
        if ($normalized === '') {
            return false;
        }
        if (preg_match('/^[a-z0-9]{1,16}$/', $normalized) !== 1) {
            return true;
        }
        return in_array($normalized, self::BLOCKED_EXTENSIONS, true);
    }

    /**
     * 校验指定用户类型是否允许上传该扩展名（同时拦截危险扩展名）
     *
     * @param string $fileext  文件扩展名
     * @param string $userType 用户类型（admin / user）
     * @return bool
     */
    public static function isAllowedExtensionForUserType(string $fileext, string $userType = 'user'): bool
    {
        $normalized = self::normalizeFileExt($fileext);
        if ($normalized === '' || self::isBlockedExtension($normalized)) {
            return false;
        }

        $config = ConfigModel::getConfigs();
        $rawAllowExt = (string) ($userType === AttachmentModel::USER_TYPE_ADMIN
            ? ($config['uploadallowext'] ?? '')
            : ($config['qtuploadallowext'] ?? 'jpg|png|gif'));
        $allowedExts = self::filterAllowedExtensions(explode('|', $rawAllowExt));

        return in_array($normalized, $allowedExts, true);
    }

    /**
     * 过滤扩展名列表中的危险类型并规范化
     *
     * @param array $extensions 扩展名列表
     * @return array
     */
    public static function filterAllowedExtensions(array $extensions): array
    {
        $result = [];
        foreach ($extensions as $ext) {
            $normalized = self::normalizeFileExt((string) $ext);
            if ($normalized === '' || self::isBlockedExtension($normalized)) {
                continue;
            }
            $result[$normalized] = true;
        }
        return array_keys($result);
    }

    /**
     * 清洗以 | 分隔的允许上传扩展名配置字符串
     */
    public static function sanitizeAllowExtString(string $allowExtStr): string
    {
        return implode('|', self::filterAllowedExtensions(explode('|', $allowExtStr)));
    }

    /**
     * 规范化文件后缀（统一为小写且不带点）
     */
    public static function normalizeFileExt(string $fileext = '', string $filename = ''): string
    {
        $ext = strtolower(ltrim(trim($fileext), '.'));
        if (!empty($ext)) {
            return $ext;
        }

        if (!empty($filename) && strpos($filename, '.') !== false) {
            return strtolower(trim(pathinfo($filename, PATHINFO_EXTENSION)));
        }

        return '';
    }

    /**
     * 根据后缀推断模块
     */
    public static function inferModuleByExt(string $fileext): string
    {
        $fileext = strtolower(trim($fileext));
        if (in_array($fileext, self::IMAGE_EXTENSIONS, true)) {
            return AttachmentModel::MODULE_IMAGE;
        }
        if (in_array($fileext, self::VIDEO_EXTENSIONS, true)) {
            return AttachmentModel::MODULE_VIDEO;
        }
        return AttachmentModel::MODULE_FILE;
    }

    /**
     * 统一文件上传操作
     */
    private function upload(AttachmentModel $attachmentModel): bool
    {
        $file = request()->file('file');
        throw_if(!$file, new \Exception('未选择文件或文件过大'));

        $attachmentModel->filename = $file->getOriginalName();
        $attachmentModel->filesize = $file->getSize();
        $attachmentModel->fileext = self::normalizeFileExt($file->getOriginalExtension(), $file->getOriginalName());
        if (self::isBlockedExtension($attachmentModel->fileext)) {
            $this->setError('不支持上传存在脚本风险的文件格式');
            return false;
        }
        $attachmentModel->create_time = time();
        $attachmentModel->update_time = time();
        $attachmentModel->upload_ip = request()->ip();
        $attachmentModel->is_private = $this->isPrivate;
        $attachmentModel->hash = $file->hash('md5');

        $config = ConfigModel::getConfigs();
        $attachmentModel->driver = $this->driverName;  // 使用实例中的驱动名称

        $maxFileSize = self::resolveMaxFileSizeBytes((string) $attachmentModel->user_type);
        $rawAllowExt = (string) ($attachmentModel->user_type == 'admin' ? ($config['uploadallowext'] ?? '') : ($config['qtuploadallowext'] ?? ''));
        $filteredAllowExts = self::filterAllowedExtensions(explode('|', $rawAllowExt));
        if (empty($filteredAllowExts)) {
            $this->setError('未配置有效的允许上传文件格式');
            return false;
        }
        $uploadAllowExt = implode(',', $filteredAllowExts);

        try {
            validate(['file' => "filesize:{$maxFileSize}|fileExt:{$uploadAllowExt}"])
                ->message([
                    'file.filesize' => '文件大小不能超过' . round($maxFileSize / 1024 / 1024, 1) . 'MB',
                    'file.fileExt' => '文件格式不对',
                ])
                ->check(request()->file());
        } catch (ValidateException $e) {
            $this->setError($e->getMessage());
            return false;
        }

        try {
            $this->driver->setIsPrivate($this->isPrivate);
            return $this->driver->upload($attachmentModel);
        } catch (\Exception $exception) {
            $this->setError($exception->getMessage());
            return false;
        }
    }

    /**
     * 获取文件 URL
     */
    public function getFileUrl(string $filePath, bool $isPrivate = false): string
    {
        if ($isPrivate) {
            return $this->driver->getPrivateUrl($filePath);
        }
        return $this->driver->getPublicUrl($filePath);
    }

    /**
     * 获取私有访问链接
     */
    public function getPrivateUrl(string $filePath): string
    {
        return $this->driver->getPrivateUrl($filePath);
    }

    /**
     * 删除文件
     */
    public function deleteFile(string $filePath): bool
    {
        return $this->driver->delete($filePath);
    }

    /**
     * 检查文件是否存在
     */
    public function fileExists(string $filePath): bool
    {
        return $this->driver->exists($filePath);
    }

    /**
     * 获取文件在存储端的真实字节大小
     *
     * @param string $filePath 文件路径
     * @return int|null
     */
    public function getFileSize(string $filePath): ?int
    {
        return $this->driver->getFileSize($filePath);
    }

    /**
     * 获取直传凭证
     */
    public function getUploadCredential(string $module = 'image', string $filename = '', string $fileext = '', int $maxFileSize = 0): array
    {
        return $this->driver->getUploadCredential($module, $filename, $fileext, $maxFileSize);
    }

    /**
     * 是否支持直传
     */
    public function supportsDirectUpload(): bool
    {
        return $this->driver->supportsDirectUpload();
    }

    /**
     * 设置私有读
     */
    public function setIsPrivate(bool $isPrivate): void
    {
        $this->isPrivate = $isPrivate;
        $this->driver->setIsPrivate($isPrivate);
    }
}
