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

        $logModel = new EmailSendLogModel();
        $log = [
            'to_email'   => (string) $email,
            'from_email' => $fromEmail,
            'subject'    => (string) $subject,
            'content'    => (string) $message,
            'status'     => 1,
            'error_msg'  => '',
            'send_time'  => time()
        ];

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

            $result = $mail->send();
            if ($result) {
                $logModel->insert($log);
                return self::createReturn(true, null, '发送成功');
            }

            $log['status'] = 0;
            $log['error_msg'] = $mail->ErrorInfo;
            $logModel->insert($log);
            return self::createReturn(false, null, '发送失败: '.$mail->ErrorInfo);
        } catch (\Throwable $e) {
            $log['status'] = 0;
            $log['error_msg'] = $e->getMessage();
            $logModel->insert($log);
            return self::createReturn(false, null, '发送失败: '.$e->getMessage());
        }
    }
}