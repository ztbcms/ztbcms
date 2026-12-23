<?php

declare(strict_types=1);

use app\common\service\ConfigService;
use app\common\service\email\EmailService;
use PHPMailer\PHPMailer\PHPMailer;
use think\App;
use think\facade\Config;
use think\facade\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/TestCacheHelper.php';

error_reporting(E_ALL);

set_error_handler(
    function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
);

function assertEmail(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('断言失败: ' . $message);
    }
}

function assertEmailSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            sprintf(
                '断言失败: %s | 预期: %s | 实际: %s',
                $message,
                var_export($expected, true),
                var_export($actual, true)
            )
        );
    }
}

function cleanupEmailTestDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir);
    if ($items === false) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            cleanupEmailTestDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$suffix = getmypid() . '_' . substr(bin2hex(random_bytes(4)), 0, 6);
$tmpRuntimeDir = sys_get_temp_dir() . '/ztbcms_email_svc_' . $suffix . DIRECTORY_SEPARATOR;
$tmpLogDir = $tmpRuntimeDir . 'log' . DIRECTORY_SEPARATOR;
@mkdir($tmpRuntimeDir . 'cache', 0777, true);
@mkdir($tmpLogDir, 0777, true);

$exitCode = 0;

try {
    $app = new App(dirname(__DIR__));
    $app->setRuntimePath($tmpRuntimeDir);
    $app->initialize();
    configureIsolatedTestFileCache($tmpRuntimeDir . 'cache');

    Config::set([
        'default' => 'file',
        'channels' => [
            'file' => [
                'type' => 'file',
                'path' => $tmpLogDir,
                'single' => true,
                'file_size' => 2097152,
                'realtime_write' => true,
            ],
        ],
    ], 'log');

    Config::set([
        'default' => 'email_svc_test',
        'auto_timestamp' => false,
        'datetime_format' => 'Y-m-d H:i:s',
        'connections' => [
            'email_svc_test' => [
                'type' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'fields_strict' => true,
            ],
        ],
    ], 'database');

    Db::execute('CREATE TABLE config (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        varname VARCHAR(128) NOT NULL DEFAULT "",
        info VARCHAR(255) NOT NULL DEFAULT "",
        groupid INTEGER NOT NULL DEFAULT 1,
        value TEXT
    )');
    Db::execute('CREATE TABLE email_send_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        to_email VARCHAR(64) NOT NULL DEFAULT "",
        from_email VARCHAR(64) NOT NULL DEFAULT "",
        subject VARCHAR(256) NOT NULL DEFAULT "",
        content TEXT NOT NULL,
        status INTEGER NOT NULL DEFAULT 1,
        error_msg VARCHAR(512) NOT NULL DEFAULT "",
        send_time INTEGER NOT NULL
    )');

    $baseConfig = [
        'mail_server' => 'smtp.example.com',
        'mail_port' => '465',
        'mail_from' => 'noreply@example.com',
        'mail_fname' => 'ZTBCMS',
        'mail_auth' => '1',
        'mail_user' => 'noreply@example.com',
        'mail_password' => 'secret',
    ];

    // 1. 端口自动推断 SMTPSecure 与默认 Timeout=15
    $m465 = EmailService::buildMailer($baseConfig, 'to@example.com', '主题', '<p>正文</p>');
    assertEmailSame(PHPMailer::ENCRYPTION_SMTPS, $m465->SMTPSecure, '465 端口未配置 mail_secure 时应自动推断为 SMTPS (ssl)');
    assertEmailSame(true, $m465->SMTPAutoTLS, '465 端口 SMTPAutoTLS 应为 true');
    assertEmailSame(15, $m465->Timeout, '未配置 mail_timeout 时默认超时应为 15 秒');
    assertEmailSame(15, $m465->getSMTPInstance()->Timelimit, '465 端口 SMTP Timelimit 应同步为 15 秒');

    $m587 = EmailService::buildMailer(array_merge($baseConfig, ['mail_port' => '587']), 'to@example.com', '主题', '正文');
    assertEmailSame(PHPMailer::ENCRYPTION_STARTTLS, $m587->SMTPSecure, '587 端口未配置 mail_secure 时应自动推断为 STARTTLS (tls)');
    assertEmailSame(true, $m587->SMTPAutoTLS, '587 端口 SMTPAutoTLS 应为 true');

    $m25 = EmailService::buildMailer(array_merge($baseConfig, ['mail_port' => '25']), 'to@example.com', '主题', '正文');
    assertEmailSame('', $m25->SMTPSecure, '25 端口未配置 mail_secure 时不强制加密');
    assertEmailSame(true, $m25->SMTPAutoTLS, '25 端口默认保留 SMTPAutoTLS=true');

    // 2. 显式 mail_secure 与 mail_timeout 配置
    $mStartTls = EmailService::buildMailer(
        array_merge($baseConfig, ['mail_port' => '25', 'mail_secure' => 'STARTTLS', 'mail_timeout' => '30']),
        'to@example.com',
        '主题',
        '正文'
    );
    assertEmailSame(PHPMailer::ENCRYPTION_STARTTLS, $mStartTls->SMTPSecure, 'mail_secure=STARTTLS 应解析为 tls');
    assertEmailSame(30, $mStartTls->Timeout, 'mail_timeout=30 应生效');
    assertEmailSame(30, $mStartTls->getSMTPInstance()->Timelimit, 'SMTP Timelimit 应同步为 30 秒');

    $mSmtps = EmailService::buildMailer(
        array_merge($baseConfig, ['mail_port' => '25', 'mail_secure' => 'smtps', 'mail_timeout' => 999]),
        'to@example.com',
        '主题',
        '正文'
    );
    assertEmailSame(PHPMailer::ENCRYPTION_SMTPS, $mSmtps->SMTPSecure, 'mail_secure=smtps 应解析为 ssl');
    assertEmailSame(EmailService::MAX_SMTP_TIMEOUT, $mSmtps->Timeout, '超大 mail_timeout 应裁剪至上限');
    assertEmailSame(EmailService::MAX_SMTP_TIMEOUT, $mSmtps->getSMTPInstance()->Timelimit, 'SMTP Timelimit 应同步裁剪至上限');

    $mNone = EmailService::buildMailer(
        array_merge($baseConfig, ['mail_port' => '465', 'mail_secure' => 'none', 'mail_timeout' => '0']),
        'to@example.com',
        '主题',
        '正文'
    );
    assertEmailSame('', $mNone->SMTPSecure, 'mail_secure=none 应关闭加密');
    assertEmailSame(false, $mNone->SMTPAutoTLS, 'mail_secure=none 应关闭 SMTPAutoTLS');
    assertEmailSame(EmailService::DEFAULT_SMTP_TIMEOUT, $mNone->Timeout, 'mail_timeout=0 应回退默认超时 15 秒');

    // 3. 非法配置与邮箱前置校验
    $invalidCases = [
        '空 mail_server' => [array_merge($baseConfig, ['mail_server' => '   ']), 'to@example.com'],
        '非法端口 0' => [array_merge($baseConfig, ['mail_port' => '0']), 'to@example.com'],
        '非法端口 70000' => [array_merge($baseConfig, ['mail_port' => '70000']), 'to@example.com'],
        '非法端口 abc' => [array_merge($baseConfig, ['mail_port' => 'abc']), 'to@example.com'],
        '非法 mail_secure' => [array_merge($baseConfig, ['mail_secure' => 'invalid_tls']), 'to@example.com'],
        '非法发件人' => [array_merge($baseConfig, ['mail_from' => 'not-an-email']), 'to@example.com'],
        '非法收件人' => [$baseConfig, 'bad-recipient'],
        '数组收件人' => [$baseConfig, ['bad@example.com']],
    ];
    foreach ($invalidCases as $label => [$cfg, $to]) {
        $caught = false;
        try {
            EmailService::buildMailer($cfg, $to, 's', 'b');
        } catch (\InvalidArgumentException $e) {
            $caught = true;
        }
        assertEmail($caught, "前置校验应拒绝 {$label}");
    }

    // 4. send() 前置校验失败仍写入 email_send_log，且非标量参数不引发 TypeError
    $rows = [];
    foreach ($baseConfig as $k => $v) {
        $rows[] = ['varname' => $k, 'value' => $v];
    }
    $rows[] = ['varname' => 'mail_secure', 'value' => 'invalid_proto'];
    Db::name('config')->insertAll($rows);
    ConfigService::getInstance()->clearConfigCache();

    $sendBadSecure = EmailService::send('to@example.com', str_repeat('标', 300), 'body');
    assertEmailSame(false, $sendBadSecure['status'], '非法 mail_secure 时 send() 应返回失败');
    assertEmail(strpos($sendBadSecure['msg'], '邮件加密方式配置无效') !== false, '错误信息应指明加密方式无效');
    assertEmailSame(1, (int) Db::name('email_send_log')->where('status', 0)->count(), '前置校验失败也必须落失败发送日志');
    assertEmailSame(256, mb_strlen((string) Db::name('email_send_log')->order('id', 'desc')->value('subject'), 'UTF-8'), '标题应按 256 字符截断');

    $sendNonScalar = EmailService::send(['not-string'], ['subj'], ['msg']);
    assertEmailSame(false, $sendNonScalar['status'], '非标量参数调用 send() 应安全返回失败而非抛出 TypeError');
    assertEmailSame(2, (int) Db::name('email_send_log')->where('status', 0)->count(), '非标量参数失败应记录日志');

    // 5. 日志表写入失败时记录错误日志且不影响结构化返回
    Db::execute('DROP TABLE email_send_log');
    $resLogFail = EmailService::send('to@example.com', 'log failure test', 'body');
    assertEmailSame(false, $resLogFail['status'], '日志表写入失败时 send() 仍应返回结构化失败');

    $logFile = $tmpLogDir . 'single.log';
    assertEmail(is_file($logFile), '日志表写入失败后必须写入系统错误日志');
    $logLines = file($logFile, FILE_IGNORE_NEW_LINES) ?: [];
    $errorLogLine = '';
    foreach ($logLines as $line) {
        if (strpos($line, 'EmailService 日志表写入失败') !== false) {
            $errorLogLine = $line;
            break;
        }
    }
    assertEmail($errorLogLine !== '', '错误日志应包含 EmailService 日志表写入失败');
    assertEmail(strpos($errorLogLine, 'to=to@example.com') !== false, '该错误日志行应包含收件人占位符替换值');
    assertEmail(strpos($errorLogLine, 'exception=') !== false, '该错误日志行应包含异常类名');
    assertEmail(strpos($errorLogLine, 'error=') !== false && strpos($errorLogLine, 'email_send_log') !== false, '该错误日志行应包含实际数据库异常原因');

    echo "ALL TESTS PASSED: email_service_security_and_smtp_test\n";
} catch (\Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
} finally {
    restore_error_handler();
    cleanupEmailTestDir($tmpRuntimeDir);
}

exit($exitCode);
