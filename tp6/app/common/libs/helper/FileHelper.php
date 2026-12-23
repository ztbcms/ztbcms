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
     * 规范化并安全校验待操作目录路径（拒绝空串、NUL、相对段 . / .. 及根路径/盘符）
     *
     * 按当前运行平台去除末尾路径分隔符，避免在 POSIX 下误改以反斜杠结尾的合法目录名，
     * 并确保后续 is_link() 不会被尾斜杠或 /. 等等价路径绕过。
     *
     * @param mixed $path 原始路径
     * @return string|null 合法的规范化路径，非法时返回 null
     */
    public static function normalizeDirectoryPath($path): ?string
    {
        if (!is_string($path) || $path === '' || strpos($path, "\0") !== false) {
            return null;
        }

        // 统一拒绝 Windows 盘符根路径（如 C:、C:/、C:\）
        if (preg_match('/^[a-zA-Z]:[\/\\\\]*$/', $path) === 1) {
            return null;
        }

        // 仅按当前平台去除尾分隔符：Linux/POSIX 下反斜杠 '\' 是合法文件名字符
        $isWindows = DIRECTORY_SEPARATOR === '\\';
        $separators = $isWindows ? "/\\" : '/';
        $normalized = rtrim($path, $separators);
        if ($normalized === '') {
            return null;
        }

        // 拒绝包含 '.' 或 '..' 的路径分量，防止 link/.、link/./// 或 /. 等等价路径绕过检查
        $pattern = $isWindows ? '#[/\\\\]+#' : '#/+#';
        $segments = preg_split($pattern, $normalized);
        if ($segments === false) {
            return null;
        }
        foreach ($segments as $segment) {
            if ($segment === '.' || $segment === '..') {
                return null;
            }
        }

        return $normalized;
    }

    /**
     * 安全清空指定目录内的所有文件和子目录（保留顶层目录自身，不穿透符号链接）
     *
     * @param mixed $path 待清空的目录路径
     * @return bool 全部清理成功返回 true，路径非法、顶层为符号链接或任一项删除失败返回 false
     */
    public function deldir($path): bool
    {
        $normalizedPath = self::normalizeDirectoryPath($path);
        if ($normalizedPath === null) {
            return false;
        }

        if (is_link($normalizedPath) || !is_dir($normalizedPath)) {
            return false;
        }

        $realPath = realpath($normalizedPath);
        if ($realPath === false || dirname($realPath) === $realPath) {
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
