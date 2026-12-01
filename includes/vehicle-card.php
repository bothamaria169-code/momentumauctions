<?php
/**
 * Auction lot card.
 * Expects $v (a row from fetch_vehicles()) and optionally $watched (from watched_ids()).
 */
$card_state = auction_state($v);
[$card_badge, $card_badge_class, $card_badge_icon] = state_badge($v);
$card_open = in_array($card_state, ['live', 'closing'], true);
// Closed with no bids and still for sale: shown as a Pre-Auction vehicle, not as a closed auction.
$card_buy = $card_state === 'ended' && (int) $v['bid_count'] === 0 && pre_auction_offer($v)['can'];
if ($card_buy) {
    [$card_badge, $card_badge_class, $card_badge_icon] = ['Upcoming · Pre-Auction', 'badge-live', 'fa-tag'];
}
$card_has_bid = $v['current_bid'] !== null;
$card_watching = isset($watched[(int) $v['id']]);
$card_href = vehicle_url($v);
$card_title = vehicle_title($v);
?>
<article class="vehicle-card" data-vehicle="<?= (int) $v['id'] ?>" data-bids="<?= (int) $v['bid_count'] ?>" data-close="<?= (int) (ts($v['auction_ends_at'] ?? null) ?? 0) ?>">
    <a class="vc-media" href="<?= e($card_href) ?>" tabindex="-1" aria-hidden="true">
        <img src="<?= e(media($v['cover'])) ?>" alt="" loading="lazy" width="640" height="480">
        <span class="badge <?= $card_badge_class ?>">
            <i class="fa-solid <?= $card_badge_icon ?>"></i>
            <?php if ($card_open): ?>
                <span class="countdown" data-ends="<?= e(iso_datetime($v['auction_ends_at'])) ?>"><?= e(time_left_label($v['auction_ends_at'])) ?></span>
            <?php else: ?>
                <?= e($card_badge) ?>
            <?php endif; ?>
        </span>
        <?php if ($v['lot_number']): ?><span class="vc-lot">Lot <?= (int) $v['lot_number'] ?></span><?php endif; ?>
        <span class="vc-photos"><i class="fa-solid fa-camera"></i> <?= (int) $v['image_count'] ?></span>
        <?= report_seal(dekra_status($v)) ?>
        <?php if ($card_state === 'sold'): ?><img class="sold-sticker" src="<?= asset('img/sold-sticker.webp') ?>" alt="Sold" width="480" height="480"><?php endif; ?>
    </a>
    <div class="vc-icons">
        <span class="vc-chip" title="Bids placed"><i class="fa-solid fa-gavel"></i> <span data-bid-count><?= (int) $v['bid_count'] ?></span></span>
        <button type="button" class="watch-btn<?= $card_watching ? ' is-watching' : '' ?>" data-watch="<?= (int) $v['id'] ?>" aria-pressed="<?= $card_watching ? 'true' : 'false' ?>" title="Watch this lot">
            <i class="fa-<?= $card_watching ? 'solid' : 'regular' ?> fa-heart"></i><?php if (is_admin() || (int) $v['watch_count'] >= WATCHERS_PUBLIC_FROM): ?> <span data-watch-count><?= (int) $v['watch_count'] ?></span><?php endif; ?>
        </button>
    </div>
    <div class="vc-body">
        <a class="vc-title" href="<?= e($card_href) ?>"><?= e($card_title) ?></a>
        <div class="vc-sub">
            <?php if ($v['body_type']): ?><span><i class="fa-solid <?= category_icon($v['category']) ?>"></i> <?= e(nice_label($v['body_type'])) ?></span><?php endif; ?>
            <?php if ((int) $v['mileage'] > 0): ?><span><i class="fa-solid fa-gauge-high"></i> <?= e(format_km($v['mileage'])) ?></span><?php endif; ?>
            <?php if ($v['transmission']): ?><span><i class="fa-solid fa-gears"></i> <?= e(nice_label($v['transmission'])) ?></span><?php endif; ?>
        </div>
        <div class="vc-rows">
            <?php if ($card_state === 'sold'): $card_sold = sold_via($v); ?>
                <?php if (sold_prices_visible()): ?>
                    <div class="vc-row"><span>Sold for</span><strong class="vc-price"><?= e(format_rand($v['sold_price'])) ?></strong></div>
                <?php else: ?>
                    <div class="vc-row"><span>Status</span><strong class="vc-price">SOLD</strong></div>
                <?php endif; ?>
                <div class="vc-row">
                    <span><i class="fa-solid <?= e($card_sold['icon']) ?>"></i> <?= e($card_sold['label']) ?></span>
                    <span><?= e(format_datetime($v['sold_at'] ?? $v['auction_ends_at'])) ?></span>
                </div>
            <?php elseif ($card_buy): ?>
                <div class="vc-row"><span>Pre-Auction price</span><strong class="vc-price"><?= e(format_rand($v['starting_bid'])) ?></strong></div>
                <div class="vc-row"><span>Upcoming</span><span>Pre-auction or finance in-house — or bid next auction</span></div>
            <?php else: ?>
                <div class="vc-row">
                    <span data-bid-label><?= $card_has_bid ? 'Current bid' : 'Opening bid' ?></span>
                    <strong class="vc-price" data-current-bid><?= e(format_rand($card_has_bid ? $v['current_bid'] : $v['starting_bid'])) ?></strong>
                </div>
                <div class="vc-row"><span><?= $card_state === 'ended' ? 'Closed' : 'Closes' ?></span><span><?= e(format_datetime($v['auction_ends_at'])) ?></span></div>
            <?php endif; ?>
        </div>
        <?php // Pre-Auction is offered on the lot page itself, not pushed on every card. ?>
        <div class="vc-foot">
            <span class="chip"><i class="fa-solid fa-location-dot"></i> <?= e($v['location']) ?></span>
            <?php if ($v['stock_code'] && is_admin()): ?><span class="chip"><i class="fa-solid fa-hashtag"></i> <?= e($v['stock_code']) ?></span><?php endif; ?>
            <?php if (lot_no_reserve($v) && !in_array($card_state, ['sold', 'withdrawn'], true)): ?>
                <span class="pill pill-noreserve"><i class="fa-solid fa-bolt"></i> No reserve</span>
            <?php elseif ($card_has_bid && $card_state !== 'sold'): ?>
                <span class="pill <?= reserve_met($v) ? 'pill-met' : 'pill-reserve' ?>"><?= reserve_met($v) ? 'Reserve met' : '&#9679; On reserve' ?></span>
            <?php endif; ?>
        </div>
    </div>
</article>
