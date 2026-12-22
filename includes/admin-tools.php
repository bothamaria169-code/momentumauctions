<?php
/**
 * Three admin helpers:
 *  - Reminders ("remind me"): a note about a client for a chosen day. Due ones show on Today until
 *    done or moved to another day. Kept in the setting admin_reminders (no database change).
 *  - Search: one box at the top of every admin page — name, cellphone, email, invoice number,
 *    Buyer's Code, bidder number or stock number.
 *  - Client timeline: everything that happened with one client, newest first, on the client file.
 * Plus clean-up on the client file: delete expired or cancelled invoices that hold no money.
 */
declare(strict_types=1);

// ── Reminders ──────────────────────────────────────────────

/** @return list<array{id: string, due: string, note: string, q: string, name: string, by: string, at: string}> */
function reminders_all(): array
{
    $rows = json_decode(setting('admin_reminders', '[]'), true);
    return is_array($rows) ? array_values($rows) : [];
}

function reminders_store(array $rows): void
{
    usort($rows, static fn($a, $b) => strcmp($a['due'] . $a['id'], $b['due'] . $b['id']));
    set_setting('admin_reminders', json_encode(array_values(array_slice($rows, 0, 500)), JSON_UNESCAPED_UNICODE));
}

function reminder_add(string $due, string $note, string $q, string $name, string $by): void
{
    $rows = reminders_all();
    $rows[] = ['id' => bin2hex(random_bytes(5)), 'due' => $due, 'note' => mb_substr(trim($note), 0, 300), 'q' => mb_substr(trim($q), 0, 190),
        'name' => mb_substr(trim($name), 0, 120), 'by' => mb_substr($by, 0, 60), 'at' => date('Y-m-d H:i:s')];
    reminders_store($rows);
}

/** Done ('') or moved to another day. */
function reminder_update(string $id, ?string $newDue): void
{
    $rows = [];
    foreach (reminders_all() as $r) {
        if ($r['id'] === $id) {
            if ($newDue === null) {
                continue;
            }
            $r['due'] = $newDue;
        }
        $rows[] = $r;
    }
    reminders_store($rows);
}

/** Due today or earlier. */
function reminders_due(): array
{
    $today = date('Y-m-d');
    return array_values(array_filter(reminders_all(), static fn($r) => $r['due'] <= $today));
}

/** A reminder date from a choice: 'tomorrow', '3', '7' (days) or a date. */
function reminder_date(string $when, string $date = ''): ?string
{
    if (preg_match('~^\d{4}-\d{2}-\d{2}$~', $date) && strtotime($date) >= strtotime('today')) {
        return $date;
    }
    return match ($when) {
        'tomorrow' => date('Y-m-d', strtotime('tomorrow')),
        '3'        => date('Y-m-d', strtotime('+3 days')),
        '7'        => date('Y-m-d', strtotime('+7 days')),
        'monday'   => date('Y-m-d', strtotime('next monday')),
        default    => null,
    };
}

// ── Search ─────────────────────────────────────────────────

/**
 * Everything that matches, grouped. Each hit: [label, detail, link].
 * @return array<string, list<array{0: string, 1: string, 2: string}>>
 */
function admin_search(string $q): array
{
    $q = trim($q);
    $out = ['Clients' => [], 'Invoices' => [], 'Applications & enquiries' => [], 'Vehicles' => []];
    if (mb_strlen($q) < 2) {
        return $out;
    }
    $pdo = db();
    $like = '%' . $q . '%';
    $digits = preg_replace('~\D~', '', $q);
    $phone = strlen($digits) >= 7 ? '%' . substr($digits, -9) . '%' : null;
    $clients = [];
    $addClient = static function (string $name, string $email, string $phone) use (&$clients): void {
        $key = strtolower($email) ?: client_phone_key($phone);
        if ($key === '' || isset($clients[$key])) {
            return;
        }
        $clients[$key] = [$name ?: $email ?: $phone, trim($email . ($email !== '' && $phone !== '' ? ' · ' : '') . $phone),
            url('admin/client.php', ['q' => $email !== '' ? $email : $phone])];
    };
    $phoneSql = static fn(string $col): string => "REPLACE(REPLACE(REPLACE($col, ' ', ''), '-', ''), '+27', '0') LIKE ?";

    // Invoices: number, Buyer's Code, name, email, phone.
    $sql = 'SELECT * FROM invoices WHERE invoice_number LIKE ? OR buyer_code = ? OR buyer_name LIKE ? OR buyer_email LIKE ? OR vehicle_summary LIKE ?'
        . ($phone ? ' OR ' . $phoneSql('buyer_phone') : '') . ' ORDER BY id DESC LIMIT 15';
    $st = $pdo->prepare($sql);
    $st->execute(array_merge([$like, $q, $like, $like, $like], $phone ? [$phone] : []));
    foreach ($st->fetchAll() as $r) {
        $out['Invoices'][] = [$r['invoice_number'] . ' · ' . $r['buyer_name'], (INVOICE_KINDS[$r['kind']] ?? $r['kind']) . ' · ' . format_rand((float) $r['total_price'])
            . ' · ' . (INVOICE_STATUSES[$r['status']] ?? $r['status']) . ($r['buyer_code'] === $q ? ' · Buyer\'s Code match' : ''),
            url('admin/client.php', ['q' => $r['buyer_email'] ?: $r['buyer_phone']])];
        $addClient((string) $r['buyer_name'], (string) $r['buyer_email'], (string) $r['buyer_phone']);
    }
    // Applications and enquiries.
    $sql = 'SELECT * FROM enquiries WHERE name LIKE ? OR email LIKE ?' . ($phone ? ' OR ' . $phoneSql('phone') : '') . ' ORDER BY id DESC LIMIT 15';
    $st = $pdo->prepare($sql);
    $st->execute(array_merge([$like, $like], $phone ? [$phone] : []));
    $types = ['contact' => 'Question', 'sell' => 'Wants to sell', 'finance' => 'Finance', 'buy_now' => 'Cash Deal', 'offer' => 'Cash Deal', 'bidder' => 'Registration'];
    foreach ($st->fetchAll() as $r) {
        $out['Applications & enquiries'][] = [($types[$r['type']] ?? $r['type']) . ' · ' . $r['name'],
            ($r['status'] === 'closed' ? 'Done' : 'Open') . ' · ' . format_datetime($r['created_at'], 'j M Y') . ($r['subject'] ? ' · ' . mb_strimwidth((string) $r['subject'], 0, 60, '…') : ''),
            url('admin/client.php', ['q' => $r['email'] ?: $r['phone']])];
        $addClient((string) $r['name'], (string) $r['email'], (string) $r['phone']);
    }
    // Accounts: name, email, phone, bidder number.
    $sql = "SELECT * FROM users WHERE CONCAT(first_name, ' ', last_name) LIKE ? OR email LIKE ? OR bidder_number = ?" . ($phone ? ' OR ' . $phoneSql('phone') : '') . ' ORDER BY id DESC LIMIT 10';
    $st = $pdo->prepare($sql);
    $st->execute(array_merge([$like, $like, $q], $phone ? [$phone] : []));
    foreach ($st->fetchAll() as $r) {
        $addClient(trim($r['first_name'] . ' ' . $r['last_name']) . (!empty($r['bidder_number']) ? ' · Bidder ' . $r['bidder_number'] : ''), (string) $r['email'], (string) ($r['phone'] ?? ''));
    }
    // Vehicles: stock number, make, model.
    $st = $pdo->prepare("SELECT id, slug, stock_code, year, make, model, status FROM vehicles WHERE stock_code LIKE ? OR CONCAT(year, ' ', make, ' ', model) LIKE ? ORDER BY id DESC LIMIT 10");
    $st->execute([$like, $like]);
    foreach ($st->fetchAll() as $r) {
        $out['Vehicles'][] = [trim($r['year'] . ' ' . make_label((string) $r['make']) . ' ' . $r['model']), ($r['stock_code'] ?: 'No stock no.') . ' · ' . $r['status'],
            url('admin/vehicles.php', ['q' => $r['stock_code'] ?: $r['model']])];
    }
    $out['Clients'] = array_values($clients);
    return $out;
}

// ── Client timeline ────────────────────────────────────────

/**
 * Everything that happened with one client, newest first: [when, icon, text].
 * Built from what is already stored — applications, their steps, invoices, payments, refunds, emails, reminders.
 * @return list<array{0: string, 1: string, 2: string}>
 */
function client_timeline(array $file): array
{
    $t = [];
    $add = static function (?string $when, string $icon, string $text) use (&$t): void {
        if ($when && strtotime($when)) {
            $t[] = [$when, $icon, $text];
        }
    };
    $types = ['contact' => 'Sent a question', 'sell' => 'Asked to sell a vehicle', 'bidder' => 'Registered as a bidder', 'finance' => 'Applied for in-house finance'];
    foreach ($file['applications'] as $row) {
        $d = $row['details'];
        if (!empty($d['bn'])) {
            $bn = $d['bn'];
            $v = (string) ($bn['vehicle'] ?? '');
            $add($row['created_at'], 'fa-bolt', 'Cash Deal request · ' . $v . ' at ' . (int) ($bn['percent'] ?? 0) . '%');
            $add($bn['confirmed_at'] ?? null, 'fa-circle-check', 'Confirmed the Cash Deal request');
            $add($bn['decided_at'] ?? null, 'fa-gavel', 'Office answered the request (' . ($bn['status'] ?? '') . ')');
            $add($bn['paid_at'] ?? null, 'fa-money-bill', 'Commitment paid · ' . $v);
            $add($bn['review']['at'] ?? null, 'fa-circle-info', 'Commitment declined — ' . ($bn['review']['institution'] ?? '') . ' needs ' . (int) ($bn['review']['percent'] ?? 0) . '%');
            $add($bn['review']['topup_paid_at'] ?? null, 'fa-money-bill', 'Top-up paid');
            $add($bn['code_sent']['at'] ?? null, 'fa-key', 'Buyer\'s Code sent by ' . ($bn['code_sent']['how'] ?? 'email'));
            $add($bn['buying_at'] ?? null, 'fa-car-side', 'Decided to buy after the test drive');
            $add($bn['refund_at'] ?? null, 'fa-rotate-left', 'Asked for the commitment back');
            $add($bn['sold_at'] ?? null, 'fa-flag-checkered', 'Marked sold');
        } else {
            $vehicle = (string) ($d['quote']['vehicle'] ?? '');
            $add($row['created_at'], $row['type'] === 'finance' ? 'fa-handshake-angle' : 'fa-envelope',
                ($types[$row['type']] ?? 'Enquiry') . ($vehicle !== '' ? ' · ' . $vehicle : ($row['subject'] ? ' · ' . mb_strimwidth((string) $row['subject'], 0, 70, '…') : '')));
            $add($d['approved_at'] ?? null, 'fa-circle-check', 'Finance approved');
            $add($d['code_sent']['at'] ?? null, 'fa-key', 'Approval letter and Buyer\'s Code sent by ' . ($d['code_sent']['how'] ?? 'email'));
            $add($d['declined_at'] ?? null, 'fa-ban', 'Finance declined');
            $add($d['sold_at'] ?? null, 'fa-flag-checkered', 'Marked sold on finance');
        }
        $vw = $d['viewing'] ?? [];
        if (!empty($vw['date'])) {
            $add($vw['at'] ?? $row['created_at'], 'fa-calendar', 'Chose a test drive: ' . finance_viewing_label((string) $vw['date'], (string) $vw['time']));
            if (($vw['status'] ?? '') === 'confirmed') {
                $add($vw['answered_at'] ?? null, 'fa-calendar-check', 'Test drive confirmed: ' . finance_viewing_label((string) $vw['date'], (string) $vw['time']));
            }
        }
        if (!empty($d['source'])) {
            $add($row['created_at'], 'fa-route', 'Came from ' . $d['source']);
        }
    }
    foreach ($file['invoices'] as $inv) {
        $what = $inv['invoice_number'] . ' · ' . (INVOICE_KINDS[$inv['kind']] ?? $inv['kind']) . ' · ' . format_rand((float) $inv['total_price']);
        $add($inv['created_at'], 'fa-file-invoice', 'Invoice made ' . $what);
        $add($inv['sent_at'] ?? null, 'fa-paper-plane', 'Invoice sent ' . $inv['invoice_number']);
        $add($inv['paid_at'] ?? null, 'fa-money-bill', 'Invoice paid in full ' . $inv['invoice_number']);
        if ($inv['status'] === 'expired' && !empty($inv['expires_at']) && strtotime((string) $inv['expires_at']) <= time()) {
            $add($inv['expires_at'], 'fa-ban', 'Invoice expired unpaid ' . $inv['invoice_number']);
        }
    }
    foreach ($file['payments'] as $p) {
        $add($p['created_at'], 'fa-receipt', 'Uploaded proof of payment' . ($p['amount'] !== null ? ' · ' . format_rand((float) $p['amount']) : '') . ' · ' . $p['status']);
    }
    foreach ($file['refunds'] as $r) {
        $add($r['created_at'] ?? null, 'fa-rotate-left', 'Refund' . ($r['amount'] !== null ? ' ' . format_rand((float) $r['amount']) : '') . ' · ' . (REFUND_STATUSES[$r['status']] ?? $r['status']));
    }
    foreach ($file['emails'] as $m) {
        $add($m['created_at'], 'fa-envelope-open-text', 'Email: ' . $m['subject'] . ($m['status'] === 'sent' ? '' : ' (did not go out)'));
    }
    $keys = array_filter([strtolower($file['email']), client_phone_key($file['phone'])]);
    foreach (reminders_all() as $r) {
        if (in_array(strtolower($r['q']), $keys, true) || in_array(client_phone_key($r['q']), $keys, true)) {
            $add($r['at'], 'fa-bell', 'Reminder set for ' . date('D j M', strtotime($r['due'])) . ': ' . $r['note']);
        }
    }
    usort($t, static fn($a, $b) => strcmp($b[0], $a[0]));
    return $t;
}

// ── Clean-up ───────────────────────────────────────────────

/** An expired or cancelled invoice holding no money (nothing paid, moved in or moved out) can be deleted. */
function invoice_can_delete(array $inv): bool
{
    return in_array($inv['status'], ['expired', 'cancelled'], true)
        && invoice_paid_amount($inv) <= 0 && !invoice_credits((int) $inv['id']) && !invoice_moved((int) $inv['id']);
}

/**
 * Deletes an invoice. Without $force only an empty expired or cancelled one goes (the bulk clean-ups);
 * with $force (the office's own Delete button) any invoice goes, whatever its status. Either way what
 * pointed at it is tidied: refunds keep their record (the database sets invoice_id to NULL), Cash Deal
 * requests forget the invoice so a new one can be drafted, and moved-payment notes are removed.
 */
function invoice_delete(int $id, bool $force = false): bool
{
    $inv = find_invoice($id);
    if (!$inv || (!$force && !invoice_can_delete($inv))) {
        return false;
    }
    $pdo = db();
    $pdo->prepare('DELETE FROM invoices WHERE id = ?')->execute([$id]);
    try {
        $pdo->prepare('DELETE FROM settings WHERE name IN (?, ?)')->execute(['invoice_moved_' . $id, 'invoice_credit_' . $id]);
        settings_all(true);
    } catch (PDOException $e) {
        // No settings table yet: nothing to tidy.
    }
    try {
        $find = $pdo->prepare("SELECT id, details FROM enquiries WHERE type = 'offer' AND details LIKE ?");
        $find->execute(['%invoice_id":' . $id . '%']);
        $save = $pdo->prepare('UPDATE enquiries SET details = ? WHERE id = ?');
        foreach ($find->fetchAll() as $row) {
            $details = json_decode((string) $row['details'], true);
            if (!is_array($details) || empty($details['bn'])) {
                continue;
            }
            $changed = false;
            foreach (['invoice_id', 'balance_invoice_id'] as $key) {
                if ((int) ($details['bn'][$key] ?? 0) === $id) {
                    unset($details['bn'][$key]);
                    $changed = true;
                }
            }
            if ($changed) {
                $save->execute([json_encode($details, JSON_UNESCAPED_UNICODE), (int) $row['id']]);
            }
        }
    } catch (PDOException $e) {
        // No enquiries table yet: nothing to tidy.
    }
    return true;
}

/**
 * An application that went nowhere: its invoices all expired or were cancelled (or it never got one) and
 * it is done, declined, cancelled or expired. Paid ones are never offered for deleting.
 */
function application_is_dead(array $row): bool
{
    $d = $row['details'];
    $invoices = enquiry_invoices($row);
    foreach ($invoices as $inv) {
        if (!in_array($inv['status'], ['expired', 'cancelled'], true)) {
            return false;
        }
    }
    if (!empty($d['bn'])) {
        return in_array(buynow_stage($d)['key'], ['expired', 'not_ready', 'declined'], true);
    }
    if ($row['type'] === 'finance') {
        return !empty($d['declined_at']) || ($row['status'] === 'closed' && empty($d['approved_at']));
    }
    // A registration (or anything else) only when its invoice expired or was cancelled — questions are never cleared here.
    return $invoices !== [] && $row['type'] === 'bidder';
}
