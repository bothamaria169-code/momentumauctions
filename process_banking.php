<?php
// ============================================================
// process_banking.php — Banking-details request/approval flow
//   User:  request_bank_details
//   Admin: save_bank_settings, save_and_send,
//          approve_bank_request, reject_bank_request
// ============================================================
session_start();
require 'config.php';
require_once 'banking-email-helper.php';

header('Content-Type: application/json');

$action = $_POST['action'] ?? '';

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Please log in first.']);
    exit;
}

$isAdmin = (($_SESSION['user_role'] ?? '') === 'admin');

// ── USER: request banking details ────────────────────────────
if ($action === 'request_bank_details') {
    $userId    = (int)$_SESSION['user_id'];
    $auctionId = !empty($_POST['auction_id']) ? (int)$_POST['auction_id'] : null;
    $reason    = trim($_POST['reason'] ?? '');

    try {
        // Dedupe: don't stack pending requests
        $chk = $pdo->prepare("SELECT id FROM bank_detail_requests WHERE user_id = ? AND status = 'pending'");
        $chk->execute([$userId]);
        if ($chk->fetch()) {
            echo json_encode(['success' => true, 'message' => 'Your request is already pending admin approval. You will receive an email once approved.']);
            exit;
        }

        $ins = $pdo->prepare("INSERT INTO bank_detail_requests (user_id, auction_id, reason) VALUES (?, ?, ?)");
        $ins->execute([$userId, $auctionId, $reason ?: null]);

        echo json_encode(['success' => true, 'message' => 'Your request has been submitted and is pending admin approval. You will receive an email once approved.']);
    } catch (Throwable $e) {
        error_log('request_bank_details: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Could not submit your request. Please try again.']);
    }
    exit;
}

// ── Everything below is admin-only ───────────────────────────
if (!$isAdmin) {
    echo json_encode(['success' => false, 'message' => 'Unauthorised.']);
    exit;
}

// Helper: persist bank settings from POST into site_settings
function saveBankSettings(PDO $pdo, array $post): void {
    $keys = ['bank_name', 'bank_account_name', 'bank_account_no', 'bank_branch_code', 'bank_account_type', 'bank_reference_note'];
    $stmt = $pdo->prepare("
        INSERT INTO site_settings (setting_key, setting_value) VALUES (?, ?)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
    ");
    foreach ($keys as $k) {
        if (array_key_exists($k, $post)) {
            $stmt->execute([$k, trim((string)$post[$k])]);
        }
    }
}

// ── ADMIN: save bank settings ────────────────────────────────
if ($action === 'save_bank_settings' || $action === 'save_and_send') {
    try {
        saveBankSettings($pdo, $_POST);

        if ($action === 'save_and_send') {
            // Send fresh details to everyone with a pending request, mark approved
            $q = $pdo->query("
                SELECT br.id AS req_id, u.id AS uid, u.full_name, u.email
                FROM bank_detail_requests br
                JOIN users u ON u.id = br.user_id
                WHERE br.status = 'pending'
            ");
            $pending = $q->fetchAll();
            $sent = 0;
            $upd = $pdo->prepare("UPDATE bank_detail_requests SET status = 'approved', processed_at = NOW(), processed_by = ? WHERE id = ?");
            foreach ($pending as $p) {
                $ok = sendBankDetailsEmail(['id' => $p['uid'], 'full_name' => $p['full_name'], 'email' => $p['email']]);
                if ($ok) $sent++;
                $upd->execute([$_SESSION['user_id'], $p['req_id']]);
            }
            echo json_encode(['success' => true, 'message' => "Banking details saved. Sent to " . count($pending) . " pending request(s) ($sent delivered)."]);
        } else {
            echo json_encode(['success' => true, 'message' => 'Banking details saved successfully.']);
        }
    } catch (Throwable $e) {
        error_log('save_bank_settings: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Could not save banking details.']);
    }
    exit;
}

// ── ADMIN: approve a single request ──────────────────────────
if ($action === 'approve_bank_request') {
    $requestId = (int)($_POST['request_id'] ?? 0);
    if (!$requestId) { echo json_encode(['success' => false, 'message' => 'Missing request ID.']); exit; }

    try {
        $stmt = $pdo->prepare("
            SELECT br.id, u.id AS uid, u.full_name, u.email
            FROM bank_detail_requests br
            JOIN users u ON u.id = br.user_id
            WHERE br.id = ? AND br.status = 'pending'
        ");
        $stmt->execute([$requestId]);
        $req = $stmt->fetch();
        if (!$req) { echo json_encode(['success' => false, 'message' => 'Request not found or already processed.']); exit; }

        $ok = sendBankDetailsEmail(['id' => $req['uid'], 'full_name' => $req['full_name'], 'email' => $req['email']]);

        $pdo->prepare("UPDATE bank_detail_requests SET status = 'approved', processed_at = NOW(), processed_by = ? WHERE id = ?")
            ->execute([$_SESSION['user_id'], $requestId]);

        $note = $ok ? '' : ' (email could not be delivered — check SMTP/sendmail config).';
        echo json_encode(['success' => true, 'message' => "Approved. Banking details sent to {$req['full_name']} ({$req['email']})." . $note]);
    } catch (Throwable $e) {
        error_log('approve_bank_request: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Could not approve the request.']);
    }
    exit;
}

// ── ADMIN: reject a single request ───────────────────────────
if ($action === 'reject_bank_request') {
    $requestId = (int)($_POST['request_id'] ?? 0);
    if (!$requestId) { echo json_encode(['success' => false, 'message' => 'Missing request ID.']); exit; }

    try {
        $stmt = $pdo->prepare("SELECT id FROM bank_detail_requests WHERE id = ? AND status = 'pending'");
        $stmt->execute([$requestId]);
        if (!$stmt->fetch()) { echo json_encode(['success' => false, 'message' => 'Request not found or already processed.']); exit; }

        $pdo->prepare("UPDATE bank_detail_requests SET status = 'rejected', processed_at = NOW(), processed_by = ? WHERE id = ?")
            ->execute([$_SESSION['user_id'], $requestId]);

        echo json_encode(['success' => true, 'message' => 'Request rejected.']);
    } catch (Throwable $e) {
        error_log('reject_bank_request: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Could not reject the request.']);
    }
    exit;
}

echo json_encode(['success' => false, 'message' => 'Unknown action.']);
