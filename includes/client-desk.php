<?php
/**
 * The office's view of a client, and the things that make switching easy:
 *
 *  - desk_todo():           finance and Cash Deal applications that are waiting on the OFFICE (Admin → Today).
 *  - client_file():         everything about one person (applications, invoices, payments, refunds, emails), found by
 *                           email or cellphone (Admin → Client file).
 *  - client_switch():       a client who paid and changes their mind: creates the new invoice (Cash Deal on the same
 *                           vehicle, or a bidder registration) and moves their payment onto it, in one step.
 *  - finance_budget_suggestions(): vehicles the client's deposit already covers, offered gently when we cannot
 *                           approve the one they asked for. No pressure: only what fits, and only when it exists.
 */
declare(strict_types=1);

/**
 * Finance and Cash Deal applications where the next move is ours.
 * @return list<array{who: string, phone: string, what: string, vehicle: string, href: string, since: string}>
 */
function desk_todo(): array
{
    $rows = db()->query("SELECT * FROM enquiries WHERE type IN ('finance','offer') AND status <> 'closed'
        AND created_at > NOW() - INTERVAL 60 DAY ORDER BY id DESC LIMIT 300")->fetchAll();
    $out = [];
    foreach ($rows as $row) {
        $d = json_decode((string) $row['details'], true) ?: [];
        $what = '';
        $vehicle = '';
        if ($row['type'] === 'finance') {
            if (!empty($d['sold_at'])) {
                continue;
            }
            $stage = finance_inhouse_stage($d);
            $vehicle = (string) ($d['quote']['vehicle'] ?? '');
            $what = match (true) {
                !empty($d['followup']['ask']) && $stage['key'] === 'invoiced' => 'Asked for ' . (int) $d['followup']['ask']['days'] . ' more day(s) on the deposit invoice — give them time',
                $stage['key'] === 'new'               => 'New finance application — send the quotation',
                $stage['key'] === 'chosen'            => $stage['label'],
                $stage['key'] === 'viewing_requested' => 'Asked for a viewing — approve it or offer times',
                default                               => '',
            };
        } elseif (!empty($d['bn'])) {
            $bn = $d['bn'];
            if (!empty($bn['sold_at'])) {
                continue;
            }
            $stage = buynow_stage($d);
            $vehicle = (string) ($bn['vehicle'] ?? '');
            $what = match (true) {
                !empty($bn['followup']['ask']) && $stage['key'] === 'invoiced' => 'Asked for ' . (int) $bn['followup']['ask']['days'] . ' more day(s) on the commitment invoice — give them time',
                $stage['key'] === 'requested' && !empty($bn['confirmed_at']) => 'Cash Deal request, buyer has confirmed — approve, suggest or decline',
                $stage['key'] === 'requested' => 'New Cash Deal request — approve, suggest or decline',
                $stage['key'] === 'approved'  => 'Buyer confirmed — review and send the commitment invoice',
                $stage['key'] === 'buying'    => 'Buyer is going ahead — send the balance invoice',
                $stage['key'] === 'refund'    => 'Asked for the commitment back — process the refund',
                $stage['key'] === 'expired'   => 'Commitment invoice expired — renew it or close',
                default                       => '',
            };
        }
        if ($what !== '') {
            $out[] = ['who' => (string) $row['name'], 'phone' => (string) $row['phone'], 'email' => (string) $row['email'], 'what' => $what, 'vehicle' => $vehicle,
                'href' => url('admin/finance.php', ['view' => $row['type'] === 'finance' ? 'finance' : 'buynow']) . '#app-' . (int) $row['id'], 'since' => (string) $row['created_at']];
        }
    }
    return $out;
}

/** The last nine digits of a cellphone number: how we match "082…" with "+27 82…". */
function client_phone_key(string $phone): string
{
    $digits = preg_replace('~\D~', '', $phone);
    return strlen($digits) >= 9 ? substr($digits, -9) : '';
}

/** The link to a person's client file. */
function client_file_url(string $email, string $phone = ''): string
{
    return url('admin/client.php', ['q' => trim($email) !== '' ? trim($email) : $phone]);
}

/**
 * Everything we hold about one person, found by email or cellphone (and then widened to the other).
 * @return array{found: bool, name: string, email: string, phone: string, user: ?array, applications: list<array>, invoices: list<array>, payments: list<array>, refunds: list<array>, emails: list<array>}
 */
function client_file(string $q): array
{
    $q = trim($q);
    $file = ['found' => false, 'name' => '', 'email' => '', 'phone' => '', 'user' => null, 'applications' => [], 'invoices' => [], 'payments' => [], 'refunds' => [], 'emails' => []];
    if ($q === '') {
        return $file;
    }
    $pdo = db();
    $emails = [];
    $phones = [];
    if (filter_var($q, FILTER_VALIDATE_EMAIL)) {
        $emails[strtolower($q)] = true;
    } elseif (($k = client_phone_key($q)) !== '') {
        $phones[$k] = true;
    } else {
        // A name: take the most recent person with it.
        $find = $pdo->prepare("SELECT email, phone FROM enquiries WHERE name LIKE ? ORDER BY id DESC LIMIT 1");
        $find->execute(['%' . $q . '%']);
        $hit = $find->fetch();
        if (!$hit) {
            $find = $pdo->prepare("SELECT buyer_email AS email, buyer_phone AS phone FROM invoices WHERE buyer_name LIKE ? ORDER BY id DESC LIMIT 1");
            $find->execute(['%' . $q . '%']);
            $hit = $find->fetch();
        }
        if (!$hit) {
            return $file;
        }
        if (filter_var((string) $hit['email'], FILTER_VALIDATE_EMAIL)) {
            $emails[strtolower((string) $hit['email'])] = true;
        }
        if (($k = client_phone_key((string) $hit['phone'])) !== '') {
            $phones[$k] = true;
        }
    }
    $mine = static function (?string $email, ?string $phone) use (&$emails, &$phones): bool {
        $e = strtolower(trim((string) $email));
        $p = client_phone_key((string) $phone);
        return ($e !== '' && isset($emails[$e])) || ($p !== '' && isset($phones[$p]));
    };
    $learn = static function (?string $email, ?string $phone) use (&$emails, &$phones): void {
        $e = strtolower(trim((string) $email));
        if (filter_var($e, FILTER_VALIDATE_EMAIL)) {
            $emails[$e] = true;
        }
        if (($p = client_phone_key((string) $phone)) !== '') {
            $phones[$p] = true;
        }
    };

    $enquiries = $pdo->query('SELECT * FROM enquiries ORDER BY id DESC LIMIT 3000')->fetchAll();
    $invoices = $pdo->query('SELECT i.*, u.bidder_number FROM invoices i LEFT JOIN users u ON u.id = i.user_id ORDER BY i.id DESC LIMIT 3000')->fetchAll();
    // Two passes, so an application found by cellphone also brings in what was filed under their email.
    for ($pass = 0; $pass < 2; $pass++) {
        foreach ($enquiries as $row) {
            if ($mine($row['email'], $row['phone'])) {
                $learn($row['email'], $row['phone']);
            }
        }
        foreach ($invoices as $row) {
            if ($mine($row['buyer_email'], $row['buyer_phone'])) {
                $learn($row['buyer_email'], $row['buyer_phone']);
            }
        }
    }
    foreach ($enquiries as $row) {
        if ($mine($row['email'], $row['phone'])) {
            $row['details'] = json_decode((string) $row['details'], true) ?: [];
            $file['applications'][] = $row;
            $file['name'] = $file['name'] ?: (string) $row['name'];
        }
    }
    foreach ($invoices as $row) {
        if ($mine($row['buyer_email'], $row['buyer_phone'])) {
            $file['invoices'][] = $row;
            $file['name'] = $file['name'] ?: (string) $row['buyer_name'];
        }
    }
    if ($emails) {
        $in = implode(',', array_fill(0, count($emails), '?'));
        $find = $pdo->prepare("SELECT * FROM users WHERE LOWER(email) IN ($in) ORDER BY id LIMIT 1");
        $find->execute(array_keys($emails));
        $file['user'] = $find->fetch() ?: null;
        if (has_tables('email_log')) {
            $log = $pdo->prepare("SELECT kind, subject, status, created_at FROM email_log WHERE LOWER(recipient) IN ($in) ORDER BY id DESC LIMIT 25");
            $log->execute(array_keys($emails));
            $file['emails'] = $log->fetchAll();
        }
    }
    if ($file['user']) {
        $uid = (int) $file['user']['id'];
        $file['name'] = trim($file['user']['first_name'] . ' ' . $file['user']['last_name']) ?: $file['name'];
        $learn((string) $file['user']['email'], (string) ($file['user']['phone'] ?? ''));
        if (has_tables('payments')) {
            $pay = $pdo->prepare('SELECT * FROM payments WHERE user_id = ? ORDER BY id DESC LIMIT 20');
            $pay->execute([$uid]);
            $file['payments'] = $pay->fetchAll();
        }
    }
    if (has_tables('refund_requests')) {
        try {
            foreach ($pdo->query('SELECT * FROM refund_requests ORDER BY id DESC LIMIT 500')->fetchAll() as $row) {
                if (($file['user'] && (int) $row['user_id'] === (int) $file['user']['id']) || $mine($row['email'] ?? '', $row['phone'] ?? '')) {
                    $file['refunds'][] = $row;
                }
            }
        } catch (Throwable) {
            // an older refunds table without guest columns: nothing to show
        }
    }
    $file['email'] = (string) (array_key_first($emails) ?? '');
    foreach ($file['applications'] as $row) {
        $file['phone'] = $file['phone'] ?: (string) $row['phone'];
    }
    foreach ($file['invoices'] as $row) {
        $file['phone'] = $file['phone'] ?: (string) $row['buyer_phone'];
    }
    $file['found'] = $file['applications'] || $file['invoices'] || $file['user'];
    return $file;
}

/**
 * What a switch (or a move to an existing invoice) will do, worked out without changing anything: the
 * office reviews this before it is carried out.
 * $to is 'buynow', 'registration' or 'move' (with $moveTo the invoice it goes to).
 * @return array{ok: bool, message: string, title?: string, rows?: array<string, string>, effects?: list<string>}
 */
function client_switch_preview(int $invoiceId, string $to, int $moveTo = 0): array
{
    $from = find_invoice($invoiceId);
    if (!$from || !invoice_can_move($from)) {
        return ['ok' => false, 'message' => 'Only a paid finance deposit or Cash Deal commitment can be switched.'];
    }
    $paid = invoice_paid_amount($from);
    $vehicle = !empty($from['vehicle_id']) ? find_vehicle(null, (int) $from['vehicle_id']) : null;
    $hasEmail = filter_var((string) $from['buyer_email'], FILTER_VALIDATE_EMAIL);
    $account = !empty($from['user_id']);
    if (!$account && $hasEmail) {
        $find = db()->prepare('SELECT id FROM users WHERE LOWER(email) = ? LIMIT 1');
        $find->execute([strtolower((string) $from['buyer_email'])]);
        $account = (bool) $find->fetchColumn();
    }
    $kind = $to;
    $sameVehicle = false;
    if ($to === 'buynow') {
        if ($from['kind'] !== 'finance' || !$vehicle) {
            return ['ok' => false, 'message' => 'Switching to Cash Deal needs a finance invoice with its vehicle on it.'];
        }
        $title = 'Switch to Cash Deal';
        $what = 'A new Cash Deal invoice for the ' . vehicle_title($vehicle);
        $total = (float) $from['total_price'];
        $due = min($paid, $total);
        $kind = 'pre_auction';
        $sameVehicle = true;
    } elseif ($to === 'registration') {
        $title = 'Switch to bidder registration';
        $what = 'A new bidder registration invoice';
        $total = $due = registration_deposit($vehicle ?: null);
        $kind = 'deposit';
    } elseif ($to === 'move') {
        $target = null;
        foreach (invoice_transfer_targets($from) as $t) {
            if ((int) $t['id'] === $moveTo) {
                $target = $t;
            }
        }
        if (!$target) {
            return ['ok' => false, 'message' => 'Choose an open invoice of the same client to move the payment to.'];
        }
        $title = 'Move the payment to invoice ' . $target['invoice_number'];
        $what = 'Invoice ' . $target['invoice_number'] . ' (' . (INVOICE_KINDS[$target['kind']] ?? $target['kind']) . ')' . (trim((string) $target['vehicle_summary']) !== '' ? ' — ' . $target['vehicle_summary'] : '');
        $total = round((float) $target['total_price'] - invoice_credit_outside((int) $target['id']), 2);
        $due = (float) $target['deposit_amount'];
        $kind = (string) $target['kind'];
        $sameVehicle = !empty($from['vehicle_id']) && (int) $from['vehicle_id'] === (int) ($target['vehicle_id'] ?? 0);
    } else {
        return ['ok' => false, 'message' => 'Choose Cash Deal or bidder registration.'];
    }
    $moved = round(min($paid, $total), 2);
    $left = round($paid - $moved, 2);
    $covers = $moved >= $due - 0.005;
    $full = $moved >= $total - 0.005;

    $effects = ['Invoice ' . $from['invoice_number'] . ' is closed and marked "payment moved". Its ' . ($from['kind'] === 'finance' ? 'finance application' : 'Cash Deal request') . ' is closed.'];
    if (!empty($from['vehicle_id'])) {
        $effects[] = $sameVehicle ? 'The vehicle stays held for this client.' : 'The vehicle on the old invoice goes back on sale.';
    }
    if (!$covers) {
        $effects[] = 'The client still pays ' . format_rand($due - $moved) . ' on the new invoice. Nothing else is sent until that is paid.';
    } elseif ($kind === 'deposit') {
        $effects[] = $account ? 'The registration is paid: their bidder number is issued and emailed to them.'
            : 'The registration is paid, but they have no website account yet. They must register on the site first; then press "Registration paid" on Bidders to issue the number.';
    } elseif ($kind === 'finance') {
        $effects[] = 'The finance deposit is paid: the approval letter and Buyer\'s Code are emailed to them.';
    } elseif ($kind === 'pre_auction') {
        $effects[] = 'The commitment is paid: the Buyer\'s Code letter is emailed to them' . ($full ? ' and the invoice is paid in full.' : '. Balance after the test drive: ' . format_rand($total - $moved) . '.');
    } else {
        $effects[] = 'The invoice is marked ' . ($full ? 'paid in full.' : 'paid for now.');
    }
    if ($left > 0) {
        $effects[] = format_rand($left) . ' is left over. It is added to Admin → Refunds for you to pay back.';
    }
    $effects[] = $hasEmail ? 'The client gets a short email: "We have moved your payment".' : 'There is no email address for this client, so nothing is emailed. Let them know by WhatsApp.';

    return ['ok' => true, 'message' => '', 'title' => $title, 'effects' => $effects, 'rows' => [
        'Client'        => (string) $from['buyer_name'],
        'Paid on'       => 'Invoice ' . $from['invoice_number'] . ' — ' . format_rand($paid),
        'Goes to'       => $what,
        'Amount moved'  => format_rand($moved),
        'Still to pay now' => $covers ? 'Nothing' : format_rand($due - $moved),
        'Refund to client' => $left > 0 ? format_rand($left) : 'None',
    ]];
}

/**
 * The client paid on one path and now wants another: makes the new invoice and moves the payment in one go.
 * $to is 'buynow' (the same vehicle, at its Cash Deal price) or 'registration' (a bidder number).
 * @return array{ok: bool, message: string}
 */
function client_switch(int $invoiceId, string $to, ?int $adminId = null): array
{
    $from = find_invoice($invoiceId);
    if (!$from || !invoice_can_move($from)) {
        return ['ok' => false, 'message' => 'Only a paid finance deposit or Cash Deal commitment can be switched.'];
    }
    $vehicle = !empty($from['vehicle_id']) ? find_vehicle(null, (int) $from['vehicle_id']) : null;
    $userId = !empty($from['user_id']) ? (int) $from['user_id'] : 0;
    if (!$userId && filter_var((string) $from['buyer_email'], FILTER_VALIDATE_EMAIL)) {
        $find = db()->prepare('SELECT id FROM users WHERE LOWER(email) = ? LIMIT 1');
        $find->execute([strtolower((string) $from['buyer_email'])]);
        $userId = (int) $find->fetchColumn();
    }
    $base = ['user_id' => $userId ?: null, 'buyer_name' => $from['buyer_name'], 'buyer_email' => $from['buyer_email'], 'buyer_phone' => $from['buyer_phone'],
        'buyer_id_number' => $from['buyer_id_number'], 'buyer_address' => $from['buyer_address']];

    if ($to === 'buynow') {
        if ($from['kind'] !== 'finance' || !$vehicle) {
            return ['ok' => false, 'message' => 'Switching to Cash Deal needs a finance invoice with its vehicle on it.'];
        }
        $price = (float) $from['total_price'];   // the Cash Deal price the finance was quoted on
        $paid = invoice_paid_amount($from);
        $made = create_invoice($base + ['kind' => 'pre_auction', 'vehicle_id' => (int) $vehicle['id'],
            'vehicle_summary' => trim(vehicle_title($vehicle) . (!empty($vehicle['stock_code']) ? ' (' . $vehicle['stock_code'] . ')' : '')),
            'total_price' => $price, 'deposit_amount' => min($paid, $price),
            'notes' => 'Switched from in-house finance (invoice ' . $from['invoice_number'] . '). Your deposit was moved here as your Cash Deal commitment.'], $adminId);
    } elseif ($to === 'registration') {
        $amount = registration_deposit($vehicle ?: null);
        $made = create_invoice($base + ['kind' => 'deposit',
            'vehicle_summary' => in_array(strtolower((string) ($vehicle['category'] ?? '')), HEAVY_CATEGORIES, true) ? 'Bidder registration deposit — trucks, trailers & plant' : 'Bidder registration deposit — cars & bakkies',
            'total_price' => $amount, 'deposit_amount' => $amount, 'valid_days' => 14,
            'notes' => 'Switched from invoice ' . $from['invoice_number'] . '. Your payment was moved here.'], $adminId);
    } else {
        return ['ok' => false, 'message' => 'Choose Cash Deal or bidder registration.'];
    }
    set_invoice_status((int) $made['id'], 'sent', $adminId);
    $done = invoice_transfer($invoiceId, (int) $made['id'], $adminId);
    if (!$done['ok']) {
        set_invoice_status((int) $made['id'], 'cancelled', $adminId);
        return $done;
    }
    if ($to === 'registration' && !$userId) {
        $done['message'] .= ' They have no website account yet: ask them to register on the site with ' . $from['buyer_email'] . ', then press "Registration paid" on Bidders to issue the bidder number.';
    }
    return ['ok' => true, 'message' => 'Switched. New invoice ' . $made['invoice_number'] . ' created. ' . $done['message']];
}

/**
 * Vehicles on finance that the client's deposit covers and that cost less than the one we could not approve
 * (so the same deposit is a bigger share of the price), dearest first. Empty when nothing fits: we never pad the list.
 * @return list<array<string, mixed>>
 */
function finance_budget_suggestions(float $deposit, int $excludeVehicleId = 0, float $belowPrice = 0.0, int $limit = 3): array
{
    if ($deposit <= 0) {
        return [];
    }
    $lots = fetch_vehicles("v.status IN ('active','coming_soon','ended') AND v.bid_count = 0 AND v.starting_bid > 0", [], 'v.starting_bid DESC', 400);
    $fit = [];
    foreach ($lots as $v) {
        if ((int) $v['id'] === $excludeVehicleId) {
            continue;
        }
        $price = finance_inhouse_price($v);
        if ($price > 0 && ($belowPrice <= 0 || $price < $belowPrice) && finance_inhouse_deposit_error($v, $deposit) === null) {
            $fit[] = $v + ['finance_price' => $price];
        }
    }
    usort($fit, static fn($a, $b) => $b['finance_price'] <=> $a['finance_price']);
    return array_slice($fit, 0, $limit);
}

/**
 * Done, reopen, delete and "keep one, close the rest" for applications and enquiries — the office's
 * housekeeping, from Finance, Cash Deal, the client file and the Inbox.
 */
function enquiry_set_done(int $id, bool $done): bool
{
    $stmt = db()->prepare("UPDATE enquiries SET status = ? WHERE id = ?");
    $stmt->execute([$done ? 'closed' : 'in_progress', $id]);
    return $stmt->rowCount() > 0;
}

/** The invoices an application has led to (finance deposit, Cash Deal commitment and balance). @return list<array> */
function enquiry_invoices(array $row): array
{
    $d = is_array($row['details'] ?? null) ? $row['details'] : (json_decode((string) ($row['details'] ?? ''), true) ?: []);
    $ids = array_filter([(int) ($d['invoice_id'] ?? 0), (int) ($d['bn']['invoice_id'] ?? 0), (int) ($d['bn']['balance_invoice_id'] ?? 0)]);
    return array_values(array_filter(array_map(static fn($id) => find_invoice($id), array_unique($ids))));
}

/**
 * Deletes an application or enquiry the office does not need (a duplicate, a test, spam).
 * Refused when a payment has been made on it — mark it done instead, so the money trail stays.
 * Unpaid invoices are cancelled and uploaded documents removed.
 * @return array{ok: bool, message: string}
 */
function enquiry_delete(int $id, ?int $adminId = null): array
{
    $find = db()->prepare('SELECT * FROM enquiries WHERE id = ?');
    $find->execute([$id]);
    $row = $find->fetch();
    if (!$row) {
        return ['ok' => false, 'message' => 'That application is already gone.'];
    }
    $invoices = enquiry_invoices($row);
    foreach ($invoices as $inv) {
        if (in_array($inv['status'], ['deposit_paid', 'paid'], true)) {
            return ['ok' => false, 'message' => 'Not deleted: ' . $row['name'] . ' has paid on invoice ' . $inv['invoice_number'] . '. Mark it done instead, so the payment stays on record.'];
        }
    }
    foreach ($invoices as $inv) {
        if (in_array($inv['status'], ['draft', 'sent'], true)) {
            set_invoice_status((int) $inv['id'], 'cancelled', $adminId);
        }
    }
    $dir = APP_ROOT . '/uploads/finance/' . $id;
    if (is_dir($dir)) {
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
    db()->prepare('DELETE FROM enquiries WHERE id = ?')->execute([$id]);
    return ['ok' => true, 'message' => 'Deleted ' . $row['name'] . '\'s ' . (ENQUIRY_LABELS[$row['type']] ?? 'enquiry') . ($invoices ? ' and cancelled its unpaid invoice.' : '.')];
}

const ENQUIRY_LABELS = ['finance' => 'finance application', 'offer' => 'Cash Deal request', 'buy_now' => 'Cash Deal request', 'bidder' => 'registration enquiry',
    'contact' => 'enquiry', 'sell' => 'selling enquiry', 'vehicle' => 'vehicle enquiry'];

/** Closes the client's other open applications of the same kind, keeping this one. Returns how many were closed. */
function enquiry_keep_only(int $keepId): int
{
    $find = db()->prepare('SELECT * FROM enquiries WHERE id = ?');
    $find->execute([$keepId]);
    $keep = $find->fetch();
    if (!$keep) {
        return 0;
    }
    $types = in_array($keep['type'], ['offer', 'buy_now'], true) ? ['offer', 'buy_now'] : [$keep['type']];
    $closed = 0;
    foreach (application_siblings($keep, $types) as $other) {
        $closed += enquiry_set_done((int) $other['id'], true) ? 1 : 0;
    }
    return $closed;
}

/** The same client's other open applications of these types (matched on email or cellphone). @return list<array> */
function application_siblings(array $row, array $types): array
{
    $in = implode(',', array_fill(0, count($types), '?'));
    $stmt = db()->prepare("SELECT * FROM enquiries WHERE type IN ($in) AND status <> 'closed' AND id <> ? ORDER BY id DESC LIMIT 200");
    $stmt->execute([...$types, (int) $row['id']]);
    $email = strtolower(trim((string) $row['email']));
    $phone = client_phone_key((string) $row['phone']);
    return array_values(array_filter($stmt->fetchAll(), static fn($o) => ($email !== '' && strtolower(trim((string) $o['email'])) === $email)
        || ($phone !== '' && client_phone_key((string) $o['phone']) === $phone)));
}

/**
 * How many open finance + Cash Deal applications each client has, keyed by enquiry id — so a list can
 * flag "2 applications" and point to the client file.
 * @param list<array> $rows
 * @return array<int, int>
 */
function application_counts(array $rows): array
{
    $all = db()->query("SELECT id, email, phone FROM enquiries WHERE type IN ('finance','offer','buy_now') AND status <> 'closed'")->fetchAll();
    $byKey = [];
    foreach ($all as $a) {
        foreach (array_filter([strtolower(trim((string) $a['email'])), client_phone_key((string) $a['phone'])]) as $k) {
            $byKey[$k][(int) $a['id']] = true;
        }
    }
    $out = [];
    foreach ($rows as $r) {
        $ids = [];
        foreach (array_filter([strtolower(trim((string) $r['email'])), client_phone_key((string) $r['phone'])]) as $k) {
            $ids += $byKey[$k] ?? [];
        }
        $out[(int) $r['id']] = count($ids);
    }
    return $out;
}

/** The small Done / Reopen / Delete bar under a client's name in Finance and Cash Deal. */
function application_tools(array $row, string $view, int $count): string
{
    $done = $row['status'] === 'closed';
    $f = static fn(string $action, string $label, string $class, string $confirm = '') =>
        '<form method="post" class="inline-form">' . csrf_field()
        . '<input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="app_id" value="' . (int) $row['id'] . '">'
        . '<input type="hidden" name="view" value="' . e($view) . '">'
        . '<button class="' . $class . '"' . ($confirm !== '' ? ' data-confirm="' . e($confirm) . '"' : '') . '>' . $label . '</button></form>';
    return '<div class="app-tools">'
        . ($done ? '<span class="status-tag green">Done</span>' . $f('app_reopen', 'Reopen', 'link-btn')
                 : $f('app_done', '<i class="fa-solid fa-check"></i> Done', 'link-btn'))
        . $f('app_delete', '<i class="fa-regular fa-trash-can"></i> Delete', 'link-btn danger', 'Delete ' . $row['name'] . '\'s application? Unpaid invoices are cancelled and their documents removed. This cannot be undone.')
        . ($count > 1 ? '<a class="app-dupe" href="' . e(client_file_url((string) $row['email'], (string) $row['phone'])) . '"><i class="fa-solid fa-clone"></i> ' . $count . ' applications — client file</a>' : '')
        . '</div>';
}

/**
 * Deletes a whole client file: every application and invoice in it (paid or not), their refund
 * requests and uploaded documents, and — only when $withAccount — their website/bidder account with
 * its bids (the lots they bid on are recalculated). Staff accounts are never deleted here.
 * @return array{ok: bool, message: string}
 */
function client_file_delete(string $q, bool $withAccount = false): array
{
    $file = client_file($q);
    if (!$file['found']) {
        return ['ok' => false, 'message' => 'No client file found for that search.'];
    }
    $pdo = db();
    $invs = 0;
    foreach ($file['invoices'] as $inv) {
        if (invoice_delete((int) $inv['id'], true)) {
            $invs++;
        }
    }
    $apps = 0;
    foreach ($file['applications'] as $row) {
        $dir = APP_ROOT . '/uploads/finance/' . (int) $row['id'];
        if (is_dir($dir)) {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
        $pdo->prepare('DELETE FROM enquiries WHERE id = ?')->execute([(int) $row['id']]);
        $apps++;
    }
    foreach ($file['refunds'] as $r) {
        $pdo->prepare('DELETE FROM refund_requests WHERE id = ?')->execute([(int) $r['id']]);
    }
    $account = '';
    $user = $file['user'];
    if ($user && $withAccount) {
        if (($user['role'] ?? '') !== 'bidder') {
            $account = ' Their account was kept: it is a staff account.';
        } else {
            $uid = (int) $user['id'];
            $lots = $pdo->prepare('SELECT DISTINCT vehicle_id FROM bids WHERE user_id = ?');
            $lots->execute([$uid]);
            $touched = $lots->fetchAll(PDO::FETCH_COLUMN);
            $pdo->prepare('DELETE FROM bids WHERE user_id = ?')->execute([$uid]);
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
            if ($touched) {
                require_once APP_ROOT . '/includes/assisted-bidders.php';
                assisted_recalculate(array_map('intval', $touched));
            }
            $account = ' Their website account' . (!empty($user['bidder_number']) ? ' (bidder ' . $user['bidder_number'] . ')' : '') . ' and its bids were deleted too.';
        }
    } elseif ($user) {
        $account = ' Their website account was kept.';
    }
    $name = $file['name'] !== '' ? $file['name'] : $q;
    return ['ok' => true, 'message' => 'Deleted the client file of ' . $name . ': ' . $apps . ' application(s), ' . $invs . ' invoice(s) and ' . count($file['refunds']) . ' refund request(s).' . $account];
}
