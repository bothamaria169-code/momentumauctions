<?php
// ============================================================
// banking-email-helper.php
// Emails the current banking details (from site_settings) to a user.
// Used by process_banking.php when an admin approves a request.
// ============================================================

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/mailer.php';

/**
 * Send the current banking details to a user.
 *
 * @param array $user ['id' => int, 'full_name' => string, 'email' => string]
 * @return bool true if mail() accepted the message
 */
function sendBankDetailsEmail(array $user): bool {
    $email = $user['email'] ?? '';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    // Always read the freshest values (admin may have just saved them)
    $bank = getBankSettings(true);
    $name = $user['full_name'] ?? 'Customer';
    $ref  = isset($user['id']) ? momPaymentRef((int)$user['id']) : '';

    $rows = [
        ['Bank',           $bank['bank_name']],
        ['Account Name',   $bank['bank_account_name']],
        ['Account Number', $bank['bank_account_no']],
        ['Branch Code',    $bank['bank_branch_code']],
        ['Account Type',   $bank['bank_account_type']],
    ];
    if ($ref !== '') {
        $rows[] = ['Payment Reference', $ref];
    }

    $rowsHtml = '';
    foreach ($rows as $r) {
        if (trim((string)$r[1]) === '') continue;
        $rowsHtml .= '<tr>'
            . '<td style="padding:10px 14px;border:1px solid #eee;background:#f8f8f8;font-weight:600;width:42%;">' . e($r[0]) . '</td>'
            . '<td style="padding:10px 14px;border:1px solid #eee;">' . e($r[1]) . '</td>'
            . '</tr>';
    }

    $note = trim((string)($bank['bank_reference_note'] ?? ''));
    $noteHtml = $note !== ''
        ? '<p style="background:#fff5f5;border-left:4px solid #c8102e;padding:12px 16px;margin:18px 0;">' . e($note) . '</p>'
        : '';

    $body = '<div style="max-width:600px;margin:0 auto;font-family:Segoe UI,Arial,sans-serif;color:#333;">'
        . '<div style="background:#c8102e;color:#fff;padding:24px;text-align:center;border-radius:8px 8px 0 0;">'
        . '<h1 style="margin:0;font-size:22px;">Momentum Auctions</h1>'
        . '<p style="margin:8px 0 0;font-size:15px;">Banking Details</p>'
        . '</div>'
        . '<div style="border:1px solid #eee;border-top:none;padding:28px;border-radius:0 0 8px 8px;">'
        . '<p>Dear ' . e($name) . ',</p>'
        . '<p>As requested, here are our banking details for your EFT payment:</p>'
        . '<table style="width:100%;border-collapse:collapse;margin:18px 0;">' . $rowsHtml . '</table>'
        . $noteHtml
        . '<p>Once you have made payment, please email your proof of payment to '
        . '<a href="mailto:finance@momentumauctions.co.za">finance@momentumauctions.co.za</a> so we can confirm and arrange collection.</p>'
        . '<p style="margin-top:24px;">Kind regards,<br><strong>The Momentum Auctions Team</strong><br>'
        . '<span style="color:#888;font-size:13px;">+27 10 516 0683 &middot; info@momentumauctions.co.za</span></p>'
        . '</div></div>';

    return sendMail(
        $email,
        'Momentum Auctions — Banking Details',
        $body,
        $name,
        MAIL_REPLY_TO_FINANCE
    );
}
