<?php
/**
 * A client's own applications — in-house finance and Pre-Auction — in plain words, for My account and the
 * "lost your link?" email: what it is, where it stands, and the private link to carry on.
 */
declare(strict_types=1);

/** Where a finance application stands, as the client would say it. */
function finance_client_stage(array $details): array
{
    $key = finance_inhouse_stage($details)['key'];
    $d = $details;
    $text = match ($key) {
        'quoted'            => !empty($d['quote']['counter']) ? 'We suggested a deposit we can approve — choose your monthly payment' : 'Your quotation is ready — choose your monthly payment',
        'chosen'            => 'Plan chosen — we are preparing your deposit invoice',
        'invoiced'          => 'Deposit invoice sent — pay it and upload your proof of payment',
        'approved'          => 'Approved! Book your test drive at our head office, or delivery',
        'viewing_requested' => 'Approved — we are confirming your viewing',
        'viewing_offered'   => 'Approved — choose one of the viewing times we offered',
        'viewing_confirmed' => 'Approved — your viewing is confirmed',
        'declined'          => 'Not approved this time — see the other ways to buy',
        'cancelled'         => !empty($d['moved_at']) ? 'You switched — your payment was moved to invoice ' . ($d['moved_to'] ?? '') : 'You cancelled this application',
        default             => 'We are reviewing your application',
    };
    $step = match ($key) { 'quoted' => 1, 'chosen', 'invoiced' => 2, 'approved', 'viewing_requested', 'viewing_offered', 'viewing_confirmed' => 3, default => 1 };
    return ['key' => $key, 'text' => !empty($d['sold_at']) ? 'Sold to you — congratulations!' : $text, 'step' => $step, 'steps' => 3,
        'open' => !in_array($key, ['declined', 'cancelled'], true) && empty($d['sold_at'])];
}

/**
 * Everything a client has applied for, by their email (and account, when signed in), newest first.
 * @return array<int, array{kind:string, vehicle:string, date:string, text:string, step:int, steps:int, link:string, open:bool, code:string}>
 */
function client_applications(string $email, ?int $userId = null): array
{
    if ($email === '' && !$userId) {
        return [];
    }
    $stmt = db()->prepare("SELECT id, type FROM enquiries WHERE type IN ('finance','offer') AND (email = ? OR (? > 0 AND user_id = ?)) ORDER BY id DESC LIMIT 30");
    $stmt->execute([$email, (int) $userId, (int) $userId]);
    $out = [];
    foreach ($stmt->fetchAll() as $row) {
        if ($row['type'] === 'finance') {
            $app = finance_inhouse_get((int) $row['id']);
            if (!$app || empty($app['details']['quote']['token'])) {
                continue;
            }
            $st = finance_client_stage($app['details']);
            $out[] = ['kind' => 'In-house finance', 'icon' => 'fa-handshake', 'vehicle' => (string) ($app['details']['quote']['vehicle'] ?? ''), 'date' => (string) $app['created_at'],
                'text' => $st['text'], 'step' => $st['step'], 'steps' => 3, 'link' => finance_inhouse_link($app['details']['quote']), 'open' => $st['open'],
                'code' => !empty($app['details']['approved_at']) ? finance_buyer_code($app) : ''];
        } else {
            $app = buynow_get((int) $row['id']);
            if (!$app) {
                continue;
            }
            $st = buynow_stage($app['details']);
            $bn = $app['details']['bn'];
            $out[] = ['kind' => 'Pre-Auction', 'icon' => 'fa-bolt', 'vehicle' => (string) $bn['vehicle'], 'date' => (string) $app['created_at'],
                'text' => (string) ($st['client'] ?? $st['label']), 'step' => (int) $st['step'], 'steps' => 5, 'link' => buynow_link($app),
                'open' => !in_array($st['key'], ['declined', 'not_ready', 'refund', 'expired'], true) && empty($bn['sold_at']),
                'code' => !empty($bn['paid_at']) ? buynow_code($app) : ''];
        }
    }
    // Finance first (the open ones), then Pre-Auction; newest first within each.
    usort($out, static fn($a, $b) => [$b['open'], $a['kind'] !== 'In-house finance', $b['date']] <=> [$a['open'], $b['kind'] !== 'In-house finance', $a['date']]);
    return $out;
}

/** "Lost your link?": every application link for that email, by email (the page never says whether any exist). */
function mail_client_applications(string $email): bool
{
    $apps = client_applications($email);
    if (!$apps || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $list = '';
    foreach ($apps as $a) {
        $list .= '<tr><td style="padding:10px 0;border-bottom:1px solid #e3e8e5"><strong>' . e($a['kind']) . ' · ' . e($a['vehicle']) . '</strong><br>'
            . '<span style="color:#5f6b64;font-size:13px">' . e($a['text']) . '</span><br>'
            . '<a href="' . e($a['link']) . '" style="color:#0d1270;font-weight:bold">Open this application</a></td></tr>';
    }
    $body = '<p>Hello,</p><p>You asked for the links to your applications with ' . e(SITE_NAME) . '. Here they are:</p>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">' . $list . '</table>'
        . '<p style="font-size:13px;color:#5f6b64">Keep these links private — anyone with a link can see that application. Did not ask for this? You can ignore this email.</p>';
    return mail_send($email, '', 'Your applications with ' . SITE_NAME,
        mail_template('Your applications', $body, 'See vehicles', absolute_url('inventory.php'), 'finance'), ['kind' => 'finance']);
}
