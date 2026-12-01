<?php
/**
 * Bring a buyer, for everyone: a registered bidder is sent to their own link under My account;
 * anybody else (a past enquirer, a mechanic, a transporter, a WhatsApp group admin) types a
 * name and WhatsApp number and gets a link straight away. People who arrive through it are
 * credited to them in Admin → Buyer database → Referrals, and the reward is paid when one buys.
 *
 * Off (404) until the office types a reward in Admin → Bring a buyer.
 */
require_once __DIR__ . '/config.php';

if (!referrals_on() || !has_tables('buyer_leads') || !has_column('buyer_leads', 'ref_code')) {
    http_response_code(404);
    require __DIR__ . '/404.php';
    exit;
}
$user = current_user();
if ($user && ($user['role'] ?? '') === 'bidder') {
    redirect(url('account.php', ['tab' => 'refer']));
}

$code = '';
$name = '';
if (is_post()) {
    require_csrf();
    if (is_spam_submission()) {
        redirect(url('refer.php'));
    }
    $name = trim(input('name'));
    $phone = wa_number(input('phone'));
    if ($name === '' || $phone === '') {
        flash('error', 'Please fill in your name and a WhatsApp number we can reach you on.');
        redirect(url('refer.php'));
    }
    $leadId = lead_upsert(['phone' => $phone, 'name' => $name, 'email' => input('email'), 'source' => 'referrer',
        'notes' => 'Asked for a Bring a buyer link', 'referred_code' => referral_cookie()]);
    $stmt = db()->prepare('SELECT * FROM buyer_leads WHERE id = ?');
    $stmt->execute([$leadId]);
    $code = lead_ref_code($stmt->fetch());
    $_SESSION['my_ref'] = ['code' => $code, 'name' => $name];
    redirect(url('refer.php', ['done' => 1]));
}
if (input('done') === '1' && !empty($_SESSION['my_ref'])) {
    ['code' => $code, 'name' => $name] = $_SESSION['my_ref'];
}

$reward = referral_reward();
$link = $code !== '' ? lead_ref_link($code) : '';
$shareText = 'Looking for a car, bakkie, truck or plant? ' . SITE_NAME . ' auctions stock every week — bid online from anywhere, '
    . 'viewing every ' . VIEWING_DAY . '. Have a look: ' . $link;

$page_title = 'Bring a buyer — earn ' . $reward;
$page_description = 'Know someone looking for a vehicle? Send them to ' . SITE_NAME . ' with your link and earn ' . $reward . ' when they buy.';
$page_canonical = absolute_link(url('refer.php'));
$active_nav = '';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><span>Bring a buyer</span></div>
        <h1>Bring a buyer, earn <?= e($reward) ?></h1>
        <p>Know someone looking for a car, bakkie, truck, trailer or plant? Send them your link. When they buy a vehicle
           from us, you get <?= e($reward) ?>. One reward for every buyer — there is no limit.</p>
    </div>
</section>

<section class="section">
    <div class="container narrow stack">
        <?php if ($link !== ''): ?>
            <div class="form-card">
                <h2 class="mb-0">Your link is ready<?= $name !== '' ? ', ' . e(explode(' ', $name)[0]) : '' ?></h2>
                <p>Send it to anyone looking for a vehicle, or post it in your WhatsApp groups and Facebook buy-and-sell pages.
                   Anyone who opens it and enquires or registers in the next 30 days counts as yours.</p>
                <div class="field">
                    <label for="refLink">Your link</label>
                    <input class="input" id="refLink" value="<?= e($link) ?>" readonly onclick="this.select()">
                </div>
                <div class="share-row mt-1">
                    <a class="share-btn share-whatsapp" target="_blank" rel="noopener" href="https://wa.me/?text=<?= rawurlencode($shareText) ?>"><i class="fa-brands fa-whatsapp"></i> Share on WhatsApp</a>
                    <a class="share-btn share-facebook" target="_blank" rel="noopener" href="https://www.facebook.com/sharer/sharer.php?u=<?= rawurlencode($link) ?>"><i class="fa-brands fa-facebook-f"></i> Facebook</a>
                    <button class="share-btn" type="button" data-copy="<?= e($link) ?>"><i class="fa-solid fa-link"></i> Copy link</button>
                </div>
                <p class="help mt-1 mb-0">Tip: add <code>?ref=<?= e($code) ?></code> to the end of any vehicle's link on our site and it counts too.
                   Save this page — our team contacts you on WhatsApp when a reward is due.</p>
            </div>
        <?php else: ?>
            <div class="form-card">
                <h2 class="mb-0">Get your link</h2>
                <p class="help">It takes 20 seconds. We only use your number to tell you when you have earned a reward.</p>
                <form method="post" class="stack">
                    <?= csrf_field() ?><?= honeypot_field() ?>
                    <div class="form-grid">
                        <div class="field"><label for="rName">Your name</label><input class="input" id="rName" name="name" required autocomplete="name"></div>
                        <div class="field"><label for="rPhone">WhatsApp number</label><input class="input" id="rPhone" name="phone" type="tel" required autocomplete="tel" placeholder="082 123 4567"></div>
                        <div class="field field-full"><label for="rEmail">Email (optional)</label><input class="input" id="rEmail" name="email" type="email" autocomplete="email"></div>
                    </div>
                    <button class="btn btn-brand btn-lg" type="submit"><i class="fa-solid fa-gift"></i> Get my link</button>
                </form>
                <p class="help mt-1 mb-0">Already a registered bidder? <a href="<?= url('login.php', ['redirect' => url('account.php', ['tab' => 'refer'])]) ?>">Log in</a> — your link is under My account.</p>
            </div>
        <?php endif; ?>

        <div class="info-cards">
            <div class="info-card"><i class="fa-solid fa-share-nodes"></i><div><h3>1. Share your link</h3><p>WhatsApp, Facebook, your workshop, your transport clients — anyone looking for a vehicle.</p></div></div>
            <div class="info-card"><i class="fa-solid fa-gavel"></i><div><h3>2. They buy</h3><p>They enquire or register within 30 days of opening your link, then buy on auction or Pre-Auction.</p></div></div>
            <div class="info-card"><i class="fa-solid fa-gift"></i><div><h3>3. You get <?= e($reward) ?></h3><p>Paid once their vehicle is paid for. One reward per buyer, no limit on buyers.</p></div></div>
        </div>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
