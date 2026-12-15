<?php
/**
 * OTP email deliverability helpers (government / NIC mail filters).
 */

use PHPMailer\PHPMailer\PHPMailer;

require_once __DIR__ . '/phpmailer_smtp.php';

if (!function_exists('otpMailStrictRecipientDomain')) {
    /**
     * Mail to GoI / NIC-hosted domains is often quarantined unless the message looks transactional.
     */
    function otpMailStrictRecipientDomain(string $email): bool
    {
        $email = strtolower(trim($email));
        if ($email === '' || !preg_match('/@([a-z0-9.-]+)$/i', $email, $m)) {
            return false;
        }
        $domain = $m[1];
        if (preg_match('/\.(gov|nic)\.in$/', $domain)) {
            return true;
        }
        return in_array($domain, ['nielit.gov.in', 'meity.gov.in'], true);
    }
}

if (!function_exists('otpMailTunePhpMailerForRecipient')) {
    function otpMailTunePhpMailerForRecipient(PHPMailer $mail, string $toEmail, string $plainBody, string $htmlBody): void
    {
        if (otpMailStrictRecipientDomain($toEmail)) {
            $mail->isHTML(false);
            $mail->CharSet = 'UTF-8';
            $mail->Body = $plainBody;
            $mail->AltBody = '';
            try {
                $mail->addCustomHeader('Auto-Submitted', 'auto-generated');
                $mail->addCustomHeader('X-Auto-Response-Suppress', 'All');
            } catch (Throwable $e) {
            }
            return;
        }

        $mail->isHTML(true);
        $mail->Body = $htmlBody;
        $mail->AltBody = $plainBody;
    }
}

if (!function_exists('sendOtpPhpMail')) {
    /**
     * Send an OTP message with SMTP fallback and stricter formatting for @*.gov.in recipients.
     *
     * @return array{ok:bool,error:string,profile:string}
     */
    function sendOtpPhpMail(string $toEmail, string $subject, string $htmlBody, string $plainBody, array $options = []): array
    {
        $toEmail = trim($toEmail);
        $options = array_merge(['timeout' => 25, 'authenticated_only' => true], $options);

        return sendPhpMailerWithSmtpFallback(static function (PHPMailer $mail) use ($toEmail, $subject, $htmlBody, $plainBody) {
            $mail->clearAddresses();
            $mail->addAddress($toEmail);
            $mail->Subject = $subject;
            otpMailTunePhpMailerForRecipient($mail, $toEmail, $plainBody, $htmlBody);
        }, $options);
    }
}

if (!function_exists('otpMailDeliveryHintForRecipient')) {
    /**
     * Short UI hint after OTP is queued (shown to the user on kiosk / login).
     */
    function otpMailDeliveryHintForRecipient(string $email): string
    {
        if (otpMailStrictRecipientDomain($email)) {
            return ' Check your Inbox and Quarantine/Junk folders. Government mail (@nielit.gov.in) may delay external mail — ask your NIC/email admin to allow messages from nielitbhubaneswar.in if nothing arrives within 15 minutes.';
        }
        return ' Check your inbox and spam/junk folders.';
    }
}