<?php

namespace app\install\service;

use think\facade\App;
use think\facade\Db;
use think\facade\Log;
use app\common\contract\ModuleLifecycle;
use app\common\service\InstallState;
use app\common\libs\helper\SqlHelper;
use app\common\libs\helper\StringHelper;

class InstallService
{
    const INSTALL_STATE_KEY = 'ztbcms_install_state';
    const INSTALL_CONFIG_KEY = 'ztbcms_install_config';
    const MIN_PHP_VERSION = '7.4';
    const MAX_PHP_VERSION = '8.4';
    const MIN_MANAGER_PWD_LENGTH = 6;
    const INSTALL_FINISHED_STEP = 999999;
    const ENV_INSTALL_MARKER = InstallState::ENV_INSTALL_MARKER;

    /**
     * 命令行安装状态缓存
     *
     * @var array|null
     */
    protected $runtimeInstallState;

    /**
     * 已通过连接测试的数据库配置签名
     *
     * @var string|null
     */
    protected $verifiedDbConnectionKey;

    /**
     * 安装 SQL 语句切分缓存（按表前缀缓存）
     *
     * @var array
     */
    protected $sqlStatementsCache = [];

    /**
     * 检查系统环境
     *
     * @return array
     */
    public function checkEnvironment()
    {
        $err = 0;
        $items = [];

        $_php_version = phpversion();
        $mini_php_version = self::MIN_PHP_VERSION;
        $max_php_version = self::MAX_PHP_VERSION;
        $isPhpValid = version_compare($_php_version, $mini_php_version, '>=')
            && version_compare($_php_version, $max_php_version, '<');
        $phpGroup = [
            'name' => 'PHP版本',
            'require' => '>=' . $mini_php_version . ' <' . $max_php_version,
            'current' => $_php_version,
            'status' => $isPhpValid,
        ];
        $items[] = $phpGroup;
        if (!$isPhpValid) {
            $err++;
        }

        $isUploadValid = (bool) ini_get('file_uploads');
        $uploadMaxFilesize = ini_get('upload_max_filesize');
        $uploadGroup = [
            'name' => '文件上传',
            'require' => '开启',
            'current' => $isUploadValid ? $uploadMaxFilesize : '禁止上传',
            'status' => $isUploadValid,
        ];
        $items[] = [
            'name' => '文件上传',
            'require' => '开启',
            'current' => $isUploadValid ? $uploadMaxFilesize : '禁止',
            'status' => $isUploadValid,
        ];
        if (!$isUploadValid) {
            $err++;
        }

        $isSessionValid = function_exists('session_start');
        $sessionGroup = [
            'name' => 'Session',
            'require' => '支持',
            'current' => $isSessionValid ? '支持' : '不支持',
            'status' => $isSessionValid,
        ];
        $items[] = $sessionGroup;
        if (!$isSessionValid) {
            $err++;
        }

        $envFile = root_path() . '.env';
        $hasEnvFile = file_exists($envFile);
        $folders = [
            $hasEnvFile ? '.env' : './',
            'runtime/',
            'app/install/',
        ];
        $folderGroups = [];
        foreach ($folders as $dir) {
            if ($dir === '.env') {
                $path = $envFile;
            } elseif ($dir === './') {
                $path = root_path();
            } else {
                $path = root_path() . $dir;
            }
            if ($dir === 'runtime/' && !is_dir($path)) {
                @mkdir($path, 0755, true);
            }
            $isReadable = is_readable($path);
            $isWritable = is_writable($path);
            $isValid = $isReadable && $isWritable;
            $folderGroups[] = [
                'dir' => $dir,
                'is_readable' => $isReadable,
                'is_writable' => $isWritable,
                'status' => $isValid,
            ];
            $items[] = [
                'name' => '目录权限: ' . $dir,
                'require' => '可读写',
                'current' => ($isReadable ? '可读 ' : '不可读 ') . ($isWritable ? '可写' : '不可写'),
                'status' => $isValid,
            ];
            if (!$isValid) {
                $err++;
            }
        }

        $extensions = ['pdo', 'pdo_mysql'];
        $extensionGroups = [];
        foreach ($extensions as $ext) {
            $isValid = extension_loaded($ext);
            $extensionGroups[] = [
                'name' => $ext,
                'status' => $isValid,
            ];
            $items[] = [
                'name' => '核心扩展: ' . $ext,
                'require' => '开启',
                'current' => $isValid ? '已开启' : '未开启',
                'status' => $isValid,
            ];
            if (!$isValid) {
                $err++;
            }
        }

        $functions = ['mb_strlen', 'curl_init'];
        $functionGroups = [];
        foreach ($functions as $func) {
            $isValid = function_exists($func);
            $functionGroups[] = [
                'name' => $func,
                'status' => $isValid,
            ];
            $items[] = [
                'name' => '核心函数: ' . $func,
                'require' => '支持',
                'current' => $isValid ? '支持' : '不支持',
                'status' => $isValid,
            ];
            if (!$isValid) {
                $err++;
            }
        }

        return [
            'status' => $err === 0,
            'err_count' => $err,
            'items' => $items,
            'groups' => [
                'php' => $phpGroup,
                'upload' => $uploadGroup,
                'session' => $sessionGroup,
                'folders' => $folderGroups,
                'extensions' => $extensionGroups,
                'functions' => $functionGroups,
            ],
        ];
    }

    /**
     * 校验数据库连接配置
     *
     * @param array $config
     * @param bool $requirePrefix
     * @return array
     */
    public function validateDbConfig(array $config, bool $requirePrefix = false): array
    {
        $dbHost = trim((string) ($config['db_host'] ?? ''));
        if ($dbHost === '') {
            return ['status' => false, 'msg' => '数据库服务器地址不能为空'];
        }

        $dbPort = trim((string) ($config['db_port'] ?? ''));
        if ($dbPort === '') {
            return ['status' => false, 'msg' => '数据库服务器端口不能为空'];
        }
        if (!ctype_digit($dbPort) || (int) $dbPort < 1 || (int) $dbPort > 65535) {
            return ['status' => false, 'msg' => '数据库服务器端口格式不正确'];
        }

        $dbUser = trim((string) ($config['db_user'] ?? ''));
        if ($dbUser === '') {
            return ['status' => false, 'msg' => '数据库用户名不能为空'];
        }

        $dbName = trim((string) ($config['db_name'] ?? ''));
        if ($dbName === '') {
            return ['status' => false, 'msg' => '数据库名不能为空'];
        }
        if (!preg_match('/^[a-z0-9_]+$/i', $dbName)) {
            return ['status' => false, 'msg' => '数据库名格式不正确，仅支持字母、数字和下划线'];
        }

        $dbPrefix = trim((string) ($config['db_prefix'] ?? ''));
        if ($requirePrefix && $dbPrefix === '') {
            return ['status' => false, 'msg' => '数据库表前缀不能为空'];
        }
        if ($dbPrefix !== '' && !preg_match('/^[a-z0-9_]+$/i', $dbPrefix)) {
            return ['status' => false, 'msg' => '数据库表前缀格式不正确，仅支持字母、数字和下划线'];
        }

        return ['status' => true, 'msg' => ''];
    }

    /**
     * 校验完整安装参数
     *
     * @param array $config
     * @return array
     */
    public function validateInstallConfig(array $config): array
    {
        $dbValidateRes = $this->validateDbConfig($config, true);
        if (!$dbValidateRes['status']) {
            return $dbValidateRes;
        }

        $manager = trim((string) ($config['manager'] ?? ''));
        if ($manager === '') {
            return ['status' => false, 'msg' => '管理员帐号不能为空'];
        }

        $managerPwd = (string) ($config['manager_pwd'] ?? '');
        if ($managerPwd === '') {
            return ['status' => false, 'msg' => '管理员密码不能为空'];
        }
        if (mb_strlen($managerPwd, 'UTF-8') < self::MIN_MANAGER_PWD_LENGTH) {
            return ['status' => false, 'msg' => '管理员密码长度不能少于' . self::MIN_MANAGER_PWD_LENGTH . '位'];
        }

        if (array_key_exists('manager_ckpwd', $config)) {
            $managerCkpwd = (string) ($config['manager_ckpwd'] ?? '');
            if ($managerCkpwd === '') {
                return ['status' => false, 'msg' => '重复密码不能为空'];
            }
            if ($managerCkpwd !== $managerPwd) {
                return ['status' => false, 'msg' => '两次输入的密码不一致'];
            }
        }

        $managerEmail = trim((string) ($config['manager_email'] ?? ''));
        if ($managerEmail === '') {
            return ['status' => false, 'msg' => '管理员邮箱不能为空'];
        }
        if (filter_var($managerEmail, FILTER_VALIDATE_EMAIL) === false) {
            return ['status' => false, 'msg' => '管理员邮箱格式不正确'];
        }

        return ['status' => true, 'msg' => ''];
    }

    /**
     * 测试链接数据库
     *
     * @param array $config
     * @return array
     */
    public function testDbConnection($config)
    {
        $validateRes = $this->validateDbConfig(is_array($config) ? $config : [], false);
        if (!$validateRes['status']) {
            $this->verifiedDbConnectionKey = null;
            return ['status' => false, 'data' => null, 'msg' => $validateRes['msg']];
        }

        $db_config = config('database');
        $db_config['connections']['install'] = [
            'type'     => 'mysql',
            'hostname' => $config['db_host'] ?? '',
            'database' => $config['db_name'] ?? '',
            'username' => $config['db_user'] ?? '',
            'password' => $config['db_pwd'] ?? '',
            'hostport' => $config['db_port'] ?? '',
            'prefix'   => $config['db_prefix'] ?? '',
            'charset'  => 'utf8mb4',
            'params'   => [],
        ];
        config($db_config, 'database');

        try {
            Db::connect('install', true)->query('SELECT 1');
            $this->verifiedDbConnectionKey = $this->createDbConnectionKey($config);

            return ['status' => true, 'data' => $db_config['connections']['install'], 'msg' => '数据库链接成功'];
        } catch (\Throwable $exception) {
            $this->verifiedDbConnectionKey = null;
            return ['status' => false, 'data' => null, 'msg' => '数据库链接配置失败:' . $exception->getMessage()];
        }
    }

    /**
     * 检查是否存在安装锁文件
     *
     * @return bool
     */
    public function hasInstallLock(): bool
    {
        return InstallState::hasInstallLock();
    }

    /**
     * 检查 .env 中是否已包含安装器生成的配置区块
     *
     * @return bool
     */
    public function hasInstallEnvBlock(): bool
    {
        return InstallState::hasInstallEnvBlock();
    }

    /**
     * 判断系统是否已安装（锁文件或 .env 安装配置任一存在即视为已安装）
     *
     * @return bool
     */
    public function isInstalled(): bool
    {
        return InstallState::isInstalled();
    }

    /**
     * 检测目标数据库中是否已存在核心 user 表
     *
     * @param string $dbName
     * @param string $dbPrefix
     * @return bool
     */
    public function hasExistingUserTable(string $dbName, string $dbPrefix): bool
    {
        $rows = Db::connect('install')->query(
            'SELECT 1 FROM information_schema.tables WHERE table_schema = ? AND table_name = ? LIMIT 1',
            [$dbName, $dbPrefix . 'user']
        );

        return !empty($rows);
    }

    /**
     * 执行分步安装
     *
     * @param array $config
     * @param int $n
     * @param bool $allowOverwrite 是否允许覆盖已存在的安装配置与数据表（仅 CLI 显式指定时开启）
     * @return array
     */
    public function executeInstallStep($config, $n = 0, bool $allowOverwrite = false)
    {
        $n = (int) $n;
        $prefixLogs = [];

        if ($n < 0) {
            $errMsg = '非法安装步骤参数';
            return $this->createResponse(false, null, [$this->buildLogItem(false, $errMsg)], $errMsg);
        }

        $lockRes = $this->acquireInstallLock();
        if (!$lockRes['status']) {
            $errMsg = $lockRes['msg'];
            return $this->createResponse(false, null, [$this->buildLogItem(false, $errMsg)], $errMsg);
        }

        $lockHandle = $lockRes['handle'];
        try {
            return $this->executeInstallStepLocked($config, $n, $allowOverwrite, $prefixLogs);
        } finally {
            $this->releaseInstallLock($lockHandle);
        }
    }

    /**
     * 在已持有安装排他锁的前提下执行安装步骤（避免 TOCTOU 竞态）
     *
     * @param array $config
     * @param int   $n
     * @param bool  $allowOverwrite
     * @param array $prefixLogs
     * @return array
     */
    protected function executeInstallStepLocked($config, int $n, bool $allowOverwrite, array $prefixLogs = [])
    {
        if (!$allowOverwrite && $this->isInstalled()) {
            $errMsg = '系统已安装（检测到 install.lock、.env 安装配置或环境变量数据库配置），禁止在非覆盖模式下重新安装';
            return $this->createResponse(false, null, [$this->buildLogItem(false, $errMsg)], $errMsg);
        }

        $validateRes = $this->validateInstallConfig(is_array($config) ? $config : []);
        if (!$validateRes['status']) {
            if ($n > 0) {
                $this->markInstallFailed();
            }
            return $this->createResponse(false, null, [$this->buildLogItem(false, $validateRes['msg'])], $validateRes['msg']);
        }

        if ($n > 0) {
            $stateRes = $this->validateRunningState($config);
            if (!$stateRes['status']) {
                return $stateRes;
            }
        }

        if ($this->verifiedDbConnectionKey !== $this->createDbConnectionKey($config)) {
            $res = $this->testDbConnection($config);
            if (!$res['status']) {
                if ($n > 0) {
                    $this->markInstallFailed();
                }
                return $this->createResponse(false, null, [$this->buildLogItem(false, $res['msg'])], $res['msg']);
            }
        }

        $db_config = config('database');
        $db_config['default'] = 'install';
        config($db_config, 'database');

        if ($n === 0) {
            $startRes = $this->prepareInstallStart($config);
            if (!$startRes['status']) {
                return $startRes;
            }
            $prefixLogs = $startRes['data']['logs'] ?? [];

            $dbName = (string) ($config['db_name'] ?? '');
            $dbPrefix = (string) ($config['db_prefix'] ?? '');
            if (!$allowOverwrite && $this->hasExistingUserTable($dbName, $dbPrefix)) {
                $this->clearInstallState();
                $errMsg = "目标数据库已存在 {$dbPrefix}user 表，为防止现有数据被清空，禁止覆盖安装；请更换空库/表前缀，或通过命令行使用 --overwrite 参数重装";
                return $this->createResponse(false, null, [$this->buildLogItem(false, $errMsg)], $errMsg);
            }
        }

        $sqlFormat = $this->loadInstallSqlStatements($config['db_prefix'] ?? '');
        $counts = count($sqlFormat);
        if ($n > $counts) {
            $errMsg = '安装步骤参数超出范围';
            return $this->createResponse(false, null, [$this->buildLogItem(false, $errMsg)], $errMsg);
        }

        for ($i = $n; $i < $counts; $i++) {
            $sql = trim($sqlFormat[$i]);
            if ($sql === '') {
                continue;
            }

            if (preg_match('/^\s*CREATE\s+(TEMPORARY\s+)?TABLE\b/i', $sql, $createMatches) === 1) {
                $isTemporaryTable = !empty($createMatches[1]);
                $tableName = $this->extractTableName($sql);

                try {
                    Db::execute($sql);
                    if (!$isTemporaryTable && $tableName !== '' && $tableName !== '未知表') {
                        $this->appendCreatedTable($tableName);
                    }
                    $logs = $prefixLogs;
                    $logs[] = $this->buildLogItem(true, '创建数据表 ' . $tableName . '，完成');

                    return $this->createResponse(true, $i + 1, $logs, '创建数据表 ' . $tableName . '，完成');
                } catch (\Throwable $e) {
                    $this->markInstallFailed();
                    $this->writeInstallLog('创建数据表失败', $e, $sql);

                    $logs = $prefixLogs;
                    $logs[] = $this->buildLogItem(false, '创建数据表 ' . $tableName . '，失败: ' . $e->getMessage());

                    return $this->createResponse(false, null, $logs, '创建数据表 ' . $tableName . ' 失败: ' . $e->getMessage());
                }
            }

            try {
                Db::execute($sql);
            } catch (\Throwable $e) {
                $this->markInstallFailed();
                $this->writeInstallLog('SQL执行失败', $e, $sql);

                $shortSql = mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags($sql))), 0, 60);
                $logs = $prefixLogs;
                $logs[] = $this->buildLogItem(false, '执行异常: ' . $shortSql . ' (' . $e->getMessage() . ')');

                return $this->createResponse(false, null, $logs, '安装 SQL 执行失败: ' . $e->getMessage());
            }
        }

        return $this->finishInstall($config, $prefixLogs);
    }

    /**
     * 完成安装剩余操作
     *
     * @param array $config
     * @param array $prefixLogs
     * @return array
     */
    protected function finishInstall(array $config, array $prefixLogs = [])
    {
        try {
            Db::name('config')->where('varname', 'sitename')->update(['value' => $config['sitename'] ?? '']);
            Db::name('config')->where('varname', 'siteurl')->update(['value' => $config['siteurl'] ?? '']);
            Db::name('config')->where('varname', 'siteinfo')->update(['value' => $config['siteinfo'] ?? '']);
            Db::name('config')->where('varname', 'sitekeywords')->update(['value' => $config['sitekeywords'] ?? '']);
            Db::name('config')->where('varname', 'siteemail')->update(['value' => $config['manager_email'] ?? '']);

            $verify = StringHelper::genRandomString(6);
            $time = time();
            $password = $config['manager_pwd'] ?? '';
            $passwordEnc = md5($password . md5($verify));
            $adminData = [
                'username'        => $config['manager'] ?? '',
                'nickname'        => '超级管理员',
                'password'        => $passwordEnc,
                'bind_account'    => '',
                'last_login_time' => $time,
                'last_login_ip'   => $config['ip'] ?? '127.0.0.1',
                'verify'          => $verify,
                'email'           => $config['manager_email'] ?? '',
                'remark'          => '',
                'create_time'     => $time,
                'update_time'     => $time,
                'status'          => '1',
                'role_id'         => '1',
                'info'            => '',
            ];

            if (!Db::name('user')->insert($adminData)) {
                throw new \RuntimeException('添加管理员失败');
            }

            $moduleService = app(ModuleLifecycle::class);
            foreach (['admin', 'common'] as $module) {
                $moduleRes = $moduleService->install($module);
                if (!$moduleRes['status']) {
                    throw new \RuntimeException('安装模块 ' . $module . ' 失败: ' . ($moduleRes['msg'] ?? '未知错误'));
                }
                $this->appendInstalledModule($module);
            }

            $envTemplatePath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'env.example';
            $strEnv = file_get_contents($envTemplatePath);
            $strEnv = strtr($strEnv, [
                '#DB_HOST#'       => $this->formatEnvValue($config['db_host'] ?? '127.0.0.1', '数据库地址'),
                '#DB_NAME#'       => $this->formatEnvValue($config['db_name'] ?? '', '数据库名称'),
                '#DB_USER#'       => $this->formatEnvValue($config['db_user'] ?? 'root', '数据库用户名'),
                '#DB_PWD#'        => $this->formatEnvValue($config['db_pwd'] ?? '', '数据库密码'),
                '#DB_PORT#'       => $this->formatEnvValue($config['db_port'] ?? '3306', '数据库端口'),
                '#DB_PREFIX#'     => $this->formatEnvValue($config['db_prefix'] ?? 'ztb_', '数据表前缀'),
                '#COOKIE_PREFIX#' => $this->formatEnvValue(bin2hex(random_bytes(3)) . '_', 'COOKIE_PREFIX'),
                '#CACHE_PREFIX#'  => $this->formatEnvValue(bin2hex(random_bytes(3)) . '_', 'CACHE_PREFIX'),
            ]);

            $envTarget = root_path() . '.env';
            $envExistedBeforeWrite = file_exists($envTarget);
            $previousEnvContent = $envExistedBeforeWrite ? file_get_contents($envTarget) : false;
            if ($envExistedBeforeWrite && $previousEnvContent === false) {
                throw new \RuntimeException('读取现有配置文件失败');
            }

            $this->snapshotEnvIfNeeded($envExistedBeforeWrite, is_string($previousEnvContent) ? $previousEnvContent : '');

            if ($envExistedBeforeWrite) {
                $newEnv = $this->mergeInstallEnvContent((string) $previousEnvContent, $strEnv);
            } else {
                $newEnv = $strEnv;
            }
            $this->writeEnvFileAtomically($envTarget, $newEnv);

            if (!touch(install_lock_path())) {
                $this->rollbackEnvOnImmediateFailure($envTarget, $envExistedBeforeWrite, $previousEnvContent);
                throw new \RuntimeException('写入安装锁文件失败');
            }

            $this->clearInstallState();

            $logs = $prefixLogs;
            $logs[] = $this->buildLogItem(true, '安装完成');
            return $this->createResponse(true, self::INSTALL_FINISHED_STEP, $logs, '安装完成');
        } catch (\Throwable $e) {
            $this->markInstallFailed();
            $this->writeInstallLog('安装收尾失败', $e);

            $logs = $prefixLogs;
            $logs[] = $this->buildLogItem(false, '安装收尾失败: ' . $e->getMessage());

            return $this->createResponse(false, null, $logs, '安装失败: ' . $e->getMessage());
        }
    }

    /**
     * 格式化写入 .env 的配置值（拒绝双引号与换行符，并使用双引号包裹）
     *
     * @param mixed $value
     * @param string $fieldName
     * @return string
     */
    protected function formatEnvValue($value, string $fieldName = '配置项'): string
    {
        $str = (string) $value;
        if (preg_match('/["\r\n\0]/', $str)) {
            throw new \RuntimeException($fieldName . '不能包含双引号或换行符');
        }

        return '"' . $str . '"';
    }

    /**
     * 准备新一轮安装
     *
     * @param array $config
     * @return array
     */
    protected function prepareInstallStart(array $config)
    {
        $state = $this->getInstallState();
        $logs = [];

        if (!empty($state) && in_array($state['status'] ?? '', ['running', 'failed'], true)) {
            $currentSignature = $this->createDbSignature($config);
            $savedSignature = $state['db_signature'] ?? '';

            if ($savedSignature === $currentSignature) {
                $cleanupRes = $this->cleanupFailedInstall($state);
                $logs = array_merge($logs, $cleanupRes['logs'] ?? []);
                if (!$cleanupRes['status']) {
                    return $this->createResponse(false, null, $logs, '清理上一次未完成安装残留失败，请先手动处理后重试');
                }
            } else {
                $logs[] = $this->buildLogItem(true, '检测到旧的未完成安装记录，但数据库配置已变化，已按全新安装处理');
            }
        }

        // 替换进度记录，保留当前 Web 会话中下一步仍需使用的表单配置。
        $this->saveInstallState($this->createEmptyInstallState($config));

        return $this->createResponse(true, null, $logs);
    }

    /**
     * 校验当前运行中的安装状态
     *
     * @param array $config
     * @return array
     */
    protected function validateRunningState(array $config)
    {
        $state = $this->getInstallState();
        if (empty($state)) {
            return $this->createResponse(false, null, [$this->buildLogItem(false, '安装状态已失效，请返回上一步重新开始安装')], '安装状态已失效，请重新开始安装');
        }

        if (($state['db_signature'] ?? '') !== $this->createDbSignature($config)) {
            $this->clearInstallState();
            return $this->createResponse(false, null, [$this->buildLogItem(false, '数据库配置已变化，请重新开始安装')], '数据库配置已变化，请重新开始安装');
        }

        if (($state['status'] ?? '') !== 'running') {
            return $this->createResponse(false, null, [$this->buildLogItem(false, '安装已中断，请重新开始安装')], '安装已中断，请重新开始安装');
        }

        return ['status' => true, 'data' => null, 'msg' => ''];
    }

    /**
     * 重新开始安装前清理上一次残留
     *
     * @param array $state
     * @return array
     */
    protected function cleanupFailedInstall(array $state)
    {
        $logs = [];
        $hasError = false;
        $moduleService = app(ModuleLifecycle::class);

        $logs[] = $this->buildLogItem(true, '检测到上一次未完成安装，开始清理残留');

        $modules = array_reverse($state['installed_modules'] ?? []);
        foreach ($modules as $module) {
            try {
                // 安装失败回滚阶段允许显式清理已部分落盘的核心系统模块
                $res = $moduleService->uninstall($module, true);
                if (!($res['status'] ?? false)) {
                    $hasError = true;
                    $logs[] = $this->buildLogItem(false, '清理模块 ' . $module . ' 失败: ' . ($res['msg'] ?? '未知错误'));
                    continue;
                }
                $logs[] = $this->buildLogItem(true, '清理模块 ' . $module . '，完成');
            } catch (\Throwable $e) {
                $hasError = true;
                $logs[] = $this->buildLogItem(false, '清理模块 ' . $module . ' 失败: ' . $e->getMessage());
                $this->writeInstallLog('清理模块失败', $e);
            }
        }

        $envSnapshot = $state['env_snapshot'] ?? [];
        if (!empty($envSnapshot['captured'])) {
            $envTarget = root_path() . '.env';
            if (!empty($envSnapshot['exists'])) {
                if (!empty($envSnapshot['had_install_block'])) {
                    $hasError = true;
                    $logs[] = $this->buildLogItem(false, '配置文件 .env 包含已有安装区块且被上次中断的安装覆盖，无法自动还原，请先手动恢复 .env 后重试');
                } elseif (file_exists($envTarget)) {
                    try {
                        $existingEnv = @file_get_contents($envTarget);
                        if ($existingEnv === false) {
                            throw new \RuntimeException('读取现有配置文件失败');
                        }
                        $cleanedEnv = $this->stripInstallEnvBlock($existingEnv);
                        $this->writeEnvFileAtomically($envTarget, $cleanedEnv);
                        $logs[] = $this->buildLogItem(true, '恢复配置文件，完成');
                    } catch (\Throwable $e) {
                        $hasError = true;
                        $logs[] = $this->buildLogItem(false, '恢复配置文件失败: ' . $e->getMessage());
                        $this->writeInstallLog('恢复配置文件失败', $e);
                    }
                }
            } elseif (file_exists($envTarget)) {
                if (!@unlink($envTarget)) {
                    $hasError = true;
                    $logs[] = $this->buildLogItem(false, '删除上次生成的配置文件失败');
                } else {
                    $logs[] = $this->buildLogItem(true, '删除上次生成的配置文件，完成');
                }
            }
        }

        $tables = array_reverse($state['created_tables'] ?? []);
        foreach ($tables as $tableName) {
            try {
                Db::execute('DROP TABLE IF EXISTS ' . $this->quoteTableIdentifier((string) $tableName));
                $logs[] = $this->buildLogItem(true, '清理数据表 ' . $tableName . '，完成');
            } catch (\Throwable $e) {
                $hasError = true;
                $logs[] = $this->buildLogItem(false, '清理数据表 ' . $tableName . ' 失败: ' . $e->getMessage());
                $this->writeInstallLog('清理数据表失败', $e);
            }
        }

        if ($hasError) {
            $this->clearInstallState();
            $logs[] = $this->buildLogItem(false, '上一次安装残留清理未完全成功，请先手动处理后再重试');
            return ['status' => false, 'logs' => $logs];
        }

        $logs[] = $this->buildLogItem(true, '上一次安装残留已清理完成，开始重新安装');
        return ['status' => true, 'logs' => $logs];
    }

    /**
     * 读取安装 SQL
     *
     * @param string $dbPrefix
     * @return array
     */
    protected function loadInstallSqlStatements($dbPrefix)
    {
        $prefixKey = (string) $dbPrefix;
        if (!isset($this->sqlStatementsCache[$prefixKey])) {
            $sqldata = file_get_contents(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'cms.sql');
            $this->sqlStatementsCache[$prefixKey] = SqlHelper::splitSQL($sqldata, $dbPrefix);
        }

        return $this->sqlStatementsCache[$prefixKey];
    }

    /**
     * 创建空安装状态
     *
     * @param array $config
     * @return array
     */
    protected function createEmptyInstallState(array $config)
    {
        return [
            'status' => 'running',
            'db_signature' => $this->createDbSignature($config),
            'created_tables' => [],
            'env_snapshot' => [
                'captured' => false,
                'exists' => false,
                'had_install_block' => false,
            ],
            'installed_modules' => [],
            'started_at' => time(),
        ];
    }

    /**
     * 记录创建成功的数据表
     *
     * @param string $tableName
     * @return void
     */
    protected function appendCreatedTable($tableName)
    {
        if ($tableName === '') {
            return;
        }

        $state = $this->getInstallState();
        if (empty($state)) {
            return;
        }

        $tables = $state['created_tables'] ?? [];
        if (!in_array($tableName, $tables, true)) {
            $tables[] = $tableName;
            $state['created_tables'] = $tables;
            $this->saveInstallState($state);
        }
    }

    /**
     * 记录已安装模块
     *
     * @param string $module
     * @return void
     */
    protected function appendInstalledModule($module)
    {
        if ($module === '') {
            return;
        }

        $state = $this->getInstallState();
        if (empty($state)) {
            return;
        }

        $modules = $state['installed_modules'] ?? [];
        if (!in_array($module, $modules, true)) {
            $modules[] = $module;
            $state['installed_modules'] = $modules;
            $this->saveInstallState($state);
        }
    }

    /**
     * 记录 .env 初始状态（不保存文件内容，避免残留明文密码）
     *
     * @param bool|null $exists
     * @param string $existingContent
     * @return void
     */
    protected function snapshotEnvIfNeeded(?bool $exists = null, string $existingContent = '')
    {
        $state = $this->getInstallState();
        if (empty($state)) {
            return;
        }

        $snapshot = $state['env_snapshot'] ?? [];
        if (!empty($snapshot['captured'])) {
            return;
        }

        $envTarget = root_path() . '.env';
        if ($exists === null) {
            $exists = file_exists($envTarget);
            $existingContent = $exists ? (string) file_get_contents($envTarget) : '';
        }
        $hadInstallBlock = $exists && (bool) preg_match(
            '/' . preg_quote(InstallState::ENV_INSTALL_MARKER, '/') . '.*?' . preg_quote(InstallState::ENV_INSTALL_END_MARKER, '/') . '/s',
            $existingContent
        );

        $state['env_snapshot'] = [
            'captured' => true,
            'exists' => $exists,
            'had_install_block' => $hadInstallBlock,
        ];

        $this->saveInstallState($state);
    }

    /**
     * 校验 .env 中安装区块标记完整性并合并安装配置区块
     *
     * @param string $existingEnv  现有 .env 内容
     * @param string $installBlock 待写入的安装区块内容
     * @return string
     */
    protected function mergeInstallEnvContent(string $existingEnv, string $installBlock): string
    {
        $blockRange = $this->locateInstallEnvBlock($existingEnv);
        if ($blockRange !== null) {
            return substr($existingEnv, 0, $blockRange['start'])
                . $installBlock
                . substr($existingEnv, $blockRange['end']);
        }

        if (trim($existingEnv) === '') {
            return $installBlock;
        }

        return rtrim($existingEnv) . PHP_EOL . PHP_EOL . $installBlock;
    }

    /**
     * 校验 .env 中安装区块标记完整性并移除该区块
     *
     * @param string $existingEnv 现有 .env 内容
     * @return string
     */
    protected function stripInstallEnvBlock(string $existingEnv): string
    {
        $blockRange = $this->locateInstallEnvBlock($existingEnv);
        if ($blockRange === null) {
            return $existingEnv;
        }

        $before = rtrim(substr($existingEnv, 0, $blockRange['start']), "\r\n");
        $after = ltrim(substr($existingEnv, $blockRange['end']), "\r\n");
        if ($before !== '' && $after !== '') {
            return $before . PHP_EOL . PHP_EOL . $after;
        }

        return $before . $after;
    }

    /**
     * 定位 .env 中唯一合法的 ZTBCMS 安装区块起止字节位置
     * 若标记缺失一半、顺序颠倒或重复出现，立即抛出异常防止静默损坏或追加重复区块
     *
     * @param string $content .env 文件内容
     * @return array{start: int, end: int}|null
     */
    protected function locateInstallEnvBlock(string $content): ?array
    {
        $startMarker = InstallState::ENV_INSTALL_MARKER;
        $endMarker = InstallState::ENV_INSTALL_END_MARKER;
        $startCount = substr_count($content, $startMarker);
        $endCount = substr_count($content, $endMarker);

        if ($startCount === 0 && $endCount === 0) {
            return null;
        }

        if ($startCount !== 1 || $endCount !== 1) {
            throw new \RuntimeException('现有 .env 文件包含不完整或重复的 ZTBCMS 安装配置区块标记，请先手动修复 .env 后重试');
        }

        $startPos = strpos($content, $startMarker);
        $endPos = strpos($content, $endMarker);
        if ($startPos === false || $endPos === false || $endPos < $startPos) {
            throw new \RuntimeException('现有 .env 文件包含顺序异常的 ZTBCMS 安装配置区块标记，请先手动修复 .env 后重试');
        }

        return [
            'start' => $startPos,
            'end' => $endPos + strlen($endMarker),
        ];
    }

    /**
     * 使用同目录临时文件 + LOCK_EX + chmod(0600) + rename 原子写入 .env
     *
     * @param string $envTarget 目标 .env 文件路径
     * @param string $content   待写入内容
     * @return void
     */
    protected function writeEnvFileAtomically(string $envTarget, string $content): void
    {
        $dir = dirname($envTarget);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('配置文件目录不可用');
        }

        $tmpFile = $dir . DIRECTORY_SEPARATOR . '.env.tmp.' . bin2hex(random_bytes(8));
        $written = @file_put_contents($tmpFile, $content, LOCK_EX);
        if ($written === false) {
            @unlink($tmpFile);
            throw new \RuntimeException('写入临时配置文件失败');
        }

        if (!@chmod($tmpFile, 0600)) {
            @unlink($tmpFile);
            throw new \RuntimeException('设置临时配置文件权限失败');
        }

        if (!@rename($tmpFile, $envTarget)) {
            @unlink($tmpFile);
            throw new \RuntimeException('原子替换配置文件失败');
        }
    }

    /**
     * 当 finishInstall 写入 .env 后紧邻步骤（如写锁）失败时，使用内存中的原始内容立即回滚
     *
     * @param string $envTarget
     * @param bool $envExistedBeforeWrite
     * @param string|false $previousEnvContent
     * @return void
     */
    protected function rollbackEnvOnImmediateFailure(string $envTarget, bool $envExistedBeforeWrite, $previousEnvContent)
    {
        $restored = false;
        if ($envExistedBeforeWrite && is_string($previousEnvContent)) {
            try {
                $this->writeEnvFileAtomically($envTarget, $previousEnvContent);
                $restored = true;
            } catch (\Throwable $e) {
                $this->writeInstallLog('回滚配置文件失败', $e);
                $restored = false;
            }
        } elseif (!$envExistedBeforeWrite) {
            $restored = !file_exists($envTarget) || @unlink($envTarget);
        }

        if ($restored) {
            $state = $this->getInstallState();
            if (!empty($state) && isset($state['env_snapshot'])) {
                $state['env_snapshot']['captured'] = false;
                $this->saveInstallState($state);
            }
        }
    }

    /**
     * 获取安装进程级互斥锁文件路径
     * 固定锚定项目根 runtime 目录，避免 ThinkPHP 多应用模式下 Web（runtime/install/...）与 CLI 锁文件分离
     *
     * @return string
     */
    protected function getInstallMutexLockPath(): string
    {
        return root_path() . 'runtime' . DIRECTORY_SEPARATOR . 'install' . DIRECTORY_SEPARATOR . 'install.lock.flock';
    }

    /**
     * 获取安装非阻塞排他锁，防止并发请求触发 TOCTOU 竞态
     *
     * @return array{status: bool, handle: resource|null, msg: string}
     */
    protected function acquireInstallLock(): array
    {
        $lockPath = $this->getInstallMutexLockPath();
        $lockDir = dirname($lockPath);
        if (!is_dir($lockDir) && !@mkdir($lockDir, 0755, true) && !is_dir($lockDir)) {
            return ['status' => false, 'handle' => null, 'msg' => '安装锁目录不可用，请检查 runtime/install/ 目录权限'];
        }

        $handle = @fopen($lockPath, 'c+');
        if (!is_resource($handle)) {
            return ['status' => false, 'handle' => null, 'msg' => '无法打开安装锁文件，请检查 runtime/install/ 目录权限'];
        }

        $wouldBlock = 0;
        if (!flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
            fclose($handle);
            if ((int) $wouldBlock === 1) {
                return ['status' => false, 'handle' => null, 'msg' => '已有其他安装任务正在进行中，请勿并发重复提交'];
            }
            return ['status' => false, 'handle' => null, 'msg' => '获取安装互斥锁失败，请稍后重试'];
        }

        return ['status' => true, 'handle' => $handle, 'msg' => ''];
    }

    /**
     * 释放安装互斥锁（不删除锁文件以免造成 inode 竞态）
     *
     * @param resource|mixed $handle
     * @return void
     */
    protected function releaseInstallLock($handle): void
    {
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * 标记安装失败
     *
     * @return void
     */
    protected function markInstallFailed()
    {
        $state = $this->getInstallState();
        if (empty($state)) {
            return;
        }

        $state['status'] = 'failed';
        $this->saveInstallState($state);
    }

    /**
     * 获取当前安装状态
     *
     * @return array
     */
    protected function getInstallState()
    {
        if (App::runningInConsole()) {
            if (is_array($this->runtimeInstallState)) {
                return $this->runtimeInstallState;
            }

            $stateFile = $this->getConsoleStateFile();
            if (!is_file($stateFile)) {
                $this->runtimeInstallState = [];
                return [];
            }

            $content = file_get_contents($stateFile);
            $state = json_decode((string) $content, true);
            $this->runtimeInstallState = is_array($state) ? $state : [];
            return $this->runtimeInstallState;
        }

        $state = session(self::INSTALL_STATE_KEY);
        return is_array($state) ? $state : [];
    }

    /**
     * 保存安装状态
     *
     * @param array $state
     * @return void
     */
    protected function saveInstallState(array $state)
    {
        if (App::runningInConsole()) {
            $this->runtimeInstallState = $state;
            $stateFile = $this->getConsoleStateFile();
            $stateDir = dirname($stateFile);
            if (!is_dir($stateDir)) {
                mkdir($stateDir, 0755, true);
            }
            file_put_contents($stateFile, json_encode($state, JSON_UNESCAPED_UNICODE));
            return;
        }

        session(self::INSTALL_STATE_KEY, $state);
    }

    /**
     * 清理安装状态
     *
     * @return void
     */
    protected function clearInstallState()
    {
        if (App::runningInConsole()) {
            $this->runtimeInstallState = [];
            $stateFile = $this->getConsoleStateFile();
            if (is_file($stateFile)) {
                @unlink($stateFile);
            }
            return;
        }

        session(self::INSTALL_STATE_KEY, null);
        session(self::INSTALL_CONFIG_KEY, null);
    }

    /**
     * 生成数据库签名
     *
     * @param array $config
     * @return string
     */
    protected function createDbSignature(array $config)
    {
        $parts = [
            trim((string) ($config['db_host'] ?? '')),
            trim((string) ($config['db_port'] ?? '')),
            trim((string) ($config['db_name'] ?? '')),
            trim((string) ($config['db_prefix'] ?? '')),
        ];

        return md5(implode('|', $parts));
    }

    /**
     * 生成数据库连接配置签名（包含认证信息，用于同一实例内复用已验证连接）
     *
     * @param array $config
     * @return string
     */
    protected function createDbConnectionKey(array $config): string
    {
        return md5((string) json_encode([
            (string) ($config['db_host'] ?? ''),
            (string) ($config['db_port'] ?? ''),
            (string) ($config['db_name'] ?? ''),
            (string) ($config['db_user'] ?? ''),
            (string) ($config['db_pwd'] ?? ''),
            (string) ($config['db_prefix'] ?? ''),
        ]));
    }

    /**
     * 从 SQL 中提取表名
     *
     * @param string $sql
     * @return string
     */
    protected function extractTableName($sql)
    {
        $identPattern = '(?:`((?:[^`]|``)+)`|([a-zA-Z0-9_$\p{L}\p{N}]+))';
        $pattern = '/^\s*CREATE\s+(?:TEMPORARY\s+)?TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?'
            . '(?:' . $identPattern . '\s*\.\s*)?' . $identPattern
            . '(?!\s*\.)(?=$|[\s(;])/iu';

        if (!preg_match($pattern, $sql, $matches)) {
            return '未知表';
        }

        $schemaRaw = ($matches[1] ?? '') !== '' ? $matches[1] : ($matches[2] ?? '');
        $tableRaw = ($matches[3] ?? '') !== '' ? $matches[3] : ($matches[4] ?? '');
        $table = str_replace('``', '`', $tableRaw);
        if ($table === '') {
            return '未知表';
        }
        $schema = str_replace('``', '`', $schemaRaw);
        return $schema !== '' ? ($schema . '.' . $table) : $table;
    }

    /**
     * 安全引用单表或 db.table 标识符，防止跨库建表清理时丢弃库名或误转义含连字符/反引号的库名
     *
     * @param string $tableName
     * @return string
     */
    protected function quoteTableIdentifier(string $tableName): string
    {
        $parts = explode('.', $tableName);
        $quoted = [];
        foreach ($parts as $part) {
            $clean = trim($part);
            if ($clean === '') {
                continue;
            }
            if (strlen($clean) >= 2 && $clean[0] === '`' && $clean[strlen($clean) - 1] === '`') {
                $clean = str_replace('``', '`', substr($clean, 1, -1));
            }
            $quoted[] = '`' . str_replace('`', '``', $clean) . '`';
        }
        return implode('.', $quoted);
    }

    /**
     * 生成结构化日志项
     *
     * @param bool $status
     * @param string $message
     * @return array
     */
    protected function buildLogItem($status, $message)
    {
        return [
            'status' => (bool) $status,
            'msg' => (string) $message,
        ];
    }

    /**
     * 统一响应结构
     *
     * @param bool $status
     * @param int|null $n
     * @param array $logs
     * @param string $plainMessage
     * @return array
     */
    protected function createResponse($status, $n, array $logs, $plainMessage = '')
    {
        $data = ['logs' => $logs];
        if ($n !== null) {
            $data['n'] = $n;
        }

        return [
            'status' => (bool) $status,
            'data' => $data,
            'msg' => $plainMessage !== '' ? $plainMessage : $this->joinLogMessages($logs),
        ];
    }

    /**
     * 拼接结构化日志纯文本
     *
     * @param array $logs
     * @return string
     */
    protected function joinLogMessages(array $logs)
    {
        $messages = [];
        foreach ($logs as $log) {
            if (!empty($log['msg'])) {
                $messages[] = $log['msg'];
            }
        }

        return implode("\n", $messages);
    }

    /**
     * 记录安装日志
     *
     * @param string $title
     * @param \Throwable $exception
     * @param string $sql
     * @return void
     */
    protected function writeInstallLog($title, \Throwable $exception, $sql = '')
    {
        try {
            $content = $title . ': ' . $exception->getMessage();
            if ($sql !== '') {
                $content .= "\nSQL: " . $sql;
            }
            Log::write($content, 'error');
        } catch (\Throwable $logException) {
        }
    }

    /**
     * 命令行安装状态文件
     *
     * @return string
     */
    protected function getConsoleStateFile()
    {
        return runtime_path() . 'install' . DIRECTORY_SEPARATOR . 'install_state.json';
    }
}
