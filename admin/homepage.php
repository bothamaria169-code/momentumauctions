<?php
/**
 * Admin → Home page figures. The numbers quoted on the home page, the about page and
 * the footer.
 *
 * Stock, open lots, bids and makes are counted from the database every time a page is
 * drawn — nothing to fill in here. The two figures that reach back further than this
 * website do need a number: how many auctions the company has run and how many vehicles
 * it has sold since it started. Those are typed in once; the site then adds everything
 * it sells from here on, so the totals only ever climb.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

if (!has_tables('settings')) {
    $admin_title = 'Home page figures';
    $admin_nav = 'homepage';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Home page figures');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}

/** Only whole numbers; an empty box means "leave it to the site". */
$whole = static function (string $field): string {
    $value = preg_replace('/[^\d]/', '', (string) input($field));
    return $value === '' ? '' : (string) (int) $value;
};

if (is_post()) {
    require_csrf();
    if (input('action') === 'clear_overrides') {
        foreach (['stats_vehicles_sold_override', 'stats_auctions_override', 'stats_bidders_override'] as $name) {
            set_setting($name, '');
        }
        flash('success', 'The fixed figures were cleared — the site is counting them again.');
    } else {
        foreach (['stats_past_auctions', 'stats_past_vehicles_sold',
                  'stats_vehicles_sold_override', 'stats_auctions_override', 'stats_bidders_override'] as $name) {
            set_setting($name, $whole($name));
        }
        flash('success', 'Saved. Open the home page to see the new figures.');
    }
    redirect(url('admin/homepage.php'));
}

$stats = site_stats();
$value = static fn(string $name): string => setting($name, '');

$admin_title = 'Home page figures';
$admin_nav = 'homepage';
require APP_ROOT . '/includes/admin-header.php';
?>

<div class="admin-card">
    <h2>What the website is showing right now</h2>
    <p>These are the numbers a visitor sees on the home page this minute.</p>
    <div class="stat-cards">
        <div class="stat-card"><div class="num"><?= number_format($stats['in_stock']) ?></div><div class="label">Lots in stock</div></div>
        <div class="stat-card"><div class="num"><?= number_format($stats['open_lots']) ?></div><div class="label">Open for bids</div></div>
        <div class="stat-card"><div class="num"><?= number_format($stats['auctions_held']) ?></div><div class="label">Auctions held</div></div>
        <div class="stat-card"><div class="num"><?= number_format($stats['sold']) ?></div><div class="label">Vehicles sold</div></div>
        <div class="stat-card"><div class="num"><?= number_format($stats['bidders']) ?></div><div class="label">Registered bidders</div></div>
        <div class="stat-card"><div class="num"><?= number_format($stats['bids']) ?></div><div class="label">Bids placed</div></div>
        <div class="stat-card"><div class="num"><?= number_format($stats['makes']) ?></div><div class="label">Makes in stock</div></div>
        <div class="stat-card"><div class="num"><?= number_format($stats['years']) ?></div><div class="label">Years trading</div></div>
    </div>
</div>

<form class="admin-card" method="post">
    <?= csrf_field() ?>
    <h2>History — the part the website cannot count</h2>
    <p>The company was auctioning vehicles long before this website existed. Type those totals in once.
       Everything sold on the site from now on is added to them automatically, so you never have to come
       back and bump the number up.</p>
    <div class="form-grid">
        <div class="field">
            <label for="stats_past_auctions">Auctions held before this website</label>
            <input class="input" id="stats_past_auctions" name="stats_past_auctions" inputmode="numeric"
                   value="<?= e($value('stats_past_auctions')) ?>" placeholder="135">
            <span class="help">
                Showing <strong><?= number_format($stats['auctions_held']) ?></strong> —
                this number plus the <?= number_format($stats['events_closed']) ?> auction<?= $stats['events_closed'] === 1 ? '' : 's' ?>
                already closed on the site.
            </span>
        </div>
        <div class="field">
            <label for="stats_past_vehicles_sold">Vehicles sold before this website</label>
            <input class="input" id="stats_past_vehicles_sold" name="stats_past_vehicles_sold" inputmode="numeric"
                   value="<?= e($value('stats_past_vehicles_sold')) ?>" placeholder="25000 (Momentum since 2010)">
            <span class="help">
                Showing <strong><?= number_format($stats['sold']) ?></strong> —
                this number plus the <?= number_format($stats['sold_here']) ?> lot<?= $stats['sold_here'] === 1 ? '' : 's' ?>
                marked sold on the site.
            </span>
        </div>
    </div>

    <hr class="divider">

    <h2>Fix a figure by hand</h2>
    <p>Leave these empty unless you need to. A number here replaces the one the site worked out, and stays
       there until you clear it — handy before a launch, risky to forget.</p>
    <div class="form-grid">
        <div class="field">
            <label for="stats_auctions_override">Auctions held</label>
            <input class="input" id="stats_auctions_override" name="stats_auctions_override" inputmode="numeric"
                   value="<?= e($value('stats_auctions_override')) ?>" placeholder="counted automatically">
        </div>
        <div class="field">
            <label for="stats_vehicles_sold_override">Vehicles sold</label>
            <input class="input" id="stats_vehicles_sold_override" name="stats_vehicles_sold_override" inputmode="numeric"
                   value="<?= e($value('stats_vehicles_sold_override')) ?>" placeholder="counted automatically">
        </div>
        <div class="field">
            <label for="stats_bidders_override">Registered bidders</label>
            <input class="input" id="stats_bidders_override" name="stats_bidders_override" inputmode="numeric"
                   value="<?= e($value('stats_bidders_override')) ?>" placeholder="counted automatically">
        </div>
    </div>

    <div class="row mt-2">
        <button class="btn btn-brand" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save figures</button>
        <button class="btn btn-outline" type="submit" name="action" value="clear_overrides"
                data-confirm="Clear the fixed figures and let the site count them again?">Clear the fixed figures</button>
        <a class="btn btn-outline" href="<?= url('index.php') ?>" target="_blank" rel="noopener">
            <i class="fa-solid fa-arrow-up-right-from-square"></i> Open the home page
        </a>
    </div>
</form>

<div class="admin-card">
    <h2>Where each figure comes from</h2>
    <table class="table">
        <thead><tr><th>Figure</th><th>Worked out from</th><th>Change it on</th></tr></thead>
        <tbody>
            <tr><td>Lots in stock / open for bids</td><td>Vehicles with the status Active or Coming soon</td><td>Vehicles &amp; lots</td></tr>
            <tr><td>Auctions open now</td><td>Published auction events that have not closed</td><td>Auction events</td></tr>
            <tr><td>Auctions held</td><td>History above + auction events that have closed</td><td>This page</td></tr>
            <tr><td>Vehicles sold</td><td>History above + lots marked Sold</td><td>This page + Vehicles &amp; lots</td></tr>
            <tr><td>Bids placed</td><td>Every bid in the database</td><td>Bids</td></tr>
            <tr><td>Registered bidders</td><td>Every bidder account, including the ones the office bids for</td><td>Bidders &amp; staff</td></tr>
            <tr><td>Makes in stock</td><td>Distinct makes across the stock list</td><td>Vehicles &amp; lots</td></tr>
            <tr><td>Years trading</td><td>This year less <?= COMPANY_FOUNDED ?>, which is set in config.php</td><td>config.php</td></tr>
        </tbody>
    </table>
</div>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
