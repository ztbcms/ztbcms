<?php
/**
 * User: jayinton
 * Date: 2020/10/9
 */

namespace app\admin\service;


use Throwable;
use think\facade\Db;
use app\admin\libs\module\ModuleMenuSynchronizer;

/**
 * 模块服务
 * Class ModuleService
 *
 * @package app\admin\service
 */
class ModuleService extends ModuleLifecycleService
{
    //系统模块，隐藏
    const SystemModuleList = ['admin', 'common', 'install'];

    /** 合法模块名称正则：小写字母开头，仅含小写字母/数字/下划线，长度 1~64 */
    public const MODULE_NAME_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';

    /**
     * 校验并规范化模块名称（拒绝路径遍历、斜杠、点号、控制字符及非法字符）
     *
     * @param mixed $module 模块名称
     * @return string 规范化后的小写模块名
     * @throws \InvalidArgumentException
     */
    public static function assertValidModuleName($module): string
    {
        if (!is_scalar($module) || is_bool($module)) {
            throw new \InvalidArgumentException('模块名称格式不正确');
        }
        $raw = (string) $module;
        if (preg_match('/[\x00-\x1F\x7F]/', $raw) === 1) {
            throw new \InvalidArgumentException('模块名称格式不正确');
        }
        $normalized = strtolower(trim($raw));
        if ($normalized === '' || preg_match(self::MODULE_NAME_PATTERN, $normalized) !== 1) {
            throw new \InvalidArgumentException('模块名称格式不正确');
        }

        return $normalized;
    }

    /**
     * 判断模块是否属于核心系统模块（禁止通过后台/CLI 卸载）
     *
     * @param string $module 模块名称
     * @return bool
     */
    public static function isSystemModule(string $module): bool
    {
        return in_array(strtolower(trim($module)), self::SystemModuleList, true);
    }

    /**
     * 规范化模块依赖声明列表
     *
     * - 索引数组项（如 `['Demo']`）：模块名取 `$value`，默认版本约束为 `'1.0.0'`（最低版本 >=1.0.0）。
     * - 关联数组项（如 `['WeChat' => '^2.0.0']`）：模块名取 `$key`，版本约束取 `$value`。
     * - 所有模块名统一转小写并去空白，避免大小写失配。
     *
     * @param mixed $rawDepend Config.inc.php 中的 depend 字段
     * @return array<int, array{module: string, version: string, valid: bool}>
     */
    public static function normalizeDepends($rawDepend): array
    {
        if (!is_array($rawDepend) || empty($rawDepend)) {
            return [];
        }
        $depends = [];
        foreach ($rawDepend as $key => $value) {
            if (is_int($key)) {
                $rawModule = $value;
                $rawVersion = '1.0.0';
            } else {
                $rawModule = $key;
                $rawVersion = $value;
            }
            $valid = true;
            $moduleName = '';
            try {
                $moduleName = self::assertValidModuleName($rawModule);
            } catch (\InvalidArgumentException $e) {
                $valid = false;
                $moduleName = is_scalar($rawModule) ? strtolower(trim((string) $rawModule)) : '';
            }
            if ($rawVersion === null) {
                $version = '*';
            } elseif (is_scalar($rawVersion) && !is_bool($rawVersion)) {
                $trimmedVersion = trim((string) $rawVersion);
                $version = $trimmedVersion === '' ? '*' : $trimmedVersion;
            } else {
                $valid = false;
                $version = '';
            }
            $depends[] = [
                'module'  => $moduleName,
                'version' => $version,
                'valid'   => $valid,
            ];
        }
        return $depends;
    }

    /**
     * 将版本字符串严格解析为 SemVer 结构（剥离 build metadata，拒绝前导零及非法预发布标识符）
     *
     * @param string $version 原始版本号
     * @return array{parts: array{0: int, 1: int, 2: int}, pre: array<int, string>, segment_count: int}|null
     */
    private static function parseSemverCore(string $version): ?array
    {
        $trimmed = trim($version);
        if ($trimmed === '') {
            return null;
        }
        $trimmed = preg_replace('/^[vV]/', '', $trimmed);
        if (!is_string($trimmed)
            || preg_match(
                '/^(0|[1-9]\d*)(?:\.(0|[1-9]\d*))?(?:\.(0|[1-9]\d*))?(?:-([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?(?:\+([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?$/',
                $trimmed,
                $matches
            ) !== 1
        ) {
            return null;
        }

        $major = (int) $matches[1];
        $minor = isset($matches[2]) && $matches[2] !== '' ? (int) $matches[2] : 0;
        $patch = isset($matches[3]) && $matches[3] !== '' ? (int) $matches[3] : 0;
        $segmentCount = 1;
        if (isset($matches[2]) && $matches[2] !== '') {
            $segmentCount = 2;
        }
        if (isset($matches[3]) && $matches[3] !== '') {
            $segmentCount = 3;
        }

        $pre = [];
        if (isset($matches[4]) && $matches[4] !== '') {
            $pre = explode('.', $matches[4]);
            foreach ($pre as $identifier) {
                if ($identifier === '') {
                    return null;
                }
                if (ctype_digit($identifier) && strlen($identifier) > 1 && $identifier[0] === '0') {
                    return null;
                }
            }
        }

        return [
            'parts'         => [$major, $minor, $patch],
            'pre'           => $pre,
            'segment_count' => $segmentCount,
        ];
    }

    /**
     * 按 SemVer 2.0 规则比较两个已解析版本（忽略构建元数据）
     *
     * @param array{parts: array{0: int, 1: int, 2: int}, pre: array<int, string>} $left
     * @param array{parts: array{0: int, 1: int, 2: int}, pre: array<int, string>} $right
     * @return int 小于返回 -1，相等返回 0，大于返回 1
     */
    private static function compareSemver(array $left, array $right): int
    {
        for ($i = 0; $i < 3; $i++) {
            if ($left['parts'][$i] !== $right['parts'][$i]) {
                return $left['parts'][$i] < $right['parts'][$i] ? -1 : 1;
            }
        }

        $leftPre = $left['pre'];
        $rightPre = $right['pre'];
        $leftHasPre = !empty($leftPre);
        $rightHasPre = !empty($rightPre);

        if (!$leftHasPre && !$rightHasPre) {
            return 0;
        }
        if ($leftHasPre && !$rightHasPre) {
            return -1;
        }
        if (!$leftHasPre && $rightHasPre) {
            return 1;
        }

        $count = min(count($leftPre), count($rightPre));
        for ($i = 0; $i < $count; $i++) {
            $l = $leftPre[$i];
            $r = $rightPre[$i];
            if ($l === $r) {
                continue;
            }
            $lNum = ctype_digit($l);
            $rNum = ctype_digit($r);
            if ($lNum && $rNum) {
                $lenDiff = strlen($l) <=> strlen($r);
                return $lenDiff !== 0 ? $lenDiff : strcmp($l, $r);
            }
            if ($lNum) {
                return -1;
            }
            if ($rNum) {
                return 1;
            }
            return strcmp($l, $r) < 0 ? -1 : 1;
        }

        return count($leftPre) <=> count($rightPre);
    }

    /**
     * 将单个原子版本约束解析为可求值条件列表（解析失败返回 null）
     *
     * @param string $atom 单个约束 token
     * @return array<int, array{op: string, target: array|null}>|null
     */
    private static function parseConstraintAtom(string $atom): ?array
    {
        $atom = trim($atom);
        if ($atom === '') {
            return null;
        }
        if ($atom === '*') {
            return [['op' => '*', 'target' => null]];
        }

        if (strpos($atom, '^') === 0) {
            $base = self::parseSemverCore(substr($atom, 1));
            if ($base === null) {
                return null;
            }
            [$major, $minor, $patch] = $base['parts'];
            if ($major > 0) {
                $upperParts = [$major + 1, 0, 0];
            } elseif ($minor > 0) {
                $upperParts = [0, $minor + 1, 0];
            } elseif ($base['segment_count'] >= 3) {
                $upperParts = [0, 0, $patch + 1];
            } elseif ($base['segment_count'] === 2) {
                $upperParts = [0, 1, 0];
            } else {
                $upperParts = [1, 0, 0];
            }
            return [
                ['op' => '>=', 'target' => $base],
                ['op' => '<', 'target' => ['parts' => $upperParts, 'pre' => ['0'], 'segment_count' => 3]],
            ];
        }

        if (strpos($atom, '~') === 0) {
            $base = self::parseSemverCore(substr($atom, 1));
            if ($base === null) {
                return null;
            }
            [$major, $minor] = $base['parts'];
            if ($base['segment_count'] >= 3) {
                $upperParts = [$major, $minor + 1, 0];
            } else {
                $upperParts = [$major + 1, 0, 0];
            }
            return [
                ['op' => '>=', 'target' => $base],
                ['op' => '<', 'target' => ['parts' => $upperParts, 'pre' => ['0'], 'segment_count' => 3]],
            ];
        }

        if (preg_match('/^(>=|<=|==|>|<|=)(.+)$/', $atom, $matches) === 1) {
            $op = $matches[1] === '=' ? '==' : $matches[1];
            $target = self::parseSemverCore($matches[2]);
            if ($target === null) {
                return null;
            }
            return [['op' => $op, 'target' => $target]];
        }

        // 纯版本号（如 "1.0.0"）按最低版本 >= 处理
        $plain = self::parseSemverCore($atom);
        if ($plain === null) {
            return null;
        }
        return [['op' => '>=', 'target' => $plain]];
    }

    /**
     * 完整解析版本约束表达式（先校验全部 OR 分支与 AND 原子语法，任一非法整体返回 null）
     *
     * @param string $constraint 版本约束表达式
     * @return array<int, array<int, array{op: string, target: array|null}>>|null
     */
    private static function parseConstraintExpression(string $constraint): ?array
    {
        $constraint = trim($constraint);
        if ($constraint === '') {
            return null;
        }

        $orBranches = explode('||', $constraint);
        $parsedBranches = [];
        foreach ($orBranches as $branch) {
            $branch = trim($branch);
            if ($branch === '') {
                return null;
            }
            // 拒绝首尾逗号及连续逗号产生的空条件（如 ">=1,,<2"）
            if (preg_match('/(^,)|(,$)|(,\s*,)/', $branch) === 1) {
                return null;
            }
            $normalizedBranch = preg_replace('/(?<=^|[\s,])(>=|<=|==|>|<|=|\^|~)\s+(?=[vV]?\d)/', '$1', $branch);
            if (!is_string($normalizedBranch)) {
                return null;
            }
            $atoms = preg_split('/[\s,]+/', trim($normalizedBranch), -1, PREG_SPLIT_NO_EMPTY);
            if (empty($atoms)) {
                return null;
            }
            $checks = [];
            foreach ($atoms as $atom) {
                $atomChecks = self::parseConstraintAtom($atom);
                if ($atomChecks === null) {
                    return null;
                }
                foreach ($atomChecks as $check) {
                    $checks[] = $check;
                }
            }
            $parsedBranches[] = $checks;
        }

        return !empty($parsedBranches) ? $parsedBranches : null;
    }

    /**
     * 校验已安装版本号是否满足模块依赖版本约束（支持 ^ / ~ / >= / <= / > / < / = / * / 纯最低版本 / 复合 AND / ||）
     *
     * 非法版本号、空表达式或包含任何非法分支的复合约束一律 fail-closed 返回 false。
     *
     * @param string $installedVersion 已安装模块版本号
     * @param string $constraint       版本约束表达式
     * @return bool
     */
    public static function satisfiesVersionConstraint(string $installedVersion, string $constraint): bool
    {
        $installed = self::parseSemverCore($installedVersion);
        if ($installed === null) {
            return false;
        }
        $branches = self::parseConstraintExpression($constraint);
        if ($branches === null) {
            return false;
        }

        foreach ($branches as $checks) {
            $allMatched = true;
            foreach ($checks as $check) {
                $op = $check['op'];
                if ($op === '*') {
                    continue;
                }
                $cmp = self::compareSemver($installed, $check['target']);
                if (
                    ($op === '>=' && $cmp < 0)
                    || ($op === '<=' && $cmp > 0)
                    || ($op === '>' && $cmp <= 0)
                    || ($op === '<' && $cmp >= 0)
                    || ($op === '==' && $cmp !== 0)
                ) {
                    $allMatched = false;
                    break;
                }
            }
            if ($allMatched) {
                return true;
            }
        }

        return false;
    }

    /**
     * 独立查询数据库中已安装的模块记录（不依赖 Config.inc.php 是否存在）
     *
     * @param string $module 模块名称
     * @return array|null
     */
    public function findInstalledModuleRecord(string $module): ?array
    {
        try {
            $moduleName = self::assertValidModuleName($module);
        } catch (\InvalidArgumentException $e) {
            return null;
        }
        $map = $this->getInstallModuleMap()['data'];
        return isset($map[$moduleName]) && is_array($map[$moduleName]) ? $map[$moduleName] : null;
    }

    /**
     * 统一校验模块是否允许执行常规卸载（拒绝非法名、系统模块及数据库/配置标记 iscore=1 的核心模块）
     *
     * @param mixed $module 模块名称
     * @return array{status: bool, data: array|null, msg: string}
     */
    public function checkUninstallAllowed($module): array
    {
        try {
            $moduleName = self::assertValidModuleName($module);
        } catch (\InvalidArgumentException $e) {
            return self::createReturn(false, null, $e->getMessage());
        }
        if (self::isSystemModule($moduleName)) {
            return self::createReturn(false, null, "核心系统模块 {$moduleName} 禁止卸载");
        }
        $installedRecord = $this->findInstalledModuleRecord($moduleName);
        if (!empty($installedRecord) && (int) ($installedRecord['iscore'] ?? 0) === 1) {
            return self::createReturn(false, null, "核心模块 {$moduleName} 禁止卸载");
        }
        $configFile = self::resolveSafeModuleFile($moduleName, 'Config.inc.php');
        if ($configFile !== null) {
            $moduleConfig = include $configFile;
            if (is_array($moduleConfig) && (int) ($moduleConfig['iscore'] ?? 0) === 1) {
                return self::createReturn(false, null, "核心模块 {$moduleName} 禁止卸载");
            }
        }
        return self::createReturn(true, ['module' => $moduleName, 'record' => $installedRecord], 'ok');
    }

    /**
     * 统一解析并校验模块内部文件路径（强制要求真实路径严格位于 base_path()/<module>/ 下，拒绝符号链接越界）
     *
     * @param string $module       模块名称
     * @param string $relativePath 相对模块目录的文件路径（如 Config.inc.php、install/Menu.php）
     * @return string|null 合法存在的真实绝对路径；不存在或越界返回 null
     */
    public static function resolveSafeModuleFile(string $module, string $relativePath): ?string
    {
        try {
            $moduleName = self::assertValidModuleName($module);
        } catch (\InvalidArgumentException $e) {
            return null;
        }
        $relativePath = ltrim(str_replace('\\', '/', trim($relativePath)), '/');
        if ($relativePath === ''
            || strpos($relativePath, '..') !== false
            || preg_match('/[\x00-\x1F\x7F]/', $relativePath) === 1
        ) {
            return null;
        }

        $baseRoot = realpath(base_path());
        if ($baseRoot === false) {
            return null;
        }
        $moduleDir = base_path() . $moduleName;
        if (is_link($moduleDir) || !is_dir($moduleDir)) {
            return null;
        }
        $realModuleDir = realpath($moduleDir);
        if ($realModuleDir === false || strpos($realModuleDir, $baseRoot . DIRECTORY_SEPARATOR) !== 0) {
            return null;
        }

        $targetPath = $realModuleDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        if (is_link($targetPath) || !is_file($targetPath)) {
            return null;
        }
        $realTarget = realpath($targetPath);
        if ($realTarget === false || strpos($realTarget, $realModuleDir . DIRECTORY_SEPARATOR) !== 0) {
            return null;
        }

        return $realTarget;
    }

    /**
     * 是否已安装
     *
     * @param $module
     *
     * @return bool
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    function isInstall($module)
    {
        try {
            $moduleName = self::assertValidModuleName($module);
        } catch (\InvalidArgumentException $e) {
            return false;
        }
        $map = $this->getInstallModuleMap()['data'];
        return isset($map[$moduleName]);
    }

    /**
     * 分析模块菜单同步计划
     *
     * @param string $module 模块目录名称
     * @return array
     */
    public function analyzeMenuSync(string $module): array
    {
        try {
            $moduleName = self::assertValidModuleName($module);
        } catch (\InvalidArgumentException $e) {
            return self::createReturn(false, null, $e->getMessage());
        }
        if (self::isSystemModule($moduleName)) {
            return self::createReturn(false, null, "系统模块 {$moduleName} 不支持菜单同步");
        }

        try {
            return (new ModuleMenuSynchronizer($moduleName))->analyze();
        } catch (Throwable $e) {
            return self::createReturn(false, null, $e->getMessage());
        }
    }

    /**
     * 执行模块菜单同步
     *
     * @param string $module 模块目录名称
     * @param string $expectedFingerprint 预览阶段计划指纹
     * @return array
     */
    public function syncMenu(string $module, string $expectedFingerprint): array
    {
        try {
            $moduleName = self::assertValidModuleName($module);
        } catch (\InvalidArgumentException $e) {
            return self::createReturn(false, null, $e->getMessage());
        }
        if (self::isSystemModule($moduleName)) {
            return self::createReturn(false, null, "系统模块 {$moduleName} 不支持菜单同步");
        }

        try {
            return (new ModuleMenuSynchronizer($moduleName))->sync($expectedFingerprint);
        } catch (Throwable $e) {
            return self::createReturn(false, null, $e->getMessage());
        }
    }

    /**
     * 获取已安装模块列表
     *
     * @return array
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    function getInstallModuleList()
    {
        $moduleList = Db::name('module')->select() ?: [];
        return self::createReturn(true, $moduleList);
    }

    /**
     * 获取已安装的模块对照表
     *
     * @return array
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    function getInstallModuleMap()
    {
        $list = $this->getInstallModuleList()['data'];
        $map = [];
        foreach ($list as $item) {
            $map[strtolower($item['module'])] = $item;
        }

        return self::createReturn(true, $map);
    }

    /**
     * 获取模块信息
     *
     * @param $module
     *
     * @return array
     */
    function getModuleInfo($module)
    {
        try {
            $moduleName = self::assertValidModuleName($module);
        } catch (\InvalidArgumentException $e) {
            return self::createReturn(false, null, $e->getMessage());
        }

        $realConfigFile = self::resolveSafeModuleFile($moduleName, 'Config.inc.php');
        if ($realConfigFile === null) {
            return self::createReturn(false, null, '找不到模块配置文件');
        }

        $moduleConfig = include $realConfigFile;
        if (!is_array($moduleConfig)) {
            return self::createReturn(false, null, '模块配置文件格式异常');
        }
        $depend = [];
        foreach (self::normalizeDepends($moduleConfig['depend'] ?? []) as $item) {
            $depend[] = [
                'module'  => $item['module'],
                'version' => $item['version'],
            ];
        }
        $moduleConfig['depend_list'] = $depend;
        $moduleConfig['module'] = $moduleName;
        $moduleConfig['install_time'] = '';
        $moduleInfo = $this->findInstalledModuleRecord($moduleName);
        if (!empty($moduleInfo) && isset($moduleInfo['installtime'])) {
            $moduleConfig['install_time'] = date('Y-m-d H:i', $moduleInfo['installtime']);
        }
        if (!empty($moduleInfo) && isset($moduleInfo['iscore'])) {
            $moduleConfig['iscore'] = ((int) $moduleInfo['iscore'] === 1 || (int) ($moduleConfig['iscore'] ?? 0) === 1) ? 1 : 0;
        }
        return self::createReturn(true, $moduleConfig);
    }

    /**
     * 获取本地模块
     *
     * @return array
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     */
    function getLocalModuleList()
    {
        //取得模块目录名称
        $dirs = glob(base_path().'*');
        $dirs_arr = [];

        foreach ($dirs as $path) {
            if (is_link($path) || !is_dir($path)) {
                continue;
            }
            //目录名称
            $pathName = basename($path);
            try {
                $normalizedName = self::assertValidModuleName($pathName);
            } catch (\InvalidArgumentException $e) {
                continue;
            }
            //系统模块隐藏
            if (self::isSystemModule($normalizedName)) {
                continue;
            }
            $safeConfigFile = self::resolveSafeModuleFile($normalizedName, 'Config.inc.php');
            if ($safeConfigFile !== null) {
                $dirs_arr[$normalizedName] = $safeConfigFile;
            }
        }

        $installedModuleMap = $this->getInstallModuleMap()['data'];
        $moduleList = [];
        foreach ($dirs_arr as $moduleDir => $moduleFilePath) {
            $moduleName = ucwords($moduleDir);
            $moduleInfo = isset($installedModuleMap[$moduleDir]) ? $installedModuleMap[$moduleDir] : null;
            $config = array(
                //真实模块目录
                'module_dir'   => $moduleDir,
                //模块目录
                'module'       => $moduleName,
                //模块名称
                'modulename'   => $moduleName,
                //图标地址，远程地址
                'icon'         => '',
                //模块介绍地址
                'address'      => '',
                //模块简介
                'introduce'    => '',
                //模块作者
                'author'       => '',
                //作者地址
                'authorsite'   => '',
                //作者邮箱
                'authoremail'  => '',
                //版本号，请不要带除数字外的其他字符
                'version'      => '',
                //适配最低CMS版本，
                'adaptation'   => '',
                //签名
                'sign'         => '',
                //依赖模块
                'depend'       => array(),
                //行为
                'tags'         => array(),
                //缓存
                'cache'        => array(),
                // 安装时间
                'install_time' => $moduleInfo && isset($moduleInfo['installtime']) ? date('Y-m-d H:i', $moduleInfo['installtime']) : ''
            );
            // Config.inc.php 存在且已通过安全路径校验才认为是模块
            $moduleConfig = include $moduleFilePath;
            if (is_array($moduleConfig)) {
                $moduleList[] = array_merge($config, $moduleConfig);
            }
        }

        return self::createReturn(true, $moduleList);
    }

}
