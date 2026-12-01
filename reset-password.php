<?php
/** Sets a new password from the one-time link sent by forgot-password.php. */
require_once __DIR__ . '/config.php';

$token = trim(input('token'));
$errors = [];
$reset = null;

if ($token !== '' && has_tables('password_resets')) {
    $stmt = db()->prepare('SELECT r.*, u.email, u.first_name, u.last_name, u.bidder_number, u.status
        FROM password_resets r JOIN users u ON u.id = r.user_id
        WHERE r.token_hash = ? AND r.used_at IS NULL AND r.expires_at > NOW() LIMIT 1');
    $stmt->execute([hash('sha256', $token)]);
    $reset = $stmt->fetch() ?: null;
}

if ($reset && is_post()) {
    require_csrf();
    $new = (string) ($_POST['password'] ?? '');
    if (strlen($new) < 8) {
        $errors['password'] = 'Use at least 8 characters.';
    } elseif ($new !== (string) ($_POST['password_confirm'] ?? '')) {
        $errors['password_confirm'] = 'The two passwords do not match.';
    }
    if (!$errors) {
        db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([password_hash($new, PASSWORD_DEFAULT), $reset['user_id']]);
        db()->prepare('UPDATE password_resets SET used_at = NOW() WHERE id = ?')->execute([$reset['id']]);

        $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$reset['user_id']]);
        login_user($stmt->fetch());
        flash('success', 'Your password has been changed and you are signed in.');
        redirect(url('account.php'));
    }
}

$page_title = 'Set a new password';
$page_description = 'Choose a new password for your ' . SITE_NAME . ' account.';
require __DIR__ . '/includes/header.php';
?>

<section class="auth-wrap">
    <div class="auth-form-col">
        <div class="auth-card form-card" style="max-width:480px">
            <span class="eyebrow"><i class="fa-solid fa-key"></i> Password help</span>
            <?php if (!$reset): ?>
                <h1 style="font-size:2rem">That link has expired</h1>
                <p class="text-muted">Links last an hour and can only be used once. Ask for a new one and we will send
                   it straight away.</p>
                <a class="btn btn-brand btn-block btn-lg mt-2" href="<?= url('forgot-password.php') ?>">Send me a new link</a>
                <p class="help mt-2 mb-0 text-center">Still stuck? Call us on <?= e(COMPANY_PHONE_LINES) ?>.</p>
            <?php else: ?>
                <h1 style="font-size:2rem">Set a new password</h1>
                <p class="text-muted">For <strong><?= e($reset['email']) ?></strong><?= $reset['bidder_number'] ? ' · bidder ' . e($reset['bidder_number']) : '' ?>.</p>
                <form method="post" class="mt-2" novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="token" value="<?= e($token) ?>">
                    <div class="field<?= isset($errors['password']) ? ' field-error' : '' ?>">
                        <label for="password">New password</label>
                        <input class="input" id="password" type="password" name="password" autocomplete="new-password" minlength="8" required>
                        <?php if (isset($errors['password'])): ?><span class="error-text"><?= e($errors['password']) ?></span><?php endif; ?>
                    </div>
                    <div class="field<?= isset($errors['password_confirm']) ? ' field-error' : '' ?>">
                        <label for="password_confirm">Type it again</label>
                        <input class="input" id="password_confirm" type="password" name="password_confirm" autocomplete="new-password" minlength="8" required>
                        <?php if (isset($errors['password_confirm'])): ?><span class="error-text"><?= e($errors['password_confirm']) ?></span><?php endif; ?>
                    </div>
                    <button class="btn btn-brand btn-block btn-lg mt-2" type="submit"><i class="fa-solid fa-lock"></i> Save and sign in</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
