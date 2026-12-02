<?php
/**
 * "Recent winners": who won what on auction lately — first name, surname initial and town,
 * never a full name, a bidder number or (unless sold prices are public) the price. It shows
 * new visitors that people really do win here. Optional: $winners_heading.
 */
// This week's winners first; in a quiet week, the latest ones from the last two months.
$winners = recent_winners(12, 7);
$winners_week = (bool) $winners;
$winners = $winners ?: recent_winners(8);
if (!$winners) {
    return;
}
$winner_quotes = winner_quotes();
?>
<section class="section section-tight winners-band">
    <div class="container">
        <div class="section-head">
            <div><h2><?= e($winners_heading ?? ($winners_week ? "This week's winners" : 'Recent winners')) ?></h2><p>Congratulations to <?= $winners_week ? 'everybody who won on auction this week' : 'our latest auction winners' ?>. You could be next.</p></div>
            <a class="view-all" href="<?= url('sold.php') ?>">All sold</a>
        </div>
        <div class="winners-row">
            <?php foreach ($winners as $wi => $w): $wv = $w['vehicle']; ?>
                <a class="winner-card" href="<?= e(vehicle_url($wv)) ?>">
                    <img src="<?= e(media($wv['cover'])) ?>" alt="" loading="lazy">
                    <span class="winner-body">
                        <span class="winner-trophy"><i class="fa-solid fa-trophy"></i> <?= e($w['name']) ?></span>
                        <strong><?= e(vehicle_title($wv)) ?></strong>
                        <em class="winner-quote">“<?= e($winner_quotes[$wi % count($winner_quotes)]) ?>”</em>
                        <span class="help">Won <?= e(format_datetime($w['when'], 'j M')) ?><?= SHOW_SOLD_PRICES && $wv['sold_price'] ? ' · ' . e(format_rand((float) $wv['sold_price'])) : '' ?></span>
                    </span>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>
