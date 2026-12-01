<?php
/**
 * "I have forgotten my password" — emails a one-time link that lasts an hour.
 * The reply is always the same, so nobody can use this to discover who has an account.
 */
require_once __DIR__ . '/config.php';

if (current_user()) {
    redirect(url('account.php'));
}

$errors = [];
if (is_post()) {
    require_csrf();
    $email = strtolower(trim(input('email')));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Please enter the email address you registered with.';
    } elseif (!is_spam_submission()) {
        $stmt = db()->prepare("SELECT * FROM users WHERE email = ? AND status = 'active' LIMIT 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && has_tables('password_resets')) {
            $token = bin2hex(random_bytes(32));
            db()->prepare('DELETE FROM password_resets WHERE user_id = ? AND used_at IS NULL')->execute([$user['id']]);
            db()->prepare('INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, ?)')
                ->execute([$user['id'], hash('sha256', $token), date('Y-m-d H:i:s', time() + 3600)]);
            $link = absolute_url('reset-password.php') . '?token=' . $token;
            mail_after_response(static fn() => mail_password_reset($user, $link));
        }
    }

    if (!$errors) {
        flash('success', 'If that address has an account with us, a link to set a new password is on its way. '
            . 'It lasts an hour. Remember to look in your spam folder.');
        redirect(url('login.php'));
    }
}

$page_title = 'Forgotten password';
$page_description = 'Set a new password for your ' . SITE_NAME . ' bidder account.';
require __DIR__ . '/includes/header.php';
?>

<section class="auth-wrap">
    <div class="auth-form-col">
        <div class="auth-card form-card" style="max-width:480px">
            <span class="eyebrow"><i class="fa-solid fa-key"></i> Password help</span>
            <h1 style="font-size:2rem">Forgotten your password?</h1>
            <p class="text-muted">Give us the email address you registered with and we will send you a link to set a
               new one.</p>
            <form method="post" class="mt-2" novalidate>
                <?= csrf_field() ?><?= honeypot_field() ?>
                <div class="field<?= isset($errors['email']) ? ' field-error' : '' ?>">
                    <label for="email">Email address</label>
                    <input class="input" id="email" type="email" name="email" autocomplete="email" value="<?= e(old('email')) ?>" required>
                    <?php if (isset($errors['email'])): ?><span class="error-text"><?= e($errors['email']) ?></span><?php endif; ?>
                </div>
                <button class="btn btn-brand btn-block btn-lg mt-2" type="submit"><i class="fa-solid fa-paper-plane"></i> Send me a link</button>
            </form>
            <p class="help mt-2 mb-0 text-center">
                Remembered it? <a class="view-all" href="<?= url('login.php') ?>">Back to the login page</a><br>
                No email on your account? Call us on <?= e(COMPANY_PHONE_LINES) ?>.
            </p>
        </div>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
