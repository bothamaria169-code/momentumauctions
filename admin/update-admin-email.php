<?php
/**
 * Moves the admin account and the site's mail settings onto admin@momentumauctions.co.za.
 *
 * Two ways to run it:
 *   - In the browser: log in as admin, open /admin/update-admin-email.php, press the button.
 *   - From the command line (cPanel Terminal or SSH):
 *       php admin/update-admin-email.php
 *       php admin/update-admin-email.php --email=someone@momentumauctions.co.za
 *
 * What it changes:
 *   - the admin login: the admin account still on an old address takes the new one
 *     (the password stays the same);
 *   - Admin → Email: the office address (where enquiries go), the "from" address and the
 *     mailbox username, which are saved in the database and win over .env.
 *
 * Safe to run more than once: anything already on the new address is left alone.
 */
declare(strict_types=1);

const NEW_ADMIN_EMAIL = 'admin@momentumauctions.co.za';

require_once dirname(__DIR__) . '/config.php';

$cli = PHP_SAPI === 'cli';
$target = NEW_ADMIN_EMAIL;
if ($cli) {
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--email=')) {
            $target = strtolower(trim(substr($arg, 8)));
        }
    }
} else {
    require_admin();
}

/** @return list<string> what was done, one line each */
function update_admin_email(string $target): array
{
    if (!filter_var($target, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException($target . ' is not a valid email address.');
    }
    $pdo = db();
    $done = [];

    // 1. The admin login.
    $owner = $pdo->prepare('SELECT id, role FROM users WHERE email = ?');
    $owner->execute([$target]);
    $existing = $owner->fetch();
    if ($existing && $existing['role'] !== 'admin') {
        throw new RuntimeException('A bidder account already uses ' . $target
            . ' (user #' . $existing['id'] . '). Change that account\'s email first, then run this again.');
    }
    if ($existing) {
        $done[] = 'Admin login: already ' . $target . ' (user #' . $existing['id'] . ') — unchanged.';
    } else {
        // The original admin account first, otherwise the oldest admin.
        $admin = $pdo->query("SELECT id, email FROM users WHERE role = 'admin'
            ORDER BY (email = 'admin@momentum.co.za') DESC, id ASC LIMIT 1")->fetch();
        if (!$admin) {
            throw new RuntimeException('There is no admin account to update.');
        }
        $pdo->prepare('UPDATE users SET email = ? WHERE id = ?')->execute([$target, (int) $admin['id']]);
        $done[] = 'Admin login: ' . $admin['email'] . ' → ' . $target . ' (user #' . $admin['id'] . '). The password is unchanged.';
    }

    // 2. Admin → Email settings, which override .env.
    if (has_tables('settings')) {
        foreach ([
            'mail_admin'      => 'Office address (enquiries go here)',
            'mail_from_email' => 'Sent from',
            'mail_username'   => 'Mailbox username',
        ] as $key => $label) {
            $before = setting($key);
            if (strcasecmp($before, $target) === 0) {
                $done[] = $label . ': already ' . $target . '.';
                continue;
            }
            set_setting($key, $target);
            $done[] = $label . ': ' . ($before !== '' ? $before : '(from .env)') . ' → ' . $target . '.';
        }
    }
    return $done;
}

if ($cli) {
    try {
        foreach (update_admin_email($target) as $line) {
            echo $line, PHP_EOL;
        }
        echo 'Done. Log in with ', $target, ' from now on.', PHP_EOL;
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, 'Not changed: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
}

$report = null;
if (is_post()) {
    require_csrf();
    try {
        $report = update_admin_email($target);
        flash('success', 'Updated. Log in with ' . $target . ' from now on.');
    } catch (Throwable $e) {
        flash('error', 'Nothing was changed: ' . $e->getMessage());
    }
}

$admins = db()->query("SELECT id, email, first_name, last_name FROM users WHERE role = 'admin' ORDER BY id")->fetchAll();
$config = mail_config();

$admin_title = 'Update the admin email';
$admin_nav = 'email';
require APP_ROOT . '/includes/admin-header.php';
?>

<div class="admin-card">
    <h2>Move the admin address to <?= e($target) ?></h2>
    <p>This changes the admin login and the addresses the site sends from and sends enquiries to. Passwords are not
       touched — the mailbox password still lives under <a href="<?= url('admin/email.php') ?>">Admin &rarr; Email</a>
       or in <code>.env</code>.</p>

    <table class="table">
        <thead><tr><th></th><th>Now</th><th>After</th></tr></thead>
        <tbody>
        <?php foreach ($admins as $row): ?>
            <tr><td>Admin login #<?= (int) $row['id'] ?></td><td><?= e($row['email']) ?></td><td><?= e($target) ?></td></tr>
            <?php break; // only the first one moves ?>
        <?php endforeach; ?>
        <tr><td>Office address</td><td><?= e((string) $config['admin']) ?></td><td><?= e($target) ?></td></tr>
        <tr><td>Sent from</td><td><?= e((string) $config['from_email']) ?></td><td><?= e($target) ?></td></tr>
        <tr><td>Mailbox username</td><td><?= e((string) $config['username'] ?: '—') ?></td><td><?= e($target) ?></td></tr>
        </tbody>
    </table>

    <form method="post" class="mt-2">
        <?= csrf_field() ?>
        <button class="btn btn-brand" type="submit" data-confirm="Change the admin email to <?= e($target) ?>?">
            <i class="fa-solid fa-envelope"></i> Update to <?= e($target) ?>
        </button>
    </form>

    <?php if ($report): ?>
        <ul class="mt-2">
            <?php foreach ($report as $line): ?><li><?= e($line) ?></li><?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
