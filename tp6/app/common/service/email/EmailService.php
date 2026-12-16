<?php
/**
 * Author: jayinton
 */

namespace app\common\service\email;

use app\common\model\email\EmailSendLogModel;
use app\common\service\BaseService;
use app\common\service\ConfigService;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * 邮件服务
 *
 * @package app\common\service\email
 */
class EmailService extends BaseService
{
    /**
     * 发送邮件
     *
     * @param $email
     * @param $subject
     * @param $message
     *
     * @return array
     */
    static function send($email, $subject, $message)
    {
        $config = ConfigService::getInstance()->getConfigList();
        $fromEmail = (string) ($config['mail_from'] ?? '');
        $fromName = (string) ($config['mail_fname'] ?? '');

        $sendSuccess = false;
        $errorMsg = '';

        try {
            $mail = new PHPMailer(true);
            $mail->CharSet = 'UTF-8';
            $mail->isSMTP(); // Set mailer to use SMTP
            $mail->Host = (string) ($config['mail_server'] ?? '');
            $mail->SMTPAuth = ($config['mail_auth'] ?? 0) == 1;
            $mail->Username = (string) ($config['mail_user'] ?? ''); // SMTP username
            $mail->Password = (string) ($config['mail_password'] ?? '');
            $mail->Port = (int) ($config['mail_port'] ?? 0);
            $mail->setFrom($fromEmail, $fromName);
            $mail->addAddress((string) $email);
            $mail->isHTML(true);
            $mail->Subject = (string) $subject;
            $mail->Body = (string) $message;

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
            'to_email'   => mb_substr((string) $email, 0, 64, 'UTF-8'),
            'from_email' => mb_substr($fromEmail, 0, 64, 'UTF-8'),
            'subject'    => mb_substr((string) $subject, 0, 256, 'UTF-8'),
            'content'    => mb_strcut((string) $message, 0, 65535, 'UTF-8'),
            'status'     => $sendSuccess ? 1 : 0,
            'error_msg'  => mb_substr($errorMsg, 0, 512, 'UTF-8'),
            'send_time'  => time(),
        ];
        try {
            (new EmailSendLogModel())->insert($log);
        } catch (\Throwable $logEx) {
            // 日志表写入失败不影响邮件真实发送结果返回
        }

        if ($sendSuccess) {
            return self::createReturn(true, null, '发送成功');
        }
        return self::createReturn(false, null, '发送失败: ' . $errorMsg);
    }
}