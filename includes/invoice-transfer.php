<?php
/**
 * Moving a payment when a client changes their mind. Somebody who paid a finance deposit or a Pre-Auction
 * commitment and then switches (to Pre-Auction, to finance on another vehicle, or to registering as a
 * bidder) does not pay again and does not wait for a refund: the office moves what they paid onto
 * their new invoice.
 *
 *  - The old invoice is closed (cancelled, marked "payment moved") and its application is closed.
 *  - The new invoice gets the money as a credit. Enough to cover what is due now? It is marked paid
 *    at once, with everything that follows (Buyer's Code, finance approval, bidder number).
 *    Not enough? The amount due now shrinks by what was moved.
 *  - Anything left over stays owed to the client: the office is told how much to refund.
 *
 * Credits are kept in settings (invoice_credit_{id}, invoice_moved_{id}), so no database update is needed.
 */
declare(strict_types=1);

/** @return list<array{from: string, amount: float, at: string, merged: bool}> */
function invoice_credits(int $invoiceId): array
{
    $rows = json_decode((string) setting('invoice_credit_' . $invoiceId, ''), true);
    return is_array($rows) ? $rows : [];
}

/** Money moved onto this invoice that is shown as its own line (not already inside the deposit amount). */
function invoice_credit_outside(int $invoiceId): float
{
    $sum = 0.0;
    foreach (invoice_credits($invoiceId) as $c) {
        $sum += empty($c['merged']) ? (float) $c['amount'] : 0.0;
    }
    return round($sum, 2);
}

/** Where this invoice's payment went, when it was moved: ['to' => number, 'amount' => x, 'left' => y, 'at' => …]. */
function invoice_moved(int $invoiceId): ?array
{
    $row = json_decode((string) setting('invoice_moved_' . $invoiceId, ''), true);
    return is_array($row) && !empty($row['to']) ? $row : null;
}

/** What the client has actually paid on this invoice. */
function invoice_paid_amount(array $invoice): float
{
    return match ((string) $invoice['status']) {
        'paid'         => (float) $invoice['total_price'],
        'deposit_paid' => round((float) $invoice['deposit_amount'] + invoice_credit_outside((int) $invoice['id']), 2),
        default        => 0.0,
    };
}

/** A payment can be moved off a paid finance deposit or Pre-Auction commitment (not a registration or an auction win). */
function invoice_can_move(array $invoice): bool
{
    return in_array($invoice['kind'], ['finance', 'pre_auction'], true) && in_array($invoice['status'], ['deposit_paid', 'paid'], true);
}

/**
 * The same client's open invoices the payment could go to: matched on their account, email or cellphone.
 * @return list<array<string, mixed>>
 */
function invoice_transfer_targets(array $invoice): array
{
    $phone = substr(preg_replace('~\D~', '', (string) ($invoice['buyer_phone'] ?? '')), -9);
    $email = strtolower(trim((string) ($invoice['buyer_email'] ?? '')));
    $rows = db()->query("SELECT * FROM invoices WHERE status IN ('draft','sent') ORDER BY id DESC LIMIT 300")->fetchAll();
    $out = [];
    foreach ($rows as $row) {
        if ((int) $row['id'] === (int) $invoice['id']) {
            continue;
        }
        $same = (!empty($invoice['user_id']) && (int) $row['user_id'] === (int) $invoice['user_id'])
            || ($email !== '' && strtolower(trim((string) $row['buyer_email'])) === $email)
            || (strlen($phone) === 9 && substr(preg_replace('~\D~', '', (string) $row['buyer_phone']), -9) === $phone);
        if ($same) {
            $out[] = $row;
        }
    }
    return $out;
}

/**
 * Moves what was paid on one invoice onto another invoice of the same client.
 * @return array{ok: bool, message: string}
 */
function invoice_transfer(int $fromId, int $toId, ?int $adminId = null): array
{
    $from = find_invoice($fromId);
    $to = find_invoice($toId);
    if (!$from || !$to || !invoice_can_move($from)) {
        return ['ok' => false, 'message' => 'Only a paid finance deposit or Pre-Auction commitment can be moved.'];
    }
    if (!in_array((int) $to['id'], array_map(static fn($r) => (int) $r['id'], invoice_transfer_targets($from)), true)) {
        return ['ok' => false, 'message' => 'Choose an open invoice of the same client (same email or cellphone) to move the payment to.'];
    }
    $paid = invoice_paid_amount($from);
    $stillOwed = round((float) $to['total_price'] - invoice_credit_outside($toId), 2);   // the most this invoice can take
    $moved = round(min($paid, $stillOwed), 2);
    if ($moved <= 0) {
        return ['ok' => false, 'message' => 'There is nothing to move on that invoice.'];
    }
    $left = round($paid - $moved, 2);
    $now = date('Y-m-d H:i:s');

    // 1. Close the old invoice and its application. The vehicle goes back on sale unless the new invoice is for the same one.
    $app = function_exists('invoice_owner_app') ? invoice_owner_app($from) : null;
    set_invoice_status($fromId, 'cancelled', $adminId);
    set_setting('invoice_moved_' . $fromId, json_encode(['to' => $to['invoice_number'], 'to_id' => $toId, 'amount' => $moved, 'left' => $left, 'at' => $now]));
    if ($app) {
        if ($from['kind'] === 'finance') {
            $app['details']['moved_at'] = $now;
            $app['details']['moved_to'] = (string) $to['invoice_number'];
            finance_inhouse_save((int) $app['id'], $app['details']);
        } else {
            $app['details']['bn']['moved_at'] = $now;
            $app['details']['bn']['moved_to'] = (string) $to['invoice_number'];
            buynow_save($app);
        }
        db()->prepare("UPDATE enquiries SET status = 'closed' WHERE id = ?")->execute([(int) $app['id']]);
    }
    if (!empty($from['vehicle_id']) && (int) $from['vehicle_id'] !== (int) ($to['vehicle_id'] ?? 0)) {
        vehicle_release((int) $from['vehicle_id']);
    }

    // 2. Put the money on the new invoice.
    $due = (float) $to['deposit_amount'];
    $total = (float) $to['total_price'];
    $before = invoice_credit_outside($toId);
    $credits = invoice_credits($toId);
    $covers = $moved >= $due - 0.005;          // covers what is due now
    $full = $before + $moved >= $total - 0.005; // covers the whole invoice
    if ($covers) {
        // Everything moved becomes "paid now": the deposit grows to what was moved, the balance shrinks.
        $newDue = $full ? round($total - $before, 2) : $moved;
        db()->prepare('UPDATE invoices SET deposit_amount = ?, balance = ? WHERE id = ?')
            ->execute([$newDue, round($total - $before - $newDue, 2), $toId]);
        $credits[] = ['from' => (string) $from['invoice_number'], 'amount' => $moved, 'at' => $now, 'merged' => true];
    } else {
        // Part of what is due now: shown as its own line, and the amount to pay shrinks.
        db()->prepare('UPDATE invoices SET deposit_amount = ? WHERE id = ?')->execute([round($due - $moved, 2), $toId]);
        $credits[] = ['from' => (string) $from['invoice_number'], 'amount' => $moved, 'at' => $now, 'merged' => false];
    }
    set_setting('invoice_credit_' . $toId, json_encode($credits));

    $extra = '';
    if ($covers) {
        set_invoice_status($toId, $full || $to['kind'] === 'deposit' ? 'paid' : 'deposit_paid', $adminId);   // fires the Buyer's Code / finance approval
        if ($to['kind'] === 'deposit' && !empty($to['user_id']) && mark_deposit_paid((int) $to['user_id'])) {
            $who = db()->prepare('SELECT * FROM users WHERE id = ?');
            $who->execute([(int) $to['user_id']]);
            if ($bidder = $who->fetch()) {
                mail_after_response(static fn() => mail_bidder_approved($bidder));
                $extra = ' Bidder number ' . $bidder['bidder_number'] . ' is active and has been emailed.';
            }
        }
    }

    // Money left over goes straight onto Admin → Refunds, so it cannot be forgotten.
    $refundLogged = false;
    if ($left > 0) {
        try {
            create_guest_refund(['user_id' => $from['user_id'] ?? null, 'name' => $from['buyer_name'], 'email' => $from['buyer_email'], 'phone' => $from['buyer_phone']],
                ['invoice_id' => $fromId, 'amount' => $left, 'reason' => 'Left over after moving the payment on invoice ' . $from['invoice_number'] . ' to invoice ' . $to['invoice_number'] . '. Ask the client for their bank details.']);
            $refundLogged = true;
        } catch (Throwable $e) {
            error_log('Refund entry after moving a payment failed: ' . $e->getMessage());
        }
    }

    $to = find_invoice($toId);
    $told = mail_invoice_transfer($from, $to, $moved, $left, $covers);
    return ['ok' => true, 'message' => format_rand($moved) . ' moved from ' . $from['invoice_number'] . ' to ' . $to['invoice_number'] . '. '
        . ($covers ? 'The new invoice is marked ' . strtolower(INVOICE_STATUSES[$to['status']] ?? 'paid') . '.' : 'The client still pays ' . format_rand((float) $to['deposit_amount']) . ' on the new invoice.')
        . $extra
        . ($left > 0 ? ' ' . format_rand($left) . ' is left over' . ($refundLogged ? ' — it is on Admin → Refunds, ready to pay back.' : ' — refund it to the client.') : '')
        . ($told ? ' The client has been emailed.' : ' The email to the client did not go out — let them know by WhatsApp.')];
}

/** Tells the client, briefly, that their payment was moved and what (if anything) is still to pay. */
function mail_invoice_transfer(array $from, array $to, float $moved, float $left, bool $covers): bool
{
    $email = (string) ($to['buyer_email'] ?: $from['buyer_email']);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $name = (string) $to['buyer_name'];
    $what = trim((string) $to['vehicle_summary']) ?: (INVOICE_KINDS[$to['kind']] ?? 'your new invoice');
    $body = '<p>' . mail_finance_greeting($name) . '</p>'
        . '<p>As you asked, we have <strong>moved your payment of ' . e(format_rand($moved)) . '</strong> to your new invoice. You do not need to pay it again.</p>'
        . mail_rows(array_filter([
            'Moved from'      => 'Invoice ' . $from['invoice_number'] . ' (now closed)',
            'Moved to'        => 'Invoice ' . $to['invoice_number'] . ' — ' . $what,
            'Amount moved'    => format_rand($moved),
            'Still to pay now' => $covers ? 'Nothing — it is paid' : format_rand((float) $to['deposit_amount']),
            'Refund due to you' => $left > 0 ? format_rand($left) . ' — we will be in touch to pay it back' : '',
        ]))
        . ($covers ? '<p>Your new invoice is paid for now. The next step for it follows in a separate email.</p>'
            : '<p>When it suits you, pay the remaining ' . e(format_rand((float) $to['deposit_amount'])) . ' using the invoice below.</p>')
        . '<p style="font-size:13px;color:#5f6b64">Please pay only into the account on your official invoice. Our banking details never change by email, SMS or WhatsApp.</p>';
    return mail_send($email, $name, 'We have moved your payment to invoice ' . $to['invoice_number'],
        mail_template('Your payment has been moved', $body, 'View my invoice', invoice_link($to), $to['kind'] === 'finance' ? 'finance' : 'pre_auction'),
        ['kind' => 'invoice']);
}
