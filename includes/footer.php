</main>

<footer class="site-footer">
    <span class="footer-chevron" aria-hidden="true"></span>
    <div class="container footer-main">
        <div class="footer-brand">
            <img src="<?= asset('img/momentum-logo-white.png') ?>" alt="<?= e(SITE_NAME) ?>" width="165" height="58" loading="lazy">
            <p><?= e(COMPANY_LEGAL_NAME) ?> has auctioned vehicles, trucks and equipment since <?= COMPANY_FOUNDED ?>, with excellence, honesty and integrity. Every vehicle is released to us by a financial institution from a liquidation, insolvency or repossession; we do not buy or keep stock of our own, so only what is advertised is available. Register once, bid from anywhere, view the vehicles on a <?= e(VIEWING_DAY) ?> and collect at our auction warehouse in Randfontein. Free delivery anywhere in South Africa, and we deliver to every other SADC country at a cost we quote per vehicle — Namibia, Botswana, Zimbabwe, Zambia, Mozambique, Malawi, Eswatini, Lesotho, Angola, Tanzania, the DRC, Madagascar, Mauritius, the Seychelles and Comoros.</p>
            <div class="footer-buttons">
                <a class="btn btn-outline-light btn-sm" href="<?= url('contact.php') ?>">Contact</a>
                <a class="btn btn-outline-accent btn-sm" href="<?= url('how-it-works.php') ?>">How to bid</a>
            </div>
            <div class="socials">
                <a href="<?= e(COMPANY_FACEBOOK) ?>" target="_blank" rel="noopener" aria-label="Facebook"><i class="fa-brands fa-facebook-f"></i></a>
                <a href="<?= e(COMPANY_INSTAGRAM) ?>" target="_blank" rel="noopener" aria-label="Instagram"><i class="fa-brands fa-instagram"></i></a>
                <a href="mailto:<?= e(company_email()) ?>" aria-label="Email"><i class="fa-solid fa-envelope"></i></a>
                <a href="tel:<?= e(COMPANY_PHONE_INTL) ?>" aria-label="Phone"><i class="fa-solid fa-phone"></i></a>
            </div>
        </div>
        <div>
            <h4>Buy</h4>
            <ul class="footer-links">
                <li><a href="<?= url('auctions.php') ?>">Current auctions</a></li>
                <li><a href="<?= url('closing-soon.php') ?>">Closing soon</a></li>
                <?php foreach (CATEGORY_GROUPS as $groupKey => [$groupName]): ?>
                    <li><a href="<?= url('inventory.php', ['group' => $groupKey]) ?>"><?= e($groupName) ?></a></li>
                <?php endforeach; ?>
                <li><a href="<?= url('sold.php') ?>">Sold vehicles</a></li>
                <?php if (SHOW_SOLD_PRICES): ?><li><a href="<?= url('price-guide.php') ?>">Sold price guide</a></li><?php endif; ?>
                <li><a href="<?= url('alerts.php') ?>">Vehicle alerts</a></li>
                <li><a href="<?= url('pre-auction.php') ?>">Pre-Auction purchase</a></li>
                <li><a href="<?= url('for-sale') ?>">By area &amp; budget</a></li>
            </ul>
        </div>
        <div>
            <h4>Company</h4>
            <ul class="footer-links">
                <li><a href="<?= url('in-house-finance.php') ?>">In-house finance</a></li>
                <li><a href="<?= url('buy-from-south-africa.php') ?>">Buying from outside SA</a></li>
                <li><a href="<?= url('bidder-number.php') ?>">Get a bidder number</a></li>
                <?php if (referrals_on()): ?><li><a href="<?= url('refer.php') ?>">Bring a buyer, earn <?= e(referral_reward()) ?></a></li><?php endif; ?>
                <li><a href="<?= url('live-auction.php') ?>">Live &amp; online auctions</a></li>
                <li><a href="<?= url('about.php') ?>">About us</a></li>
                <?php if (function_exists('careers_ready') && careers_ready()): ?><li><a href="<?= url('careers.php') ?>">Careers — entry level, Grade 10 and up</a></li><?php endif; ?>
                <li><a href="<?= url('testimonials.php') ?>">Customer reviews</a></li>
                <li><a href="<?= url('guides') ?>">Buying guides</a></li>
                <li><a href="<?= url('news.php') ?>">Auto news</a></li>
                <li><a href="<?= url('how-it-works.php') ?>">How to bid &amp; FAQ</a></li>
                <li><a href="<?= url('after-you-win.php') ?>">After you win</a></li>
                <li><a href="<?= url('terms.php') ?>">Terms &amp; conditions</a></li>
                <li><a href="<?= url('privacy.php') ?>">Privacy policy</a></li>
                <li><a href="<?= url('vin-policy.php') ?>">Why no VINs online</a></li>
            </ul>
        </div>
        <div>
            <h4>Visit us</h4>
            <ul class="footer-links footer-contact">
                <li><i class="fa-solid fa-location-dot"></i><span><strong>Auction warehouse</strong><br><?= e(COMPANY_ADDRESS) ?></span></li>
                <li><i class="fa-solid fa-building"></i><span><strong>Head office</strong><br><?= e(COMPANY_HEAD_OFFICE) ?></span></li>
                <li><i class="fa-solid fa-phone"></i><a href="tel:<?= e(COMPANY_PHONE_INTL) ?>"><?= e(COMPANY_PHONE_LINES) ?></a></li>
                <li><i class="fa-solid fa-envelope"></i><a href="mailto:<?= e(company_email()) ?>"><?= e(company_email()) ?></a></li>
            </ul>
        </div>
    </div>
    <?php
    // A line of links to the makes we actually have in. It gives a visitor a shortcut to
    // the brand they came for, and it is how the search engines find those pages at all.
    $footer_makes = footer_makes();
    ?>
    <?php if ($footer_makes): ?>
        <div class="container footer-makes">
            <h4>Browse by make</h4>
            <div class="footer-make-links">
                <?php foreach ($footer_makes as $footer_make): ?>
                    <a href="<?= e(make_url($footer_make['make'])) ?>">
                        <?= e(make_label($footer_make['make'])) ?> <small><?= (int) $footer_make['n'] ?></small>
                    </a>
                <?php endforeach; ?>
                <a href="<?= url('inventory.php') ?>">All stock</a>
            </div>
        </div>
    <?php endif; ?>

    <?php require_once APP_ROOT . '/includes/regions.php'; ?>
    <div class="container footer-makes">
        <h4>Vehicle auctions near you</h4>
        <div class="footer-make-links">
            <?php foreach (region_provinces() as $regionSlug => $regionRow): ?>
                <a href="<?= url('auctions-in/' . $regionSlug) ?>">Car auctions <?= e($regionRow['name']) ?></a>
            <?php endforeach; ?>
            <?php foreach (region_countries() as $regionSlug => $regionRow): ?>
                <a href="<?= url('auctions-in/' . $regionSlug) ?>">Import to <?= e($regionRow['name']) ?></a>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="container footer-signup">
        <div>
            <h4>Auction alerts</h4>
            <p class="mb-0">One email when a new auction opens. Unsubscribe from any of them.</p>
        </div>
        <form class="signup-form" method="post" action="<?= url('newsletter.php') ?>">
            <?= csrf_field() ?><?= honeypot_field() ?>
            <input type="hidden" name="source" value="footer">
            <input type="hidden" name="back" value="<?= e((string) ($_SERVER['REQUEST_URI'] ?? url('index.php'))) ?>">
            <label class="visually-hidden" for="footer-newsletter">Email address</label>
            <input class="input" id="footer-newsletter" name="email" type="email" required placeholder="you@email.co.za" autocomplete="email">
            <button class="btn btn-accent" type="submit">Sign up</button>
        </form>
    </div>
    <div class="container footer-bottom">
        <span>&copy; <?= date('Y') ?> <?= e(COMPANY_LEGAL_NAME) ?>. All rights reserved. <?= e(company_registration_line()) ?></span>
        <span class="footer-banks">In-house finance &middot; no credit checks &middot; viewing <?= e(VIEWING_DAY) ?>s, registered bidders only</span>
    </div>
</footer>

<?php if (function_exists('assistant_ready') && assistant_ready() && !in_array(basename($_SERVER['SCRIPT_NAME'] ?? ''), ['login.php', 'register.php', 'invoice.php', 'reset-password.php'], true)):
    $askSlug = basename($_SERVER['SCRIPT_NAME'] ?? '') === 'vehicle.php' && isset($v['slug']) ? (string) $v['slug'] : ''; ?>
<div class="ask" id="ask" data-url="<?= e(url('ajax/assistant.php')) ?>" data-token="<?= e(csrf_token()) ?>" data-vehicle="<?= e($askSlug) ?>">
    <button class="ask-open" type="button" aria-expanded="false" aria-controls="askPanel"><i class="fa-solid fa-comments"></i><span>Ask Momentum</span></button>
    <section class="ask-panel" id="askPanel" hidden aria-label="Ask Momentum">
        <header class="ask-head"><div><strong>Lerato · Ask Momentum</strong><small>Bidding, Pre-Auction, finance, DEKRA &amp; costs</small></div>
            <button class="ask-close" type="button" aria-label="Close">&times;</button></header>
        <div class="ask-log" aria-live="polite">
            <div class="ask-msg is-bot"><?= $askSlug !== '' ? 'Hi there 👋 I\'m Lerato from Momentum. Eyeing this one? I can tell you what it would cost, how Pre-Auction or our in-house finance works on it, or what its DEKRA grade means. What would you like to know?' : 'Hi there 👋 I\'m Lerato from Momentum. Looking for something in particular, or new to auctions? Tell me what you need and your budget, and I\'ll point you in the right direction.' ?></div>
        </div>
        <div class="ask-chips">
            <?php foreach (array_filter([$askSlug !== '' ? 'What will this one cost me?' : 'What do you have in my budget?', 'How does Pre-Auction work?', 'Can I get finance without a credit check?', $askSlug !== '' ? 'What does its DEKRA grade mean?' : 'How do I register to bid?', 'Is Momentum legit?']) as $chip): ?>
                <button type="button" class="ask-chip"><?= e($chip) ?></button>
            <?php endforeach; ?>
        </div>
        <form class="ask-form"><input class="ask-input" name="message" maxlength="1200" autocomplete="off" placeholder="Type your question…" aria-label="Your question"><button class="ask-send" type="submit" aria-label="Send"><i class="fa-solid fa-paper-plane"></i></button></form>
        <p class="ask-foot">An AI assistant — your invoice is always the final word. Never share banking details or passwords here. <a href="tel:<?= e(COMPANY_PHONE_INTL) ?>">Call <?= e(COMPANY_PHONE) ?></a></p>
    </section>
</div>
<script>
(function () {
    var box = document.getElementById('ask'); if (!box) return;
    var panel = box.querySelector('.ask-panel'), log = box.querySelector('.ask-log'), form = box.querySelector('.ask-form'), input = box.querySelector('.ask-input'), openBtn = box.querySelector('.ask-open');
    var history = [], busy = false;
    try { history = JSON.parse(sessionStorage.getItem('askHistory') || '[]'); } catch (e) { history = []; }
    function esc(s) { return s.replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
    function fmt(s) { return esc(s).replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>').replace(/(https?:\/\/[^\s<)]+)/g, '<a href="$1" target="_blank" rel="noopener">$1</a>').replace(/\n/g, '<br>'); }
    function add(role, text) { var d = document.createElement('div'); d.className = 'ask-msg ' + (role === 'user' ? 'is-user' : 'is-bot'); d.innerHTML = role === 'user' ? esc(text) : fmt(text); log.appendChild(d); log.scrollTop = log.scrollHeight; return d; }
    history.forEach(function (h) { add(h.role, h.content); });
    function toggle(show) { panel.hidden = !show; openBtn.setAttribute('aria-expanded', show ? 'true' : 'false'); box.classList.toggle('is-open', show); if (show) { input.focus(); log.scrollTop = log.scrollHeight; } }
    openBtn.addEventListener('click', function () { toggle(panel.hidden); });
    box.querySelector('.ask-close').addEventListener('click', function () { toggle(false); });
    function ask(text) {
        text = text.trim(); if (!text || busy) return; busy = true;
        add('user', text); input.value = '';
        var wait = add('bot', '…'); wait.classList.add('is-wait');
        var body = new FormData(); body.append('_token', box.dataset.token); body.append('message', text); body.append('vehicle', box.dataset.vehicle); body.append('history', JSON.stringify(history.slice(-14)));
        fetch(box.dataset.url, { method: 'POST', body: body, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
            wait.remove();
            if (d.ok) { add('bot', d.reply); history.push({role: 'user', content: text}, {role: 'assistant', content: d.reply}); history = history.slice(-20); try { sessionStorage.setItem('askHistory', JSON.stringify(history)); } catch (e) {} }
            else { add('bot', d.error || 'Sorry, something went wrong. Please call us.'); }
        }).catch(function () { wait.remove(); add('bot', 'Sorry, I could not connect. Please call <?= e(COMPANY_PHONE) ?> or WhatsApp us.'); }).finally(function () { busy = false; });
    }
    form.addEventListener('submit', function (e) { e.preventDefault(); ask(input.value); });
    box.querySelectorAll('.ask-chip').forEach(function (c) { c.addEventListener('click', function () { ask(c.textContent); }); });
})();
</script>
<?php endif; ?>

<div class="float-stack">
    <a class="float-whatsapp" href="<?= e(whatsapp_url('Hi ' . SITE_NAME . ', I would like to enquire about a vehicle.')) ?>" target="_blank" rel="noopener" aria-label="WhatsApp <?= e(SITE_NAME) ?>"><i class="fa-brands fa-whatsapp"></i></a>
    <a class="float-call" href="tel:<?= e(COMPANY_PHONE_INTL) ?>" aria-label="Call <?= e(SITE_NAME) ?>"><i class="fa-solid fa-phone"></i></a>
</div>
<?php
// Register to bid: a slide-in card for visitors who are not signed in, shown once they have
// shown interest (a while on the site, halfway down a lot, or a second lot). Closed, it stays
// away for a week. Never on the register, login or invoice pages.
// Off unless the office switches it on (setting reg_nudge = 1): the home page invites people to register, quietly, and that is enough.
$nudgePage = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
if (setting('reg_nudge', '0') === '1' && !current_user() && !in_array($nudgePage, ['register.php', 'login.php', 'forgot-password.php', 'reset-password.php', 'invoice.php', 'bidder-number.php'], true)):
    $nudgeStats = site_stats();
?>
<aside class="reg-nudge" data-reg-nudge hidden aria-label="Register to bid">
    <button class="reg-nudge-close" type="button" data-reg-nudge-close aria-label="Close">&times;</button>
    <span class="reg-nudge-eyebrow"><i class="fa-solid fa-gavel"></i> <?= (int) $nudgeStats['open_lots'] ?> lot<?= (int) $nudgeStats['open_lots'] === 1 ? '' : 's' ?> open now</span>
    <h3>Get your bidder number</h3>
    <ul>
        <li><i class="fa-solid fa-check"></i> Bid online from your phone, every week</li>
        <li><i class="fa-solid fa-check"></i> Free delivery anywhere in South Africa</li>
        <li><i class="fa-solid fa-check"></i> In-house finance, from us</li>
        <li><i class="fa-solid fa-check"></i> Wednesday viewing for registered bidders</li>
    </ul>
    <a class="btn btn-accent btn-block" href="<?= e(url('register.php', ['redirect' => (string) ($_SERVER['REQUEST_URI'] ?? '')])) ?>" data-reg-nudge-go>Register now &mdash; takes 2 minutes</a>
    <p class="help mb-0">The registration deposit is refundable if you don't buy.</p>
</aside>
<?php endif; ?>
<div class="toast-stack" id="toastStack" aria-live="polite"></div>
<script src="<?= asset('js/main.js') ?>" defer></script>
</body>
</html>
