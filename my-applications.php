<?php
/**
 * "Lost your link?" — a client types their email and every finance application and Pre-Auction request
 * for it is emailed to them. The page never says whether any exist (privacy), and asks are throttled.
 */
require_once __DIR__ . '/config.php';

if (current_user()) {
    redirect(url('account.php', ['tab' => 'enquiries']));
}
if (is_post()) {
    require_csrf();
    $email = strtolower(trim(input('email')));
    if (!is_spam_submission() && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $key = 'apps_link_' . md5($email);
        if (setting($key, '') < date('Y-m-d H:i:s', strtotime('-10 minutes'))) {   // one email per address every 10 minutes
            set_setting($key, date('Y-m-d H:i:s'));
            mail_after_response(static fn() => mail_client_applications($email));
        }
    }
    flash('success', 'If we have applications for that email address, the links are on their way to it now. Please check your inbox (and spam folder).');
    redirect(url('my-applications.php'));
}

$page_title = 'Find my applications';
$page_description = 'Lost the link to your finance application or Pre-Auction request? We email it to you.';
$page_robots = 'noindex';
require __DIR__ . '/includes/header.php';
?>
<section class="page-banner">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><span>My applications</span></div>
        <h1>Find my applications</h1>
        <p>Lost the link to your in-house finance application or Pre-Auction request? Enter the email you used and we send you the links.</p>
    </div>
</section>
<section class="section">
    <div class="container" style="max-width:560px">
        <form class="form-card" method="post" novalidate>
            <?= csrf_field() ?><?= honeypot_field() ?>
            <div class="field"><label for="email">Email address</label>
                <input class="input" id="email" type="email" name="email" required autocomplete="email" placeholder="you@example.com"></div>
            <button class="btn btn-brand btn-block mt-1" type="submit"><i class="fa-solid fa-paper-plane"></i> Email me my links</button>
            <p class="help mt-1 mb-0">Have an account? <a href="<?= url('login.php') ?>">Log in</a> — your applications are under My account → My applications.</p>
        </form>
    </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
