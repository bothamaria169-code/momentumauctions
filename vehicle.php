<?php
require_once __DIR__ . '/config.php';
close_expired_auctions();

$v = find_vehicle(input('slug') ?: null, (int) input('id') ?: null);
if (!$v || ($v['status'] === 'draft' && !is_admin())) {
    http_response_code(404);
    $page_title = 'Vehicle not found';
    require __DIR__ . '/includes/header.php';
    echo '<section class="section"><div class="container"><div class="empty-state"><i class="fa-solid fa-truck"></i><h2>That vehicle could not be found</h2>'
        . '<p class="text-muted">It may have been sold or removed from auction.</p>'
        . '<a class="btn btn-brand" href="' . url('inventory.php') . '">Browse current stock</a></div></div></section>';
    require __DIR__ . '/includes/footer.php';
    exit;
}

$user = current_user();
$uid = user_id();
$title = vehicle_title($v);
$errors = [];
$openModal = null;
// Cash deal: buy the lot outright instead of waiting for the auction. Open to any lot that
// has taken no bids — whether bidding has started or not — and to one that closed unsold.
// Worked out before the form posts below, which quote the price back to the buyer.
$offer = pre_auction_offer($v);

// ── Form posts: bid without JavaScript, pre-auction purchase, question ──
if (is_post()) {
    require_csrf();
    $action = input('action');

    if ($action === 'bid') {
        $bidder = require_login();
        $result = place_bid((int) $v['id'], (int) $bidder['id'], (float) preg_replace('/[^\d.]/', '', input('amount')));
        if (!$result['ok']) {
            flash('error', $result['error']);
        } elseif (bidder_verified($bidder)) {
            flash('success', 'Your bid of ' . format_rand($result['amount']) . ' has been placed.');
        } else {
            // They are allowed to bid, but they have to know the bid buys nothing until
            // the registration is paid, and that the lot's closing time is the deadline.
            flash('info', 'Your bid of ' . format_rand($result['amount']) . ' is on the lot, but it will not count '
                . 'when the lot closes until your registration deposit of ' . format_rand(registration_deposit($v))
                . ' is with us. Pay it before ' . format_datetime($v['auction_ends_at']) . '.');
        }
        redirect(vehicle_url($v));
    }

    if (in_array($action, ['pre_auction', 'question'], true)) {
        if (is_spam_submission()) {
            flash('success', 'Thank you — our sales team will be in touch shortly.');
            redirect(vehicle_url($v));
        }
        $data = ['name' => input('name'), 'email' => input('email'), 'phone' => input('phone'), 'message' => input('message')];
        if ($data['name'] === '') {
            $errors['name'] = 'Please enter your name.';
        }
        if (!valid_phone($data['phone'])) {
            $errors['phone'] = 'Please enter a valid phone number.';
        }
        if ($data['email'] !== '' && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'That email address does not look right.';
        }
        if (!$errors) {
            $preAuction = $action === 'pre_auction';
            $data['subject'] = ($preAuction ? 'Cash Deal: ' : 'Question: ') . $title;
            create_enquiry($preAuction ? 'offer' : 'contact', $data, (int) $v['id'], [
                'request'           => $preAuction ? 'Cash Deal at the opening bid' : null,
                'stock_code'        => $v['stock_code'],
                'lot'               => $v['lot_number'],
                'pre_auction_price' => $preAuction ? $offer['price'] : null,
                'current_bid'       => $v['current_bid'],
            ]);
            flash('success', $preAuction
                ? 'Thank you! Our sales team will confirm the lot is still available and contact you to finalise the purchase at ' . format_rand($offer['price']) . '.'
                : 'Thank you — your message has been sent to our sales team.');
            redirect(vehicle_url($v));
        }
        $openModal = $action === 'pre_auction' ? 'preAuctionModal' : 'questionModal';
    }
}

// Count one view per visitor session.
if (empty($_SESSION['viewed'][(int) $v['id']])) {
    $_SESSION['viewed'][(int) $v['id']] = true;
    db()->prepare('UPDATE vehicles SET views = views + 1 WHERE id = ?')->execute([(int) $v['id']]);
    $v['views']++;
}

$images = vehicle_images((int) $v['id']);
$photos = array_map(static fn(array $img) => ['src' => media($img['path']), 'thumb' => media($img['thumb_path'] ?: $img['path'])], $images);
if (!$photos) {
    $photos = [['src' => media(null), 'thumb' => media(null)]];
}

$state = auction_state($v);
[$badgeLabel, $badgeClass, $badgeIcon] = state_badge($v);
$live = live_state($v, $uid);
$open = $live['biddable'];
$watched = watched_ids($uid);
$watching = isset($watched[(int) $v['id']]);
$highlights = vehicle_highlights($v);
$related = related_vehicles($v, 8);
$canPreAuction = $offer['can'];
$dekra = dekra_status($v);

// The bid history says which bids can actually buy the lot. A bid from somebody whose
// registration is not paid still shows — it happened, and hiding it would be dishonest —
// but it is marked, so nobody reads a run of those as competition they have to beat.
$verifiedColumn = has_column('users', 'deposit_paid_at') ? 'u.deposit_paid_at' : 'NULL AS deposit_paid_at';
$modeColumn = has_column('users', 'bid_mode') ? 'u.bid_mode' : "'self' AS bid_mode";
$history = db()->prepare("SELECT b.user_id, b.amount, b.created_at, u.bidder_number, u.first_name, u.last_name, u.address, u.country, {$verifiedColumn}, {$modeColumn}
    FROM bids b JOIN users u ON u.id = b.user_id
    WHERE b.vehicle_id = ? ORDER BY b.amount DESC, b.id DESC LIMIT 10");
$history->execute([(int) $v['id']]);
$bidHistory = $history->fetchAll();

// What the lot would sell for on the bids we can collect on, which is what the hammer
// falls at. It only gets its own line when it is behind the headline bid.
$verifiedBid = verified_high_bid((int) $v['id']);
$youAreVerified = $user !== null && bidder_verified($user);
$userHasBid = false;
if ($uid !== null) {
    $mine = db()->prepare('SELECT COUNT(*) FROM bids WHERE vehicle_id = ? AND user_id = ?');
    $mine->execute([(int) $v['id'], $uid]);
    $userHasBid = (int) $mine->fetchColumn() > 0;
}

$prefill = static fn(string $field): string => old($field, match ($field) {
    'name'  => $user ? trim($user['first_name'] . ' ' . $user['last_name']) : '',
    'email' => $user['email'] ?? '',
    'phone' => $user['phone'] ?? '',
    default => '',
});

$page_title = $title;
$page_description = mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) $v['description'])), 0, 155) ?: "Bid on this {$title} at " . SITE_NAME . ".";
$page_image = absolute_link(isset($images[0]) ? media($images[0]['path']) : asset('img/hero-truck-sunset.jpg'));
$page_canonical = absolute_url('vehicle.php?slug=' . rawurlencode((string) $v['slug']));
// Tells Google this is a vehicle for sale, with a price, a photo and the mileage, so the
// lot can show as a rich result instead of a plain blue link.
$page_schema = [
    vehicle_structured_data($v, $photos),
    breadcrumb_structured_data(array_values(array_filter([
        ['Home', 'index.php'],
        [category_label($v['category']), 'inventory.php?category=' . rawurlencode((string) $v['category'])],
        [make_label($v['make']), make_url($v['make'])],
        [$title, $page_canonical],
    ]))),
];
$active_nav = 'inventory';
// Lets Facebook, Instagram and TikTok show this lot again to people who looked at it.
track_event('view_item', ['content_ids' => [(string) ($v['stock_code'] ?: $v['id'])], 'content_type' => 'product',
    'content_name' => $title, 'value' => (float) ($v['current_bid'] ?: $v['starting_bid']), 'currency' => 'ZAR']);
require __DIR__ . '/includes/header.php';

$enquiryModal = static function (string $id, string $action, string $heading, string $intro, string $button, string $message) use ($prefill, $errors, $openModal): void {
    $showErrors = $openModal === $id;
    ?>
    <div class="modal" id="<?= e($id) ?>"<?= $showErrors ? '' : ' hidden' ?>>
        <form class="modal-box" method="post" role="dialog" aria-modal="true" aria-labelledby="<?= e($id) ?>Title">
            <div class="modal-head"><span id="<?= e($id) ?>Title"><?= e($heading) ?></span><button class="modal-close" type="button" data-modal-close aria-label="Close">&times;</button></div>
            <div class="modal-body stack">
                <p class="mb-0 text-muted"><?= e($intro) ?></p>
                <?= csrf_field() ?><?= honeypot_field() ?>
                <input type="hidden" name="action" value="<?= e($action) ?>">
                <?php foreach (['name' => ['Full name', 'text', 'name'], 'phone' => ['Phone number', 'tel', 'tel'], 'email' => ['Email (optional)', 'email', 'email']] as $field => [$label, $type, $auto]): ?>
                    <div class="field<?= $showErrors && isset($errors[$field]) ? ' field-error' : '' ?>">
                        <label for="<?= e($id . $field) ?>"><?= e($label) ?></label>
                        <input class="input" id="<?= e($id . $field) ?>" type="<?= $type ?>" name="<?= $field ?>" autocomplete="<?= $auto ?>" value="<?= e($prefill($field)) ?>"<?= $field !== 'email' ? ' required' : '' ?>>
                        <?php if ($showErrors && isset($errors[$field])): ?><span class="error-text"><?= e($errors[$field]) ?></span><?php endif; ?>
                    </div>
                <?php endforeach; ?>
                <div class="field">
                    <label for="<?= e($id) ?>message">Message</label>
                    <textarea class="textarea" id="<?= e($id) ?>message" name="message" rows="3"><?= e(old('message', $message)) ?></textarea>
                </div>
            </div>
            <div class="modal-foot">
                <button class="btn btn-outline" type="button" data-modal-close>Cancel</button>
                <button class="btn btn-brand" type="submit"><?= e($button) ?></button>
            </div>
        </form>
    </div>
    <?php
};
?>

<section class="pdp-banner">
    <div class="container pdp-banner-inner">
        <div>
            <div class="crumbs">
                <a href="<?= url('index.php') ?>">Home</a>
                <span><a href="<?= url('inventory.php', ['category' => $v['category']]) ?>"><?= e(category_label($v['category'])) ?></a></span>
                <?php if ($v['event_slug']): ?><span><a href="<?= url('auction.php', ['slug' => $v['event_slug']]) ?>"><?= e($v['event_title']) ?></a></span><?php endif; ?>
            </div>
            <h1><?= e($title) ?></h1>
            <?php // At a glance: the figures a buyer looks for first, before scrolling.
            $glance = [];
            if ($state === 'sold') {
                $glance[] = ['fa-flag-checkered', 'Sold' . (sold_prices_visible() && $v['sold_price'] !== null ? ' · ' . format_rand((float) $v['sold_price']) : ''), true];
            } elseif ($open) {
                $hasBid = (float) ($live['current_bid'] ?? 0) > 0;
                $glance[] = ['fa-gavel', $hasBid ? 'Current bid ' . $live['current_bid_fmt'] : 'Opening bid ' . format_rand($v['starting_bid']), true];
            } elseif ($canPreAuction) {
                $glance[] = ['fa-tag', 'Cash Deal ' . format_rand($offer['price']), true];
            }
            if ($canPreAuction && $open) {
                $glance[] = ['fa-tag', 'Cash Deal ' . format_rand($offer['price']), false];
            }
            if ($v['year']) { $glance[] = ['fa-calendar', (string) $v['year'], false]; }
            if ((int) $v['mileage'] > 0) { $glance[] = ['fa-gauge-high', format_km($v['mileage']), false]; }
            if (nice_label($v['fuel_type'])) { $glance[] = ['fa-gas-pump', nice_label($v['fuel_type']), false]; }
            if (nice_label($v['transmission'])) { $glance[] = ['fa-gears', nice_label($v['transmission']), false]; }
            ?>
            <?php if ($glance || $open): ?>
                <div class="pdp-glance">
                    <?php foreach ($glance as [$gIcon, $gText, $gKey]): ?><span<?= $gKey ? ' class="is-key"' : '' ?>><i class="fa-solid <?= $gIcon ?>"></i><?= e($gText) ?></span><?php endforeach; ?>
                    <?php if ($open): ?><span><i class="fa-regular fa-clock"></i><span class="countdown" data-ends="<?= e($live['ends_at']) ?>" data-ends-for="<?= (int) $v['id'] ?>"><?= e(time_left_label($v['auction_ends_at'])) ?></span></span><?php endif; ?>
                </div>
            <?php endif; ?>
            <div class="pdp-meta">
                <span><i class="fa-solid fa-location-dot"></i><?= e($v['location']) ?></span>
                <?php if ($v['lot_number']): ?><span><i class="fa-solid fa-layer-group"></i>Lot <?= (int) $v['lot_number'] ?></span><?php endif; ?>
                <?php if (lot_no_reserve($v) && !in_array($state, ['sold', 'withdrawn'], true)): ?><span class="no-reserve-badge"><i class="fa-solid fa-bolt"></i> No reserve — highest bid wins</span><?php endif; ?>
                <?php if (($watchers = watchers_label($v)) !== '' && $open): ?><span><i class="fa-solid fa-eye"></i><?= e($watchers) ?></span><?php endif; ?>
                <?php if (is_admin()): // stock code and views: for admins, not the public ?>
                    <?php if ($v['stock_code']): ?><span><i class="fa-solid fa-hashtag"></i><?= e($v['stock_code']) ?></span><?php endif; ?>
                    <span><i class="fa-solid fa-eye"></i><?= (int) $v['views'] ?> views</span>
                <?php endif; ?>
            </div>
        </div>
        <button type="button" class="pdp-watch<?= $watching ? ' is-watching' : '' ?>" data-watch="<?= (int) $v['id'] ?>" aria-pressed="<?= $watching ? 'true' : 'false' ?>">
            <i class="fa-<?= $watching ? 'solid' : 'regular' ?> fa-heart"></i> Watch<?php if (is_admin() || (int) $v['watch_count'] >= WATCHERS_PUBLIC_FROM): ?> <span data-watch-count><?= (int) $v['watch_count'] ?></span><?php endif; ?>
        </button>
    </div>
</section>

<section class="pdp-stage">
    <div class="container">
        <div class="gallery" data-gallery="<?= e(json_encode($photos, JSON_UNESCAPED_SLASHES)) ?>">
            <div class="gallery-main">
                <img src="<?= e($photos[0]['src']) ?>" alt="<?= e($title) ?>" width="1280" height="960">
                <?php if ($state === 'sold'): ?><img class="sold-sticker sold-sticker-lg" src="<?= asset('img/momentum-sold.svg') ?>" alt="Sold" width="480" height="480"><?php endif; ?>
                <span class="badge <?= $badgeClass ?>" style="position:absolute;top:12px;left:12px"><i class="fa-solid <?= $badgeIcon ?>"></i> <?= e($badgeLabel) ?></span>
                <?php if (count($photos) > 1): ?>
                    <button class="gallery-nav prev" type="button" aria-label="Previous photo"><i class="fa-solid fa-chevron-left"></i></button>
                    <button class="gallery-nav next" type="button" aria-label="Next photo"><i class="fa-solid fa-chevron-right"></i></button>
                <?php endif; ?>
                <button class="gallery-count" type="button"><i class="fa-solid fa-expand"></i> <span data-gallery-counter>1 / <?= count($photos) ?></span></button>
            </div>
            <?php if (count($photos) > 1): ?>
                <div class="gallery-thumbs">
                    <?php foreach ($photos as $i => $photo): ?>
                        <button type="button"<?= $i === 0 ? ' class="active"' : '' ?> aria-label="Photo <?= $i + 1 ?>"><img src="<?= e($photo['thumb']) ?>" alt="" loading="lazy"></button>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</section>

<div class="container pdp-grid">
    <div class="pdp-main">
        <div class="panel pdp-specs">
            <div class="panel-head">Vehicle details</div>
            <div class="panel-body">
                <ul class="spec-list spec-grid">
                    <li><span>Make</span><span><a href="<?= e(make_url($v['make'])) ?>"><?= e(make_label($v['make'])) ?></a></span></li>
                    <li><span>Model</span><span>
                        <?php $family = model_family($v['model']); ?>
                        <?php if ($family !== ''): ?>
                            <a href="<?= e(make_url($v['make'], $family)) ?>"><?= e($v['model']) ?></a>
                        <?php else: ?>
                            <?= e($v['model']) ?>
                        <?php endif; ?>
                    </span></li>
                    <?php if (($specVal = e($v['year'] ?? '—')) !== '—'): ?><li><span>Year</span><span><?= $specVal ?></span></li><?php endif; ?>
                    <?php if (($specVal = e(nice_label($v['body_type']) ?: '—')) !== '—'): ?><li><span>Body type</span><span><?= $specVal ?></span></li><?php endif; ?>
                    <?php if (($specVal = e(nice_label($v['colour'] ?? '') ?: '—')) !== '—'): ?><li><span>Colour</span><span><?= $specVal ?></span></li><?php endif; ?>
                    <li><span>Category</span><span><?= e(category_label($v['category'])) ?></span></li>
                    <?php if ((int) $v['mileage'] > 0): ?><li><span>Mileage</span><span><?= e(format_km($v['mileage'])) ?></span></li><?php endif; ?>
                    <?php if (($specVal = e(nice_label($v['fuel_type']) ?: '—')) !== '—'): ?><li><span>Fuel</span><span><?= $specVal ?></span></li><?php endif; ?>
                    <?php if (($specVal = e(nice_label($v['transmission']) ?: '—')) !== '—'): ?><li><span>Transmission</span><span><?= $specVal ?></span></li><?php endif; ?>
                    <?php if (($specVal = e(nice_label($v['vehicle_condition']) ?: '—')) !== '—'): ?><li><span>Condition</span><span><?= $specVal ?></span></li><?php endif; ?>
                    <?php if (is_admin()): ?><li><span>Stock code</span><span><?= e($v['stock_code'] ?? '—') ?></span></li><?php endif; ?>
                    <?php $vin = vin_visible_to_visitor() ? vehicle_vin((int) $v['id']) : ''; ?>
                    <li><span>VIN</span><span><?php if ($vin !== ''): ?><strong><?= e($vin) ?></strong> <span class="help">(shown to verified buyers only)</span>
                        <?php else: ?>Not displayed online <span class="help">· <a href="<?= url('vin-policy.php') ?>">why</a></span><?php endif; ?></span></li>
                </ul>
                <?php if ($dekra['has']): ?>
                <div class="report-row" id="report">
                    <?= report_seal($dekra) ?>
                    <div class="report-row-text">
                        <span class="report-kicker">Inspection report</span>
                        <strong><?= e($dekra['grade']) ?></strong>
                        <span class="help"><?= $dekra['meaning'] !== '' ? e($dekra['meaning']) : 'Inspected, report on file. Sold as it stands (voetstoots).' ?></span>
                        <details class="report-why">
                            <summary>See the full report at our premises, during your preview or test drive. <span>Why not on WhatsApp?</span></summary>
                            <ol>
                                <?php foreach (DEKRA_REPORT_POLICY as [$why, $text]): ?><li><strong><?= e($why) ?>:</strong> <?= e($text) ?></li><?php endforeach; ?>
                            </ol>
                            <p class="report-law-head">The law behind this policy</p>
                            <ul class="report-law">
                                <?php foreach (DEKRA_REPORT_LAW as [$act, $text]): ?><li><strong><?= e($act) ?>:</strong> <?= e($text) ?></li><?php endforeach; ?>
                            </ul>
                            <p class="help mb-0">The report is always available to view at our premises before you buy. A plain-language summary, not legal advice.</p>
                        </details>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>


        <div class="panel">
            <div class="panel-head dark">Description</div>
            <div class="panel-body prose">
                <p class="source-note"><i class="fa-solid fa-building-columns"></i> <span><strong>Where this vehicle comes from.</strong> It comes to auction from a liquidation or a bank repossession. <?= e(SITE_NAME) ?> does not buy or keep stock, so it is available only while it is advertised here.</span></p>
                <?php foreach (preg_split('/\n{2,}/', trim((string) $v['description'])) ?: [] as $paragraph): ?>
                    <?php if (trim($paragraph) !== ''): ?><p><?= nl2br(e(trim($paragraph))) ?></p><?php endif; ?>
                <?php endforeach; ?>
                <?php if ($highlights): ?>
                    <ul class="highlight-list">
                        <?php foreach ($highlights as [$label, $value]): ?>
                            <li><i class="fa-solid fa-circle-check"></i><span><strong><?= e($label) ?>:</strong> <?= e($value) ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <p class="help mt-2 mb-0"><i class="fa-solid fa-circle-info"></i> All information in this listing must be confirmed with the seller. Viewing at our Randfontein warehouse is welcome by appointment before you bid.</p>
            </div>
        </div>

        <?php
        // Sharing a lot is how most of our traffic actually travels — somebody sends it
        // to a friend, a WhatsApp group or a Facebook buy-and-sell page.
        $shareText = $title . ' on auction at ' . SITE_NAME;
        // Bring a buyer: a bidder's shares carry their code, so a buyer they send is credited to them.
        $shareUrl = $page_canonical;
        if (referrals_on() && ($sharer = current_user()) && ($sharer['role'] ?? '') === 'bidder') {
            $shareUrl .= (str_contains($shareUrl, '?') ? '&' : '?') . 'ref=' . rawurlencode(referral_code_for((int) $sharer['id']));
        }
        ?>
        <div class="share-row">
            <span class="share-label"><i class="fa-solid fa-share-nodes"></i> Send this lot to someone</span>
            <a class="share-btn share-whatsapp" target="_blank" rel="noopener"
               href="https://wa.me/?text=<?= rawurlencode($shareText . ' — ' . $shareUrl) ?>">
                <i class="fa-brands fa-whatsapp"></i> WhatsApp
            </a>
            <a class="share-btn share-facebook" target="_blank" rel="noopener"
               href="https://www.facebook.com/sharer/sharer.php?u=<?= rawurlencode($shareUrl) ?>">
                <i class="fa-brands fa-facebook-f"></i> Facebook
            </a>
            <a class="share-btn" href="mailto:?subject=<?= rawurlencode($shareText) ?>&amp;body=<?= rawurlencode($shareText . "\n\n" . $shareUrl) ?>">
                <i class="fa-solid fa-envelope"></i> Email
            </a>
            <button class="share-btn" type="button" data-copy="<?= e($shareUrl) ?>">
                <i class="fa-solid fa-link"></i> Copy link
            </button>
            <?php if (referrals_on()): ?>
                <a class="share-earn" href="<?= url('refer.php') ?>"><i class="fa-solid fa-gift"></i> Earn <?= e(referral_reward()) ?> for every buyer you bring</a>
            <?php endif; ?>
        </div>

        <?php if ($bidHistory && ($state !== 'sold' || sold_prices_visible())): ?>
            <div class="panel">
                <div class="panel-head dark"><span>Bid history</span><span><span data-bid-count><?= (int) $v['bid_count'] ?></span> bids</span></div>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Bidder</th><th>Amount</th><th>Counts</th><th>Time</th></tr></thead>
                        <tbody>
                            <?php
                            // Every bidder shows the same way — first name, surname initial and town — to
                            // everyone, admins included, so no bid looks different from another.
                            ?>
                            <?php foreach ($bidHistory as $i => $bid): ?>
                                <?php
                                $assisted = ($bid['bid_mode'] ?? '') === 'assisted';
                                // Bidders we bid for are vetted by the office, so they count like anyone paid up.
                                $counts = !empty($bid['deposit_paid_at']) || $assisted;
                                ?>
                                <tr>
                                    <td>
                                        <?php if ((int) $bid['user_id'] === $uid): ?>
                                            <strong>You</strong>
                                        <?php else: [$bidName, $bidMore] = array_pad(explode(' · ', bidder_public_label($bid), 2), 2, ''); ?>
                                            <strong class="bh-name"><?= e($bidName) ?></strong>
                                            <?php if ($bidMore !== ''): ?><span class="bh-more"><?= e($bidMore) ?></span><?php endif; ?>
                                        <?php endif; ?>
                                        <?= $i === 0 ? ' <span class="status-tag green">Highest</span>' : '' ?>
                                    </td>
                                    <td><strong><?= e(format_rand($bid['amount'])) ?></strong></td>
                                    <td>
                                        <?php if ($counts): ?>
                                            <span class="status-tag green" title="Registration paid — this bid can take the lot">Verified</span>
                                        <?php else: ?>
                                            <span class="status-tag red" title="Registration not paid, so this bid falls away when the lot closes">Not paid</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= e(format_datetime($bid['created_at'], 'j M Y, H:i:s')) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <p class="help" style="padding:.6rem 1.1rem;margin:0">Only a verified bidder's money can take the
                       lot. When it closes, the hammer falls on the highest verified bid — the rest fall away.</p>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <aside class="pdp-side">
        <?php if ($state === 'sold'): $soldVia = sold_via($v); ?>
            <div class="sold-banner">
                <i class="fa-solid <?= e($soldVia['icon']) ?>"></i>
                <div>
                    <strong><?= e(strtoupper($soldVia['label'])) ?><?= $v['sold_price'] !== null && sold_prices_visible() ? ' &middot; ' . e(format_rand($v['sold_price'])) : '' ?></strong>
                    <span><?= $v['sold_at'] ? e(format_datetime($v['sold_at'], 'j F Y')) : 'This lot is no longer available' ?>
                        &middot; <a href="<?= url('sold.php', ['via' => $soldVia['key']]) ?>" style="color:var(--accent)">see other lots sold this way</a></span>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($state === 'sold' && function_exists('vehicle_alert_save')):
            // Missed this one? One tap and they hear about the next one like it (vehicle alerts).
            $soldFor = (float) ($v['sold_price'] ?? 0) ?: (float) ($v['current_bid'] ?? 0);
            $alertBudget = '';
            foreach (ALERT_BUDGETS as $alertStep) {
                if ($soldFor > 0 && $soldFor <= $alertStep) { $alertBudget = $alertStep; break; }
            }
            $alert_defaults = ['make' => (string) $v['make'], 'model' => strtok(trim((string) $v['model']), ' ') ?: '', 'category' => (string) $v['category'], 'max_price' => $alertBudget];
            $alert_heading = 'Missed this one?';
            $alert_intro = 'Tell us where to send it and we will email you as soon as a similar one comes in. Change anything below to widen the search.';
            $alert_button = 'Tell me when a similar one comes in';
            include APP_ROOT . '/includes/alert-form.php';
        endif; ?>

        <div class="panel" data-bid-panel="<?= (int) $v['id'] ?>" data-has-bid="<?= $userHasBid ? '1' : '0' ?>">
            <div class="panel-head<?= $state === 'closing' ? ' dark' : '' ?>">
                <?php if ($open): ?>
                    <span><i class="fa-regular fa-clock"></i> <span class="countdown" data-ends="<?= e($live['ends_at']) ?>" data-ends-for="<?= (int) $v['id'] ?>"><?= e(time_left_label($v['auction_ends_at'])) ?></span></span>
                <?php else: ?>
                    <span><i class="fa-solid <?= $badgeIcon ?>"></i> <?= e($badgeLabel) ?></span>
                <?php endif; ?>
                <span title="Bids placed"><i class="fa-solid fa-gavel"></i> <span data-bid-count><?= (int) $v['bid_count'] ?></span></span>
            </div>
            <div class="panel-body">
                <?php if ($state === 'sold'): ?>
                    <div class="bid-box">
                        <small><?= e($soldVia['label']) ?></small>
                        <div class="bid-amount"><?= sold_prices_visible() ? e(format_rand($v['sold_price'])) : 'SOLD' ?></div>
                        <div class="increment"><?= e(format_datetime($v['sold_at'])) ?></div>
                    </div>
                    <p class="mt-2 mb-0"><?= e($soldVia['note']) ?>
                       <a class="view-all" href="<?= url('inventory.php', ['category' => $v['category']]) ?>">See similar stock</a></p>
                    <?php if ($userHasBid): ?>
                        <a class="btn btn-outline btn-block mt-2" href="<?= url('testimonials.php', ['vehicle' => $v['slug']]) ?>#write"><i class="fa-solid fa-star"></i> Write a review</a>
                    <?php endif; ?>
                <?php elseif ($state === 'withdrawn'): ?>
                    <p class="mb-0">This unit has been withdrawn from auction. Contact our sales team for details.</p>
                <?php else: ?>
                    <?php $lastBid = last_bid_info((int) $v['id'], $uid); ?>
                    <div class="bid-live" data-bid-live>
                        <div class="bid-now">
                            <small><?= $open ? ($live['current_bid'] === null ? 'Opening bid' : 'Current bid') : ($live['current_bid'] === null ? 'Opening bid' : 'Final bid') ?></small>
                            <div class="bid-amount big<?= $live['current_bid'] === null ? ' muted' : '' ?>" data-current-bid data-opening="<?= e(format_rand($v['starting_bid'])) ?>"><?= e($live['current_bid_fmt'] ?? format_rand($v['starting_bid'])) ?></div>
                            <div class="bid-last" data-last-bid data-at="<?= e($lastBid['at'] ?? '') ?>" data-by="<?= e($lastBid['by'] ?? '') ?>">
                                <?= $lastBid ? '<i class="fa-solid fa-gavel"></i> Last bid by ' . e($lastBid['by']) : 'No bids yet — be the first' ?>
                            </div>
                        </div>
                        <div class="bid-steps"<?= $open ? '' : ' hidden' ?>>
                            <div><small>Your next bid</small><strong data-next-bid><?= e($live['next_bid_fmt']) ?></strong></div>
                            <div><small>Bid increment</small><strong>+<span data-increment><?= e($live['increment_fmt']) ?></span></strong></div>
                            <div><small>Bids so far</small><strong data-bid-count><?= (int) $v['bid_count'] ?></strong></div>
                        </div>
                    </div>
                    <?php if ($verifiedBid !== null && $live['current_bid'] !== null && $verifiedBid['amount'] < (float) $live['current_bid']): ?>
                        <p class="reserve-hint"><b>Highest verified bid:</b>
                           <?= e(format_rand($verifiedBid['amount'])) ?>. The bids above it are from bidders whose
                           registration is not paid, so they fall away when the lot closes.</p>
                    <?php endif; ?>
                    <?php if ($open): ?>
                    <div class="reserve-bar<?= $live['reserve_met'] ? ' met' : '' ?>">
                        <div class="reserve-fill" style="width:<?= $live['reserve_met'] ? 100 : $live['reserve_progress'] ?>%"></div>
                        <span class="reserve-label"><?= $live['current_bid'] === null ? 'No bids yet' : ($live['reserve_met'] ? 'Reserve met' : 'Keep bidding') ?></span>
                    </div>
                    <p class="reserve-hint"><b>Hint:</b> you can raise your own bid until the bar turns green.</p>
                    <?php endif; ?>

                    <?php if ($open && $user && !$youAreVerified): ?>
                        <div class="callout callout-warn mt-2">
                            <div class="callout-icon"><i class="fa-solid fa-triangle-exclamation"></i></div>
                            <div>
                                <h3>Your bid will not count yet</h3>
                                <p>Bid away — but a bid only takes the lot once your registration deposit of
                                   <strong><?= e(format_rand(registration_deposit($v))) ?></strong> is with us. Pay it before this
                                   lot closes <strong><?= e(format_datetime($v['auction_ends_at'])) ?></strong>, or the
                                   hammer falls on the highest bid behind yours.</p>
                                <a class="btn btn-dark btn-sm mt-1" href="<?= url('bidder-number.php') ?>">
                                    <i class="fa-solid fa-id-card"></i> Get your bidder number
                                </a>
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php if ($open && $user): ?>
                        <form class="bid-form" method="post" action="<?= e(vehicle_url($v)) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="bid">
                            <label class="field-label" for="bidAmount">Your bid</label>
                            <div class="bid-input"><span>R</span><input class="input" id="bidAmount" name="amount" type="number" inputmode="numeric" min="<?= (int) $live['next_bid'] ?>" step="1" value="<?= (int) $live['next_bid'] ?>" required></div>
                            <div class="quick-bids">
                                <?php foreach ([0 => 'Minimum', 1 => 'Step up', 4 => 'Big jump'] as $steps => $label): ?>
                                    <button type="button" data-quick="<?= $steps ?>" data-value="<?= (int) ($live['next_bid'] + $steps * $live['increment']) ?>"<?= $steps === 0 ? ' class="is-picked"' : '' ?>>
                                        <span class="qb-amount"><?= e(format_rand($live['next_bid'] + $steps * $live['increment'])) ?></span>
                                        <span class="qb-label"><?= e($label) ?></span>
                                    </button>
                                <?php endforeach; ?>
                            </div>
                            <button class="btn btn-accent btn-block btn-lg bid-submit" type="submit"><i class="fa-solid fa-gavel"></i> Bid <span data-bid-btn-amount><?= e($live['next_bid_fmt']) ?></span></button>
                        </form>
                        <div data-bid-status hidden></div>
                        <!-- Phones: the last bid and increment stay on screen while scrolling the lot. -->
                        <div class="bid-dock" data-bid-dock>
                            <div class="bid-dock-figures">
                                <span><small>Last bid</small><strong data-current-bid><?= e($live['current_bid_fmt'] ?? 'None') ?></strong></span>
                                <span><small>Increment</small><strong data-increment><?= e($live['increment_fmt']) ?></strong></span>
                            </div>
                            <a class="btn btn-accent" href="#bidAmount"><i class="fa-solid fa-gavel"></i> Bid <span data-next-bid><?= e($live['next_bid_fmt']) ?></span></a>
                        </div>
                        <p class="help mt-1 mb-0" data-closed-note hidden>Bidding on this lot has closed.</p>
                    <?php elseif ($open): ?>
                        <p class="text-center mt-2">Register and you can bid on this lot straight away. To take it home
                           you also need your registration deposit in before the lot closes. It is refunded in full if you do not buy.</p>
                        <div class="form-grid">
                            <a class="btn btn-dark" href="<?= url('login.php', ['redirect' => vehicle_url($v)]) ?>">Login</a>
                            <a class="btn btn-outline" href="<?= url('register.php', ['redirect' => vehicle_url($v)]) ?>">Register to bid</a>
                        </div>
                    <?php elseif (in_array($state, ['upcoming', 'coming_soon'], true)): ?>
                        <p class="mt-2 mb-0"><strong>Bidding opens <?= e(format_datetime($v['auction_starts_at'])) ?>.</strong> Tap Watch to keep this unit on your list.</p>
                    <?php else: ?>
                        <p class="mt-2 mb-0"><strong>Bidding has closed.</strong> The highest bid is subject to seller approval — contact us if you are still interested.</p>
                    <?php endif; ?>

                    <div class="pdp-tools"><span>Work it out:</span>
                        <button class="btn btn-outline btn-sm" type="button" data-modal-open="calcModal"><i class="fa-solid fa-calculator"></i> Total cost</button>
                        <button class="btn btn-outline btn-sm" type="button" data-modal-open="financeModal"><i class="fa-solid fa-coins"></i> Monthly</button>
                        <button class="btn btn-outline btn-sm" type="button" data-modal-open="deliveryModal"><i class="fa-solid fa-truck-fast"></i> Delivery</button></div>
                    <hr class="divider">
                    <ul class="spec-list">
                        <?php if ($v['event_slug']): ?><li><span>Auction</span><span><a href="<?= url('auction.php', ['slug' => $v['event_slug']]) ?>"><?= e($v['event_title']) ?></a></span></li><?php endif; ?>
                        <li><span><?= $open ? 'Closes' : 'Closed' ?></span><span data-ends-text><?= e(format_datetime($v['auction_ends_at'])) ?></span></li>
                        <li><span>Location</span><span>Online &middot; <?= e($v['location']) ?></span></li>
                        <li><span>Viewing</span><span><?= e(VIEWING_DAY_LABEL) ?> · <strong>registered bidders only</strong></span></li>
                        <?php if ($canPreAuction): ?><li><span>Cash Deal / finance</span><span>Test drive at our head office or on delivery, once you have your Buyer&rsquo;s Code</span></li><?php endif; ?>
                        <li><span>Bids placed</span><span data-bid-count><?= (int) $v['bid_count'] ?></span></li>
                    </ul>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($canPreAuction): ?>
            <?php
            [$offerHeading, $offerCopy] = match ($offer['reason']) {
                'before' => ['Bidding has not opened yet — buy it now',
                    'Bidding opens ' . format_datetime($v['auction_starts_at']) . '. Until then you can take this lot off the auction at its opening bid of ' . format_rand($offer['price']) . '.'],
                'unsold' => ['Closed without a bid — still for sale',
                    'This lot closed without a single bid, so it is still available at ' . format_rand($offer['price']) . '. Ask us and we will arrange it.'],
                'reserve' => ['Closed below the reserve — make it yours',
                    'Bidding closed at ' . format_rand($offer['price']) . ' without meeting the reserve. You can still buy it at that figure, subject to the seller agreeing.'],
                'unverified' => ['Closed without a paid-up bidder — still for sale',
                    'Bidding reached ' . format_rand($offer['price']) . ', but the bidders at the top had not paid their registration, so the hammer could not fall. A registered bidder can still take it at that figure.'],
                default => $open
                    ? ['Prefer to settle it now?',
                       'This vehicle is on auction, and bidding is how most buyers get the best price. If you would rather not wait for the auction, you can also buy it at its opening bid of ' . format_rand($offer['price']) . ' while it has no bids.']
                    : ['No auction date yet — you can buy it now',
                       'This vehicle has not gone on auction yet, so you can buy it now at ' . format_rand($offer['price']) . ' instead of waiting for its auction date.'],
            };
            ?>
            <?php // Live lots: bidding leads and Cash Deal is simply one of the options. Lots without an
                  // auction date yet: Cash Deal leads. ?>
            <div class="buy-options<?= $open ? ' is-live' : '' ?>">
                <div class="buy-options-head">
                    <small>Your options</small>
                    <?php if (!$open): ?>
                        <strong><?= e(format_rand($offer['price'])) ?></strong>
                        <span>Cash Deal price</span>
                    <?php endif; ?>
                </div>
                <?php if ($open): ?>
                    <a class="buy-choice is-primary" href="<?= $user ? '#bidAmount' : e(url('login.php', ['redirect' => vehicle_url($v)])) ?>">
                        <i class="fa-solid fa-gavel"></i>
                        <span><strong>Place a bid</strong><small>Bidding from <?= e($live['next_bid_fmt']) ?></small></span>
                    </a>
                <?php else: ?>
                    <a class="buy-choice is-primary" href="<?= e(url('pre-auction.php', ['vehicle' => $v['slug']])) ?>#reserve">
                        <i class="fa-solid fa-bolt"></i>
                        <span><strong>Cash Deal</strong><small>At <?= e(format_rand($offer['price'])) ?> — a bargain, no bidding war</small></span>
                    </a>
                <?php endif; ?>
                <a class="buy-choice" href="<?= e(url('in-house-finance.php', ['vehicle' => $v['slug']])) ?>#apply">
                    <i class="fa-solid fa-hand-holding-dollar"></i>
                    <span><strong>Request a finance quote</strong><small>In-house finance, no bank, no credit check</small></span>
                </a>
                <?php if ($open): ?>
                    <a class="buy-choice" href="<?= e(url('pre-auction.php', ['vehicle' => $v['slug']])) ?>#reserve">
                        <i class="fa-solid fa-tag"></i>
                        <span><strong>Cash Deal</strong><small>At <?= e(format_rand($offer['price'])) ?>, while it has no bids — no bidding war</small></span>
                    </a>
                <?php endif; ?>
            </div>

            <div class="panel">
                <div class="panel-head"><?= e($offerHeading) ?></div>
                <div class="panel-body stack">
                    <?php if (!($open && $offer['reason'] === 'nobids')): // live lot: the two points below say it all ?><p class="mb-0"><?= e($offerCopy) ?></p><?php endif; ?>
                    <ul class="offer-points">
                        <li><i class="fa-solid fa-tag"></i> <span><strong>Cash Deal at <?= e(format_rand($offer['price'])) ?></strong> — commitment from <?= e(format_rand(buynow_money((float) $offer['price'], buynow_range()[0]))) ?> (<?= buynow_range()[0] ?>%), comes off the price. The rest only if you buy after your test drive.</span></li>
                        <li><i class="fa-solid fa-hand-holding-dollar"></i> <span><strong>Or in-house finance</strong> — no bank, no credit check.</span></li>
                    </ul>
                    <div class="pdp-tools">
                        <a class="btn btn-outline btn-sm" href="<?= url('pre-auction.php', ['vehicle' => $v['slug']]) ?>"><i class="fa-solid fa-circle-info"></i> How Cash Deal works</a>
                        <a class="btn btn-outline btn-sm" href="<?= url('in-house-finance.php', ['vehicle' => $v['slug']]) ?>"><i class="fa-solid fa-handshake"></i> Do I qualify for finance?</a></div>
                </div>
            </div>
        <?php endif; ?>

        <?php $priceHint = sold_price_hint($v); if ($priceHint && !in_array($state, ['sold'], true)): ?>
            <div class="panel price-hint">
                <div class="panel-body">
                    <strong><i class="fa-solid fa-chart-simple"></i> What similar ones sold for</strong>
                    <p class="mb-0"><?= (int) $priceHint['count'] ?> <?= e($priceHint['name']) ?> sold through us in the last two years:
                        <b><?= e(format_rand($priceHint['low'])) ?> – <?= e(format_rand($priceHint['high'])) ?></b>, average <b><?= e(format_rand(round($priceHint['avg'], -3))) ?></b>.
                        <a href="<?= e($priceHint['link']) ?>">See the price guide</a></p>
                </div>
            </div>
        <?php endif; ?>

        <?php $canFollow = lot_followers_ready() && in_array($state, ['live', 'closing', 'upcoming', 'coming_soon'], true); $me = current_user(); ?>
        <div class="panel pdp-talk" id="lot-updates">
            <div class="panel-head green"><span><i class="fa-solid fa-headset"></i> Talk to us about this unit</span></div>
            <div class="panel-body stack">
                <p class="mb-0 help">Our sales team answers questions and books viewings at our auction warehouse in Randfontein.</p>
                <div class="pdp-talk-btns">
                    <a class="btn btn-brand" href="tel:<?= e(COMPANY_PHONE_INTL) ?>"><i class="fa-solid fa-phone"></i> Call</a>
                    <a class="btn btn-whatsapp" href="<?= e(whatsapp_url('Hi ' . SITE_NAME . ', I am interested in ' . $title . ' — ' . absolute_url('vehicle.php') . '?slug=' . rawurlencode($v['slug']))) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> WhatsApp</a>
                    <button class="btn btn-outline" type="button" data-modal-open="questionModal"><i class="fa-solid fa-envelope"></i> Ask / book a viewing</button>
                    <?php if (!$canPreAuction): ?><a class="btn btn-outline" href="<?= url('in-house-finance.php', ['vehicle' => $v['slug']]) ?>"><i class="fa-solid fa-handshake"></i> Finance it</a><?php endif; ?>
                </div>
                <?php if ($canFollow): ?>
                    <?php if (!empty($_SESSION['followed'][(int) $v['id']])): ?>
                        <p class="mb-0"><i class="fa-brands fa-whatsapp"></i> <strong>You'll get WhatsApp updates on this vehicle.</strong> <span class="help">We message you before it closes. Reply STOP any time.</span></p>
                    <?php else: ?>
                        <details class="pdp-follow">
                            <summary><i class="fa-brands fa-whatsapp"></i> Keep me posted on WhatsApp before it closes</summary>
                            <p class="help">With the latest bid. No account needed.</p>
                            <form method="post" action="<?= url('lot-follow.php') ?>" class="lot-updates-form">
                                <?= csrf_field() ?><?= honeypot_field() ?>
                                <input type="hidden" name="vehicle_id" value="<?= (int) $v['id'] ?>">
                                <input class="input" name="name" placeholder="Your name" autocomplete="name" required value="<?= e($me ? trim($me['first_name'] . ' ' . $me['last_name']) : '') ?>" aria-label="Your name">
                                <input class="input" name="phone" type="tel" placeholder="WhatsApp number" autocomplete="tel" required value="<?= e((string) ($me['phone'] ?? '')) ?>" aria-label="WhatsApp number">
                                <button class="btn btn-whatsapp" type="submit"><i class="fa-brands fa-whatsapp"></i> Keep me posted</button>
                            </form>
                        </details>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </aside>
</div>

<?php if (in_array($state, ['sold', 'withdrawn'], true) === false && ($open || $canPreAuction)): // phones: the next step is always one tap away ?>
    <div class="pdp-bar">
        <?php $barBid = (float) ($live['current_bid'] ?? 0) > 0; ?>
        <div class="pdp-bar-price"><small><?= $open ? ($barBid ? 'Current bid' : 'Opening bid') : 'Cash Deal price' ?></small>
            <strong><?= e($open ? ($barBid ? $live['current_bid_fmt'] : format_rand($v['starting_bid'])) : format_rand($offer['price'])) ?></strong></div>
        <?php if ($open): ?><a class="btn btn-brand" href="<?= $user ? '#bidAmount' : e(url('login.php', ['redirect' => vehicle_url($v)])) ?>"><i class="fa-solid fa-gavel"></i> Bid <?= e($live['next_bid_fmt']) ?></a><?php endif; ?>
        <?php if ($canPreAuction): ?><a class="btn <?= $open ? 'btn-outline' : 'btn-brand' ?>" href="<?= e(url('pre-auction.php', ['vehicle' => $v['slug']])) ?>#reserve"><i class="fa-solid fa-tag"></i> Cash Deal</a><?php endif; ?>
    </div>
<?php endif; ?>

<?php if ($related): ?>
<section class="section section-alt">
    <div class="container">
        <div class="section-head">
            <div><h2>Similar lots</h2><p>More <?= e(strtolower(category_label($v['category']))) ?> closing on auction.</p></div>
            <a class="view-all" href="<?= url('inventory.php', ['category' => $v['category']]) ?>">View all</a>
        </div>
        <div class="carousel-wrap">
            <button class="carousel-btn prev" type="button" aria-label="Scroll back"><i class="fa-solid fa-chevron-left"></i></button>
            <div class="carousel">
                <?php $v_current = $v; foreach ($related as $v_related) { $v = $v_related; include __DIR__ . '/includes/vehicle-card.php'; } $v = $v_current; ?>
            </div>
            <button class="carousel-btn next" type="button" aria-label="Scroll forward"><i class="fa-solid fa-chevron-right"></i></button>
        </div>
    </div>
</section>
<?php endif; ?>

<div class="modal" id="calcModal" hidden>
    <div class="modal-box" role="dialog" aria-modal="true" aria-labelledby="calcTitle">
        <div class="modal-head"><span id="calcTitle"><i class="fa-solid fa-calculator"></i> Auction calculator</span><button class="modal-close" type="button" data-modal-close aria-label="Close">&times;</button></div>
        <div class="modal-body">
            <?php
            $calc_bid = (int) $live['next_bid'];
            $calc_intro = 'Estimate the invoice total for a winning bid.';
            require __DIR__ . '/includes/auction-calculator.php';
            ?>
        </div>
        <div class="modal-foot"><button class="btn btn-outline" type="button" data-modal-close>Close</button></div>
    </div>
</div>

<div class="modal" id="deliveryModal" hidden>
    <div class="modal-box" role="dialog" aria-modal="true" aria-labelledby="deliveryCalcTitle">
        <div class="modal-head"><span id="deliveryCalcTitle"><i class="fa-solid fa-truck-fast"></i> Delivery cost</span><button class="modal-close" type="button" data-modal-close aria-label="Close">&times;</button></div>
        <div class="modal-body">
            <p class="mb-0"><strong>Free delivery anywhere in South Africa</strong> — to your home, workplace or nearest police station. Or view and collect at our Randfontein warehouse.</p>
        </div>
        <div class="modal-foot"><button class="btn btn-outline" type="button" data-modal-close>Close</button></div>
    </div>
</div>

<div class="modal" id="financeModal" hidden>
    <div class="modal-box" role="dialog" aria-modal="true" aria-labelledby="financeCalcTitle">
        <div class="modal-head"><span id="financeCalcTitle"><i class="fa-solid fa-coins"></i> Monthly instalment</span><button class="modal-close" type="button" data-modal-close aria-label="Close">&times;</button></div>
        <div class="modal-body">
            <?php
            $calc_price   = $canPreAuction ? (float) $v['starting_bid'] : (float) ($v['current_bid'] ?? $v['starting_bid']);
            $calc_label   = $canPreAuction ? 'Cash Deal price' : 'Your bid';
            $calc_lot     = $title;
            $calc_compact = true;
            require __DIR__ . '/includes/finance-calculator.php';
            ?>
        </div>
        <div class="modal-foot">
            <a class="btn btn-brand" href="<?= url('in-house-finance.php', ['vehicle' => $v['slug']]) ?>"><i class="fa-solid fa-handshake"></i> Finance it through us</a>
            <button class="btn btn-outline" type="button" data-modal-close>Close</button>
        </div>
    </div>
</div>

<?php
if ($canPreAuction) {
    $preAuctionPrice = format_rand($offer['price']);
    $enquiryModal('preAuctionModal', 'pre_auction', 'Cash Deal at ' . $preAuctionPrice,
        "Buy the {$title} now at {$preAuctionPrice}, instead of waiting for the auction. Our sales team will confirm the lot is still available and finalise the sale.",
        'Cash Deal',
        "I would like to Cash Deal: {$title} at {$preAuctionPrice}.");
}
$enquiryModal('questionModal', 'question', 'Ask about this unit', 'Send your question or preferred viewing time and we will get back to you.', 'Send message', "I have a question about {$title}.");
?>

<div class="lightbox" id="lightbox" hidden>
    <div class="lb-top"><span class="lb-counter"></span><button class="lb-close" type="button" aria-label="Close gallery">&times;</button></div>
    <button class="lb-arrow prev" type="button" aria-label="Previous photo"><i class="fa-solid fa-chevron-left"></i></button>
    <div class="lb-stage"><img src="" alt="<?= e($title) ?>"></div>
    <button class="lb-arrow next" type="button" aria-label="Next photo"><i class="fa-solid fa-chevron-right"></i></button>
    <div class="lb-thumbs"></div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
