<?php
// ============================================================
// mailer.php — single outbound email helper (PHPMailer/SMTP)
//
//   sendMail($to, $subject, $htmlBody, $toName, $replyTo)
//
// Every email in the site should go through this so there is one
// place to change SMTP settings. Falls back to PHP mail() only if
// PHPMailer is unavailable. Returns true on success.
// ============================================================

require_once __DIR__ . '/config.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

if (!function_exists('sendMail')) {
    /**
     * Send an HTML email via SMTP.
     *
     * @param string      $to       Recipient address
     * @param string      $subject  Subject line
     * @param string      $htmlBody HTML body
     * @param string      $toName   Optional recipient name
     * @param string|null $replyTo  Optional reply-to override
     * @param string|null $error    Receives the failure reason (by reference)
     */
    function sendMail(string $to, string $subject, string $htmlBody, string $toName = '', ?string $replyTo = null, ?string &$error = null): bool {
        $error = null;

        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $error = 'Invalid recipient address: ' . $to;
            error_log('[mail] ' . $error);
            return false;
        }

        if (defined('EMAIL_ENABLED') && !EMAIL_ENABLED) {
            error_log("[mail] EMAIL_ENABLED=false — skipped sending to $to");
            return true; // pretend success so flows continue during testing
        }

        // ── Preferred path: PHPMailer over SMTP ──────────────
        if (class_exists(PHPMailer::class)) {
            $mail = new PHPMailer(true);
            try {
                $mail->isSMTP();
                $mail->Host       = MAIL_HOST;
                $mail->SMTPAuth   = true;
                $mail->Username   = MAIL_USERNAME;
                $mail->Password   = MAIL_PASSWORD;
                $mail->SMTPSecure = MAIL_ENCRYPTION;      // 'ssl' | 'tls'
                $mail->Port       = MAIL_PORT;
                $mail->CharSet    = 'UTF-8';
                $mail->Timeout    = 20;

                // Some shared hosts use self-signed certs; don't let that
                // block delivery.
                $mail->SMTPOptions = [
                    'ssl' => [
                        'verify_peer'       => false,
                        'verify_peer_name'  => false,
                        'allow_self_signed' => true,
                    ],
                ];

                $mail->setFrom(MAIL_FROM_EMAIL, MAIL_FROM_NAME);
                $mail->addAddress($to, $toName ?: $to);
                $mail->addReplyTo($replyTo ?: (defined('MAIL_REPLY_TO') ? MAIL_REPLY_TO : MAIL_FROM_EMAIL));

                $mail->Subject = $subject;
                $mail->msgHTML($htmlBody);
                $mail->AltBody = trim(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", $htmlBody)));

                $mail->send();
                error_log("[mail] sent to $to — " . $subject);
                return true;

            } catch (PHPMailerException $e) {
                $error = $mail->ErrorInfo ?: $e->getMessage();
                error_log("[mail] SMTP failed for $to — " . $error);
                return false;
            } catch (Throwable $e) {
                $error = $e->getMessage();
                error_log("[mail] SMTP error for $to — " . $error);
                return false;
            }
        }

        // ── Fallback: PHP mail() ─────────────────────────────
        $headers = [
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
            'From: ' . MAIL_FROM_NAME . ' <' . MAIL_FROM_EMAIL . '>',
            'Reply-To: ' . ($replyTo ?: MAIL_FROM_EMAIL),
            'X-Mailer: PHP/' . phpversion(),
        ];
        $ok = @mail($to, $subject, $htmlBody, implode("\r\n", $headers));
        if (!$ok) {
            $error = 'PHP mail() returned false (no SMTP configured on this server)';
            error_log("[mail] $error — $to");
        }
        return $ok;
    }
}
