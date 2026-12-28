<?php
/**
 * Author: cycle_3
 */

namespace app\downloader\libs;

use app\admin\service\AdminConfigService;
use app\common\model\upload\AttachmentModel;

/**
 * 文件下载工具
 */
class DownloaderTool
{
    /**
     * 最大允许重定向次数
     */
    const MAX_REDIRECTS = 3;

    /**
     * 默认单文件下载大小上限（100MB）
     */
    const DEFAULT_MAX_FILE_SIZE = 104857600;

    /**
     * 允许下载的扩展名与对应合法 MIME 类型映射白名单
     */
    private const ALLOWED_EXTENSION_MIMES = [
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'gif'  => ['image/gif'],
        'bmp'  => ['image/bmp', 'image/x-ms-bmp', 'image/x-bmp'],
        'mp4'  => ['video/mp4', 'application/mp4', 'video/quicktime', 'video/x-m4v'],
        'pdf'  => ['application/pdf'],
        'doc'  => ['application/msword', 'application/vnd.ms-office', 'application/cdfv2'],
        'xls'  => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/cdfv2'],
        'ppt'  => ['application/vnd.ms-powerpoint', 'application/vnd.ms-office', 'application/cdfv2'],
        'docx' => [
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/zip',
            'application/x-zip-compressed',
        ],
        'xlsx' => [
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/zip',
            'application/x-zip-compressed',
        ],
        'pptx' => [
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'application/zip',
            'application/x-zip-compressed',
        ],
        'txt'  => ['text/plain', 'inode/x-empty', 'application/x-empty'],
    ];

    /**
     * OOXML 文档必须包含的主部件路径与 [Content_Types].xml 必需 ContentType 声明
     */
    private const OOXML_STRUCTURE_RULES = [
        'docx' => [
            'main_part'    => 'word/document.xml',
            'content_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml',
        ],
        'xlsx' => [
            'main_part'    => 'xl/workbook.xml',
            'content_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml',
        ],
        'pptx' => [
            'main_part'    => 'ppt/presentation.xml',
            'content_type' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml',
        ],
    ];

    /**
     * 读取 [Content_Types].xml 时的最大字节上限（256KB，防范 ZIP 炸弹）
     */
    private const MAX_CONTENT_TYPES_XML_BYTES = 262144;

    /**
     * 读取下载文件大小上限（字节），优先读取配置 downloader_max_file_size，缺省回退 100MB
     *
     * @return int
     */
    public static function getMaxFileSize(): int
    {
        try {
            $raw = AdminConfigService::getInstance()->getConfig('downloader_max_file_size')['data'] ?? null;
            if (is_int($raw) && $raw > 0) {
                return $raw;
            }
            if (is_string($raw)) {
                $trimmed = trim($raw);
                if (preg_match('/^[1-9]\d*$/D', $trimmed) === 1) {
                    $parsed = filter_var($trimmed, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    if ($parsed !== false) {
                        return (int) $parsed;
                    }
                }
            }
        } catch (\Throwable $ignored) {
        }

        return self::DEFAULT_MAX_FILE_SIZE;
    }

    static function getFileExtensionByUrl($url)
    {
        $path = parse_url((string) $url, PHP_URL_PATH);
        $target = is_string($path) && $path !== '' ? $path : (string) $url;
        $path_info = pathinfo($target);
        if (isset($path_info['extension'])) {
            return strtolower($path_info['extension']);
        }
        return '';
    }

    /**
     * 根据文件名称获取扩展名
     *
     * @param string $file_name
     * @return string
     */
    static function getFileExtensionByFileName($file_name)
    {
        $path_info = pathinfo((string) $file_name);
        if (isset($path_info['extension'])) {
            return strtolower($path_info['extension']);
        }
        return '';
    }

    /**
     * 在线文件下载
     *
     * @param string        $url         目标 URL
     * @param string        $file_name   保存文件名
     * @param callable|null $dnsResolver 可选 DNS 解析器（用于测试注入）
     * @param callable|null $httpFetcher 可选 HTTP 请求执行器（用于测试注入）
     * @param int|null      $maxFileSize 可选单文件大小上限（字节，null 时读取配置/默认 100MB）
     * @return array
     */
    static function downloaderFile(
        string $url,
        string $file_name = '',
        ?callable $dnsResolver = null,
        ?callable $httpFetcher = null,
        ?int $maxFileSize = null
    ): array {
        $file_name = trim($file_name);
        // 文件类型获取 文件名称 > URL 中获取
        $name_extension = self::getFileExtensionByFileName($file_name);
        $file_extension = $name_extension;
        if (empty($file_extension)) {
            $file_extension = self::getFileExtensionByUrl($url);
        }
        $file_extension = strtolower(ltrim((string) $file_extension, '.'));
        if ($file_extension === '') {
            return createReturn(false, null, '文件类型暂不支持');
        }
        if ($file_name === '') {
            $file_name = md5($url) . '.' . $file_extension;
        } elseif (
            $name_extension === ''
            && basename($file_name) === $file_name
            && strpos($file_name, '..') === false
            && trim($file_name, '.') !== ''
        ) {
            // 兼容调用方传入无后缀的自定义文件名：从 URL 推断扩展名后自动补齐，保证与 doDownloadFile 一致性校验兼容
            $file_name = rtrim($file_name, '.') . '.' . $file_extension;
        }
        if (in_array($file_extension, ['jpg', 'gif', 'png', 'jpeg', 'bmp'], true)) {
            //图片
            return self::doDownloadFile($url, $file_name, $file_extension, AttachmentModel::MODULE_IMAGE, $dnsResolver, $httpFetcher, $maxFileSize);
        }
        if (in_array($file_extension, ['mp4'], true)) {
            //视频
            return self::doDownloadFile($url, $file_name, $file_extension, AttachmentModel::MODULE_VIDEO, $dnsResolver, $httpFetcher, $maxFileSize);
        }
        if (in_array($file_extension, ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt'], true)) {
            //文件
            return self::doDownloadFile($url, $file_name, $file_extension, AttachmentModel::MODULE_FILE, $dnsResolver, $httpFetcher, $maxFileSize);
        }
        return createReturn(false, null, '文件类型暂不支持');
    }

    /**
     * 文件下载实现（流式写入临时文件 + 强制字节上限 + 同目录原子 rename 落盘）
     *
     * @param string        $url            目标 URL
     * @param string        $filename       保存文件名
     * @param string        $file_extension 文件扩展名
     * @param string        $module         附件所属模块
     * @param callable|null $dnsResolver    可选 DNS 解析器（用于测试注入）
     * @param callable|null $httpFetcher    可选 HTTP 请求执行器（用于测试注入）
     * @param int|null      $maxFileSize    可选单文件大小上限（字节，null 时读取配置/默认 100MB）
     * @return array
     */
    static function doDownloadFile(
        string $url = '',
        string $filename = '',
        $file_extension = '',
        string $module = '',
        ?callable $dnsResolver = null,
        ?callable $httpFetcher = null,
        ?int $maxFileSize = null
    ) {
        $url = trim($url);
        $filename = trim($filename);
        $file_extension = strtolower(ltrim(trim((string) $file_extension), '.'));
        if ($filename === '' || basename($filename) !== $filename || strpos($filename, '..') !== false) {
            return createReturn(false, [], '文件名非法');
        }
        if ($file_extension === '' || !isset(self::ALLOWED_EXTENSION_MIMES[$file_extension])) {
            return createReturn(false, [], '文件类型暂不支持');
        }
        $filenameExt = self::getFileExtensionByFileName($filename);
        if ($filenameExt !== $file_extension) {
            return createReturn(false, [], '文件名后缀与文件类型不一致');
        }

        $effectiveMaxSize = ($maxFileSize !== null && $maxFileSize > 0)
            ? $maxFileSize
            : self::getMaxFileSize();

        $save_path_base = '/downloader/' . substr(md5($url), 0, 2) . '/';
        $save_path = app()->getRootPath() . 'public' . $save_path_base;
        $file_path = $save_path . $filename;
        $file_path_base = $save_path_base . $filename;

        $currentUrl = $url;
        $redirectCount = 0;
        $tempFilePath = null;
        $expectedWrittenBytes = null;

        try {
            while (true) {
                $guardRes = SsrfGuard::validateUrl($currentUrl, $dnsResolver);
                if (empty($guardRes['status'])) {
                    $guardData = is_array($guardRes['data'] ?? null) ? $guardRes['data'] : [];
                    return createReturn(false, $guardData, (string) ($guardRes['msg'] ?? '目标地址不安全'));
                }

                $targetMeta = $guardRes['data'];
                $targetUrl = (string) ($targetMeta['url'] ?? $currentUrl);

                if ($httpFetcher !== null) {
                    $fetchRes = $httpFetcher($targetUrl, $targetMeta, $effectiveMaxSize);
                } else {
                    if ($tempFilePath === null) {
                        if (!self::ensureDirectory($save_path, 0755)) {
                            return createReturn(false, [], '创建下载目录失败');
                        }
                        $tempFilePath = self::createTempFileInDir($save_path);
                        if ($tempFilePath === null) {
                            return createReturn(false, [], '创建临时文件失败');
                        }
                    }
                    $fetchRes = self::executeCurlRequest($targetUrl, $targetMeta, $tempFilePath, $effectiveMaxSize);
                }

                if (empty($fetchRes['status'])) {
                    return createReturn(false, [], (string) ($fetchRes['msg'] ?? '下载请求失败'));
                }

                $httpCode = (int) ($fetchRes['data']['http_code'] ?? 0);
                if (in_array($httpCode, [301, 302, 303, 307, 308], true)) {
                    if ($redirectCount >= self::MAX_REDIRECTS) {
                        return createReturn(false, [], '重定向次数过多');
                    }
                    $location = (string) ($fetchRes['data']['location'] ?? '');
                    $nextUrl = SsrfGuard::resolveRedirectUrl($targetUrl, $location);
                    if ($nextUrl === null) {
                        return createReturn(false, [], '重定向目标地址无效');
                    }
                    $currentUrl = $nextUrl;
                    $redirectCount++;
                    continue;
                }

                if ($httpCode < 200 || $httpCode >= 300) {
                    return createReturn(false, [], 'HTTP Error: ' . $httpCode);
                }

                if ($httpFetcher !== null) {
                    if (!self::ensureDirectory($save_path, 0755)) {
                        return createReturn(false, [], '创建下载目录失败');
                    }
                    $tempFilePath = self::createTempFileInDir($save_path);
                    if ($tempFilePath === null) {
                        return createReturn(false, [], '创建临时文件失败');
                    }
                    $resource = (string) ($fetchRes['data']['body'] ?? '');
                    $bodyLen = strlen($resource);
                    if ($bodyLen > $effectiveMaxSize) {
                        return createReturn(false, [], '文件大小超过限制（最大 ' . $effectiveMaxSize . ' 字节）');
                    }
                    if (!self::writeAllToFile($tempFilePath, $resource)) {
                        return createReturn(false, [], '文件写入失败');
                    }
                    $expectedWrittenBytes = $bodyLen;
                } else {
                    $expectedWrittenBytes = (int) ($fetchRes['data']['written_bytes'] ?? -1);
                }
                break;
            }

            if ($tempFilePath === null || !is_file($tempFilePath)) {
                return createReturn(false, [], '文件写入失败');
            }

            clearstatcache(true, $tempFilePath);
            $actualSize = filesize($tempFilePath);
            if ($actualSize === false || ($expectedWrittenBytes !== null && $expectedWrittenBytes >= 0 && $actualSize !== $expectedWrittenBytes)) {
                return createReturn(false, [], '文件写入不完整');
            }
            if ($actualSize > $effectiveMaxSize) {
                return createReturn(false, [], '文件大小超过限制（最大 ' . $effectiveMaxSize . ' 字节）');
            }

            // 原子落盘前通过 finfo 校验文件实际 MIME 类型与白名单扩展名一致，防止伪装文件或错误页落盘
            $mimeCheckRes = self::validateFileMime($tempFilePath, $file_extension);
            if (empty($mimeCheckRes['status'])) {
                return createReturn(false, [], (string) ($mimeCheckRes['msg'] ?? '文件内容类型与扩展名不匹配'));
            }

            $fileHash = @hash_file('md5', $tempFilePath);
            if ($fileHash === false) {
                return createReturn(false, [], '计算文件校验和失败');
            }

            // 在原子替换前完成配置读取与元数据拼装，确保失败时不覆盖既有目标文件
            $host = (string) (AdminConfigService::getInstance()->getConfig('downloader_domain')['data'] ?? '');
            $file_url = rtrim($host, '/') . $file_path_base;
            $file_thumb = '';
            if (in_array($file_extension, ['jpg', 'gif', 'png', 'jpeg'], true)) {
                //图片
                $file_thumb = rtrim($host, '/') . $file_path_base;
            }
            if (in_array($file_extension, ['mp4'], true)) {
                //视频
                $file_thumb = rtrim($host, '/') . '/statics/admin/upload/video.png';
            }
            if (in_array($file_extension, ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt'], true)) {
                //文件
                $file_thumb = rtrim($host, '/') . '/statics/admin/upload/file.png';
            }

            @chmod($tempFilePath, 0644);
            if (!@rename($tempFilePath, $file_path)) {
                return createReturn(false, [], '文件保存失败');
            }
            // 已原子移交目标路径，不再清理 $tempFilePath
            $tempFilePath = null;
        } finally {
            if ($tempFilePath !== null && is_file($tempFilePath)) {
                @unlink($tempFilePath);
            }
        }

        return createReturn(true, [
            'module'     => $module,
            'file_name'  => $filename,
            'file_path'  => $file_path_base,
            'file_url'   => $file_url,
            'file_thumb' => $file_thumb,
            'file_size'  => $actualSize,
            'file_ext'   => $file_extension,
            'file_hash'  => $fileHash,
        ]);
    }

    /**
     * 使用 finfo 校验临时文件实际 MIME 类型是否与白名单后缀匹配
     *
     * @param string $filePath      待校验本地文件路径
     * @param string $fileExtension 期望扩展名（不含前导点）
     * @return array
     */
    public static function validateFileMime(string $filePath, string $fileExtension): array
    {
        $ext = strtolower(ltrim(trim($fileExtension), '.'));
        if ($ext === '' || !isset(self::ALLOWED_EXTENSION_MIMES[$ext])) {
            return createReturn(false, null, '文件类型暂不支持');
        }

        if (!is_file($filePath) || !is_readable($filePath)) {
            return createReturn(false, null, '待校验文件不可读');
        }

        if (!class_exists(\finfo::class)) {
            return createReturn(false, null, '缺少 fileinfo 扩展，无法校验文件类型');
        }

        $finfo = @new \finfo(FILEINFO_MIME_TYPE);
        if (!$finfo) {
            return createReturn(false, null, '初始化文件类型检测器失败');
        }

        $detectedRaw = @$finfo->file($filePath);
        if (!is_string($detectedRaw) || trim($detectedRaw) === '') {
            return createReturn(false, null, '无法识别文件实际类型');
        }

        // 仅取主 MIME 部分（剔除可能附带的 ; charset=... 参数）并统一小写
        $detectedMime = strtolower(trim(explode(';', $detectedRaw, 2)[0]));
        $allowedMimes = self::ALLOWED_EXTENSION_MIMES[$ext];
        if (!in_array($detectedMime, $allowedMimes, true)) {
            return createReturn(false, [
                'detected_mime' => $detectedMime,
                'expected_ext'  => $ext,
            ], '文件内容类型不匹配（检测到 ' . $detectedMime . '，不允许保存为 .' . $ext . '）');
        }

        // 对所有 OOXML 文档统一执行 ZIP 容器与 [Content_Types].xml 结构校验，防范普通压缩包或异类 OOXML 伪装
        if (isset(self::OOXML_STRUCTURE_RULES[$ext])) {
            $ooxmlCheck = self::validateOoxmlPackage($filePath, $ext);
            if (empty($ooxmlCheck['status'])) {
                return createReturn(false, [
                    'detected_mime' => $detectedMime,
                    'expected_ext'  => $ext,
                ], (string) ($ooxmlCheck['msg'] ?? ('文件内容不符合 .' . $ext . ' 文档结构')));
            }
        }

        return createReturn(true, ['mime' => $detectedMime], 'ok');
    }

    /**
     * 校验 OOXML ZIP 包是否包含对应文档主部件及合法的 [Content_Types].xml 内容类型声明
     *
     * @param string $filePath 文件路径
     * @param string $ext      目标扩展名（docx/xlsx/pptx）
     * @return array
     */
    private static function validateOoxmlPackage(string $filePath, string $ext): array
    {
        if (!isset(self::OOXML_STRUCTURE_RULES[$ext])) {
            return createReturn(false, null, '不支持的 OOXML 文档类型');
        }
        if (!class_exists(\ZipArchive::class)) {
            return createReturn(false, null, '缺少 zip 扩展，无法校验 .' . $ext . ' 文档结构');
        }

        $rule = self::OOXML_STRUCTURE_RULES[$ext];
        $mainPart = $rule['main_part'];
        $expectedContentType = strtolower($rule['content_type']);

        $zip = new \ZipArchive();
        if ($zip->open($filePath) !== true) {
            return createReturn(false, null, '文件内容不符合 .' . $ext . ' 文档结构');
        }

        try {
            if ($zip->locateName($mainPart) === false) {
                return createReturn(false, null, '文件内容缺少 .' . $ext . ' 主文档部件');
            }

            $ctIndex = $zip->locateName('[Content_Types].xml');
            if ($ctIndex === false) {
                return createReturn(false, null, '文件内容缺少 [Content_Types].xml 声明');
            }

            $ctStat = $zip->statIndex($ctIndex);
            if (!is_array($ctStat) || (int) ($ctStat['size'] ?? 0) <= 0 || (int) $ctStat['size'] > self::MAX_CONTENT_TYPES_XML_BYTES) {
                return createReturn(false, null, '[Content_Types].xml 大小非法');
            }

            $ctXml = $zip->getFromIndex($ctIndex, self::MAX_CONTENT_TYPES_XML_BYTES + 1);
            if (!is_string($ctXml) || $ctXml === '' || strlen($ctXml) > self::MAX_CONTENT_TYPES_XML_BYTES) {
                return createReturn(false, null, '读取 [Content_Types].xml 失败');
            }

            // 防范 XXE / DOCTYPE 实体注入
            if (stripos($ctXml, '<!DOCTYPE') !== false || stripos($ctXml, '<!ENTITY') !== false) {
                return createReturn(false, null, '[Content_Types].xml 包含禁止的 XML 声明');
            }

            $prevErrors = libxml_use_internal_errors(true);
            try {
                $dom = new \DOMDocument();
                $loaded = $dom->loadXML($ctXml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
                if (!$loaded || $dom->documentElement === null || $dom->documentElement->localName !== 'Types') {
                    return createReturn(false, null, '[Content_Types].xml 结构无效');
                }

                $expectedPartName = strtolower(ltrim($mainPart, '/'));
                $overrides = $dom->getElementsByTagName('Override');
                $matched = false;
                foreach ($overrides as $node) {
                    if (!$node instanceof \DOMElement) {
                        continue;
                    }
                    $partName = strtolower(ltrim(trim($node->getAttribute('PartName')), '/'));
                    $contentType = strtolower(trim($node->getAttribute('ContentType')));
                    if ($partName === $expectedPartName && $contentType === $expectedContentType) {
                        $matched = true;
                        break;
                    }
                }
                if (!$matched) {
                    return createReturn(false, null, '[Content_Types].xml 未声明有效的 .' . $ext . ' 主文档类型');
                }
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($prevErrors);
            }
        } finally {
            $zip->close();
        }

        return createReturn(true, null, 'ok');
    }

    /**
     * 并发安全地确保目录存在（权限 0755）
     *
     * @param string $dir  目标目录路径
     * @param int    $mode 目录权限（默认 0755）
     * @return bool
     */
    private static function ensureDirectory(string $dir, int $mode = 0755): bool
    {
        if (is_dir($dir)) {
            return true;
        }
        if (@mkdir($dir, $mode, true)) {
            return true;
        }
        clearstatcache(true, $dir);
        return is_dir($dir);
    }

    /**
     * 在目标同目录下创建唯一临时文件，确保后续 rename() 处于同一文件系统实现原子替换
     *
     * @param string $dir 目录路径
     * @return string|null
     */
    private static function createTempFileInDir(string $dir): ?string
    {
        $dir = rtrim($dir, DIRECTORY_SEPARATOR);
        $tempPath = @tempnam($dir, '.dl_tmp_');
        if ($tempPath === false || $tempPath === '') {
            return null;
        }
        // 确保 tempnam 未回退到系统 /tmp 目录（跨文件系统无法保证原子 rename）
        $realDir = realpath($dir);
        $realTempDir = realpath(dirname($tempPath));
        if ($realDir === false || $realTempDir === false || $realDir !== $realTempDir) {
            @unlink($tempPath);
            return null;
        }
        return $tempPath;
    }

    /**
     * 将缓冲区数据完整写入目标文件并校验写入字节数
     *
     * @param string $filePath 文件路径
     * @param string $content  写入内容
     * @return bool
     */
    private static function writeAllToFile(string $filePath, string $content): bool
    {
        $fp = @fopen($filePath, 'wb');
        if ($fp === false) {
            return false;
        }
        $ok = self::writeChunkFully($fp, $content);
        if ($ok) {
            $ok = @fflush($fp);
        }
        $closed = @fclose($fp);
        return $ok && $closed;
    }

    /**
     * 循环写入分块数据直到全部落盘，防范部分写入（short write）
     *
     * @param resource $fp    已打开的文件句柄
     * @param string   $chunk 待写入数据块
     * @return bool
     */
    private static function writeChunkFully($fp, string $chunk): bool
    {
        $totalLen = strlen($chunk);
        $offset = 0;
        while ($offset < $totalLen) {
            $written = @fwrite($fp, $offset === 0 ? $chunk : substr($chunk, $offset));
            if ($written === false || $written === 0) {
                return false;
            }
            $offset += $written;
        }
        return true;
    }

    /**
     * 使用 cURL 发起单跳受保护的 HTTP/HTTPS 流式请求（禁用自动重定向、锁定解析 IP 并强制校验大小上限）
     *
     * @param string      $url          目标 URL
     * @param array       $targetMeta   SsrfGuard 解析元数据
     * @param string|null $tempFilePath 写入目标临时文件路径（为 null 时写入内部临时文件并返回 body 以兼容旧调用）
     * @param int|null    $maxFileSize  最大允许字节数（null 时使用 getMaxFileSize()）
     * @return array
     */
    private static function executeCurlRequest(
        string $url,
        array $targetMeta,
        ?string $tempFilePath = null,
        ?int $maxFileSize = null
    ): array {
        $ch = curl_init();
        if ($ch === false) {
            return createReturn(false, [], 'CURL Error:init failed');
        }

        $effectiveMaxSize = ($maxFileSize !== null && $maxFileSize > 0)
            ? $maxFileSize
            : self::getMaxFileSize();

        $ownsTempFile = false;
        $targetTempFile = $tempFilePath;
        if ($targetTempFile === null) {
            $createdTemp = @tempnam(sys_get_temp_dir(), 'ztbcms_dl_');
            if ($createdTemp === false || $createdTemp === '') {
                curl_close($ch);
                return createReturn(false, [], 'CURL Error:failed to create temp file');
            }
            $targetTempFile = $createdTemp;
            $ownsTempFile = true;
        }

        $fp = @fopen($targetTempFile, 'wb');
        if ($fp === false) {
            curl_close($ch);
            if ($ownsTempFile && is_file($targetTempFile)) {
                @unlink($targetTempFile);
            }
            return createReturn(false, [], '文件写入失败');
        }

        $location = '';
        $httpStatusCode = 0;
        $contentLength = null;
        $hasContentEncoding = false;
        $writtenBytes = 0;
        $sizeExceeded = false;
        $writeFailed = false;
        $abortedForRedirect = false;
        $abortedForNon2xx = false;

        try {
            $targetUrl = (string) ($targetMeta['url'] ?? $url);
            curl_setopt($ch, CURLOPT_URL, $targetUrl);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
            curl_setopt($ch, CURLOPT_MAXREDIRS, 0);
            curl_setopt($ch, CURLOPT_PROXY, '');
            if (defined('CURLOPT_NOPROXY')) {
                curl_setopt($ch, CURLOPT_NOPROXY, '*');
            }
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 30);
            curl_setopt($ch, CURLOPT_TIMEOUT, 60);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

            if (defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
                curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
                curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
            }

            // 锁定已校验的公网 IP，防范 DNS Rebinding
            $host = (string) ($targetMeta['host'] ?? '');
            $port = (int) ($targetMeta['port'] ?? 80);
            $primaryIp = (string) ($targetMeta['primary_ip'] ?? '');
            if ($host !== '' && $primaryIp !== '' && filter_var($host, FILTER_VALIDATE_IP) === false) {
                $formattedIp = strpos($primaryIp, ':') !== false ? '[' . $primaryIp . ']' : $primaryIp;
                if (!curl_setopt($ch, CURLOPT_RESOLVE, ["{$host}:{$port}:{$formattedIp}"])) {
                    return createReturn(false, [], 'CURL Error:failed to bind resolved IP');
                }
            }

            curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($curl, string $headerLine) use (
                &$location,
                &$httpStatusCode,
                &$contentLength,
                &$hasContentEncoding,
                &$sizeExceeded,
                $effectiveMaxSize
            ): int {
                $trimmed = trim($headerLine);
                if (preg_match('/^HTTP\/\d(?:\.\d)?\s+(\d{3})\b/i', $trimmed, $matches) === 1) {
                    $httpStatusCode = (int) $matches[1];
                    $location = '';
                    $contentLength = null;
                    $hasContentEncoding = false;
                    return strlen($headerLine);
                }

                if (stripos($headerLine, 'Location:') === 0) {
                    $location = trim(substr($headerLine, 9));
                } elseif (stripos($headerLine, 'Content-Encoding:') === 0) {
                    $encoding = strtolower(trim(substr($headerLine, 17)));
                    if ($encoding !== '' && $encoding !== 'identity') {
                        $hasContentEncoding = true;
                    }
                } elseif (stripos($headerLine, 'Content-Length:') === 0) {
                    $rawLen = trim(substr($headerLine, 15));
                    if (preg_match('/^\d+$/D', $rawLen) === 1) {
                        // 规范化合法前导零（如 0005 / 00），同时保留超大整数溢出拦截
                        $normalizedLen = ltrim($rawLen, '0');
                        $normalizedLen = $normalizedLen === '' ? '0' : $normalizedLen;
                        $parsedLen = filter_var($normalizedLen, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                        $isRedirect = in_array($httpStatusCode, [301, 302, 303, 307, 308], true);
                        $isInformational = ($httpStatusCode >= 100 && $httpStatusCode < 200);
                        if (!$isRedirect && !$isInformational) {
                            if ($parsedLen === false || (int) $parsedLen > $effectiveMaxSize) {
                                $sizeExceeded = true;
                                return 0;
                            }
                            $contentLength = (int) $parsedLen;
                        }
                    }
                }
                return strlen($headerLine);
            });

            curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($curl, string $chunk) use (
                $fp,
                $effectiveMaxSize,
                &$httpStatusCode,
                &$writtenBytes,
                &$sizeExceeded,
                &$writeFailed,
                &$abortedForRedirect,
                &$abortedForNon2xx
            ): int {
                if (in_array($httpStatusCode, [301, 302, 303, 307, 308], true)) {
                    $abortedForRedirect = true;
                    return 0;
                }
                if ($httpStatusCode > 0 && ($httpStatusCode < 200 || $httpStatusCode >= 300)) {
                    $abortedForNon2xx = true;
                    return 0;
                }

                $chunkLen = strlen($chunk);
                if ($chunkLen === 0) {
                    return 0;
                }
                if ($chunkLen > ($effectiveMaxSize - $writtenBytes)) {
                    $sizeExceeded = true;
                    return 0;
                }
                if (!self::writeChunkFully($fp, $chunk)) {
                    $writeFailed = true;
                    return 0;
                }
                $writtenBytes += $chunkLen;
                return $chunkLen;
            });

            $execOk = curl_exec($ch);
            $curlError = $execOk === false ? curl_error($ch) : '';
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($httpCode === 0 && $httpStatusCode > 0) {
                $httpCode = $httpStatusCode;
            }

            $flushOk = @fflush($fp);
            $closeOk = @fclose($fp);
            $fp = null;

            if ($sizeExceeded) {
                return createReturn(false, [], '文件大小超过限制（最大 ' . $effectiveMaxSize . ' 字节）');
            }
            if ($writeFailed || !$flushOk || !$closeOk) {
                return createReturn(false, [], '文件写入失败');
            }
            if ($execOk === false && !$abortedForRedirect && !$abortedForNon2xx) {
                return createReturn(false, [], 'CURL Error:' . $curlError);
            }

            if ($httpCode >= 200 && $httpCode < 300 && !$hasContentEncoding && $contentLength !== null && $writtenBytes !== $contentLength) {
                return createReturn(false, [], '文件下载不完整');
            }

            $resultData = [
                'http_code'     => $httpCode,
                'location'      => $location,
                'written_bytes' => $writtenBytes,
            ];
            if ($ownsTempFile) {
                $body = ($httpCode >= 200 && $httpCode < 300) ? @file_get_contents($targetTempFile) : '';
                if ($body === false) {
                    return createReturn(false, [], '文件读取失败');
                }
                $resultData['body'] = $body;
            } else {
                $resultData['temp_file'] = $targetTempFile;
            }

            return createReturn(true, $resultData, 'ok');
        } finally {
            if (is_resource($fp)) {
                @fclose($fp);
            }
            curl_close($ch);
            if ($ownsTempFile && is_file($targetTempFile)) {
                @unlink($targetTempFile);
            }
        }
    }
}
