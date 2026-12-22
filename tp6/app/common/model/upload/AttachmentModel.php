<?php

/**
 * User: zhlhuang
 * Date: 2020-09-15
 */

namespace app\common\model\upload;

use app\common\service\upload\UploadService;
use think\Model;
use think\model\concern\SoftDelete;

/**
 * 附件
 *
 * @package app\common\model\upload
 */
class AttachmentModel extends Model
{
    use SoftDelete;

    protected $defaultSoftDelete = 0;
    protected $autoWriteTimestamp = true;

    protected $name = 'attachment';
    protected $pk = 'aid';

    const MODULE_IMAGE = "image";
    const MODULE_VIDEO = "video";
    const MODULE_FILE = "file";

    const DRIVER_ALIYUN = "Aliyun";
    const DRIVER_LOCAL = "Local";
    const DRIVER_QINIU = "Qiniu";

    const IS_IMAGES_YES = 1;
    const IS_IMAGES_NO = 0;

    const IS_PRIVATE_YES = 1;
    const IS_PRIVATE_NO = 0;

    // 上传用户类型
    const USER_TYPE_ADMIN = 'admin';
    const USER_TYPE_USER = 'user';

    /**
     * 获取缩略图处理器
     *
     * @param $value
     * @param $data
     *
     * @return string
     */
    public function getFilethumbAttr($value, $data)
    {
        $isPrivate = $data['is_private'] ?? self::IS_PRIVATE_NO;
        $module = $data['module'] ?? '';
        $driver = $data['driver'] ?? '';
        $filepath = $data['filepath'] ?? '';

        // 仅私有图片的缩略图需要签名 URL；视频/文件使用内置静态图标，不能被文件签名链接覆盖
        if ($isPrivate
            && $module === self::MODULE_IMAGE
            && is_string($driver) && $driver !== ''
            && is_string($filepath) && $filepath !== ''
        ) {
            $uploadService = new UploadService($driver);
            $uploadService->setIsPrivate(true);
            $res = $uploadService->getPrivateUrl($filepath);
            return $res ?: $value;
        }

        return $value;
    }

    /**
     * 获取访问链接处理
     *
     * @param $value
     * @param $data
     * @return string
     */
    public function getFileurlAttr($value, $data)
    {
        $isPrivate = $data['is_private'] ?? self::IS_PRIVATE_NO;
        $driver = $data['driver'] ?? '';
        $filepath = $data['filepath'] ?? '';
        if ($isPrivate == self::IS_PRIVATE_YES
            && is_string($driver) && $driver !== ''
            && is_string($filepath) && $filepath !== ''
        ) {
            $uploadService = new UploadService($driver);
            $uploadService->setIsPrivate(true);
            $res = $uploadService->getPrivateUrl($filepath);
            return $res ?: $value;
        }

        return $value;
    }
}
