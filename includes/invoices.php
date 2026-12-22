<?php
/**
 * Cash Deal invoices — the quote a buyer gets when they take a lot off the auction.
 *
 * It carries the full price, the reservation amount, the balance and the six-digit
 * Buyer's Code described in the Cash Deal Purchase guide. The buyer opens their own
 * invoice with a link that carries a token, so they do not need an account, and uploads
 * proof of payment against it.
 */
declare(strict_types=1);

const INVOICE_KINDS = [
    'pre_auction' => 'Cash Deal purchase',
    'finance'     => 'In-house finance',
    'purchase'    => 'Won at auction',
    'deposit'     => 'Bidder registration',
];

const INVOICE_STATUSES = [
    'draft'        => 'Draft',
    'sent'         => 'Sent to the buyer',
    'deposit_paid' => 'Reservation paid',
    'paid'         => 'Paid in full',
    'cancelled'    => 'Cancelled',
    'expired'      => 'Expired',
];

function invoice_next_number(): string
{
    $year = date('Y');
    $stmt = db()->prepare("SELECT invoice_number FROM invoices WHERE invoice_number LIKE ?
        ORDER BY id DESC LIMIT 1");
    $stmt->execute(['MA-' . $year . '-%']);
    $last = (string) ($stmt->fetchColumn() ?: '');
    $next = $last !== '' && preg_match('~-(\d+)$~', $last, $m) ? (int) $m[1] + 1 : 1;
    return sprintf('MA-%s-%04d', $year, $next);
}

/**
 * The reservation amount the guide promises: half the price under R100 000, otherwise a
 * percentage the office sets per quote.
 */
function invoice_default_deposit(float $price): float
{
    if ($price <= 0) {
        return 0.0;
    }
    return $price < 100000 ? round($price * 0.5, 2) : round($price * 0.3, 2);
}

/**
 * The payment reference a client uses on their EFT: their name and surname ("Hendrik Christoffel
 * Schoeman" → "Hendrik Schoeman"), so the office recognises the payment at a glance on the statement.
 */
function payment_reference(string $fullName): string
{
    $parts = preg_split('~\s+~', trim($fullName)) ?: [];
    $parts = array_values(array_filter($parts, static fn($p) => $p !== ''));
    if (!$parts) {
        return '';
    }
    $ref = count($parts) > 1 ? $parts[0] . ' ' . end($parts) : $parts[0];
    return mb_convert_case(mb_strtolower($ref), MB_CASE_TITLE);
}

function invoice_payment_reference(array $invoice): string
{
    return payment_reference((string) ($invoice['buyer_name'] ?? '')) ?: (string) ($invoice['invoice_number'] ?? '');
}

/**
 * A new Buyer's Code: six random digits (100000–999999), never one that any invoice has had before,
 * so a code always points to one buyer and one vehicle.
 */
function buyer_code_unique(): string
{
    $check = db()->prepare('SELECT 1 FROM invoices WHERE buyer_code = ? LIMIT 1');
    for ($i = 0; $i < 50; $i++) {
        $code = (string) random_int(100000, 999999);
        $check->execute([$code]);
        if (!$check->fetchColumn()) {
            return $code;
        }
    }
    throw new RuntimeException('Could not find a free Buyer\'s Code.');
}

/**
 * The proof of payment a client uploaded from their invoice link, kept against the invoice itself:
 * ['file_path', 'file_type', 'amount', 'reference', 'at', 'status' => pending|approved|declined, 'note', 'payment_id'].
 * payment_id is set when the client has an account (the slip is then also under Payments).
 */
function invoice_slip(int $invoiceId): ?array
{
    $row = json_decode(setting('invoice_slip_' . $invoiceId, ''), true);
    return is_array($row) && !empty($row['file_path']) ? $row : null;
}

function invoice_slip_save(int $invoiceId, array $slip): void
{
    $old = invoice_slip($invoiceId);
    // A guest's earlier slip is replaced by the new one (an account holder's stays under Payments).
    if ($old && empty($old['payment_id']) && $old['file_path'] !== ($slip['file_path'] ?? '') && str_starts_with((string) $old['file_path'], 'uploads/payments/0/')) {
        @unlink(APP_ROOT . '/' . $old['file_path']);
    }
    set_setting('invoice_slip_' . $invoiceId, (string) json_encode([
        'file_path'  => (string) ($slip['file_path'] ?? ''),
        'file_type'  => (string) ($slip['file_type'] ?? ''),
        'amount'     => isset($slip['amount']) && $slip['amount'] !== null && $slip['amount'] !== '' ? round((float) $slip['amount'], 2) : null,
        'reference'  => mb_substr((string) ($slip['reference'] ?? ''), 0, 60),
        'at'         => (string) ($slip['at'] ?? date('Y-m-d H:i:s')),
        'status'     => in_array($slip['status'] ?? '', ['approved', 'declined'], true) ? $slip['status'] : 'pending',
        'note'       => mb_substr((string) ($slip['note'] ?? ''), 0, 255),
        'payment_id' => (int) ($slip['payment_id'] ?? 0),
    ]));
}

/** The authorised signature shown on every invoice: its path under the site, or '' when none is loaded. */
function invoice_signature(): string
{
    $path = setting('invoice_signature', '');
    return $path !== '' && str_starts_with($path, 'uploads/branding/') && is_file(APP_ROOT . '/' . $path) ? $path : '';
}

/**
 * Saves an uploaded signature image (PNG, JPG or WebP, up to 500 KB) and makes it the one on invoices.
 * @return array{ok: bool, message: string}
 */
function invoice_signature_store(array $file): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
        return ['ok' => false, 'message' => 'Choose the signature image first.'];
    }
    if (($file['size'] ?? 0) > 500 * 1024) {
        return ['ok' => false, 'message' => 'That image is over 500 KB. Crop it to just the signature and try again.'];
    }
    $type = (string) (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $ext = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$type] ?? '';
    if ($ext === '' || !@getimagesize($file['tmp_name'])) {
        return ['ok' => false, 'message' => 'Use a PNG, JPG or WebP picture of the signature.'];
    }
    $dir = APP_ROOT . '/uploads/branding';
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
        return ['ok' => false, 'message' => 'The upload folder could not be created.'];
    }
    $relative = 'uploads/branding/signature-' . bin2hex(random_bytes(5)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], APP_ROOT . '/' . $relative)) {
        return ['ok' => false, 'message' => 'The image could not be saved. Please try again.'];
    }
    invoice_signature_remove();
    set_setting('invoice_signature', $relative);
    return ['ok' => true, 'message' => 'Signature saved. It now shows on every invoice and invoice PDF.'];
}

function invoice_signature_remove(): void
{
    $old = setting('invoice_signature', '');
    if ($old !== '' && str_starts_with($old, 'uploads/branding/signature-')) {
        @unlink(APP_ROOT . '/' . $old);
    }
    set_setting('invoice_signature', '');
}

/** The winning bid a "Won at auction" invoice was worked out from (0 when it carries no breakdown). */
function invoice_win_bid(int $invoiceId): float
{
    return (float) setting('invoice_bid_' . $invoiceId, '0');
}

/**
 * The lines of a "Won at auction" invoice. Made from a winning bid, it shows the bid, buyer's premium,
 * admin fee and VAT that add up to the total: the same figures the winner saw on their win page.
 * @return list<array{0: string, 1: float, 2?: bool}>
 */
function invoice_purchase_lines(array $invoice, string $item, float $total, float $due, float $balance): array
{
    $bid = !empty($invoice['id']) ? invoice_win_bid((int) $invoice['id']) : 0.0;
    $charges = $bid > 0 && function_exists('auction_win_charges') ? auction_win_charges($bid) : null;
    if (!$charges || abs($charges['total'] - $total) > 0.01) {
        return [[$item . ' — winning bid', $total], ['Amount due now', $due, true], ['Balance before collection', $balance]];
    }
    $lines = [];
    foreach ($charges['lines'] as $i => [$label, $amount]) {
        $lines[] = [$i === 0 ? $item . ' — winning bid' : $label, (float) $amount];
    }
    $lines[] = ['Total', $total];
    $lines[] = ['Amount due now', $due, true];
    $lines[] = ['Balance before collection', $balance];
    return $lines;
}

function create_invoice(array $data, ?int $adminId = null): array
{
    $price = round((float) ($data['total_price'] ?? 0), 2);
    $deposit = round((float) ($data['deposit_amount'] ?? 0), 2);
    if (($data['kind'] ?? '') === 'deposit') {
        $deposit = $price;   // a registration is paid in one go: there is no reservation or balance
    }
    if ($deposit <= 0) {
        $deposit = invoice_default_deposit($price);
    }
    $deposit = min($deposit, $price);

    $number = invoice_next_number();
    $code = buyer_code_unique();
    $token = bin2hex(random_bytes(16));
    $days = max(1, (int) ($data['valid_days'] ?? 7));

    db()->prepare('INSERT INTO invoices (invoice_number, kind, user_id, vehicle_id, buyer_name, buyer_email,
            buyer_phone, buyer_id_number, buyer_address, vehicle_summary, total_price, deposit_amount, balance,
            buyer_code, access_token, status, notes, created_by, expires_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
        $number,
        isset(INVOICE_KINDS[$data['kind'] ?? '']) ? $data['kind'] : 'pre_auction',
        !empty($data['user_id']) ? (int) $data['user_id'] : null,
        !empty($data['vehicle_id']) ? (int) $data['vehicle_id'] : null,
        mb_substr((string) ($data['buyer_name'] ?? ''), 0, 150) ?: 'Buyer',
        mb_substr((string) ($data['buyer_email'] ?? ''), 0, 190) ?: null,
        mb_substr((string) ($data['buyer_phone'] ?? ''), 0, 40) ?: null,
        mb_substr((string) ($data['buyer_id_number'] ?? ''), 0, 30) ?: null,
        mb_substr((string) ($data['buyer_address'] ?? ''), 0, 255) ?: null,
        mb_substr((string) ($data['vehicle_summary'] ?? ''), 0, 255) ?: null,
        $price,
        $deposit,
        round($price - $deposit, 2),
        $code,
        $token,
        'draft',
        mb_substr((string) ($data['notes'] ?? ''), 0, 500) ?: null,
        $adminId,
        date('Y-m-d H:i:s', strtotime("+{$days} days")),
    ]);

    $id = (int) db()->lastInsertId();
    return ['id' => $id, 'invoice_number' => $number, 'buyer_code' => $code, 'access_token' => $token];
}

/**
 * What an invoice drafted from an enquiry should say. The enquiry type picks what it is for;
 * the client's registered account (when there is one) supplies their details.
 *
 *   bidder (bidder number application) -> registration deposit, the heavier one for trucks,
 *                                         trailers, plant or farm equipment
 *   finance                            -> in-house finance, with the deposit they offered
 *   anything else                      -> Cash Deal, at the lot's Cash Deal price
 *
 * @return array{kind: string, price: float, deposit: float, name: string, id_number: string, address: string, note: string}
 */
function invoice_draft_from_enquiry(array $enquiry, array $details, ?array $account, ?array $lot): array
{
    $num = static fn($v): float => (float) preg_replace('/[^\d.]/', '', (string) $v);
    $kind = match ((string) ($enquiry['type'] ?? '')) {
        'bidder'  => 'deposit',
        'finance' => 'finance',
        default   => 'pre_auction',
    };
    if ($kind === 'deposit') {
        $want = strtolower((string) ($details['looking_for'] ?? ($lot['category'] ?? '')));
        $heavy = false;
        foreach (HEAVY_CATEGORIES as $category) {
            $heavy = $heavy || str_contains($want, $category);
        }
        $price = registration_deposit($lot ?: ($heavy ? 'truck' : 'car'));
        $deposit = $price;
    } else {
        $price = $num($details['pre_auction_price'] ?? $details['buy_now_price'] ?? $details['price'] ?? 0);
        if ($price <= 0 && $lot) {
            $price = (float) (pre_auction_offer($lot)['price'] ?: ($lot['current_bid'] ?? $lot['starting_bid'] ?? 0));
        }
        $deposit = $kind === 'finance' ? $num($details['deposit'] ?? 0) : 0.0;
        // A pre-auction (Cash Deal) request: the price and the percentage the client chose on the
        // pre-auction page (or the one the office approved with them) — never a fixed rule.
        if ($kind === 'pre_auction' && !empty($details['bn']['percent']) && function_exists('buynow_figures')) {
            $f = buynow_figures($details['bn']);
            $price = $f['price'] > 0 ? $f['price'] : $price;
            $deposit = buynow_money($price, $f['percent']);
            $bnNote = 'Cash Deal commitment of ' . $f['percent'] . '%, ' . ($f['percent'] === (int) $details['bn']['percent'] ? 'as you chose' : 'as agreed with you') . '. It comes off the price — it is not an extra cost.';
        }
    }
    return [
        'kind'      => $kind,
        'price'     => $price,
        'deposit'   => $deposit,
        'name'      => $account ? trim($account['first_name'] . ' ' . $account['last_name']) : (string) ($enquiry['name'] ?? ''),
        'id_number' => (string) ($account['id_number'] ?? '') ?: (string) ($details['id_number'] ?? ''),
        'address'   => (string) ($account['address'] ?? '') ?: (string) ($enquiry['location'] ?? ''),
        'note'      => match ($kind) {
            'deposit' => 'Registration deposit for your bidder number. Refunded in full if you do not buy; it goes towards your purchase if you do.',
            'finance' => 'Approval deposit for in-house finance' . (isset($details['choice']['months'])
                ? ' (' . (int) $details['choice']['months'] . ' months at R' . number_format((float) $details['choice']['monthly'], 2, '.', ' ') . ' a month'
                  . (isset($details['quote']['number']) ? ', quotation ' . $details['quote']['number'] : '') . ')'
                : '') . '. It comes off the purchase price.',
            default   => $bnNote ?? '',
        },
    ];
}

/**
 * What each kind of invoice says, so a registration never carries Cash Deal wording and the
 * other way round. Used by the client's invoice page and by the invoice email.
 *
 * @return array{title: string, party: string, lines: list<array{0: string, 1: float, 2?: bool}>, due_label: string,
 *               code: ?array{label: string, value: string, ready: string, pending: string}, steps: list<string>,
 *               note: string, until: string, paid: string, pay_now: float, slip: string}
 */
function invoice_layout(array $invoice): array
{
    $total = (float) $invoice['total_price'];
    $due = (float) $invoice['deposit_amount'];
    $balance = (float) $invoice['balance'];
    $item = trim((string) ($invoice['vehicle_summary'] ?? '')) ?: 'Vehicle';
    $paid = in_array($invoice['status'] ?? '', ['deposit_paid', 'paid'], true);
    $buyerCode = [
        'label'   => 'Your Buyer\'s Code',
        'value'   => $paid ? (string) ($invoice['buyer_code'] ?? '') : '',
        'ready'   => 'Bring it to your test drive and when you collect.',
        'pending' => 'Issued once we have received and confirmed your payment.',
    ];
    $headOffice = defined('COMPANY_HEAD_OFFICE') ? COMPANY_HEAD_OFFICE : 'our head office';

    $layout = match ((string) $invoice['kind']) {
        'deposit' => [
            'title'     => 'Bidder registration invoice',
            'party'     => 'Bidder',
            'lines'     => [[trim((string) ($invoice['vehicle_summary'] ?? '')) ?: 'Bidder registration deposit', $total]],
            'due_label' => 'Registration deposit due',
            'code'      => [
                'label'   => 'Your bidder number',
                'value'   => $paid ? (string) ($invoice['bidder_number'] ?? '') : '',
                'ready'   => 'Active — sign in and bid on any lot.',
                'pending' => 'Issued as soon as your registration deposit reflects.',
            ],
            'steps'     => [
                'Pay the registration deposit of ' . format_rand($due) . ', using the reference shown.',
                'Send us your proof of payment.',
                'Receive your bidder number by email as soon as it reflects.',
                'Bid online on any lot, and view the vehicles on a Wednesday (registered bidders only).',
            ],
            'note'      => 'Your registration deposit is refunded in full if you do not buy, and goes towards your purchase if you do.',
            'until'     => 'Please pay by',
            'paid'      => 'Registration paid. ' . (($invoice['bidder_number'] ?? '') !== '' ? 'Your bidder number is ' . $invoice['bidder_number'] . ' — sign in and start bidding.' : 'Your bidder number is on its way by email.'),
            'pay_now'   => $due,
            'slip'      => 'registration',
        ],
        'finance' => [
            'title'     => 'In-house finance invoice',
            'party'     => 'Client',
            'lines'     => [[$item, $total], ['Approval deposit — pay now', $due, true], ['Balance on your finance agreement', $balance]],
            'due_label' => 'Approval deposit due',
            'code'      => $buyerCode,
            'steps'     => [
                'Pay the approval deposit of ' . format_rand($due) . '. It comes off the purchase price; it is not an extra charge.',
                'Send us your proof of payment with your ID, proof of address, payslip and 3 months\' bank statements.',
                'We send your Buyer\'s Code and book your test drive at our head office, ' . $headOffice . ', or deliver it free in South Africa and you test drive it there.',
                'Sign your finance agreement and drive away.',
            ],
            'note'      => 'No credit check. The approval deposit is refundable until you sign the finance agreement. Vehicles are sold as they stand (voetstoots). '
                . 'Payment by EFT only — we do not accept cash.',
            'until'     => 'Held for you until',
            'paid'      => 'Approval deposit received. We will be in touch to book your test drive at our head office or your delivery.',
            'pay_now'   => $due,
            'slip'      => 'approval deposit',
        ],
        'purchase' => [
            'title'     => 'Auction purchase invoice',
            'party'     => 'Buyer',
            'lines'     => invoice_purchase_lines($invoice, $item, $total, $due, $balance),
            'due_label' => 'Amount due',
            'code'      => ['label' => 'Your collection code', 'ready' => 'Quote it at the gate when you collect.'] + $buyerCode,
            'steps'     => [
                'Pay ' . format_rand($due) . ' using the reference shown.',
                'Send us your proof of payment.',
                $balance > 0 ? 'Settle the balance of ' . format_rand($balance) . ' before collection.' : 'We confirm your payment and send your collection code.',
                'Collect at our auction warehouse with your ID and your collection code.',
            ],
            'note'      => 'Congratulations on your winning bid. Vehicles are sold as they stand (voetstoots). Licensing and roadworthy are for the buyer\'s account.',
            'until'     => 'Please pay by',
            'paid'      => 'Paid in full. Bring your ID and this invoice to ' . COMPANY_ADDRESS . ' to collect.',
            'pay_now'   => $due,
            'slip'      => 'payment',
        ],
        default => [   // pre_auction: Cash Deal
            'title'     => 'Cash Deal invoice',
            'party'     => 'Buyer',
            'lines'     => [[$item . ' — Cash Deal price (opening bid)', $total], ['Commitment — pay now', $due, true], ['Balance — only if you go ahead after your test drive', $balance]],
            'due_label' => 'Commitment due',
            'code'      => $buyerCode,
            'steps'     => [
                'Pay the commitment of ' . format_rand($due) . ' and the vehicle comes off the auction, held in your name.',
                'Upload your proof of payment on your Cash Deal page (or send it to us).',
                'We send your Buyer\'s Code and confirm your test drive at our head office, ' . $headOffice . ', or deliver it free in South Africa and you test drive it there. No Buyer\'s Code, no entry or handover.',
                'Happy? Settle the balance of ' . format_rand($balance) . ' and collect. Not for you? Ask for your commitment back.',
            ],
            'note'      => 'The commitment is deducted from the price — it is not an extra cost. Vehicles are sold as they stand (voetstoots). Licensing and roadworthy are for the buyer\'s account. '
                . 'Payment by EFT only — we do not accept cash.',
            'until'     => 'Held for you until',
            'paid'      => 'Paid in full. Bring your ID and this invoice when you collect, and quote your Buyer\'s Code.',
            'pay_now'   => $due,
            'slip'      => 'reservation',
        ],
    };
    // The client chose delivery or to meet at the border: say so first, with the cost and (outside SA) the pay-first rule.
    if (function_exists('invoice_handover') && ($hv = invoice_handover($invoice))) {
        $layout['note'] = invoice_handover_text($hv + ['_kind' => (string) $invoice['kind']]) . ' '
            . preg_replace('~ SADC clients \(outside South Africa\):.*?allowing for any delays\.~', '', $layout['note']);
    }
    // A payment moved here from an earlier invoice (the client switched): shown so the figures add up.
    if (function_exists('invoice_credits') && !empty($invoice['id'])) {
        foreach (invoice_credits((int) $invoice['id']) as $c) {
            if (empty($c['merged'])) {
                array_splice($layout['lines'], 1, 0, [['Already paid — moved from invoice ' . $c['from'], (float) $c['amount']]]);
            } else {
                $layout['note'] = format_rand((float) $c['amount']) . ' was moved here from invoice ' . $c['from'] . ' — you did not need to pay it again. ' . $layout['note'];
            }
        }
    }
    return $layout;
}

/**
 * The registration invoice for a person: the open one when its amount still matches,
 * otherwise a fresh one (the old one is cancelled). $size is 'light' or 'heavy'.
 */
function registration_invoice_for(array $person, string $size, ?int $adminId = null): int
{
    $amount = $size === 'heavy' ? registration_deposit('truck') : registration_deposit('car');
    $open = db()->prepare("SELECT id, total_price FROM invoices WHERE user_id = ? AND kind = 'deposit'
        AND status IN ('draft','sent') ORDER BY id DESC LIMIT 1");
    $open->execute([(int) $person['id']]);
    $row = $open->fetch();
    if ($row && (float) $row['total_price'] === (float) $amount) {
        return (int) $row['id'];
    }
    if ($row) {
        set_invoice_status((int) $row['id'], 'cancelled', $adminId);
    }
    return (int) create_invoice([
        'kind'            => 'deposit',
        'user_id'         => (int) $person['id'],
        'buyer_name'      => trim($person['first_name'] . ' ' . $person['last_name']),
        'buyer_email'     => $person['email'],
        'buyer_phone'     => $person['phone'] ?? '',
        'buyer_id_number' => $person['id_number'] ?? '',
        'buyer_address'   => $person['address'] ?? '',
        'vehicle_summary' => $size === 'heavy' ? 'Bidder registration deposit — trucks, trailers & plant' : 'Bidder registration deposit — cars & bakkies',
        'total_price'     => $amount,
        'deposit_amount'  => $amount,
        'valid_days'      => 14,
    ], $adminId)['id'];
}

function find_invoice(int $id): ?array
{
    $stmt = db()->prepare('SELECT i.*, v.slug, v.year, v.make, v.model, v.stock_code, v.dekra_grade,
            u.bidder_number, a.first_name AS admin_name
        FROM invoices i
        LEFT JOIN vehicles v ON v.id = i.vehicle_id
        LEFT JOIN users u ON u.id = i.user_id
        LEFT JOIN users a ON a.id = i.created_by
        WHERE i.id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/** Opens an invoice from the link in the email: the number plus its token. */
function find_invoice_by_token(string $number, string $token): ?array
{
    if ($number === '' || strlen($token) !== 32) {
        return null;
    }
    $stmt = db()->prepare('SELECT i.*, v.slug, v.year, v.make, v.model, v.stock_code, v.dekra_grade, u.bidder_number
        FROM invoices i
        LEFT JOIN vehicles v ON v.id = i.vehicle_id
        LEFT JOIN users u ON u.id = i.user_id
        WHERE i.invoice_number = ? AND i.access_token = ? LIMIT 1');
    $stmt->execute([$number, $token]);
    return $stmt->fetch() ?: null;
}

/** @return list<array<string, mixed>> */
function invoices_for_user(int $userId): array
{
    if (!has_tables('invoices')) {
        return [];
    }
    $stmt = db()->prepare('SELECT i.*, v.slug, v.year, v.make, v.model FROM invoices i
        LEFT JOIN vehicles v ON v.id = i.vehicle_id
        WHERE i.user_id = ? AND i.status <> \'draft\' ORDER BY i.id DESC');
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

function invoices_open(): int
{
    return has_tables('invoices')
        ? (int) db()->query("SELECT COUNT(*) FROM invoices WHERE status IN ('sent','deposit_paid')")->fetchColumn()
        : 0;
}

function set_invoice_status(int $id, string $status, ?int $adminId = null): bool
{
    if (!isset(INVOICE_STATUSES[$status])) {
        return false;
    }
    $sets = 'status = ?';
    $params = [$status];
    if ($status === 'paid') {
        $sets .= ', paid_at = NOW()';
    }
    if ($status === 'sent') {
        $sets .= ', sent_at = COALESCE(sent_at, NOW())';
    }
    $params[] = $id;
    db()->prepare("UPDATE invoices SET {$sets} WHERE id = ?")->execute($params);
    // A paid in-house finance deposit approves the application: the approval letter goes out (step 3).
    if (in_array($status, ['deposit_paid', 'paid'], true) && function_exists('finance_inhouse_on_invoice_paid')) {
        try {
            finance_inhouse_on_invoice_paid($id);
            if (function_exists('buynow_on_invoice_paid')) {
                buynow_on_invoice_paid($id);   // a paid Cash Deal commitment sends the Buyer's Code letter
            }
        } catch (Throwable $e) {
            error_log('Finance approval after payment failed: ' . $e->getMessage());
        }
    }
    return true;
}

/** The public link a buyer uses. */
function invoice_link(array $invoice): string
{
    return absolute_url('invoice.php') . '?n=' . rawurlencode((string) $invoice['invoice_number'])
        . '&t=' . rawurlencode((string) $invoice['access_token']);
}

/** Marks invoices past their date, so the list stays honest. */
function expire_old_invoices(): void
{
    if (!has_tables('invoices')) {
        return;
    }
    db()->exec("UPDATE invoices SET status = 'expired'
        WHERE status IN ('draft','sent') AND expires_at IS NOT NULL AND expires_at < NOW()");
}

// ── Refunds ───────────────────────────────────────────────────

const REFUND_STATUSES = [
    'pending'  => 'Waiting on us',
    'approved' => 'Approved',
    'paid'     => 'Paid out',
    'rejected' => 'Declined',
];

function create_refund(int $userId, array $data): int
{
    db()->prepare('INSERT INTO refund_requests (user_id, invoice_id, reason, amount, bank_name,
            account_holder, account_number, branch_code, account_type)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
        $userId,
        !empty($data['invoice_id']) ? (int) $data['invoice_id'] : null,
        mb_substr((string) ($data['reason'] ?? ''), 0, 500) ?: null,
        $data['amount'] !== null && $data['amount'] !== '' ? round((float) $data['amount'], 2) : null,
        mb_substr((string) ($data['bank_name'] ?? ''), 0, 80) ?: null,
        mb_substr((string) ($data['account_holder'] ?? ''), 0, 150) ?: null,
        mb_substr((string) ($data['account_number'] ?? ''), 0, 40) ?: null,
        mb_substr((string) ($data['branch_code'] ?? ''), 0, 20) ?: null,
        mb_substr((string) ($data['account_type'] ?? ''), 0, 40) ?: null,
    ]);
    return (int) db()->lastInsertId();
}

/**
 * A Cash Deal buyer asks for their commitment back: it goes on Admin → Refunds with everyone else's.
 * They need no account, so their name, email and phone are kept on the row.
 */
function create_guest_refund(array $person, array $data): int
{
    db()->prepare('INSERT INTO refund_requests (user_id, invoice_id, enquiry_id, name, email, phone, reason, amount, bank_name,
            account_holder, account_number, branch_code, account_type)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
        !empty($person['user_id']) ? (int) $person['user_id'] : null,
        !empty($data['invoice_id']) ? (int) $data['invoice_id'] : null,
        !empty($data['enquiry_id']) ? (int) $data['enquiry_id'] : null,
        mb_substr((string) ($person['name'] ?? ''), 0, 150) ?: null,
        mb_substr((string) ($person['email'] ?? ''), 0, 190) ?: null,
        mb_substr((string) ($person['phone'] ?? ''), 0, 40) ?: null,
        mb_substr((string) ($data['reason'] ?? ''), 0, 500) ?: null,
        round((float) ($data['amount'] ?? 0), 2) ?: null,
        mb_substr((string) ($data['bank_name'] ?? ''), 0, 80) ?: null,
        mb_substr((string) ($data['account_holder'] ?? ''), 0, 150) ?: null,
        mb_substr((string) ($data['account_number'] ?? ''), 0, 40) ?: null,
        mb_substr((string) ($data['branch_code'] ?? ''), 0, 20) ?: null,
        mb_substr((string) ($data['account_type'] ?? ''), 0, 40) ?: null,
    ]);
    return (int) db()->lastInsertId();
}

/** @return list<array<string, mixed>> */
function refunds_for(int $userId): array
{
    if (!has_tables('refund_requests')) {
        return [];
    }
    $stmt = db()->prepare('SELECT r.*, i.invoice_number FROM refund_requests r
        LEFT JOIN invoices i ON i.id = r.invoice_id
        WHERE r.user_id = ? ORDER BY r.id DESC');
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

function refunds_pending(): int
{
    return has_tables('refund_requests')
        ? (int) db()->query("SELECT COUNT(*) FROM refund_requests WHERE status = 'pending'")->fetchColumn()
        : 0;
}

function find_refund(int $id): ?array
{
    $guest = has_column('refund_requests', 'enquiry_id');   // Cash Deal buyers without an account (name/email on the row)
    $stmt = db()->prepare('SELECT r.*, i.invoice_number, ' . ($guest
            ? "COALESCE(u.first_name, SUBSTRING_INDEX(r.name, ' ', 1)) AS first_name, COALESCE(u.last_name, '') AS last_name, COALESCE(u.email, r.email) AS email,"
            : 'u.first_name, u.last_name, u.email,') . ' u.bidder_number
        FROM refund_requests r
        LEFT JOIN invoices i ON i.id = r.invoice_id
        LEFT JOIN users u ON u.id = r.user_id
        WHERE r.id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function decide_refund(int $id, string $status, string $note = '', ?int $adminId = null): bool
{
    if (!isset(REFUND_STATUSES[$status])) {
        return false;
    }
    db()->prepare('UPDATE refund_requests SET status = ?, admin_note = ?, decided_at = NOW(), decided_by = ?
        WHERE id = ?')->execute([$status, mb_substr($note, 0, 255) ?: null, $adminId, $id]);
    return true;
}

/**
 * The invoice as a PDF on the company letterhead — the same figures, steps, banking details and
 * payment reference as the invoice page — so the office can send it on WhatsApp as a file.
 */
function invoice_pdf(array $invoice, bool $withBank = true): string
{
    require_once __DIR__ . '/finance-quotation.php';   // letter_photos()
    require_once __DIR__ . '/invoice-pdf.php';
    return (new InvoicePdf())->render($invoice, invoice_pdf_data($invoice), bank_details(), $withBank);
}

/** The file name the invoice PDF downloads as. */
function invoice_pdf_name(array $invoice): string
{
    return 'Momentum Invoice ' . preg_replace('~[^A-Za-z0-9\-]+~', '', (string) $invoice['invoice_number']) . '.pdf';
}

/**
 * One click on an enquiry: "WhatsApp invoice PDF". On a phone it opens the share menu with the
 * invoice PDF attached (choose WhatsApp and the client); on a computer it downloads the PDF and
 * opens the client's WhatsApp chat with the message ready, so the file can be dropped in.
 */
function invoice_share_button(int $invoiceId, string $label = 'WhatsApp invoice PDF'): string
{
    $invoice = $invoiceId > 0 ? find_invoice($invoiceId) : null;
    if (!$invoice || in_array($invoice['status'], ['cancelled'], true)) {
        return '';
    }
    $first = explode(' ', trim((string) $invoice['buyer_name']))[0] ?? '';
    $text = 'Good day ' . $first . ', here is your ' . SITE_NAME . ' invoice ' . $invoice['invoice_number']
        . ' (PDF attached). Please pay by EFT only into the account on the invoice, using your reference. You can also open it here: ' . invoice_link($invoice);
    $pdf = url('invoice.php', ['n' => $invoice['invoice_number'], 't' => $invoice['access_token'], 'pdf' => 1, 'dl' => 1]);
    $chat = function_exists('wa_to') ? wa_to((string) $invoice['buyer_phone'], $text) : '';
    static $script = false;
    $html = '<button class="btn btn-sm" type="button" style="background:#25d366;color:#fff;border-color:#25d366" data-share-pdf="' . e($pdf) . '"'
        . ' data-share-name="' . e(invoice_pdf_name($invoice)) . '" data-share-text="' . e($text) . '" data-share-chat="' . e($chat) . '"'
        . ' title="Phone: share menu with the PDF attached. Computer: downloads the PDF and opens their WhatsApp chat.">'
        . '<i class="fa-brands fa-whatsapp"></i> ' . e($label) . '</button>';
    if (!$script) {
        $script = true;
        $html .= invoice_share_script();
    }
    return $html;
}

/** The click handler for data-share-pdf buttons (printed once per page). */
function invoice_share_script(): string
{
    return <<<'JS'
<script>
document.addEventListener('click', async function (ev) {
    var btn = ev.target.closest('[data-share-pdf]');
    if (!btn || btn.dataset.busy) return;
    btn.dataset.busy = '1';
    var url = btn.getAttribute('data-share-pdf'), chat = btn.getAttribute('data-share-chat') || '';
    try {
        var res = await fetch(url, {credentials: 'same-origin'});
        if (!res.ok) throw new Error('pdf');
        var blob = await res.blob();
        var file = new File([blob], btn.getAttribute('data-share-name'), {type: 'application/pdf'});
        if (navigator.canShare && navigator.canShare({files: [file]}) && /Android|iPhone|iPad|Mobile/i.test(navigator.userAgent)) {
            await navigator.share({files: [file], text: btn.getAttribute('data-share-text')});
        } else {
            var a = document.createElement('a');
            a.href = URL.createObjectURL(blob); a.download = btn.getAttribute('data-share-name');
            document.body.appendChild(a); a.click(); a.remove();
            if (chat) window.open(chat, '_blank', 'noopener');
        }
    } catch (e) {
        if (!(e && e.name === 'AbortError')) window.location.href = url;
    } finally {
        delete btn.dataset.busy;
    }
});
</script>
JS;
}

/**
 * The plain "this money is refundable" line shown on the invoice (page, PDF and email) for money
 * paid up front: the registration deposit, the Cash Deal commitment and the finance start-up deposit.
 * '' for invoices that are a final payment (auction purchase, Cash Deal balance).
 */
function invoice_refund_note(array $invoice): string
{
    $kind = (string) ($invoice['kind'] ?? '');
    $summary = (string) ($invoice['vehicle_summary'] ?? '');
    if ($kind === 'deposit') {
        return 'Refundable: your registration deposit is refunded in full if you do not buy, and goes towards your purchase if you do.';
    }
    if ($kind === 'pre_auction' && !str_contains($summary, 'balance after')) {
        $fee = function_exists('buynow_withdrawal_fee') ? buynow_withdrawal_fee() : 0.0;
        return 'Refundable: if you decide not to buy after your inspection and test drive, your commitment is refunded'
            . ($fee > 0 ? ' less a ' . format_rand($fee) . ' administration fee' : ' in full') . '. It is never an extra cost — if you buy, it comes off the price.';
    }
    if ($kind === 'finance') {
        return 'Refundable: your deposit is refunded if we cannot approve your finance, or if you decide not to go ahead before you sign your finance agreement. If you go ahead, it comes off the price.';
    }
    return '';
}
