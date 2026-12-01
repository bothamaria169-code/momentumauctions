<?php
require_once __DIR__ . '/config.php';

$page_title = 'Privacy policy';
$page_description = 'How ' . SITE_NAME . ' collects, uses and protects your personal information under POPIA.';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><span>Privacy policy</span></div>
        <h1>Privacy policy</h1>
        <p>How we collect, use and protect your personal information.</p>
    </div>
</section>

<section class="section">
    <div class="container legal">
        <?php if (is_admin()): ?>
            <div class="flash flash-info"><i class="fa-solid fa-circle-info"></i><span>Staff note: this policy is a starting draft written for the website. Have it reviewed, and name your Information Officer, before relying on it.</span></div>
        <?php endif; ?>

        <h2>1. Who we are</h2>
        <p>This website is operated by <?= e(COMPANY_LEGAL_NAME) ?> (registration no. <?= e(COMPANY_REG_NO) ?>) ("<?= e(SITE_NAME) ?>", "we", "us"), <?= e(COMPANY_ADDRESS) ?>. We are the responsible party for your personal information under the Protection of Personal Information Act, 2013 (POPIA).</p>

        <h2>2. What we collect</h2>
        <ul>
            <li><strong>Account details</strong> you give us when you register: name, email address, cellphone numbers, country, residential address, company, and your ID or passport number (required by law before you can bid).</li>
            <li><strong>Sign-in with Google:</strong> if you choose "Continue with Google", Google shares your name, email address and an account identifier with us. We do not receive your Google password or anything else from your Google account.</li>
            <li><strong>Activity on the site:</strong> your bids, watchlist, enquiries, pre-auction and finance requests, invoices and proof-of-payment uploads.</li>
            <li><strong>Usage information:</strong> pages visited, device and browser type, and how you arrived at the site, collected through cookies by Google Analytics and, where switched on, the Meta (Facebook) and TikTok pixels.</li>
        </ul>

        <h2>3. Why we use it</h2>
        <ul>
            <li>To run your bidder account, process bids and sales, issue invoices and arrange delivery.</li>
            <li>To meet our legal duties, including FICA identity checks.</li>
            <li>To answer your enquiries and finance applications.</li>
            <li>To send the weekly vehicles email and vehicle alerts you asked for. Every email has a one-click unsubscribe link.</li>
            <li>To understand how the site is used and to show our lots to people who may be interested in them, through Google, Facebook, Instagram and TikTok advertising — including matching your email address or phone number, in scrambled (hashed) form, so we can show our adverts to our own customers and to people like them. Ask us to stop and we take you off these lists.</li>
        </ul>

        <h2>4. Who we share it with</h2>
        <p>We do not sell your personal information. We share it only with: banks and finance houses you ask us to approach; our auction partners and the seller of a vehicle you buy, as far as needed to complete the sale; delivery companies; our hosting, email and photo-hosting providers; and Google, Meta and TikTok for the analytics and advertising described above. We disclose information to authorities where the law requires it.</p>

        <h2>5. How long we keep it</h2>
        <p>We keep your account for as long as it is open, and records of sales and payments for the period the law requires (usually five years). After that we delete or anonymise them.</p>

        <h2>6. Your rights</h2>
        <p>You may ask to see the personal information we hold about you, ask us to correct it, object to its use for marketing, or ask us to delete your account. Email <a href="mailto:<?= e(company_email()) ?>"><?= e(company_email()) ?></a> or call <?= e(COMPANY_PHONE) ?>. You may also complain to the Information Regulator (inforegulator.org.za).</p>

        <h2 id="delete">7. Deleting your data</h2>
        <p>To delete your account and the personal information linked to it — including anything received through Google sign-in or Facebook — email <a href="mailto:<?= e(company_email()) ?>?subject=<?= rawurlencode('Delete my account') ?>"><?= e(company_email()) ?></a> with the subject "Delete my account" from the address you registered with. We confirm within 30 days. Records we must keep by law (such as invoices) are kept only for the required period.</p>

        <h2>8. Cookies</h2>
        <p>The site uses a session cookie to keep you logged in, and analytics and advertising cookies as described above. You can block or delete cookies in your browser settings; the site still works, but you will need to log in again.</p>

        <h2>9. Security</h2>
        <p>Passwords are stored only as secure hashes, the site is served over HTTPS, and banking details are released only per request after staff approval.</p>

        <h2>10. Changes</h2>
        <p>We may update this policy from time to time. The latest version is always on this page.</p>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
