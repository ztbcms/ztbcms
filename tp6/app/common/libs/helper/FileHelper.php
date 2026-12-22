<?php


namespace app\common\libs\helper;

use app\common\service\BaseService;

/**
 * 文件辅助工具
 * Class FileHelper
 * @package app\common\libs\helper
 */
class FileHelper extends BaseService
{

    /**
     * 安全清空指定目录内的所有文件和子目录（保留顶层目录自身，不穿透符号链接）
     *
     * @param mixed $path 待清空的目录路径
     * @return bool 全部清理成功返回 true，路径非法、顶层为符号链接或任一项删除失败返回 false
     */
    public function deldir($path): bool
    {
        if (!is_string($path) || $path === '' || strpos($path, "\0") !== false) {
            return false;
        }

        // 必须在 is_link() 之前去除尾分隔符：Linux 下 is_link('/path/link/') 返回 false
        $normalizedPath = rtrim($path, "/\\");
        if ($normalizedPath === '' || preg_match('/^[a-zA-Z]:$/', $normalizedPath) === 1) {
            return false;
        }

        if (is_link($normalizedPath) || !is_dir($normalizedPath)) {
            return false;
        }

        $entries = @scandir($normalizedPath);
        if ($entries === false) {
            return false;
        }

        $allSucceeded = true;
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $fullPath = $normalizedPath . DIRECTORY_SEPARATOR . $entry;
            // 优先判断符号链接（含指向目录、文件及悬空断链），仅解除链接绝不递归进入
            if (is_link($fullPath)) {
                if (!@unlink($fullPath)) {
                    $allSucceeded = false;
                }
                continue;
            }
            if (is_dir($fullPath)) {
                if (!$this->deldir($fullPath)) {
                    $allSucceeded = false;
                } elseif (!@rmdir($fullPath)) {
                    $allSucceeded = false;
                }
            } else {
                if (!@unlink($fullPath)) {
                    $allSucceeded = false;
                }
            }
        }

        return $allSucceeded;
    }

}
