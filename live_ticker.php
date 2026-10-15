<?php
// ============================================================
// live_ticker.php — site-wide live ticker (include on every page)
// A fixed black rectangular bar pinned above the nav, visible on
// all screen sizes and while scrolling. Shows live bid leaders,
// recently sold vehicles, and announcements. Refreshes itself.
//
// Usage:  include 'live_ticker.php';  (near the top of a page's body)
//   (public pages get it automatically via footer.php)
// ============================================================

if (!isset($pdo)) {
    require_once __DIR__ . '/config.php';
}
require_once __DIR__ . '/get_ticker.php';

$__tickerItems = buildTickerItems($pdo);

/** Render one ticker item with a type icon. */
function tickerItemHtml(array $it): string {
    $icon = match ($it['type'] ?? 'news') {
        'lead' => '<i class="fas fa-gavel" style="color:#ff6b6b;"></i>',
        'sold' => '<i class="fas fa-check-circle" style="color:#4be07a;"></i>',
        default => '<i class="fas fa-bullhorn" style="color:#ffd54f;"></i>',
    };
    return '<span class="mom-ticker-item">' . $icon . ' ' . htmlspecialchars($it['text'], ENT_QUOTES, 'UTF-8') . '</span>';
}

$__trackHtml = '';
foreach ($__tickerItems as $__it) {
    $__trackHtml .= tickerItemHtml($__it);
}
$__initialCount = count($__tickerItems);
?>

<div class="mom-ticker" id="momTicker" role="marquee" aria-label="Live auction ticker">
    <div class="mom-ticker-label"><span class="pulse"></span><span class="txt">Live</span></div>
    <div class="mom-ticker-viewport">
        <div class="mom-ticker-track" id="momTickerTrack"><?= $__trackHtml . $__trackHtml ?></div>
    </div>
</div>

<script>
(function () {
    var track = document.getElementById('momTickerTrack');
    if (!track) return;

    function iconFor(type) {
        if (type === 'lead') return '<i class="fas fa-gavel" style="color:#ff6b6b;"></i> ';
        if (type === 'sold') return '<i class="fas fa-check-circle" style="color:#4be07a;"></i> ';
        return '<i class="fas fa-bullhorn" style="color:#ffd54f;"></i> ';
    }
    function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }

    function setDuration(count) {
        // ~5s of travel per item, minimum 30s
        track.style.animationDuration = Math.max(30, count * 5) + 's';
    }

    function render(items) {
        if (!items || !items.length) return;
        var html = items.map(function (it) {
            return '<span class="mom-ticker-item">' + iconFor(it.type) + esc(it.text) + '</span>';
        }).join('');
        track.innerHTML = html + html; // duplicate for a seamless loop
        setDuration(items.length);
    }

    function refresh() {
        fetch('get_ticker.php', { cache: 'no-store' })
            .then(function (r) { return r.json(); })
            .then(function (d) { if (d && d.success) render(d.items); })
            .catch(function () { /* keep current content on error */ });
    }

    // Initial duration from the server-rendered items
    setDuration(<?= (int)$__initialCount ?>);
    // Skip the refresh while the tab is in the background — it is a
    // decorative marquee, not worth a visitor's mobile data when nobody
    // is looking at it.
    setInterval(function () {
        if (!document.hidden) refresh();
    }, 25000);
})();
</script>
