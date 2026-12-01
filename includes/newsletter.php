<?php
/**
 * The mailing list. People sign up in the footer; every message carries a one-click
 * unsubscribe link, which is what the law and the mailbox providers expect.
 */
declare(strict_types=1);

/**
 * @return array{ok: bool, message: string}
 */
function newsletter_subscribe(string $email, string $name = '', string $source = 'footer'): array
{
    $email = trim(mb_strtolower($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'message' => 'Please check that email address.'];
    }
    if (!has_tables('newsletter_subscribers')) {
        return ['ok' => false, 'message' => 'The mailing list is not ready yet. Please try again later.'];
    }

    $stmt = db()->prepare('SELECT id, is_active FROM newsletter_subscribers WHERE email = ?');
    $stmt->execute([$email]);
    $existing = $stmt->fetch();

    if ($existing) {
        if ((int) $existing['is_active'] === 1) {
            return ['ok' => true, 'message' => 'You are already on the list — nothing more to do.'];
        }
        db()->prepare('UPDATE newsletter_subscribers SET is_active = 1, unsubscribed_at = NULL WHERE id = ?')
            ->execute([(int) $existing['id']]);
        return ['ok' => true, 'message' => 'Welcome back — you are on the list again.'];
    }

    db()->prepare('INSERT INTO newsletter_subscribers (email, name, source, unsubscribe_token)
        VALUES (?, ?, ?, ?)')->execute([
        mb_substr($email, 0, 190),
        mb_substr(trim($name), 0, 120) ?: null,
        mb_substr($source, 0, 60),
        bin2hex(random_bytes(16)),
    ]);
    return ['ok' => true, 'message' => 'Thank you — you will get our auction alerts.'];
}

function newsletter_unsubscribe(string $token): bool
{
    if (strlen($token) !== 32 || !has_tables('newsletter_subscribers')) {
        return false;
    }
    $stmt = db()->prepare('SELECT id FROM newsletter_subscribers WHERE unsubscribe_token = ?');
    $stmt->execute([$token]);
    $id = (int) ($stmt->fetchColumn() ?: 0);
    if ($id === 0) {
        return false;
    }
    db()->prepare('UPDATE newsletter_subscribers SET is_active = 0, unsubscribed_at = NOW() WHERE id = ?')
        ->execute([$id]);
    return true;
}

function newsletter_link(string $token): string
{
    return absolute_url('newsletter.php') . '?u=' . rawurlencode($token);
}

/** @return list<array{id: null, email: string, name: string, token: string}> */
function newsletter_recipients(): array
{
    if (!has_tables('newsletter_subscribers')) {
        return [];
    }
    $rows = db()->query('SELECT email, name, unsubscribe_token FROM newsletter_subscribers
        WHERE is_active = 1 ORDER BY id')->fetchAll();
    return array_map(static fn(array $row): array => [
        'id'    => null,
        'email' => (string) $row['email'],
        'name'  => (string) ($row['name'] ?? ''),
        'token' => (string) $row['unsubscribe_token'],
    ], $rows);
}

function newsletter_count(bool $activeOnly = true): int
{
    if (!has_tables('newsletter_subscribers')) {
        return 0;
    }
    $sql = 'SELECT COUNT(*) FROM newsletter_subscribers' . ($activeOnly ? ' WHERE is_active = 1' : '');
    return (int) db()->query($sql)->fetchColumn();
}

/**
 * Sends one campaign to the list, each copy carrying its own unsubscribe link, and keeps a
 * copy of what went out so the office can see what was sent and to how many.
 *
 * $message is HTML and goes in as it is, so escape anything typed before passing it here.
 * It used to go through mail_custom(), which escapes its message a second time — every
 * campaign arrived with its <br /> tags showing as text.
 *
 * @param array{title?: string, button_label?: string, button_url?: string, kind?: string} $options
 * @return array{sent: int, failed: int, skipped: int}
 */
function newsletter_send(string $subject, string $message, ?int $adminId = null, array $options = []): array
{
    @set_time_limit(0);
    $result = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
    foreach (newsletter_recipients() as $person) {
        $html = newsletter_email_html($subject, $message, $person['name'], $person['token'], $options);
        $ok = mail_send($person['email'], $person['name'], $subject, $html, [
            'kind' => $options['kind'] ?? 'bulk',
            'list_unsubscribe' => newsletter_link($person['token']),
        ]);
        $ok ? $result['sent']++ : $result['failed']++;
        usleep(200000);
    }
    if (has_tables('newsletter_campaigns')) {
        db()->prepare('INSERT INTO newsletter_campaigns (subject, content_html, recipients, failed, sent_by)
            VALUES (?, ?, ?, ?, ?)')->execute([
            mb_substr($subject, 0, 190), $message, $result['sent'], $result['failed'], $adminId,
        ]);
    }
    return $result;
}

/** @return list<array<string, mixed>> */
function newsletter_campaigns(int $limit = 20): array
{
    if (!has_tables('newsletter_campaigns')) {
        return [];
    }
    return db()->query('SELECT c.*, u.first_name, u.last_name FROM newsletter_campaigns c
        LEFT JOIN users u ON u.id = c.sent_by
        ORDER BY c.id DESC LIMIT ' . max(1, $limit))->fetchAll();
}

/** One finished newsletter email: greeting, message, unsubscribe line, in the site template. */
function newsletter_email_html(string $subject, string $message, string $name, string $token, array $options = []): string
{
    $first = explode(' ', trim($name))[0];
    $body = '<p>Hi ' . e($first !== '' ? $first : 'there') . ',</p>' . $message
        . '<p style="font-size:13px;color:#6b7280;margin-top:28px">'
        . 'You are getting this because you registered with, or asked for auction news from, ' . e(SITE_NAME) . '. '
        . '<a href="' . e(newsletter_link($token)) . '">Unsubscribe</a>.</p>';
    return mail_template($options['title'] ?? $subject, $body,
        $options['button_label'] ?? '', $options['button_url'] ?? '', '', $options['campaign'] ?? 'newsletter');
}

/**
 * Puts every registered bidder on the list who is not on it yet. Anybody who unsubscribed
 * stays off: their row is already there, and this never touches an existing row.
 */
function newsletter_add_bidders(): int
{
    if (!has_tables('newsletter_subscribers')) {
        return 0;
    }
    $rows = db()->query("SELECT u.email, u.first_name, u.last_name FROM users u
        WHERE u.role = 'bidder' AND u.status = 'active' AND u.email NOT LIKE '%.invalid'
          AND NOT EXISTS (SELECT 1 FROM newsletter_subscribers s WHERE s.email = u.email)")->fetchAll();
    $insert = db()->prepare('INSERT IGNORE INTO newsletter_subscribers (email, name, source, unsubscribe_token)
        VALUES (?, ?, ?, ?)');
    $added = 0;
    foreach ($rows as $row) {
        $email = mb_strtolower(trim((string) $row['email']));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            continue;
        }
        $insert->execute([$email, mb_substr(trim($row['first_name'] . ' ' . $row['last_name']), 0, 120) ?: null,
            'registered bidder', bin2hex(random_bytes(16))]);
        $added += $insert->rowCount();
    }
    return $added;
}

// ── The weekly vehicles email ─────────────────────────────────

const NEWSLETTER_WEEKLY_LOTS = 12;

/**
 * What is open for bidding, closing soonest first.
 *
 * @return array{lots: list<array<string, mixed>>, total: int}
 */
function newsletter_weekly_lots(int $limit = NEWSLETTER_WEEKLY_LOTS): array
{
    $where = "v.status = 'active' AND v.auction_ends_at > NOW()";
    return [
        'lots'  => fetch_vehicles($where, [], 'v.auction_ends_at ASC', $limit),
        'total' => (int) db()->query("SELECT COUNT(*) FROM vehicles v WHERE {$where}")->fetchColumn(),
    ];
}

function newsletter_weekly_subject(int $total): string
{
    return $total . ' ' . ($total === 1 ? 'vehicle' : 'vehicles') . ' on auction this week — ' . SITE_NAME;
}

/** One lot as a card: photo on top, then the title, a line of facts and the price. */
function newsletter_lot_card(array $lot): string
{
    $link = mail_track_link(absolute_url('vehicle.php') . '?slug=' . rawurlencode((string) $lot['slug']), 'weekly_newsletter');
    $facts = array_filter([
        (int) ($lot['mileage'] ?? 0) > 0 ? format_km($lot['mileage']) : '',
        nice_label((string) ($lot['transmission'] ?? '')),
        nice_label((string) ($lot['fuel_type'] ?? '')),
    ]);
    $hasBid = (float) ($lot['current_bid'] ?? 0) > 0;
    $price = $hasBid ? (float) $lot['current_bid'] : (float) ($lot['starting_bid'] ?? 0);

    return '<td valign="top" width="50%" style="padding:8px;width:50%">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #e4e8e5;'
        . 'border-radius:10px;overflow:hidden;background:#ffffff">'
        . '<tr><td><a href="' . e($link) . '"><img src="' . e(absolute_link(media($lot['cover'] ?? null)))
        . '" alt="' . e(vehicle_title($lot)) . '" width="260" style="width:100%;height:auto;display:block;border:0"></a></td></tr>'
        . '<tr><td style="padding:10px 12px 12px;font-family:Arial,Helvetica,sans-serif;font-size:13px;color:#1f2421">'
        . (!empty($lot['lot_number']) ? '<span style="color:#5f6b64;font-size:11px;text-transform:uppercase;letter-spacing:1px">Lot '
            . (int) $lot['lot_number'] . '</span><br>' : '')
        . '<a href="' . e($link) . '" style="color:#14151a;font-weight:700;text-decoration:none;font-size:15px;line-height:1.3">'
        . e(vehicle_title($lot)) . '</a><br>'
        . ($facts ? '<span style="color:#5f6b64">' . e(implode(' · ', $facts)) . '</span><br>' : '')
        . '<span style="display:block;margin-top:8px;color:#5f6b64;font-size:11px;text-transform:uppercase;letter-spacing:1px">'
        . ($hasBid ? 'Current bid' : 'Opening bid') . '</span>'
        . '<strong style="font-size:18px;color:#0d1270">' . e(format_rand($price)) . '</strong><br>'
        . '<span style="color:#5f6b64">Closes ' . e(format_datetime($lot['auction_ends_at'], 'D j M, H:i')) . '</span><br>'
        . '<a href="' . e($link) . '" style="display:inline-block;margin-top:10px;background:#0d1270;color:#ffffff;'
        . 'text-decoration:none;font-weight:700;padding:8px 14px;border-radius:6px;font-size:13px">View &amp; bid</a>'
        . '</td></tr></table></td>';
}

/** @param list<array<string, mixed>> $lots */
function newsletter_weekly_body(array $lots, int $total): string
{
    $rows = '';
    foreach (array_chunk($lots, 2) as $pair) {
        $rows .= '<tr>' . implode('', array_map('newsletter_lot_card', $pair))
            . (count($pair) === 1 ? '<td width="50%" style="width:50%"></td>' : '') . '</tr>';
    }
    $more = $total - count($lots);
    $intro = function_exists('newsletter_ai_intro') ? newsletter_ai_intro() : '';
    $guide = function_exists('articles_latest') ? (articles_latest(1)[0] ?? null) : null;

    return ($intro !== '' ? '<p>' . nl2br(e($intro)) . '</p>' : '')
        . '<p>Here is what is going under the hammer this week at ' . e(SITE_NAME) . ' — '
        . '<strong>' . $total . ' ' . ($total === 1 ? 'vehicle' : 'vehicles') . '</strong> open for bidding, '
        . 'closing soonest first.</p>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">' . $rows . '</table>'
        . ($more > 0 ? '<p style="margin-top:14px">There ' . ($more === 1 ? 'is one more lot' : 'are ' . $more . ' more lots')
            . ' on the website — the button below opens them all.</p>' : '')
        . ($guide ? '<p style="margin-top:14px;padding:12px 14px;background:#eeeef6;border-radius:8px">📖 <strong>New buying guide:</strong> '
            . '<a href="' . e(absolute_link(article_url($guide)) . '?utm_source=newsletter&utm_medium=email&utm_campaign=weekly') . '">'
            . e($guide['title']) . '</a></p>' : '')
        . '<p>Viewing is every ' . e(VIEWING_DAY) . ', ' . e(VIEWING_HOURS) . ', at ' . e(COMPANY_ADDRESS) . '. '
        . 'Not registered yet? Your bidder number comes with a refundable registration deposit, and we finance our '
        . 'own stock with no credit check.</p>';
}

/** Has this week's email gone out yet? Weeks run Monday to Sunday. */
function newsletter_weekly_sent_this_week(): bool
{
    return setting('newsletter_weekly_week') === date('o-W');
}

/**
 * Sends this week's vehicles to everybody on the list, once a week. $force sends again in a
 * week that already had one. Nothing is stamped while email is off, so the next run tries again.
 *
 * @return array{status: string, sent: int, failed: int, lots: int}
 */
function newsletter_send_weekly(?int $adminId = null, bool $force = false): array
{
    $none = ['sent' => 0, 'failed' => 0, 'lots' => 0];
    if (!$force && newsletter_weekly_sent_this_week()) {
        return ['status' => 'already'] + $none;
    }
    ['lots' => $lots, 'total' => $total] = newsletter_weekly_lots();
    if (!$lots) {
        return ['status' => 'empty'] + $none;
    }
    if (!mail_ready()) {
        return ['status' => 'mail_off'] + $none;
    }

    $result = newsletter_send(newsletter_weekly_subject($total), newsletter_weekly_body($lots, $total), $adminId, [
        'title'        => 'On auction this week',
        'button_label' => 'See every lot',
        'button_url'   => absolute_url('inventory.php'),
        'kind'         => 'weekly',
        'campaign'     => 'weekly_newsletter',
    ]);
    set_setting('newsletter_weekly_week', date('o-W'));
    set_setting('newsletter_weekly_last', date('Y-m-d H:i:s'));
    return ['status' => 'sent', 'sent' => $result['sent'], 'failed' => $result['failed'], 'lots' => $total];
}
