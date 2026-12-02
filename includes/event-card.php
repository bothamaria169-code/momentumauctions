<?php
/**
 * Auction event card (yellow header, after GoBid's live auction cards).
 * Expects $event (a row from auction_events_with_stats()).
 */
$event_close = $event['next_close'] ?: ($event['last_close'] ?: $event['ends_at']);
$event_categories = array_filter(explode(',', (string) $event['categories']));
$event_open = (int) $event['open_lots'] > 0;
?>
<article class="event-card">
    <div class="event-head">
        <span><i class="fa-regular fa-calendar"></i> <?= e(format_datetime($event_close, 'D, j M Y')) ?></span>
        <span><?= e(format_datetime($event_close, 'H:i')) ?></span>
    </div>
    <h3 class="event-title"><?= e($event['title']) ?></h3>
    <div class="event-body">
        <div class="event-cover">
            <img src="<?= e(media($event['cover'])) ?>" alt="" loading="lazy">
            <span class="event-tag"><?= $event_open ? 'Bidding open' : 'Closed' ?></span>
        </div>
        <ul class="event-facts">
            <li><i class="fa-solid fa-layer-group"></i> <?= (int) $event['lot_count'] ?> lots</li>
            <li><i class="fa-solid fa-location-dot"></i> Online &middot; Randfontein</li>
            <li><i class="fa-solid fa-truck"></i> <?= e(implode(', ', array_map('category_label', $event_categories))) ?></li>
            <li><i class="fa-solid fa-gavel"></i> Timed &middot; <?= (int) $event['total_bids'] ?> bids</li>
            <?php if ($event_open && $event['next_close']): ?>
                <li><i class="fa-regular fa-clock"></i> <span class="countdown" data-ends="<?= e(iso_datetime($event['next_close'])) ?>"><?= e(time_left_label($event['next_close'])) ?></span></li>
            <?php endif; ?>
        </ul>
    </div>
    <p class="event-note">Lots close <?= max(1, intdiv((int) $event['lot_interval_seconds'], 60)) ?> minutes apart from <?= e(format_datetime($event['ends_at'], 'j M, H:i')) ?>. Pre-bidding is open now.</p>
    <div class="event-foot">
        <a class="btn btn-outline btn-block" href="<?= e(event_url($event)) ?>">View catalogue</a>
    </div>
</article>
