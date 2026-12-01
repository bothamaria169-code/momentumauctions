<?php
/**
 * A winning bidder confirms before we invoice. The "You won" email congratulates them and asks one
 * thing: tell us to go ahead with your invoice, and say when you can come through for the vehicle.
 * They have WIN_CONFIRM_DAYS days. The page (win.php) opens from a signed link in the email, so no
 * login is needed, and from My account → Won.
 *
 * What they say is kept in settings (win_confirm_{vehicle id}), so no database update is needed. The
 * date they give is also booked as their collection viewing, where the office confirms it as usual.
 * The office still decides when the invoice goes out: this only tells them the winner is ready.
 */
declare(strict_types=1);

const WIN_CONFIRM_DAYS = 3;

function win_token(int $vehicleId, int $userId): string
{
    $key = (string) setting('win_key', '');
    if ($key === '') {
        $key = bin2hex(random_bytes(16));
        set_setting('win_key', $key);
    }
    return substr(hash_hmac('sha256', $vehicleId . ':' . $userId, $key), 0, 24);
}

/** The winner's own confirmation link (absolute, for emails and WhatsApp). */
function win_link(array $vehicle, int $userId): string
{
    return absolute_url('win.php') . '?v=' . (int) $vehicle['id'] . '&t=' . win_token((int) $vehicle['id'], $userId);
}

/** What the winner told us: [] when nothing yet, else user_id, confirmed_at, date, time, note. */
function win_state(int $vehicleId): array
{
    $row = json_decode((string) setting('win_confirm_' . $vehicleId, ''), true);
    return is_array($row) ? $row : [];
}

/** The last moment to confirm: WIN_CONFIRM_DAYS after the auction closed. */
function win_deadline(array $vehicle): int
{
    return strtotime((string) ($vehicle['sold_at'] ?? 'now')) + WIN_CONFIRM_DAYS * 86400;
}

/** For the office: where a winner stands. ['key' => confirmed|waiting|overdue, 'label' => …]. */
function win_status(array $vehicle): array
{
    $state = win_state((int) $vehicle['id']);
    if (!empty($state['confirmed_at']) && (int) ($state['user_id'] ?? 0) === (int) ($vehicle['high_bidder_id'] ?? $vehicle['user_id'] ?? 0)) {
        return ['key' => 'confirmed', 'label' => 'Confirmed ' . format_datetime($state['confirmed_at'], 'D j M') . ' — go ahead with the invoice. Coming '
            . viewing_label((string) $state['date'], (string) $state['time']) . (!empty($state['note']) ? ' · "' . $state['note'] . '"' : '')];
    }
    $deadline = win_deadline($vehicle);
    return time() > $deadline
        ? ['key' => 'overdue', 'label' => 'No confirmation yet — the ' . WIN_CONFIRM_DAYS . ' days ended ' . date('D j M', $deadline) . '. Give them a call.']
        : ['key' => 'waiting', 'label' => 'Waiting for the winner to confirm (until ' . date('D j M H:i', $deadline) . ')'];
}

/**
 * The winner says: go ahead with my invoice, I can come on this date.
 * Returns null when saved, or what is wrong with the date.
 */
function win_confirm(array $vehicle, array $user, string $date, string $time, string $note): ?string
{
    if (($error = viewing_error('collect', $date, $time)) !== null) {
        return $error;
    }
    $note = mb_substr(trim($note), 0, 300);
    if (viewings_ready()) {
        $booked = viewing_book($user, 'collect', (int) $vehicle['id'], $date, $time, false, $note);   // the office confirms the slot as usual
        if (is_string($booked)) {
            return $booked;
        }
    }
    $state = ['user_id' => (int) $user['id'], 'confirmed_at' => date('Y-m-d H:i:s'), 'date' => $date, 'time' => $time, 'note' => $note];
    set_setting('win_confirm_' . (int) $vehicle['id'], json_encode($state));
    mail_after_response(static function () use ($vehicle, $user, $state): void {
        mail_win_confirmed_office($vehicle, $user, $state);
        mail_win_confirmed_client($vehicle, $user, $state);
    });
    return null;
}

/** To the office: the winner is ready for their invoice. */
function mail_win_confirmed_office(array $vehicle, array $user, array $state): void
{
    $name = mail_user_name($user);
    $title = vehicle_title($vehicle);
    $body = '<p><strong>' . e($name) . '</strong> has confirmed their winning bid and asks us to go ahead with the invoice.</p>'
        . mail_rows(array_filter([
            'Vehicle'     => $title . (!empty($vehicle['stock_code']) ? ' (' . $vehicle['stock_code'] . ')' : ''),
            'Winning bid' => format_rand((float) ($vehicle['sold_price'] ?? 0)),
            'Bidder'      => $name . (!empty($user['bidder_number']) ? ' · bidder ' . $user['bidder_number'] : ''),
            'Can come through' => viewing_label((string) $state['date'], (string) $state['time']),
            'Their note'  => (string) $state['note'],
            'Phone'       => (string) ($user['phone'] ?? ''),
            'Email'       => (string) ($user['email'] ?? ''),
        ]));
    mail_send((string) mail_config()['admin'], SITE_NAME, 'Winner confirmed — send the invoice: ' . $name . ' · ' . $title,
        mail_template('Winner confirmed', $body, 'Make the invoice',
            absolute_url('admin/invoices.php') . '?kind=purchase&lot=' . rawurlencode((string) $vehicle['slug']) . '&user_id=' . (int) $user['id'] . '#create'),
        ['kind' => 'enquiry', 'reply_to' => (string) ($user['email'] ?? ''), 'vehicle_id' => (int) $vehicle['id']]);
}

/** To the winner: thank you, here is what happens now. */
function mail_win_confirmed_client(array $vehicle, array $user, array $state): bool
{
    if (!filter_var((string) ($user['email'] ?? ''), FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $title = vehicle_title($vehicle);
    $body = '<p>Hi ' . e($user['first_name'] ?? 'there') . ',</p>'
        . '<p>Thank you for confirming your winning bid on the <strong>' . e($title) . '</strong>. We are preparing your invoice now and will email it to you with our banking details.</p>'
        . mail_rows(['Winning bid' => format_rand((float) ($vehicle['sold_price'] ?? 0)), 'You can come through' => viewing_label((string) $state['date'], (string) $state['time'])])
        . '<p>We will confirm your date by email, or offer you the nearest open time. The vehicle is released once your payment has cleared, so please bring your ID when you come.</p>'
        . mail_verify_block(true);
    return mail_send((string) $user['email'], mail_user_name($user), 'Confirmed — your invoice for the ' . $title . ' is on its way',
        mail_template('Thank you for confirming', $body, 'View my confirmation', win_link($vehicle, (int) $user['id']), 'auction'),
        ['kind' => 'won', 'user_id' => (int) $user['id'], 'vehicle_id' => (int) $vehicle['id']]);
}
