<?php
require_once __DIR__ . '/config.php';

$redirectTo = safe_redirect(input('redirect'), url('account.php'));
if (current_user()) {
    redirect($redirectTo);
}

$error = null;
if (is_post()) {
    if (!csrf_valid()) {
        // The page was open too long: show the form again with a fresh token instead of a dead-end page.
        $error = 'This page had been open for a while, so we refreshed it for your safety. Please enter your password again.';
    } elseif (login_throttled()) {
        $error = 'Too many login attempts. Please wait 15 minutes and try again.';
    } else {
        $stmt = db()->prepare('SELECT * FROM users WHERE email = ?');
        $stmt->execute([strtolower(input('email'))]);
        $account = $stmt->fetch();
        $password = (string) ($_POST['password'] ?? '');

        if ($account && password_verify($password, $account['password_hash'])) {
            if ($account['status'] !== 'active') {
                $error = 'This account has been suspended. Please contact our office on ' . COMPANY_PHONE . '.';
            } else {
                if (password_needs_rehash($account['password_hash'], PASSWORD_DEFAULT)) {
                    db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), (int) $account['id']]);
                }
                login_user($account);
                flash('success', 'Welcome back, ' . $account['first_name'] . '!');
                redirect($account['role'] === 'admin' && input('redirect') === '' ? url('admin/today.php') : $redirectTo);
            }
        } else {
            record_failed_login();
            $error = 'That email and password combination is not right.';
        }
    }
}

$page_title = 'Login';
$page_description = 'Log in to your ' . SITE_NAME . ' bidder account to bid on cars, bakkies, trucks, trailers and plant equipment.';
require __DIR__ . '/includes/header.php';
?>

<section class="auth-wrap">
    <div class="auth-form-col">
        <div class="auth-card form-card">
            <span class="eyebrow"><i class="fa-solid fa-gavel"></i> Bidder login</span>
            <h1 style="font-size:2.2rem">Welcome back</h1>
            <p class="text-muted">Log in to bid, follow your watchlist and track the lots you're winning.</p>

            <?php if ($error): ?><div class="flash flash-error mb-0" style="margin-bottom:1rem!important"><i class="fa-solid fa-circle-exclamation"></i><span><?= e($error) ?></span></div><?php endif; ?>

            <div class="mt-2"><?= google_login_button(input('redirect')) ?></div>

            <form method="post" class="stack mt-2" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="redirect" value="<?= e(input('redirect')) ?>">
                <div class="field">
                    <label for="email">Email address</label>
                    <input class="input" id="email" type="email" name="email" autocomplete="email" value="<?= e(old('email')) ?>" required autofocus>
                </div>
                <div class="field">
                    <label for="password">Password</label>
                    <input class="input" id="password" type="password" name="password" autocomplete="current-password" required>
                </div>
                <button class="btn btn-brand btn-block btn-lg" type="submit">Login</button>
            </form>
            <p class="mt-2 mb-0 text-center">New to Momentum? <a class="view-all" href="<?= url('register.php', ['redirect' => input('redirect')]) ?>">Create a bidder account</a></p>
            <p class="help text-center mt-1 mb-0">Forgotten your password? <a class="view-all" href="<?= url('forgot-password.php') ?>">Set a new one</a>, or call us on <?= e(COMPANY_PHONE) ?>.</p>
        </div>
    </div>
    <div class="auth-side" style="background-image:url('<?= asset('img/hero-trucks-dark.jpg') ?>')">
        <div>
            <h2>Trucks, trailers &amp; plant — on auction every week</h2>
            <ul class="check-list">
                <li>Bid online from anywhere in South Africa and beyond</li>
                <li>Detailed photos and specs for every unit</li>
                <li>Anti-sniping: late bids extend the lot</li>
                <li>Buy an unbid lot outright at its opening bid</li>
            </ul>
        </div>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
