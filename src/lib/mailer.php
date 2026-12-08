<?php
/**
 * Отправка HTML-писем через SMTP (PHPMailer 7.x).
 *
 * Пользователю возвращается общее сообщение об ошибке; подробности SMTP
 * (поле detail) пишутся в журнал и видны только администратору (пункт 3.7).
 */

declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as MailException;

require_once BASE_DIR . '/vendor/PHPMailer/Exception.php';
require_once BASE_DIR . '/vendor/PHPMailer/PHPMailer.php';
require_once BASE_DIR . '/vendor/PHPMailer/SMTP.php';

/** Общее сообщение для пользователя. */
const CMK_MAIL_FAIL_PUBLIC = 'Не удалось отправить письмо. Попробуйте позже или обратитесь к администратору.';

/**
 * Отправить письмо.
 * Возвращает ['ok' => bool, 'error' => публичный текст, 'detail' => техническая причина].
 *
 * @param array|null $smtpOverride параметры SMTP для проверки формы (без сохранения)
 */
function send_mail(string $toEmail, string $subject, string $htmlBody, ?array $smtpOverride = null): array
{
    $smtp = $smtpOverride ?? (settings_get()['smtp'] ?? []);

    if (empty($smtp['host']) || empty($smtp['from_email'])) {
        return ['ok' => false, 'error' => 'SMTP не настроен. Заполните настройки почты.', 'detail' => 'smtp not configured'];
    }
    if (!is_email($toEmail)) {
        return ['ok' => false, 'error' => 'Некорректный email получателя.', 'detail' => 'bad recipient'];
    }
    // тестовая подмена транспорта (используется только в тестах)
    if (isset($GLOBALS['__mail_transport']) && is_callable($GLOBALS['__mail_transport'])) {
        return ($GLOBALS['__mail_transport'])($toEmail, $subject, $htmlBody, $smtp);
    }

    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host = (string) $smtp['host'];
        $mail->SMTPAuth = !empty($smtp['user']);
        $mail->Username = (string) ($smtp['user'] ?? '');
        $mail->Password = (string) ($smtp['pass'] ?? '');
        $mail->Port = (int) ($smtp['port'] ?? 465);
        $mail->Timeout = 8;
        $mail->CharSet = 'UTF-8';
        $mail->Encoding = 'base64';

        $secure = strtolower((string) ($smtp['secure'] ?? 'ssl'));
        if ($secure === 'tls') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        } elseif ($secure === 'ssl') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        } else {
            $mail->SMTPSecure = '';
            $mail->SMTPAutoTLS = false;
        }
        // строгая проверка сертификата (защита от MITM)
        $mail->SMTPOptions = ['ssl' => [
            'verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false,
        ]];

        $fromName = (string) ($smtp['from_name'] ?? MAIL_FROM_NAME);
        $mail->setFrom((string) $smtp['from_email'], $fromName);
        $mail->addReplyTo((string) $smtp['from_email'], $fromName);
        $mail->addAddress($toEmail);

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $htmlBody;
        $mail->AltBody = trim(strip_tags($htmlBody));

        $mail->send();
        return ['ok' => true, 'error' => '', 'detail' => ''];
    } catch (MailException $e) {
        return ['ok' => false, 'error' => CMK_MAIL_FAIL_PUBLIC, 'detail' => $mail->ErrorInfo ?: $e->getMessage()];
    } catch (\Throwable $e) {
        return ['ok' => false, 'error' => CMK_MAIL_FAIL_PUBLIC, 'detail' => $e->getMessage()];
    }
}
