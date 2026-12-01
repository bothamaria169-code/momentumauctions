<?php
/**
 * Admin → Sales & money → Codes & test drives. One desk for the two things that follow a payment:
 *
 *  1. Buyer's Code outbox. When a Pre-Auction commitment or a finance deposit is paid, the Buyer's Code
 *     email (the Pre-Auction code letter, or the finance approval letter that carries the code) is not sent
 *     straight away: it waits here until the office has checked it and pressed Send (or sent it by
 *     WhatsApp). Admin → Fees & terms can switch the outbox off (setting code_outbox = 0).
 *  2. Test-drive appointments. The time each Pre-Auction and finance client chose: approve it, or offer
 *     open slots (the desk shows which hours are already taken).
 *
 * Nothing new in the database: the queue lives on the application (details code_pending / code_sent_at)
 * and, for invoices from the older Offer tool, in the setting code_outbox_inv.
 */
declare(strict_types=1);

function code_outbox_on(): bool
{
    return setting('code_outbox', '1') === '1';
}

/** @return list<int> older Offer-tool invoices whose Buyer's Code is waiting */
function code_outbox_invoices(): array
{
    return array_values(array_unique(array_map('intval', json_decode(setting('code_outbox_inv', '[]'), true) ?: [])));
}

function code_outbox_invoice_add(int $invoiceId): void
{
    $ids = code_outbox_invoices();
    $ids[] = $invoiceId;
    set_setting('code_outbox_inv', json_encode(array_values(array_unique($ids))));
}

function code_outbox_invoice_remove(int $invoiceId): void
{
    set_setting('code_outbox_inv', json_encode(array_values(array_diff(code_outbox_invoices(), [$invoiceId]))));
}

/** A paid application, loaded for the desk: kind 'finance' or 'buynow'. */
function appt_load(string $kind, int $id): ?array
{
    return $kind === 'finance' ? finance_inhouse_get($id) : buynow_get($id);
}

function appt_save(string $kind, array $app): void
{
    $kind === 'finance' ? finance_inhouse_save((int) $app['id'], $app['details']) : buynow_save($app);
}

/** What a row shows: name, vehicle, code. */
function appt_vehicle(string $kind, array $app): string
{
    return $kind === 'finance'
        ? (string) ($app['details']['quote']['vehicle'] ?? $app['subject'] ?? 'Vehicle')
        : (string) ($app['details']['bn']['vehicle'] ?? 'Vehicle');
}

function appt_code(string $kind, array $app): string
{
    return $kind === 'finance' ? finance_buyer_code($app) : buynow_code($app);
}

function appt_link(string $kind, array $app): string
{
    return $kind === 'finance' ? finance_inhouse_link($app['details']['quote']) : buynow_link($app);
}

/**
 * The Buyer's Codes waiting for the office.
 * @return list<array{kind: string, id: int, app: ?array, invoice: ?array, name: string, email: string, phone: string, vehicle: string, code: string, viewing: array, at: string}>
 */
function code_outbox(): array
{
    $out = [];
    $rows = db()->query("SELECT id, type FROM enquiries WHERE type IN ('finance','offer') AND details LIKE '%\"code_pending\"%' ORDER BY id")->fetchAll();
    foreach ($rows as $r) {
        $kind = $r['type'] === 'finance' ? 'finance' : 'buynow';
        $app = appt_load($kind, (int) $r['id']);
        $pending = $kind === 'finance' ? ($app['details']['code_pending'] ?? '') : ($app['details']['bn']['code_pending'] ?? '');
        if (!$app || $pending === '') {
            continue;
        }
        $out[] = ['kind' => $kind, 'id' => (int) $app['id'], 'app' => $app, 'invoice' => null, 'name' => (string) $app['name'],
            'email' => (string) $app['email'], 'phone' => (string) $app['phone'], 'vehicle' => appt_vehicle($kind, $app),
            'code' => appt_code($kind, $app), 'viewing' => $app['details']['viewing'] ?? [], 'at' => (string) $pending];
    }
    foreach (code_outbox_invoices() as $invoiceId) {
        if ($inv = find_invoice($invoiceId)) {
            $out[] = ['kind' => 'invoice', 'id' => $invoiceId, 'app' => null, 'invoice' => $inv, 'name' => (string) $inv['buyer_name'],
                'email' => (string) $inv['buyer_email'], 'phone' => (string) $inv['buyer_phone'], 'vehicle' => (string) $inv['vehicle_summary'],
                'code' => (string) $inv['buyer_code'], 'viewing' => [], 'at' => (string) ($inv['updated_at'] ?? '')];
        }
    }
    return $out;
}

/** Sends (or, with $preview, only builds) the Buyer's Code email for one outbox row. */
function code_outbox_mail(array $row): bool
{
    if ($row['kind'] === 'finance') {
        $vehicle = find_vehicle(null, (int) ($row['app']['details']['quote']['vehicle_id'] ?? 0));
        return mail_finance_approval($row['app'], $vehicle);
    }
    if ($row['kind'] === 'buynow') {
        $vehicle = find_vehicle(null, (int) ($row['app']['details']['bn']['vehicle_id'] ?? 0));
        return mail_buynow_code($row['app'], $vehicle, $row['code']);
    }
    $vehicle = !empty($row['invoice']['vehicle_id']) ? find_vehicle(null, (int) $row['invoice']['vehicle_id']) : null;
    return mail_buyer_code(['name' => $row['name'], 'email' => $row['email']], $row['code'], $vehicle ?: [], ['invoice' => $row['invoice']['invoice_number']]);
}

/** Takes a row off the outbox ($how: 'email' or 'whatsapp' / 'handed'). */
function code_outbox_done(array $row, string $how): void
{
    if ($row['kind'] === 'invoice') {
        code_outbox_invoice_remove($row['id']);
        return;
    }
    $app = appt_load($row['kind'], $row['id']);
    if (!$app) {
        return;
    }
    if ($row['kind'] === 'finance') {
        unset($app['details']['code_pending']);
        $app['details']['code_sent'] = ['at' => date('Y-m-d H:i:s'), 'how' => $how];
    } else {
        unset($app['details']['bn']['code_pending']);
        $app['details']['bn']['code_sent'] = ['at' => date('Y-m-d H:i:s'), 'how' => $how];
    }
    appt_save($row['kind'], $app);
}

/** The WhatsApp version of the Buyer's Code message. */
function code_outbox_whatsapp(array $row): string
{
    if ($row['kind'] === 'buynow') {
        return buynow_code_whatsapp($row['app']);
    }
    $first = trim(explode(' ', trim($row['name']))[0] ?? '') ?: 'there';
    $v = $row['viewing'];
    $text = 'Hi ' . $first . ', this is ' . SITE_NAME . '. Your payment for the ' . $row['vehicle'] . " has reflected and the vehicle is held in your name.\n\n"
        . "Your Buyer's Code: *" . $row['code'] . "*\n"
        . (!empty($v['date']) ? appt_client_line($v, true) . "\n" : "Your test drive is not booked yet — we will confirm a time with you.\n")
        . 'Where: our head office, ' . COMPANY_HEAD_OFFICE . "\n\n"
        . "Quote the code at the gate with your ID and driver's licence — no code, no entry. Keep it private: we never ask for it by phone."
        . ($row['app'] ? "\n" . appt_link($row['kind'], $row['app']) : '');
    return wa_link_to($row['phone'], $text);
}

/**
 * Every Pre-Auction and finance test drive: waiting for the office, waiting for the client, and booked.
 * @return list<array{kind: string, id: int, app: array, name: string, phone: string, vehicle: string, date: string, time: string, status: string, slots: array, note: string}>
 */
function appt_test_drives(): array
{
    $out = [];
    $rows = db()->query("SELECT id, type FROM enquiries WHERE type IN ('finance','offer') AND status <> 'closed'
        AND details LIKE '%\"viewing\"%' AND created_at >= NOW() - INTERVAL 120 DAY ORDER BY id DESC")->fetchAll();
    foreach ($rows as $r) {
        $kind = $r['type'] === 'finance' ? 'finance' : 'buynow';
        $app = appt_load($kind, (int) $r['id']);
        $v = $app['details']['viewing'] ?? [];
        if (!$app || empty($v['status']) || $v['status'] === 'cancelled') {
            continue;
        }
        $d = $app['details'];
        if ($kind === 'buynow' && (!empty($d['bn']['refund_at']) || !empty($d['bn']['sold_at']) || ($d['bn']['status'] ?? '') === 'declined')) {
            continue;
        }
        if ($kind === 'finance' && (!empty($d['sold_at']) || !empty($d['declined_at']))) {
            continue;
        }
        // Booked ones in the past drop off.
        if ($v['status'] === 'confirmed' && !empty($v['date']) && strtotime($v['date'] . ' 23:59') < time()) {
            continue;
        }
        $out[] = ['kind' => $kind, 'id' => (int) $app['id'], 'app' => $app, 'name' => (string) $app['name'], 'phone' => (string) $app['phone'],
            'vehicle' => appt_vehicle($kind, $app), 'date' => (string) ($v['date'] ?? ''), 'time' => (string) ($v['time'] ?? ''),
            'status' => (string) $v['status'], 'slots' => (array) ($v['slots'] ?? []), 'note' => (string) ($v['note'] ?? ''), 'viewing' => $v];
    }
    usort($out, static fn($a, $b) => strcmp($a['date'] . $a['time'], $b['date'] . $b['time']));
    return $out;
}

/** Hours already taken at head office: 'Y-m-d H:i' => who (confirmed bookings, and slots offered and not yet answered). */
function appt_taken(array $drives, int $skipId = 0): array
{
    $taken = [];
    foreach ($drives as $t) {
        if ($t['id'] === $skipId || ($t['viewing']['how'] ?? 'viewing') !== 'viewing') {
            continue;   // deliveries and border handovers do not take a head-office hour
        }
        if ($t['status'] === 'confirmed' && $t['date'] !== '') {
            $taken[] = [$t['date'] . ' ' . $t['time'], $t['name']];
        } elseif ($t['status'] === 'offered') {
            foreach ($t['slots'] as $s) {
                $taken[] = [($s[0] ?? '') . ' ' . ($s[1] ?? ''), $t['name'] . ' (offered)'];
            }
        }
    }
    return $taken;
}

/**
 * Open head-office slots to offer, nearest first: Monday to Saturday from tomorrow, on the viewing hours,
 * not taken. Starts near the client's own choice when there is one.
 * @return list<array{0: string, 1: string}>
 */
function appt_open_slots(array $taken, string $near = '', int $count = 8): array
{
    $start = max(strtotime('tomorrow'), $near !== '' ? (strtotime($near) ?: 0) : 0);
    $out = [];
    for ($day = 0; $day < 21 && count($out) < $count; $day++) {
        $ts = strtotime('+' . $day . ' day', $start);
        if ((int) date('N', $ts) === 7) {
            continue;   // no Sunday viewings
        }
        $date = date('Y-m-d', $ts);
        foreach (finance_viewing_times() as $time) {
            if (count($out) >= $count) {
                break;
            }
            if (finance_viewing_error($date, $time) === null && appt_clash($taken, $date, $time) === '') {
                $out[] = [$date, $time];
            }
        }
    }
    return $out;
}

/** For the menu badge and Today: Buyer's Codes waiting plus test drives waiting for the office. */
function appt_waiting(): int
{
    static $n = null;
    if ($n !== null) {
        return $n;
    }
    try {
        $n = count(code_outbox()) + count(array_filter(appt_test_drives(), static fn($t) => $t['status'] === 'requested'));
    } catch (Throwable) {
        $n = 0;
    }
    return $n;
}

/**
 * The client's appointment in words. Only a time the office has approved is called an appointment;
 * a time the client asked for is clearly "not booked yet", so nobody arrives thinking it is approved.
 */
function appt_client_line(array $v, bool $plain = false): string
{
    if (empty($v['date'])) {
        return '';
    }
    $when = finance_viewing_label((string) $v['date'], (string) $v['time']);
    if (($v['status'] ?? '') === 'confirmed') {
        return 'Your appointment (confirmed): ' . $when;
    }
    $b = $plain ? '*' : '';
    return $b . 'Not booked yet' . $b . ' — you asked for ' . $when . '. Please wait for our confirmation before you come; we confirm it or offer you another time.';
}

/** Is there an office-approved appointment? */
function appt_confirmed(array $v): bool
{
    return ($v['status'] ?? '') === 'confirmed' && !empty($v['date']);
}

/** How many clients one head-office slot can take: one per sales assistant on duty (setting test_drive_capacity, default 10). */
function appt_capacity(): int
{
    return max(1, (int) setting('test_drive_capacity', '10'));
}

/** Clients already booked (or offered) in 1h30 slots overlapping this one. */
function appt_overlapping(array $taken, string $date, string $time): array
{
    $start = strtotime($date . ' ' . $time);
    $who = [];
    foreach ($start ? $taken : [] as [$key, $name]) {
        $other = strtotime((string) $key);
        if ($other && abs($other - $start) < VIEWING_SLOT_MINUTES * 60) {
            $who[] = (string) $name;
        }
    }
    return $who;
}

/** '' while the slot still has room for another client, otherwise who fills it. */
function appt_clash(array $taken, string $date, string $time): string
{
    $who = appt_overlapping($taken, $date, $time);
    return count($who) >= appt_capacity() ? 'full (' . count($who) . ' of ' . appt_capacity() . ': ' . implode(', ', array_slice($who, 0, 3)) . (count($who) > 3 ? '…' : '') . ')' : '';
}
