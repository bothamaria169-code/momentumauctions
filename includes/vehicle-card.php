<?php
/**
 * Reusable vehicle card.
 *
 * Expects $v (array) with at least: id, item_name.
 * Optional: image_url, year, mileage, make_name, fuel_type, transmission,
 *           start_price, current_bid/highest_bid, bid_count, status,
 *           is_sold, end_time, sold_amount/final_price/sold_price.
 *
 * Optional $cardVariant: 'auction' (default) | 'sold'
 *
 * Usage:  $v = $row; include __DIR__ . '/vehicle-card.php';
 */

$v = $v ?? [];
$variant = $cardVariant ?? 'auction';

$vId    = (int)($v['id'] ?? 0);
$vName  = trim((string)($v['item_name'] ?? 'Vehicle'));
$vImg   = trim((string)($v['image_url'] ?? ''));
$vYear  = (int)($v['year'] ?? 0);
$vMake  = trim((string)($v['make_name'] ?? ''));
$vMiles = $v['mileage'] ?? null;
$vFuel  = trim((string)($v['fuel_type'] ?? ''));
$vTrans = trim((string)($v['transmission'] ?? ''));
$isSold = !empty($v['is_sold']) || $variant === 'sold';

// Price shown on the card
if ($isSold) {
    $price = $v['sold_amount'] ?? $v['final_price'] ?? $v['sold_price'] ?? $v['start_price'] ?? 0;
    $priceLabel = 'Sold For';
} else {
    $price = $v['current_bid'] ?? $v['highest_bid'] ?? $v['start_price'] ?? 0;
    $priceLabel = !empty($v['current_bid']) || !empty($v['highest_bid']) ? 'Current Bid' : 'Opening Bid';
}

$bidCount = (int)($v['bid_count'] ?? 0);

// Countdown / status
$endTs = !empty($v['end_time']) ? strtotime($v['end_time']) : 0;
$isLive = !$isSold && ($v['status'] ?? '') === 'active' && (!$endTs || $endTs > time());
$endingSoon = $isLive && $endTs && ($endTs - time()) < 86400;

// Title: avoid "2019 2019 Ford" when the year is already in the name
$displayName = ($vYear && strpos($vName, (string)$vYear) === false)
    ? $vYear . ' ' . $vName
    : $vName;

$href = 'auction.php?id=' . $vId;
?>
<article class="v-card js-reveal js-filter-item"
         data-tags="<?= htmlspecialchars(strtolower(($vMake ?: '') . ' ' . ($isSold ? 'sold' : ($isLive ? 'live' : 'closed')))) ?>"
         data-search="<?= htmlspecialchars(strtolower($displayName . ' ' . $vMake)) ?>">

    <a class="v-card-media js-img-wrap" href="<?= $href ?>" aria-label="<?= htmlspecialchars($displayName) ?>">
        <?php if ($vImg !== ''): ?>
            <img src="<?= htmlspecialchars($vImg) ?>"
                 alt="<?= htmlspecialchars($displayName) ?>"
                 loading="lazy" decoding="async" width="400" height="300">
        <?php else: ?>
            <div class="v-card-placeholder">
                <i class="fas fa-car-side"></i>
                <span>Photo coming soon</span>
            </div>
        <?php endif; ?>

        <div class="v-card-badges">
            <?php if ($isSold): ?>
                <span class="badge badge-sold"><i class="fas fa-circle-check"></i> Sold</span>
            <?php elseif ($endingSoon): ?>
                <span class="badge badge-ending"><i class="fas fa-bolt"></i> Ending Soon</span>
            <?php elseif ($isLive): ?>
                <span class="badge badge-live"><span class="dot"></span> Live</span>
            <?php endif; ?>

            <?php if ($bidCount > 0): ?>
                <span class="badge badge-count"><?= $bidCount ?> bid<?= $bidCount === 1 ? '' : 's' ?></span>
            <?php endif; ?>
        </div>
    </a>

    <div class="v-card-body">
        <?php if ($vMake !== ''): ?>
            <div class="v-card-eyebrow"><?= htmlspecialchars($vMake) ?></div>
        <?php endif; ?>

        <h3 class="v-card-title"><a href="<?= $href ?>"><?= htmlspecialchars($displayName) ?></a></h3>

        <div class="v-card-meta">
            <?php if ($vYear): ?><span><i class="fas fa-calendar"></i><?= $vYear ?></span><?php endif; ?>
            <?php if ($vMiles !== null && $vMiles !== ''): ?>
                <span><i class="fas fa-gauge-high"></i><?= number_format((float)$vMiles) ?> km</span>
            <?php endif; ?>
            <?php if ($vFuel !== ''): ?><span><i class="fas fa-gas-pump"></i><?= htmlspecialchars($vFuel) ?></span><?php endif; ?>
            <?php if ($vTrans !== ''): ?><span><i class="fas fa-gears"></i><?= htmlspecialchars($vTrans) ?></span><?php endif; ?>
        </div>

        <div class="v-card-price">
            <div>
                <div class="v-card-price-label"><?= $priceLabel ?></div>
                <div class="v-card-price-value">R<?= number_format((float)$price, 0) ?></div>
            </div>
            <?php if (!$isSold && $bidCount > 0): ?>
                <div class="v-card-bids"><?= $bidCount ?> bid<?= $bidCount === 1 ? '' : 's' ?></div>
            <?php endif; ?>
        </div>
    </div>

    <div class="v-card-foot">
        <?php if ($isLive && $endTs): ?>
            <div class="v-card-timer" data-end="<?= $endTs ?>">
                <i class="fas fa-clock"></i> —
            </div>
        <?php endif; ?>

        <a href="<?= $href ?>" class="btn btn-block<?= $isSold ? ' btn-outline' : '' ?>">
            <?php if ($isSold): ?>
                <i class="fas fa-eye"></i> View Details
            <?php elseif ($isLive): ?>
                <i class="fas fa-gavel"></i> Bid Now
            <?php else: ?>
                <i class="fas fa-eye"></i> View Vehicle
            <?php endif; ?>
        </a>
    </div>
</article>
