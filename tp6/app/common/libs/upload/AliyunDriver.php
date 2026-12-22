<?php

/**
 * 阿里云 OSS 存储驱动
 */

namespace app\common\libs\upload;

use AlibabaCloud\Client\AlibabaCloud;
use app\common\model\upload\AttachmentModel;
use app\common\service\upload\UploadService;
use OSS\Core\OssException;
use OSS\OssClient;
use think\facade\Cache;
use think\facade\Log;

class AliyunDriver extends UploadDriver
{
    protected string $accessKeyId;
    protected string $accessKeySecret;
    protected string $endpoint;
    protected string $clientEndpoint;
    protected string $bucket;
    protected int $expireTime;
    protected string $regionId;
    protected string $roleArn;

    public function __construct(array $config)
    {
        parent::__construct($config);

        $this->accessKeyId = $config['attachment_aliyun_key_id'] ?? "";
        $this->accessKeySecret = $config['attachment_aliyun_key_secret'] ?? "";
        $rawEndpoint = (string) ($config['attachment_aliyun_endpoint'] ?? "");
        $this->endpoint = self::normalizeEndpointHost($rawEndpoint);
        $this->clientEndpoint = self::buildClientEndpoint($rawEndpoint, $this->endpoint);
        $this->bucket = $config['attachment_aliyun_bucket'] ?? "";
        $this->isPrivate = intval($config['attachment_aliyun_privilege'] ?? "") == 2;
        $expireTime = intval($config['attachment_aliyun_expire_time'] ?? 3600);
        $this->expireTime = $expireTime > 0 ? $expireTime : 3600;
        $this->roleArn = $config['attachment_aliyun_sts_role_arn'] ?? "";
        $this->regionId = self::normalizeRegionId($rawEndpoint);
    }

    /**
     * 规范化 OSS endpoint 为 STS 可用的 RegionId
     *
     * 剥离协议头、路径、.aliyuncs.com 后缀、-internal 后缀与 oss- 前缀
     *
     * @param string $endpoint 原始 endpoint 配置
     * @return string
     */
    public static function normalizeRegionId(string $endpoint): string
    {
        $host = strtolower(self::normalizeEndpointHost($endpoint));
        if ($host === '') {
            return '';
        }
        $region = (string) preg_replace('/\.aliyuncs\.com$/i', '', $host);
        $region = (string) preg_replace('/-internal$/i', '', $region);
        $region = (string) preg_replace('/^oss-/i', '', $region);
        return $region;
    }

    /**
     * 构造供前端 OSS JS SDK 使用的 region 参数（保留 oss- 前缀）
     *
     * @param string $regionId 规范化后的 STS RegionId
     * @return string
     */
    public static function resolveOssSdkRegion(string $regionId): string
    {
        $trimmed = trim($regionId);
        if ($trimmed === '') {
            return '';
        }
        return strpos($trimmed, 'oss-') === 0 ? $trimmed : 'oss-' . $trimmed;
    }

    /**
     * 规范化 OSS endpoint 为纯主机名（剥离 http/https 协议头及尾部路径/斜杠）
     *
     * @param string $endpoint 原始 endpoint 配置
     * @return string
     */
    public static function normalizeEndpointHost(string $endpoint): string
    {
        $trimmed = trim($endpoint);
        if ($trimmed === '') {
            return '';
        }
        $withoutScheme = (string) preg_replace('/^https?:\/\//i', '', $trimmed);
        return rtrim(explode('/', $withoutScheme, 2)[0], '/');
    }

    /**
     * 构造供 OSS PHP SDK 使用的 endpoint（保留原始 https:// 协议语义，避免客户端退化为 HTTP）
     *
     * @param string $rawEndpoint    原始 endpoint 配置
     * @param string $normalizedHost 规范化后的纯主机名
     * @return string
     */
    protected static function buildClientEndpoint(string $rawEndpoint, string $normalizedHost): string
    {
        if ($normalizedHost === '') {
            return '';
        }
        if (preg_match('/^https:\/\//i', trim($rawEndpoint)) === 1) {
            return 'https://' . $normalizedHost;
        }
        return $normalizedHost;
    }

    /**
     * 上传文件
     */
    public function upload(AttachmentModel $attachmentModel): bool
    {
        try {
            $file = request()->file('file');
            $filePath = $file->getPath() . '/' . $file->getFilename();
            $object = $this->buildObjectKey(
                (string) $attachmentModel->module,
                (string) $attachmentModel->filename,
                (string) $attachmentModel->fileext
            );

            $ossClient = $this->createOssClient();
            $res = $ossClient->uploadFile($this->bucket, $object, $filePath);

            if (!empty($res['oss-request-url'])) {
                $attachmentModel->filepath = $object;
                $attachmentModel->fileurl = $res['oss-request-url'];

                if (!$this->getIsPrivate()) {
                    $ossClient->putObjectAcl($this->bucket, $object, OssClient::OSS_ACL_TYPE_PUBLIC_READ);
                }

                return true;
            }

            return false;
        } catch (OssException $e) {
            throw new \Exception($e->getMessage());
        }
    }

    /**
     * 删除文件
     */
    public function delete(string $filePath): bool
    {
        try {
            $ossClient = $this->createOssClient();
            $ossClient->deleteObject($this->bucket, $filePath);
            return true;
        } catch (OssException $e) {
            return false;
        }
    }

    /**
     * 获取公开访问 URL
     */
    public function getPublicUrl(string $filePath): string
    {
        $endpoint = self::normalizeEndpointHost($this->endpoint);
        return "https://{$this->bucket}.{$endpoint}/{$filePath}";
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
        $cacheKey = ($forceAttachment ? 'aliyun_private_url_attach_' : 'aliyun_private_url_')
            . md5($this->bucket . '|' . $this->clientEndpoint . '|' . $expireTime . '|' . $filePath);
        $privateUrl = Cache::get($cacheKey);

        if ($privateUrl) {
            return $privateUrl;
        }

        try {
            $ossClient = $this->createOssClient();
            $options = $forceAttachment ? ['response-content-disposition' => 'attachment'] : null;
            $privateUrl = $ossClient->signUrl($this->bucket, $filePath, $expireTime, OssClient::OSS_HTTP_GET, $options);
            $cacheTtl = $expireTime > 600 ? ($expireTime - 600) : max(1, intdiv($expireTime, 2));
            Cache::set($cacheKey, $privateUrl, $cacheTtl);
            return $privateUrl;
        } catch (\Exception $e) {
            return "";
        }
    }

    /**
     * 检查文件是否存在
     */
    public function exists(string $filePath): bool
    {
        try {
            $ossClient = $this->createOssClient();
            return $ossClient->doesObjectExist($this->bucket, $filePath);
        } catch (OssException $e) {
            return false;
        }
    }

    /**
     * 获取 OSS 对象字节大小
     */
    public function getFileSize(string $filePath): ?int
    {
        if (trim($filePath) === '') {
            return null;
        }
        try {
            $meta = $this->createOssClient()->getObjectMeta($this->bucket, $filePath);
            if (!is_array($meta)) {
                return null;
            }
            $normalizedMeta = array_change_key_case($meta, CASE_LOWER);
            if (!array_key_exists('content-length', $normalizedMeta)) {
                return null;
            }
            return self::parseNonNegativeFileSize($normalizedMeta['content-length']);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 是否支持直传
     */
    public function supportsDirectUpload(): bool
    {
        return !empty($this->roleArn);
    }

    /**
     * 获取直传凭证（STS Token）
     */
    public function getUploadCredential(string $module = 'file', string $filename = '', string $fileext = '', int $maxFileSize = 0): array
    {
        try {
            if (empty($this->bucket)) {
                return [];
            }

            $objectKey = $this->buildObjectKey($module, $filename, $fileext);
            $fileDir = dirname($objectKey) . '/';
            $policy = $this->buildUploadSessionPolicy($objectKey);

            $credentials = $this->requestStsCredentials($policy);

            if (!empty($credentials)) {
                return [
                    'driver' => 'Aliyun',
                    'module' => $module,
                    'fileext' => UploadService::normalizeFileExt($fileext, $filename),
                    'file_dir' => $fileDir,
                    'object_key' => $objectKey,
                    'region' => self::resolveOssSdkRegion($this->regionId),
                    'endpoint' => $this->endpoint,
                    'bucket' => $this->bucket,
                    'accessKeyId' => $credentials['AccessKeyId'] ?? '',
                    'accessKeySecret' => $credentials['AccessKeySecret'] ?? '',
                    'stsToken' => $credentials['SecurityToken'] ?? '',
                    'expiration' => $credentials['Expiration'] ?? '',
                ];
            }

            return [];
        } catch (\Throwable $e) {
            $sanitizedMessage = $e->getMessage();
            foreach ([$this->accessKeyId, $this->accessKeySecret] as $secret) {
                if ($secret !== '') {
                    $sanitizedMessage = str_replace($secret, '***', $sanitizedMessage);
                }
            }
            Log::error(
                'Aliyun STS getUploadCredential failed [{exception}] code={code} region={region} bucket={bucket} message={message}',
                [
                    'exception' => get_class($e),
                    'code'      => $e->getCode(),
                    'message'   => $sanitizedMessage,
                    'region'    => $this->regionId,
                    'bucket'    => $this->bucket,
                ]
            );
            return [];
        }
    }

    /**
     * 调用阿里云 STS AssumeRole 接口获取临时上传凭证
     *
     * @param string $policy STS 会话策略 JSON
     * @return array
     * @throws \Throwable
     */
    protected function requestStsCredentials(string $policy): array
    {
        AlibabaCloud::accessKeyClient($this->accessKeyId, $this->accessKeySecret)
            ->regionId($this->regionId)
            ->asDefaultClient();

        $result = AlibabaCloud::rpc()
            ->product('Sts')
            ->scheme('https')
            ->version('2015-04-01')
            ->action('AssumeRole')
            ->method('POST')
            ->host('sts.aliyuncs.com')
            ->options([
                'query' => [
                    'RegionId'        => $this->regionId,
                    'RoleArn'         => $this->roleArn,
                    'RoleSessionName' => 'upload-session',
                    'Policy'          => $policy,
                ],
            ])
            ->request();

        return $result->toArray()['Credentials'] ?? [];
    }

    /**
     * 构造限制到单个服务端核准对象键的 STS 会话策略
     *
     * @param string $objectKey 服务端核准的对象键
     * @return string
     */
    protected function buildUploadSessionPolicy(string $objectKey): string
    {
        if (preg_match('/^[a-z0-9_\/.\-]+$/i', $objectKey) !== 1 || strpos($objectKey, '..') !== false) {
            throw new \InvalidArgumentException('非法的 OSS 对象键');
        }

        return (string) json_encode([
            'Version'   => '1',
            'Statement' => [
                [
                    'Effect'   => 'Allow',
                    'Action'   => ['oss:PutObject'],
                    'Resource' => ["acs:oss:*:*:{$this->bucket}/{$objectKey}"],
                ],
            ],
        ], JSON_UNESCAPED_SLASHES);
    }

    /**
     * 创建阿里云 OSS 客户端实例
     *
     * @return OssClient
     * @throws OssException
     */
    protected function createOssClient(): OssClient
    {
        return new OssClient($this->accessKeyId, $this->accessKeySecret, $this->clientEndpoint);
    }
}
