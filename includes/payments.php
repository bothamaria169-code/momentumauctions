<?php
/**
 * Proof of payment. A bidder uploads the slip for a deposit or a lot they have won;
 * an admin approves or rejects it and the bidder is told either way.
 *
 * The files are private: they live in uploads/payments, which the web server blocks,
 * and are served through admin/proof.php to staff and to the person who uploaded them.
 */
declare(strict_types=1);

const PAYMENT_KINDS = [
    'deposit'  => 'Registration deposit',
    'purchase' => 'Payment for a lot',
    'other'    => 'Something else',
];

const PAYMENT_MAX_BYTES = 8 * 1024 * 1024;

/**
 * Stores an uploaded slip. Images are re-encoded (which strips any metadata); PDFs are
 * checked and kept as they are.
 *
 * @param  array<string, mixed> $file one entry from $_FILES
 * @return array{path?: string, type?: string, error?: string}
 */
function store_payment_proof(array $file, int $userId): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
        return ['error' => 'Please choose a file to upload.'];
    }
    if (($file['size'] ?? 0) > PAYMENT_MAX_BYTES) {
        return ['error' => 'That file is larger than 8 MB. Please send a smaller copy.'];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $type = (string) $finfo->file($file['tmp_name']);
    $directory = APP_ROOT . '/uploads/payments/' . $userId;
    if (!is_dir($directory) && !mkdir($directory, 0775, true)) {
        return ['error' => 'The upload folder could not be created. Please call the office.'];
    }
    $stem = date('Ymd-His') . '-' . bin2hex(random_bytes(4));

    if (str_starts_with($type, 'image/')) {
        $relative = 'uploads/payments/' . $userId . '/' . $stem . '.jpg';
        if (!resize_image($file['tmp_name'], APP_ROOT . '/' . $relative, 1800, 85)) {
            return ['error' => 'That image could not be read. Please try a JPG or PNG.'];
        }
        return ['path' => $relative, 'type' => 'image/jpeg'];
    }

    if ($type === 'application/pdf') {
        $handle = fopen($file['tmp_name'], 'rb');
        $magic = $handle ? fread($handle, 5) : '';
        if ($handle) {
            fclose($handle);
        }
        if ($magic !== '%PDF-') {
            return ['error' => 'That does not look like a real PDF.'];
        }
        $relative = 'uploads/payments/' . $userId . '/' . $stem . '.pdf';
        if (!move_uploaded_file($file['tmp_name'], APP_ROOT . '/' . $relative)) {
            return ['error' => 'The file could not be saved. Please try again.'];
        }
        return ['path' => $relative, 'type' => 'application/pdf'];
    }

    return ['error' => 'Please upload a photo (JPG, PNG or WebP) or a PDF.'];
}

function create_payment(int $userId, array $data): int
{
    db()->prepare('INSERT INTO payments (user_id, vehicle_id, kind, amount, reference, file_path, file_type)
        VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([
        $userId,
        !empty($data['vehicle_id']) ? (int) $data['vehicle_id'] : null,
        isset(PAYMENT_KINDS[$data['kind'] ?? '']) ? $data['kind'] : 'purchase',
        $data['amount'] !== null && $data['amount'] !== '' ? round((float) $data['amount'], 2) : null,
        mb_substr((string) ($data['reference'] ?? ''), 0, 60) ?: null,
        $data['file_path'],
        mb_substr((string) ($data['file_type'] ?? ''), 0, 60) ?: null,
    ]);
    return (int) db()->lastInsertId();
}

/** @return list<array<string, mixed>> */
function payments_for(int $userId): array
{
    if (!has_tables('payments')) {
        return [];
    }
    $stmt = db()->prepare('SELECT p.*, v.slug, v.make, v.model, v.year, v.stock_code
        FROM payments p LEFT JOIN vehicles v ON v.id = p.vehicle_id
        WHERE p.user_id = ? ORDER BY p.id DESC');
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

function payments_pending(): int
{
    return has_tables('payments')
        ? (int) db()->query("SELECT COUNT(*) FROM payments WHERE status = 'pending'")->fetchColumn()
        : 0;
}

/** The lots this bidder has won, for the upload form. @return list<array<string, mixed>> */
function won_lots_for(int $userId): array
{
    $stmt = db()->prepare("SELECT id, slug, year, make, model, stock_code, sold_price
        FROM vehicles WHERE high_bidder_id = ? AND status = 'sold' ORDER BY sold_at DESC LIMIT 50");
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

/** Approves or rejects a slip and tells the bidder. */
function decide_payment(int $paymentId, string $decision, string $note, int $adminId): bool
{
    if (!in_array($decision, ['approved', 'rejected'], true)) {
        return false;
    }
    $pdo = db();
    $find = $pdo->prepare('SELECT p.*, u.email, u.first_name, u.last_name, u.bidder_number,
            v.year, v.make, v.model, v.stock_code
        FROM payments p JOIN users u ON u.id = p.user_id
        LEFT JOIN vehicles v ON v.id = p.vehicle_id WHERE p.id = ?');
    $find->execute([$paymentId]);
    $payment = $find->fetch();
    if (!$payment) {
        return false;
    }
    $pdo->prepare('UPDATE payments SET status = ?, note = ?, decided_at = NOW(), decided_by = ? WHERE id = ?')
        ->execute([$decision, mb_substr($note, 0, 255) ?: null, $adminId, $paymentId]);

    // An approved registration deposit is the moment a bidder becomes real to us: it
    // issues their bidder number and makes their bids count at the hammer.
    // mark_deposit_paid() leaves an existing date alone, and MySQL reports no rows
    // changed in that case, so approving the same slip twice does not write to them twice.
    $verified = $decision === 'approved' && $payment['kind'] === 'deposit'
        && mark_deposit_paid((int) $payment['user_id']);

    // A Pre-Auction payment: approving it marks the invoice paid. The commitment takes the vehicle off the
    // auction and sends the Buyer's Code letter (not a bidder number); the balance settles the deal.
    $buyNowInvoice = null;
    if ($decision === 'approved' && $payment['kind'] !== 'deposit' && function_exists('buynow_invoice_for_payment')
        && ($buyNowInvoice = buynow_invoice_for_payment($payment, (string) $payment['email']))) {
        $isBalance = str_contains((string) $buyNowInvoice['vehicle_summary'], 'balance after');
        set_invoice_status((int) $buyNowInvoice['id'], $isBalance ? 'paid' : 'deposit_paid', $adminId);
        $GLOBALS['buynow_payment_linked'] = ['invoice' => $buyNowInvoice['invoice_number'], 'balance' => $isBalance];
        return true;   // the Buyer's Code (or balance) emails tell the client — no separate "payment received"
    }

    if (function_exists('mail_after_response')) {
        mail_after_response(static function () use ($payment, $decision, $note, $verified): void {
            mail_payment_decision($payment, $decision, $note);
            if ($verified) {
                $user = db()->prepare('SELECT * FROM users WHERE id = ?');
                $user->execute([(int) $payment['user_id']]);
                if ($row = $user->fetch()) {
                    mail_bidder_approved($row);
                }
            }
        });
    }
    return true;
}
