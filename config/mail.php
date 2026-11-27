<?php

declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

require_once __DIR__ . '/../vendor/autoload.php';

/**
 * DSPARROT SMTP configuration.
 *
 * LOCAL XAMPP:
 * Enter your Gmail address and NEW Gmail App Password in $localSmtpConfig.
 *
 * CPANEL:
 * Set the SMTP_* environment variables in your hosting environment.
 * Environment variables take priority over the local values below, so this
 * same file can be used in both environments without creating another file.
 *
 * Keep this file private and never publish it in a public repository.
 */

$localSmtpConfig = [
    'host'       => 'smtp.gmail.com',
    'port'       => 587,
    'username'   => 'makindeisaiah2002@gmail.com',
    'password'   => 'xlfnhtbuycylzoty',
    'from_email' => 'makindeisaiah2002@gmail.com',
    'from_name'  => 'DSPARROT',
];

function createMailer(): PHPMailer
{
    global $localSmtpConfig;

    $readSetting = static function (string $environmentKey, string $localKey, ?string $default = null) use (&$localSmtpConfig): ?string {
        $environmentValue = getenv($environmentKey);

        if ($environmentValue !== false && $environmentValue !== '') {
            return (string) $environmentValue;
        }

        $localValue = $localSmtpConfig[$localKey] ?? null;

        if (is_scalar($localValue) && (string) $localValue !== '') {
            return (string) $localValue;
        }

        return $default;
    };

    $host = $readSetting('SMTP_HOST', 'host', 'smtp.gmail.com');
    $portValue = $readSetting('SMTP_PORT', 'port', '587');
    $username = $readSetting('SMTP_USERNAME', 'username');
    $password = $readSetting('SMTP_PASSWORD', 'password');
    $fromEmail = $readSetting('SMTP_FROM_EMAIL', 'from_email', $username);
    $fromName = $readSetting('SMTP_FROM_NAME', 'from_name', 'DSPARROT');

    if (
        !$host ||
        !$username ||
        !$password ||
        !$fromEmail ||
        !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)
    ) {
        throw new RuntimeException(
            'SMTP is not configured. Add your local credentials in config/mail.php or set the SMTP environment variables.'
        );
    }

    $port = filter_var(
        $portValue,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1, 'max_range' => 65535]]
    );

    if ($port === false) {
        throw new RuntimeException('SMTP_PORT must be a valid TCP port number.');
    }

    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = $host;
    $mail->SMTPAuth = true;
    $mail->Username = $username;
    $mail->Password = $password;
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port = $port;
    $mail->SMTPAutoTLS = true;
    $mail->Timeout = 20;
    $mail->SMTPDebug = 0;

    $mail->setFrom($fromEmail, $fromName ?: 'DSPARROT');
    $mail->CharSet = PHPMailer::CHARSET_UTF8;
    $mail->isHTML(true);

    return $mail;
}
