<?php
/**
 * Author: jayinton
 */

namespace app\common\service\email;

use app\common\model\email\EmailSendLogModel;
use app\common\service\BaseService;
use app\common\service\ConfigService;
use PHPMailer\PHPMailer\PHPMailer;
use think\facade\Log;

/**
 * 邮件服务
 *
 * @package app\common\service\email
 */
class EmailService extends BaseService
{
    /**
     * 默认 SMTP 超时时间（秒）
     */
    public const DEFAULT_SMTP_TIMEOUT = 15;

    /**
     * 最大允许配置的 SMTP 超时时间（秒）
     */
    public const MAX_SMTP_TIMEOUT = 120;

    /**
     * 解析 SMTP 加密方式（未配置 mail_secure 时按端口自动推断）
     *
     * @param array $config 邮件配置数组
     * @param int   $port   SMTP 端口
     * @return array{secure: string, auto_tls: bool}
     */
    public static function resolveSmtpSecure(array $config, int $port): array
    {
        $raw = strtolower(trim((string) ($config['mail_secure'] ?? '')));
        if ($raw === 'ssl' || $raw === 'smtps') {
            return ['secure' => PHPMailer::ENCRYPTION_SMTPS, 'auto_tls' => true];
        }
        if ($raw === 'tls' || $raw === 'starttls') {
            return ['secure' => PHPMailer::ENCRYPTION_STARTTLS, 'auto_tls' => true];
        }
        if ($raw === 'none' || $raw === 'off' || $raw === 'false') {
            return ['secure' => '', 'auto_tls' => false];
        }
        if ($raw === '') {
            if ($port === 465) {
                return ['secure' => PHPMailer::ENCRYPTION_SMTPS, 'auto_tls' => true];
            }
            if ($port === 587) {
                return ['secure' => PHPMailer::ENCRYPTION_STARTTLS, 'auto_tls' => true];
            }
            return ['secure' => '', 'auto_tls' => true];
        }

        throw new \InvalidArgumentException('邮件加密方式配置无效: ' . $raw);
    }

    /**
     * 解析 SMTP 超时时间（秒）
     *
     * @param array $config 邮件配置数组
     * @return int
     */
    public static function resolveTimeout(array $config): int
    {
        $raw = $config['mail_timeout'] ?? null;
        if (is_int($raw) || (is_string($raw) && ctype_digit(trim($raw)))) {
            $timeout = (int) (is_string($raw) ? trim($raw) : $raw);
            if ($timeout > 0) {
                return min($timeout, self::MAX_SMTP_TIMEOUT);
            }
        }
        return self::DEFAULT_SMTP_TIMEOUT;
    }

    /**
     * 前置校验配置与收件人参数，并装配 PHPMailer 实例
     *
     * @param array          $config  邮件配置数组
     * @param mixed          $email   收件人邮箱
     * @param mixed          $subject 邮件标题
     * @param mixed          $message 邮件正文
     * @param PHPMailer|null $mail    可选注入实例（便于单元测试）
     * @return PHPMailer
     */
    public static function buildMailer(array $config, $email, $subject, $message, ?PHPMailer $mail = null): PHPMailer
    {
        $host = trim((string) ($config['mail_server'] ?? ''));
        if ($host === '') {
            throw new \InvalidArgumentException('邮件服务器未配置');
        }

        $rawPort = $config['mail_port'] ?? '';
        $portText = is_scalar($rawPort) ? trim((string) $rawPort) : '';
        if ($portText === '' || !ctype_digit($portText)) {
            throw new \InvalidArgumentException('邮件发送端口配置无效');
        }
        $port = (int) $portText;
        if ($port < 1 || $port > 65535) {
            throw new \InvalidArgumentException('邮件发送端口超出有效范围');
        }

        $fromEmail = trim((string) ($config['mail_from'] ?? ''));
        if ($fromEmail === '' || filter_var($fromEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('发件人邮箱格式无效');
        }

        if (!is_scalar($email) || is_bool($email)) {
            throw new \InvalidArgumentException('收件人邮箱格式无效');
        }
        $toEmail = trim((string) $email);
        if ($toEmail === '' || filter_var($toEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('收件人邮箱格式无效');
        }

        $fromName = (string) ($config['mail_fname'] ?? '');
        $secureConfig = self::resolveSmtpSecure($config, $port);
        $timeout = self::resolveTimeout($config);

        $mailer = $mail ?? new PHPMailer(true);
        $mailer->CharSet = 'UTF-8';
        $mailer->isSMTP(); // Set mailer to use SMTP
        $mailer->Host = $host;
        $mailer->SMTPAuth = ($config['mail_auth'] ?? 0) == 1;
        $mailer->Username = (string) ($config['mail_user'] ?? ''); // SMTP username
        $mailer->Password = (string) ($config['mail_password'] ?? '');
        $mailer->Port = $port;
        $mailer->SMTPSecure = $secureConfig['secure'];
        $mailer->SMTPAutoTLS = $secureConfig['auto_tls'];
        $mailer->Timeout = $timeout;
        $mailer->getSMTPInstance()->Timelimit = $timeout;
        $mailer->setFrom($fromEmail, $fromName);
        $mailer->addAddress($toEmail);
        $mailer->isHTML(true);
        $mailer->Subject = is_scalar($subject) ? (string) $subject : '';
        $mailer->Body = is_scalar($message) ? (string) $message : '';

        return $mailer;
    }

    /**
     * 发送邮件
     *
     * @param mixed $email
     * @param mixed $subject
     * @param mixed $message
     *
     * @return array
     */
    static function send($email, $subject, $message)
    {
        $config = ConfigService::getInstance()->getConfigList();
        $fromEmail = is_scalar($config['mail_from'] ?? '') ? (string) ($config['mail_from'] ?? '') : '';
        $toEmailText = is_scalar($email) ? (string) $email : '';
        $subjectText = is_scalar($subject) ? (string) $subject : '';
        $messageText = is_scalar($message) ? (string) $message : '';

        $sendSuccess = false;
        $errorMsg = '';

        try {
            $mail = self::buildMailer($config, $email, $subject, $message);

            if ($mail->send()) {
                $sendSuccess = true;
            } else {
                $errorMsg = (string) $mail->ErrorInfo;
            }
        } catch (\Throwable $e) {
            $errorMsg = $e->getMessage();
        }

        // 日志持久化与邮件发送结果解耦，并按表字段上限截断，避免日志异常中断响应或误报已发送邮件失败
        $log = [
            'to_email'   => mb_substr($toEmailText, 0, 64, 'UTF-8'),
            'from_email' => mb_substr($fromEmail, 0, 64, 'UTF-8'),
            'subject'    => mb_substr($subjectText, 0, 256, 'UTF-8'),
            'content'    => mb_strcut($messageText, 0, 65535, 'UTF-8'),
            'status'     => $sendSuccess ? 1 : 0,
            'error_msg'  => mb_substr($errorMsg, 0, 512, 'UTF-8'),
            'send_time'  => time(),
        ];
        try {
            (new EmailSendLogModel())->insert($log);
        } catch (\Throwable $logEx) {
            // 日志表写入失败不影响邮件真实发送结果返回，但记录错误日志便于排查
            try {
                Log::error(
                    'EmailService 日志表写入失败 to={to_email} from={from_email} status={send_status} exception={exception} error={error}',
                    [
                        'to_email'    => $log['to_email'],
                        'from_email'  => $log['from_email'],
                        'send_status' => $log['status'],
                        'exception'   => get_class($logEx),
                        'error'       => preg_replace('/[\r\n]+/', ' ', $logEx->getMessage()),
                    ]
                );
            } catch (\Throwable $ignore) {
                // 避免日志通道本身异常破坏邮件发送结果返回
            }
        }

        if ($sendSuccess) {
            return self::createReturn(true, null, '发送成功');
        }
        return self::createReturn(false, null, '发送失败: ' . $errorMsg);
    }
}