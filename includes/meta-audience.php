<?php
/**
 * Meta Custom Audiences: the office downloads its own buyers as a customer list (Admin → Marketing)
 * and uploads it to Meta Ads Manager, to show ads to those people on Facebook and Instagram and to
 * build Lookalike audiences of new people like them. Meta hashes the list on upload.
 *
 * Nobody who asked us to stop (opted out, unsubscribed) is ever included.
 */
declare(strict_types=1);

/** key => [label, what it is for] */
const META_AUDIENCES = [
    'buyers'     => ['People who bought from us', 'Best seed for a Lookalike audience: Meta finds new people like your buyers.'],
    'bidders'    => ['Paid-up bidders', 'Remind them of new auctions; also a strong Lookalike seed.'],
    'not_yet'    => ['Enquired but not registered', 'Retarget them with "register in 2 minutes" and Pre-Auction / finance ads.'],
    'everyone'   => ['Everyone (buyer database, bidders, newsletter)', 'The widest list: new-auction announcements to everyone who knows us.'],
];

/**
 * @return list<array{email: string, phone: string, fn: string, ln: string, country: string}>
 */
function meta_audience_rows(string $group): array
{
    $pdo = db();
    $rows = [];
    $optedPhones = [];
    $optedEmails = [];
    if (has_tables('buyer_leads')) {
        foreach ($pdo->query('SELECT phone, email FROM buyer_leads WHERE opted_out_at IS NOT NULL') as $o) {
            $optedPhones[wa_number((string) $o['phone'])] = true;
            $optedEmails[strtolower(trim((string) $o['email']))] = true;
        }
    }
    if (has_tables('newsletter_subscribers')) {
        foreach ($pdo->query('SELECT email FROM newsletter_subscribers WHERE is_active = 0 OR unsubscribed_at IS NOT NULL') as $o) {
            $optedEmails[strtolower(trim((string) $o['email']))] = true;
        }
    }
    $add = static function (string $name, string $first, string $last, ?string $phone, ?string $email, string $country = 'ZA') use (&$rows): void {
        $p = wa_number((string) $phone);
        $e = strtolower(trim((string) $email));
        if ($e !== '' && !filter_var($e, FILTER_VALIDATE_EMAIL)) {
            $e = '';
        }
        if ($p === '' && $e === '') {
            return;
        }
        if ($first === '' && $name !== '') {
            $parts = preg_split('/\s+/', trim($name)) ?: [];
            $first = (string) array_shift($parts);
            $last = $last !== '' ? $last : (string) array_pop($parts);
        }
        $rows[] = ['email' => $e, 'phone' => $p, 'fn' => mb_strtolower(trim($first)), 'ln' => mb_strtolower(trim($last)),
            'country' => preg_match('/^[A-Za-z]{2}$/', $country) ? strtolower($country) : 'za'];
    };
    $userWhere = "u.role = 'bidder' AND u.status = 'active'" . (has_column('users', 'is_demo') ? ' AND COALESCE(u.is_demo, 0) = 0' : '');

    if ($group === 'buyers') {
        $sql = "SELECT DISTINCT u.first_name, u.last_name, u.phone, u.email, u.country FROM users u
            WHERE {$userWhere} AND (EXISTS (SELECT 1 FROM vehicles v WHERE v.status = 'sold' AND v.high_bidder_id = u.id)"
            . (has_tables('invoices') ? " OR EXISTS (SELECT 1 FROM invoices i WHERE i.user_id = u.id AND i.kind = 'purchase' AND i.status IN ('paid','deposit_paid'))" : '') . ')';
        foreach ($pdo->query($sql) as $u) {
            $add('', (string) $u['first_name'], (string) $u['last_name'], $u['phone'], $u['email'], (string) $u['country']);
        }
    } elseif ($group === 'bidders') {
        if (has_column('users', 'deposit_paid_at')) {
            foreach ($pdo->query("SELECT u.first_name, u.last_name, u.phone, u.email, u.country FROM users u WHERE {$userWhere} AND u.deposit_paid_at IS NOT NULL") as $u) {
                $add('', (string) $u['first_name'], (string) $u['last_name'], $u['phone'], $u['email'], (string) $u['country']);
            }
        }
    } elseif ($group === 'not_yet') {
        if (has_tables('buyer_leads')) {
            $accounts = [];
            foreach ($pdo->query('SELECT phone, email FROM users') as $u) {
                $accounts['p' . wa_number((string) $u['phone'])] = true;
                $accounts['e' . strtolower(trim((string) $u['email']))] = true;
            }
            foreach ($pdo->query('SELECT name, phone, email FROM buyer_leads WHERE opted_out_at IS NULL') as $l) {
                if (isset($accounts['p' . wa_number((string) $l['phone'])]) || ($l['email'] && isset($accounts['e' . strtolower(trim((string) $l['email']))]))) {
                    continue;
                }
                $add((string) $l['name'], '', '', $l['phone'], $l['email']);
            }
        }
    } else {   // everyone
        foreach ($pdo->query("SELECT u.first_name, u.last_name, u.phone, u.email, u.country FROM users u WHERE {$userWhere}") as $u) {
            $add('', (string) $u['first_name'], (string) $u['last_name'], $u['phone'], $u['email'], (string) $u['country']);
        }
        if (has_tables('buyer_leads')) {
            foreach ($pdo->query('SELECT name, phone, email FROM buyer_leads WHERE opted_out_at IS NULL') as $l) {
                $add((string) $l['name'], '', '', $l['phone'], $l['email']);
            }
        }
        if (has_tables('newsletter_subscribers')) {
            foreach ($pdo->query('SELECT name, email FROM newsletter_subscribers WHERE is_active = 1 AND unsubscribed_at IS NULL') as $n) {
                $add((string) $n['name'], '', '', null, $n['email']);
            }
        }
    }

    // One row per person, and never anyone who asked us to stop.
    $out = [];
    $seen = [];
    foreach ($rows as $r) {
        if (($r['phone'] !== '' && isset($optedPhones[$r['phone']])) || ($r['email'] !== '' && isset($optedEmails[$r['email']]))) {
            continue;
        }
        $key = $r['phone'] !== '' ? 'p' . $r['phone'] : 'e' . $r['email'];
        $alt = $r['email'] !== '' ? 'e' . $r['email'] : '';
        if (isset($seen[$key]) || ($alt !== '' && isset($seen[$alt]))) {
            continue;
        }
        $seen[$key] = true;
        if ($alt !== '') {
            $seen[$alt] = true;
        }
        $out[] = $r;
    }
    return $out;
}

/** Sends the list as a CSV in Meta's customer-list format (email, phone, fn, ln, country). */
function meta_audience_download(string $group): never
{
    $group = array_key_exists($group, META_AUDIENCES) ? $group : 'everyone';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="meta-audience-' . $group . '-' . date('Y-m-d') . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['email', 'phone', 'fn', 'ln', 'country']);
    foreach (meta_audience_rows($group) as $r) {
        fputcsv($out, [$r['email'], $r['phone'] !== '' ? '+' . $r['phone'] : '', $r['fn'], $r['ln'], $r['country']]);
    }
    exit;
}
