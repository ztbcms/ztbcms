<?php

/**
 * 七牛云存储驱动
 */

namespace app\common\libs\upload;

use app\common\model\upload\AttachmentModel;
use app\common\service\upload\UploadService;
use Qiniu\Auth;
use Qiniu\Storage\UploadManager;
use Qiniu\Storage\BucketManager;
use think\facade\Cache;

class QiniuDriver extends UploadDriver
{
    protected string $accessKey;
    protected string $secretKey;
    protected string $bucket;
    protected string $domain;
    protected int $expireTime;
    protected ?Auth $auth = null;

    public function __construct(array $config)
    {
        parent::__construct($config);

        $this->accessKey = $config['attachment_qiniu_access_key'] ?? "";
        $this->secretKey = $config['attachment_qiniu_secret_key'] ?? "";
        $this->bucket = $config['attachment_qiniu_bucket'] ?? "";
        $this->domain = rtrim($config['attachment_qiniu_domain'] ?? "", '/');
        $expireTime = intval($config['attachment_qiniu_expire_time'] ?? 3600);
        $this->expireTime = $expireTime > 0 ? $expireTime : 3600;
        $this->isPrivate = intval($config['attachment_qiniu_privilege'] ?? "") == 2;
    }

    /**
     * 获取七牛认证对象
     */
    protected function getAuth(): Auth
    {
        if ($this->auth === null) {
            $this->auth = new Auth($this->accessKey, $this->secretKey);
        }
        return $this->auth;
    }

    /**
     * 上传文件
     */
    public function upload(AttachmentModel $attachmentModel): bool
    {
        try {
            $file = request()->file('file');
            $filePath = $file->getPath() . '/' . $file->getFilename();
            $key = $this->buildObjectKey(
                (string) $attachmentModel->module,
                (string) $attachmentModel->filename,
                (string) $attachmentModel->fileext
            );

            $token = $this->getAuth()->uploadToken($this->bucket);
            $uploadMgr = new UploadManager();

            list($ret, $err) = $uploadMgr->putFile($token, $key, $filePath);

            if ($err !== null) {
                throw new \Exception($err->message());
            }

            $attachmentModel->filepath = $key;
            $attachmentModel->fileurl = $this->domain . '/' . $key;

            return true;
        } catch (\Exception $e) {
            throw new \Exception($e->getMessage());
        }
    }

    /**
     * 删除文件
     */
    public function delete(string $filePath): bool
    {
        try {
            $bucketMgr = new BucketManager($this->getAuth());
            list($ret, $err) = $bucketMgr->delete($this->bucket, $filePath);
            return $err === null;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * 获取公开访问 URL
     */
    public function getPublicUrl(string $filePath): string
    {
        return $this->domain . '/' . $filePath;
    }

    /**
     * 获取私有访问 URL
     */
    public function getPrivateUrl(string $filePath, int $expireSeconds = 0): string
    {
        $expireTime = $expireSeconds > 0 ? $expireSeconds : ($this->expireTime > 0 ? $this->expireTime : 3600);
        $ext = UploadService::normalizeFileExt('', $filePath);
        $safeInlineExts = array_merge(UploadService::IMAGE_EXTENSIONS, UploadService::VIDEO_EXTENSIONS);
        $forceAttachment = !in_array($ext, $safeInlineExts, true);
        $cacheKey = ($forceAttachment ? 'qiniu_private_url_attach_' : 'qiniu_private_url_')
            . md5($this->bucket . '|' . $this->domain . '|' . $expireTime . '|' . $filePath);
        $privateUrl = Cache::get($cacheKey);

        if ($privateUrl) {
            return $privateUrl;
        }

        try {
            $baseUrl = $this->domain . '/' . ltrim($filePath, '/');
            if ($forceAttachment) {
                $separator = strpos($baseUrl, '?') === false ? '?' : '&';
                $baseUrl .= $separator . 'attname=' . rawurlencode(basename($filePath));
            }
            $privateUrl = $this->getAuth()->privateDownloadUrl($baseUrl, $expireTime);
            $cacheTtl = $expireTime > 600 ? ($expireTime - 600) : max(1, intdiv($expireTime, 2));
            Cache::set($cacheKey, $privateUrl, $cacheTtl);
            return $privateUrl;
        } catch (\Throwable $e) {
            return "";
        }
    }

    /**
     * 检查文件是否存在
     */
    public function exists(string $filePath): bool
    {
        try {
            $bucketMgr = new BucketManager($this->getAuth());
            list($fileInfo, $err) = $bucketMgr->stat($this->bucket, $filePath);
            return $err === null && !empty($fileInfo);
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * 获取七牛对象字节大小
     */
    public function getFileSize(string $filePath): ?int
    {
        if (trim($filePath) === '') {
            return null;
        }
        try {
            $bucketMgr = new BucketManager($this->getAuth());
            list($fileInfo, $err) = $bucketMgr->stat($this->bucket, $filePath);
            if ($err !== null || !is_array($fileInfo) || !array_key_exists('fsize', $fileInfo)) {
                return null;
            }
            return self::parseNonNegativeFileSize($fileInfo['fsize']);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 是否支持直传
     */
    public function supportsDirectUpload(): bool
    {
        return true;
    }

    /**
     * 构造七牛上传策略（可选附加 fsizeLimit 大小上限）
     *
     * @param string $objectKey   服务端核准的对象键
     * @param int    $maxFileSize 允许的最大文件字节数（0 表示不限制）
     * @return array
     */
    protected function buildUploadPolicy(string $objectKey, int $maxFileSize = 0): array
    {
        $policy = [
            'scope'    => $this->bucket . ':' . $objectKey,
            'deadline' => time() + $this->expireTime,
        ];
        if ($maxFileSize > 0) {
            $policy['fsizeLimit'] = $maxFileSize;
        }
        return $policy;
    }

    /**
     * 获取直传凭证（上传 Token）
     */
    public function getUploadCredential(string $module = 'file', string $filename = '', string $fileext = '', int $maxFileSize = 0): array
    {
        try {
            $objectKey = $this->buildObjectKey($module, $filename, $fileext);
            $fileDir = dirname($objectKey) . '/';
            $policy = $this->buildUploadPolicy($objectKey, $maxFileSize);

            $token = $this->getAuth()->uploadToken($this->bucket, $objectKey, $this->expireTime, $policy);

            // 通过 SDK 查询 bucket 对应区域的上传域名
            $config = new \Qiniu\Config();
            $config->useHTTPS = true;
            $config->useCdnDomains = true;
            $uploadUrl = $config->getUpHost($this->accessKey, $this->bucket);

            return [
                'driver' => 'Qiniu',
                'module' => $module,
                'fileext' => UploadService::normalizeFileExt($fileext, $filename),
                'file_dir' => $fileDir,
                'object_key' => $objectKey,
                'upload_url' => $uploadUrl,
                'domain' => $this->domain,
                'bucket' => $this->bucket,
                'token' => $token,
                'expireTime' => time() + $this->expireTime,
            ];
        } catch (\Throwable $e) {
            return [];
        }
    }
}
