<?php
// ============================================================
// process_email.php — Email Centre backend (admin only)
// Sends templated / custom emails to selected users + ad-hoc
// addresses, substitutes placeholders, and logs each send.
// ============================================================
session_start();
require 'config.php';
require_once __DIR__ . '/mailer.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'admin') {
    echo json_encode(['success' => false, 'message' => 'Unauthorised.']);
    exit;
}

$action = $_POST['action'] ?? '';

/**
 * Templates that are about money — replies go to the finance desk.
 */
function isPaymentTemplate(?string $templateKey): bool {
    return in_array($templateKey, ['winner', 'payment_reminder'], true);
}

/**
 * Send one Email Centre message via the shared SMTP mailer.
 */
function sendCentreEmail(string $to, string $subject, string $bodyHtml, string $toName = '', ?string $replyTo = null, ?string &$error = null): bool {
    return sendMail($to, $subject, $bodyHtml, $toName, $replyTo, $error);
}

/**
 * Replace {{placeholder}} tokens with per-recipient data.
 */
function applyPlaceholders(string $text, array $data): string {
    return strtr($text, [
        '{{name}}'      => $data['name']      ?? '',
        '{{email}}'     => $data['email']     ?? '',
        '{{vehicle}}'   => $data['vehicle']   ?? '',
        '{{amount}}'    => $data['amount']    ?? '',
        '{{reference}}' => $data['reference'] ?? '',
        '{{regfee}}'    => regFeeLabel(),
    ]);
}

// ── SEND BULK / INDIVIDUAL ───────────────────────────────────
if ($action === 'send_bulk') {

    $subject = trim($_POST['subject'] ?? '');
    $body    = $_POST['body'] ?? '';
    $vehicle = trim($_POST['vehicle'] ?? '');
    $amount  = trim($_POST['amount'] ?? '');
    $tplKey  = $_POST['template_key'] ?? null;

    if ($subject === '' || trim(strip_tags($body)) === '') {
        echo json_encode(['success' => false, 'message' => 'Subject and message body are required.']);
        exit;
    }

    // Resolve recipients: registered users + ad-hoc addresses (de-duplicated by email)
    $recipients = [];

    $userIds = $_POST['user_ids'] ?? [];
    if (!is_array($userIds)) $userIds = [];
    $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));

    if ($userIds) {
        $ph   = implode(',', array_fill(0, count($userIds), '?'));
        $stmt = $pdo->prepare("SELECT id, full_name, email FROM users WHERE id IN ($ph)");
        $stmt->execute($userIds);
        foreach ($stmt->fetchAll() as $u) {
            if (filter_var($u['email'], FILTER_VALIDATE_EMAIL)) {
                $recipients[strtolower($u['email'])] = [
                    'name'      => $u['full_name'] ?: 'Customer',
                    'email'     => $u['email'],
                    'reference' => momPaymentRef((int)$u['id']),
                ];
            }
        }
    }

    $manual = $_POST['manual_emails'] ?? '';
    foreach (preg_split('/[\s,;]+/', $manual) as $em) {
        $em = trim($em);
        if ($em !== '' && filter_var($em, FILTER_VALIDATE_EMAIL)) {
            $key = strtolower($em);
            if (!isset($recipients[$key])) {
                $recipients[$key] = ['name' => 'Customer', 'email' => $em, 'reference' => ''];
            }
        }
    }

    if (empty($recipients)) {
        echo json_encode(['success' => false, 'message' => 'No valid recipients selected.']);
        exit;
    }

    // Payment templates (winner / payment reminder) reply to finance@
    $replyTo = isPaymentTemplate($tplKey) ? MAIL_REPLY_TO_FINANCE : null;

    $sent = 0;
    $failed = 0;
    $lastError = null;
    $logStmt = $pdo->prepare("
        INSERT INTO email_log
            (recipient_email, recipient_name, subject, template_key, status, error, sent_by)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");

    foreach ($recipients as $r) {
        $data = [
            'name'      => $r['name'],
            'email'     => $r['email'],
            'vehicle'   => $vehicle,
            'amount'    => $amount,
            'reference' => $r['reference'],
        ];
        $finalSubject = applyPlaceholders($subject, $data);
        $finalBody    = applyPlaceholders($body, $data);

        $sendError = null;
        $ok = sendCentreEmail($r['email'], $finalSubject, $finalBody, $r['name'], $replyTo, $sendError);
        if ($ok) {
            $sent++;
            $status = 'sent';
            $err = null;
        } else {
            $failed++;
            $status = 'failed';
            $err = $sendError ?: 'Unknown sending error';
            $lastError = $err;
        }

        try {
            // Guard against non-UTF-8 bytes so the audit row is never lost
            $logSubject = mb_convert_encoding($finalSubject, 'UTF-8', 'UTF-8');
            $logName    = mb_convert_encoding($r['name'], 'UTF-8', 'UTF-8');
            $logStmt->execute([$r['email'], $logName, $logSubject, $tplKey, $status, $err, $_SESSION['user_id']]);
        } catch (Throwable $e) {
            error_log('email_log insert failed: ' . $e->getMessage());
        }
    }

    $note = ($failed && $lastError) ? ' Last error: ' . $lastError : '';

    echo json_encode([
        'success' => true,
        'message' => 'Processed ' . count($recipients) . " recipient(s): $sent sent, $failed failed." . $note,
        'sent'    => $sent,
        'failed'  => $failed,
    ]);
    exit;
}

echo json_encode(['success' => false, 'message' => 'Unknown action.']);
