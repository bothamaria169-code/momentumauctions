<?php
/**
 * Admin → Marketing & tracking. The IDs that connect the site to Google Analytics, the
 * Meta (Facebook) Pixel and the search consoles, so the office can see where buyers come
 * from and what brings in registrations, enquiries and bids.
 *
 * Nothing is loaded on the site until an ID is filled in here.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

// Customer list for Meta Custom Audiences (see includes/meta-audience.php).
if (input('meta_audience') !== '') {
    meta_audience_download(input('meta_audience'));
}

if (!has_tables('settings')) {
    $admin_title = 'Marketing & tracking';
    $admin_nav = 'marketing';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Marketing & tracking');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}

const MARKETING_FIELDS = ['marketing_ga4', 'marketing_meta_pixel', 'marketing_google_verify', 'marketing_bing_verify',
    'marketing_tiktok_pixel', 'marketing_fb_domain', 'marketing_whatsapp'];

if (is_post() && input('action') === 'google') {
    require_csrf();
    set_setting('google_client_id', mb_substr(trim((string) input('google_client_id')), 0, 190));
    if (input('clear_google_secret') !== '') {
        set_setting('google_client_secret', '');
    } elseif (trim((string) ($_POST['google_client_secret'] ?? '')) !== '') {
        set_setting('google_client_secret', mb_substr(trim((string) $_POST['google_client_secret']), 0, 190));
    }
    flash('success', google_login_enabled()
        ? 'Saved. "Continue with Google" now shows on the login and register pages.'
        : 'Saved. The Google button appears once both the client ID and the client secret are filled in.');
    redirect(url('admin/marketing.php'));
}

if (is_post()) {
    require_csrf();
    foreach (MARKETING_FIELDS as $name) {
        set_setting($name, mb_substr(trim((string) input($name)), 0, 120));
    }
    set_setting('site_indexing', input('site_indexing') !== '' ? '1' : '0');
    $saved = marketing_settings();
    $rejected = [];
    if (trim((string) input('marketing_ga4')) !== '' && $saved['ga4'] === '') {
        $rejected[] = 'the Google Analytics ID (it looks like G-XXXXXXXXXX)';
    }
    if (trim((string) input('marketing_tiktok_pixel')) !== '' && $saved['tiktok'] === '') {
        $rejected[] = 'the TikTok Pixel ID (letters and numbers, about 20 characters)';
    }
    if (trim((string) input('marketing_meta_pixel')) !== '' && $saved['pixel'] === '') {
        $rejected[] = 'the Meta Pixel ID (it is a long number)';
    }
    flash($rejected ? 'error' : 'success', $rejected
        ? 'Saved, but ' . implode(' and ', $rejected) . ' is not in the right format, so it is not being used.'
        : 'Saved. The tracking is live on every public page.');
    redirect(url('admin/marketing.php'));
}

$active = marketing_settings();
$value = static fn(string $name): string => setting($name, '');
$sitemap = absolute_url('sitemap.xml');

$admin_title = 'Marketing & tracking';
$admin_nav = 'marketing';
require APP_ROOT . '/includes/admin-header.php';
?>

<div class="admin-card">
    <h2>What is switched on</h2>
    <div class="stat-cards">
        <div class="stat-card"><div class="num"><?= site_noindex() ? 'Hidden' : 'On' ?></div><div class="label">Found on Google</div></div>
        <div class="stat-card"><div class="num"><?= $active['ga4'] !== '' ? 'On' : 'Off' ?></div><div class="label">Google Analytics</div></div>
        <div class="stat-card"><div class="num"><?= $active['pixel'] !== '' ? 'On' : 'Off' ?></div><div class="label">Meta Pixel</div></div>
        <div class="stat-card"><div class="num"><?= $active['tiktok'] !== '' ? 'On' : 'Off' ?></div><div class="label">TikTok Pixel</div></div>
        <div class="stat-card"><div class="num"><?= $active['google_verify'] !== '' ? 'On' : 'Off' ?></div><div class="label">Google Search Console</div></div>
        <div class="stat-card"><div class="num"><?= $active['bing_verify'] !== '' ? 'On' : 'Off' ?></div><div class="label">Bing Webmaster</div></div>
    </div>
    <p class="mb-0">Once they are on, these conversions are reported automatically:
       <strong>sign_up</strong> when someone registers, <strong>generate_lead</strong> for every form on the site
       (contact, finance, pre-auction, sell, bidder number) and <strong>place_bid</strong> for every bid. On the Meta
       Pixel they show as CompleteRegistration, Lead and SubmitApplication, so you can build ad audiences from them.
       Links in the site&rsquo;s emails are tagged, so email visits show in Analytics as <em>email / email</em>.</p>
</div>

<form class="admin-card" method="post">
    <?= csrf_field() ?>
    <h2>Tracking IDs</h2>
    <label class="check" style="margin-bottom:14px"><input type="checkbox" name="site_indexing" value="1"<?= site_noindex() ? '' : ' checked' ?>>
        <span><strong>Let Google and Bing list this site.</strong> Untick only for a test copy you want kept out of search results.</span></label>
    <div class="form-grid">
        <div class="field">
            <label for="whatsapp">WhatsApp number</label>
            <input class="input" id="whatsapp" name="marketing_whatsapp" value="<?= e($value('marketing_whatsapp')) ?>" placeholder="<?= e(whatsapp_number()) ?>" inputmode="tel">
            <span class="help">The number every WhatsApp button on the site opens, e.g. 065 731 9482. Now: <a href="<?= e(whatsapp_url()) ?>" target="_blank" rel="noopener">+<?= e(whatsapp_number()) ?></a>. Empty = the server default.</span>
        </div>
        <div class="field">
            <label for="ga4">Google Analytics 4 measurement ID</label>
            <input class="input" id="ga4" name="marketing_ga4" value="<?= e($value('marketing_ga4')) ?>" placeholder="G-XXXXXXXXXX">
            <span class="help">Analytics → Admin → Data streams → your website.</span>
        </div>
        <div class="field">
            <label for="pixel">Meta (Facebook) Pixel ID</label>
            <input class="input" id="pixel" name="marketing_meta_pixel" value="<?= e($value('marketing_meta_pixel')) ?>" placeholder="123456789012345" inputmode="numeric">
            <span class="help">Meta Events Manager → Data sources. Lets you retarget visitors with Facebook and Instagram ads.</span>
        </div>
        <div class="field">
            <label for="tiktok">TikTok Pixel ID</label>
            <input class="input" id="tiktok" name="marketing_tiktok_pixel" value="<?= e($value('marketing_tiktok_pixel')) ?>" placeholder="C1A2B3C4D5E6F7G8H9I0">
            <span class="help">TikTok Ads Manager → Tools → Events → Web events → your pixel. Retarget visitors and count sign-ups from TikTok ads.</span>
        </div>
        <div class="field">
            <label for="fbdomain">Facebook domain verification code</label>
            <input class="input" id="fbdomain" name="marketing_fb_domain" value="<?= e($value('marketing_fb_domain')) ?>">
            <span class="help">Meta Business Settings → Brand safety → Domains → Meta-tag method. Paste only the <code>content="…"</code> part.</span>
        </div>
        <div class="field">
            <label for="gverify">Google Search Console verification code</label>
            <input class="input" id="gverify" name="marketing_google_verify" value="<?= e($value('marketing_google_verify')) ?>">
            <span class="help">Choose the &ldquo;HTML tag&rdquo; method and paste only the <code>content="…"</code> part.</span>
        </div>
        <div class="field">
            <label for="bverify">Bing Webmaster verification code</label>
            <input class="input" id="bverify" name="marketing_bing_verify" value="<?= e($value('marketing_bing_verify')) ?>">
            <span class="help">The <code>msvalidate.01</code> code from Bing Webmaster Tools.</span>
        </div>
    </div>
    <button class="btn btn-brand mt-2" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save</button>
</form>

<form class="admin-card" method="post" id="google-login">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="google">
    <h2>Login with Google <?= google_login_enabled() ? '<span class="status-tag green">on</span>' : '<span class="status-tag">off</span>' ?></h2>
    <p>Adds a <strong>Continue with Google</strong> button to the login and register pages. Someone new still gives their
       cellphone number and accepts the terms, but has no password to remember.</p>
    <div class="form-grid">
        <div class="field field-full">
            <label for="google_client_id">Client ID</label>
            <input class="input" id="google_client_id" autocomplete="off" name="google_client_id" value="<?= e(setting('google_client_id')) ?>" placeholder="1234567890-abc123.apps.googleusercontent.com">
        </div>
        <div class="field field-full">
            <label for="google_client_secret">Client secret</label>
            <input class="input" id="google_client_secret" name="google_client_secret" type="password" autocomplete="new-password" data-lpignore="true"
                   placeholder="<?= setting('google_client_secret') !== '' ? 'Saved — type to replace' : 'GOCSPX-…' ?>">
            <?php if (setting('google_client_secret') !== ''): ?><label class="check mt-1"><input type="checkbox" name="clear_google_secret" value="1"> Remove the saved secret</label><?php endif; ?>
        </div>
    </div>
    <button class="btn btn-brand mt-2" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save</button>
    <details class="mt-2">
        <summary><strong>How to get the client ID and secret (about 10 minutes)</strong></summary>
        <ol>
            <li>Go to <strong>console.cloud.google.com</strong> and create a project called "Momentum Auctions".</li>
            <li><strong>APIs &amp; Services → OAuth consent screen</strong> (Google Auth Platform → Branding): app name Momentum Auctions,
                support email, logo, and the home page, privacy and terms links below. Audience: <em>External</em>. Then <em>Publish app</em>.</li>
            <li><strong>Clients → Create client → Web application</strong>. Under <em>Authorised redirect URIs</em> add exactly:
                <code><?= e(google_login_redirect_uri()) ?></code></li>
            <li>Copy the client ID and client secret into the boxes above and Save.</li>
        </ol>
        <p class="mb-0">Home page <code><?= e(absolute_url('')) ?></code> · Privacy <code><?= e(absolute_url('privacy.php')) ?></code> · Terms <code><?= e(absolute_url('terms.php')) ?></code></p>
    </details>
</form>

<div class="admin-card mt-2" id="audiences">
    <h2>Target your own buyers on Facebook &amp; Instagram</h2>
    <p>Download a list of people who already know Momentum, upload it to Meta, and show your ads to <strong>exactly those people</strong> — or let Meta find
       <strong>new people like them</strong> (a Lookalike audience). Meta scrambles (hashes) the list when you upload it and only matches people who have Facebook or Instagram.
       People who opted out or unsubscribed are never included.</p>
    <div class="meta-audiences">
        <?php foreach (META_AUDIENCES as $key => [$label, $why]): $n = count(meta_audience_rows($key)); ?>
        <div class="meta-aud">
            <strong><?= e($label) ?></strong>
            <span class="help"><?= e($why) ?></span>
            <a class="btn btn-outline btn-sm" href="<?= url('admin/marketing.php', ['meta_audience' => $key]) ?>"<?= $n ? '' : ' aria-disabled="true" style="pointer-events:none;opacity:.5"' ?>><i class="fa-solid fa-download"></i> Download (<?= $n ?> people)</a>
        </div>
        <?php endforeach; ?>
    </div>
    <details class="mt-1"><summary style="cursor:pointer;font-weight:600">How to use it in Meta (5 minutes)</summary>
        <ol>
            <li>Meta Ads Manager → <strong>Audiences</strong> → Create audience → <strong>Custom audience</strong> → <strong>Customer list</strong>.</li>
            <li>Upload the file you downloaded. Meta reads the columns (email, phone, first name, last name, country) by itself — check they are mapped, then continue.</li>
            <li>Name it, e.g. "Momentum buyers <?= e(date('M Y')) ?>". Meta needs a few hours, and at least about 100 matched people before it can be used.</li>
            <li><strong>Lookalike:</strong> Create audience → <strong>Lookalike audience</strong> → source = your buyers list → location <strong>South Africa</strong> → size <strong>1%</strong> (the closest match). Use it for your "new auction" and "register in 2 minutes" ads.</li>
            <li>Download a fresh list every month and replace the old one, so new buyers are included and opt-outs drop off.</li>
        </ol>
        <p class="help mb-0">POPIA: only upload people who gave you their details and have not opted out (this list already does that), and make sure your privacy policy says you may use contact details to show them Momentum adverts on social media.</p>
    </details>
</div>

<div class="admin-card">
    <h2>Vehicle catalogue for Facebook, Instagram and TikTok ads</h2>
    <p>Both ad platforms can show your lots as automatic carousel ads, with the right photo and price, to people
       who looked at them on this site. Give them these links as a <strong>scheduled feed</strong> (daily) and they
       stay up to date by themselves — only lots open for bidding are listed.</p>
    <ul class="mb-0">
        <li>Meta Commerce Manager → Catalogue → Data sources → Data feed: <code><?= e(absolute_url('catalog-feed.php')) ?></code></li>
        <li>TikTok Ads Manager → Assets → Catalogs → Add products → Data feed: <code><?= e(absolute_url('catalog-feed.php')) ?>?for=tiktok</code></li>
    </ul>
</div>

<div class="admin-card">
    <h2>Getting found on Google</h2>
    <ol class="mb-0">
        <li>Verify the site in Google Search Console with the code above, then submit the sitemap:
            <code><?= e($sitemap) ?></code>. It lists every lot, make, model and auction, and updates itself.</li>
        <li>Claim the business on Google Business Profile with the same name, address and phone number as the site.
            The home page already tells Google these details, which helps the site show on Maps.</li>
        <li>Share new lots from the share buttons on each lot page to WhatsApp groups and Facebook buy-and-sell pages.
            Every lot has its own photo and description when it is shared.</li>
        <li>Use <strong>Newsletter</strong> to email the mailing list when a new auction opens, and point people who
            are looking for something particular to <strong>Vehicle alerts</strong>.</li>
    </ol>
</div>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
