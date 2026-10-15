<?php
// ============================================================
// process_bidder.php — Bidder registration flow
//
//   USER:   upload_pop          (submit proof of payment)
//   ADMIN:  approve_pop         (assign bidder number + email)
//           reject_pop          (reason + email)
//
// Mirrors the Auction Hub Group process:
//   registered → pending_payment → pending_approval → verified_bidder
// ============================================================
session_start();
require 'config.php';
require_once __DIR__ . '/mailer.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Please log in first.']);
    exit;
}

$action  = $_POST['action'] ?? '';
$isAdmin = (($_SESSION['user_role'] ?? '') === 'admin');
$meId    = (int)$_SESSION['user_id'];

/** Where proof-of-payment files live (never on a public CDN). */
const POP_DIR = __DIR__ . '/uploads/proof_of_payment/';

/**
 * Render an email template from the DB, substituting placeholders.
 */
function bidderEmail(PDO $pdo, string $key, array $vars): array {
    $stmt = $pdo->prepare("SELECT subject, body_html FROM email_templates WHERE template_key = ?");
    $stmt->execute([$key]);
    $tpl = $stmt->fetch();
    if (!$tpl) return ['', ''];

    $map = [
        '{{name}}'          => $vars['name']          ?? '',
        '{{bidder_number}}' => $vars['bidder_number'] ?? '',
        '{{reason}}'        => $vars['reason']        ?? '',
        '{{regfee}}'        => regFeeLabel(),
        '{{email}}'         => $vars['email']         ?? '',
    ];
    return [strtr($tpl['subject'], $map), strtr($tpl['body_html'], $map)];
}

// ══════════════════════════════════════════════════════════════
// USER — upload proof of payment
// ══════════════════════════════════════════════════════════════
if ($action === 'upload_pop') {

    try {
        $stmt = $pdo->prepare("SELECT id, full_name, email, phone, bidder_status FROM users WHERE id = ?");
        $stmt->execute([$meId]);
        $me = $stmt->fetch();
        if (!$me) { echo json_encode(['success' => false, 'message' => 'Account not found.']); exit; }

        if ($me['bidder_status'] === 'verified_bidder') {
            echo json_encode(['success' => false, 'message' => 'Your bidder registration is already approved.']);
            exit;
        }

        if (empty($_FILES['pop_file']) || $_FILES['pop_file']['error'] !== UPLOAD_ERR_OK) {
            echo json_encode(['success' => false, 'message' => 'Please choose a file to upload.']);
            exit;
        }

        $file = $_FILES['pop_file'];

        if ($file['size'] > 10 * 1024 * 1024) {
            echo json_encode(['success' => false, 'message' => 'File is too large. Maximum size is 10MB.']);
            exit;
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime  = $finfo->file($file['tmp_name']);
        $allowed = ['image/jpeg', 'image/jpg', 'image/png', 'image/webp', 'application/pdf'];
        if (!in_array($mime, $allowed, true)) {
            echo json_encode(['success' => false, 'message' => 'Please upload a JPG, PNG or PDF file.']);
            exit;
        }

        if (!is_dir(POP_DIR)) { mkdir(POP_DIR, 0755, true); }

        $ext  = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) ?: 'dat';
        $name = 'pop_' . $meId . '_' . time() . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
        $dest = POP_DIR . $name;

        if (!move_uploaded_file($file['tmp_name'], $dest)) {
            echo json_encode(['success' => false, 'message' => 'Could not save the file. Please try again.']);
            exit;
        }

        $relPath = 'uploads/proof_of_payment/' . $name;

        // Reuse an open registration row if one exists, else create it
        $chk = $pdo->prepare("SELECT id FROM bidder_registrations WHERE user_id = ? AND status IN ('pending','under_review') LIMIT 1");
        $chk->execute([$meId]);
        $existing = $chk->fetchColumn();

        if ($existing) {
            $pdo->prepare("
                UPDATE bidder_registrations
                SET pop_file_path = ?, pop_file_type = ?, pop_original_name = ?,
                    submitted_at = NOW(), status = 'pending'
                WHERE id = ?
            ")->execute([$relPath, $mime, $file['name'], $existing]);
        } else {
            $pdo->prepare("
                INSERT INTO bidder_registrations
                    (user_id, full_name, email, phone, bank_reference, payment_amount,
                     pop_file_path, pop_file_type, pop_original_name, status, submitted_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', NOW())
            ")->execute([
                $meId, $me['full_name'], $me['email'], $me['phone'] ?? null,
                momPaymentRef($meId), regFee(), $relPath, $mime, $file['name'],
            ]);
        }

        $pdo->prepare("
            UPDATE users
            SET pop_file_path = ?, pop_file_type = ?, pop_original_name = ?,
                pop_uploaded_at = NOW(), bidder_status = 'pending_approval'
            WHERE id = ?
        ")->execute([$relPath, $mime, $file['name'], $meId]);

        // Let the admin know something is waiting
        try {
            sendMail(
                MAIL_FROM_EMAIL,
                'New proof of payment — ' . $me['full_name'],
                '<p><strong>' . e($me['full_name']) . '</strong> (' . e($me['email']) . ') uploaded proof of payment '
                . 'for the ' . regFeeLabel() . ' bidder registration.</p>'
                . '<p>Review it in the admin dashboard under <strong>Bidders</strong>.</p>',
                'Momentum Admin'
            );
        } catch (Throwable $e) { error_log('POP admin notify: ' . $e->getMessage()); }

        echo json_encode([
            'success' => true,
            'message' => 'Thank you! Your proof of payment has been received and is being verified. We will email you as soon as it is approved (usually 1–2 business days).',
            'status'  => 'pending_approval',
        ]);
    } catch (Throwable $e) {
        error_log('upload_pop: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Upload failed. Please try again.']);
    }
    exit;
}

// ══════════════════════════════════════════════════════════════
// Everything below is admin-only
// ══════════════════════════════════════════════════════════════
if (!$isAdmin) {
    echo json_encode(['success' => false, 'message' => 'Unauthorised.']);
    exit;
}

// ── ADMIN: approve proof of payment ──────────────────────────
if ($action === 'approve_pop') {
    $targetId  = (int)($_POST['user_id'] ?? 0);
    $bidderNum = trim($_POST['bidder_number'] ?? '');

    if (!$targetId) { echo json_encode(['success' => false, 'message' => 'Missing user.']); exit; }

    try {
        $stmt = $pdo->prepare("SELECT id, full_name, email, bidder_status FROM users WHERE id = ?");
        $stmt->execute([$targetId]);
        $target = $stmt->fetch();
        if (!$target) { echo json_encode(['success' => false, 'message' => 'User not found.']); exit; }

        if ($bidderNum === '') {
            $bidderNum = momBidderNumber($pdo);
        } elseif (!preg_match('/^MOM-\d{4}-\d{3}$/', $bidderNum)) {
            echo json_encode(['success' => false, 'message' => 'Bidder number must look like MOM-2026-001.']);
            exit;
        }

        $dup = $pdo->prepare("SELECT id FROM users WHERE bidder_number = ? AND id <> ?");
        $dup->execute([$bidderNum, $targetId]);
        if ($dup->fetch()) {
            echo json_encode(['success' => false, 'message' => "Bidder number $bidderNum is already assigned."]);
            exit;
        }

        $pdo->beginTransaction();

        $pdo->prepare("
            UPDATE bidder_registrations
            SET status = 'approved', reviewed_at = NOW(), reviewed_by = ?
            WHERE user_id = ? AND status IN ('pending','under_review')
        ")->execute([$meId, $targetId]);

        $pdo->prepare("
            UPDATE users
            SET bidder_status = 'verified_bidder', bidder_number = ?,
                pop_approved_at = NOW(), pop_approved_by = ?
            WHERE id = ?
        ")->execute([$bidderNum, $meId, $targetId]);

        $pdo->commit();

        [$subject, $body] = bidderEmail($pdo, 'bidder_approved', [
            'name' => $target['full_name'], 'bidder_number' => $bidderNum, 'email' => $target['email'],
        ]);
        $sent = $subject ? sendMail($target['email'], $subject, $body, $target['full_name']) : false;

        echo json_encode([
            'success' => true,
            'message' => "Approved. {$target['full_name']} is now a verified bidder ($bidderNum)."
                       . ($sent ? ' Confirmation email sent.' : ' (Email could not be delivered — check SMTP.)'),
            'bidder_number' => $bidderNum,
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('approve_pop: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Could not approve: ' . $e->getMessage()]);
    }
    exit;
}

// ── ADMIN: reject proof of payment ───────────────────────────
if ($action === 'reject_pop') {
    $targetId = (int)($_POST['user_id'] ?? 0);
    $reason   = trim($_POST['reason'] ?? '');

    if (!$targetId) { echo json_encode(['success' => false, 'message' => 'Missing user.']); exit; }
    if ($reason === '') { echo json_encode(['success' => false, 'message' => 'Please give a reason so the buyer knows what to fix.']); exit; }

    try {
        $stmt = $pdo->prepare("SELECT id, full_name, email FROM users WHERE id = ?");
        $stmt->execute([$targetId]);
        $target = $stmt->fetch();
        if (!$target) { echo json_encode(['success' => false, 'message' => 'User not found.']); exit; }

        $pdo->prepare("
            UPDATE bidder_registrations
            SET status = 'rejected', admin_notes = ?, reviewed_at = NOW(), reviewed_by = ?
            WHERE user_id = ? AND status IN ('pending','under_review')
        ")->execute([$reason, $meId, $targetId]);

        // Back to pending_payment so they can simply re-upload
        $pdo->prepare("UPDATE users SET bidder_status = 'pending_payment' WHERE id = ?")->execute([$targetId]);

        [$subject, $body] = bidderEmail($pdo, 'bidder_rejected', [
            'name' => $target['full_name'], 'reason' => $reason, 'email' => $target['email'],
        ]);
        $sent = $subject ? sendMail($target['email'], $subject, $body, $target['full_name'], MAIL_REPLY_TO_FINANCE) : false;

        echo json_encode([
            'success' => true,
            'message' => "Rejected. {$target['full_name']} has been asked to re-upload."
                       . ($sent ? ' Email sent with your reason.' : ' (Email could not be delivered.)'),
        ]);
    } catch (Throwable $e) {
        error_log('reject_pop: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Could not reject the submission.']);
    }
    exit;
}

echo json_encode(['success' => false, 'message' => 'Unknown action.']);
