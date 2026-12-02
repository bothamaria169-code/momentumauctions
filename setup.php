<?php
/**
 * First-run setup, in the browser (shared hosting has no Terminal):
 *   1. creates the tables from database/schema.sql and runs the database updates;
 *   2. creates the first admin login, with a generated password shown once.
 * It locks itself the moment an admin exists: after that it only points to the login page.
 * The old site's data comes across next, from Admin → Old site data.
 */
require_once __DIR__ . '/config.php';
require_once APP_ROOT . '/includes/migrations.php';

$pdo = db();
$hasTables = has_tables('users', 'vehicles', 'settings');
$adminCount = $hasTables ? (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn() : 0;
$done = null;      // the new admin's login, shown once
$error = '';

if (is_post() && $adminCount === 0) {
    require_csrf();
    if (input('step') === 'tables' && !$hasTables) {
        try {
            $schema = (string) preg_replace('/^\s*--.*$/m', '', (string) file_get_contents(APP_ROOT . '/database/schema.sql'));
            foreach (preg_split('/;\s*(?:\R|$)/', $schema) ?: [] as $statement) {
                if (trim($statement) !== '') {
                    $pdo->exec($statement);
                }
            }
            run_migrations($pdo);
            flash('success', 'The tables are ready. Now create your admin login.');
        } catch (Throwable $e) {
            $error = 'The tables could not be created: ' . $e->getMessage();
        }
        if ($error === '') {
            redirect(url('setup.php'));
        }
    } elseif (input('step') === 'admin' && $hasTables) {
        $email = strtolower(trim(input('email')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid email address for the admin login.';
        } else {
            $password = substr(strtr(base64_encode(random_bytes(15)), '+/=', 'kMq'), 0, 16);
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $find = $pdo->prepare('SELECT id FROM users WHERE email = ?');
            $find->execute([$email]);
            if ($id = $find->fetchColumn()) {
                $pdo->prepare("UPDATE users SET password_hash = ?, role = 'admin', status = 'active' WHERE id = ?")->execute([$hash, (int) $id]);
            } else {
                $pdo->prepare("INSERT INTO users (first_name, last_name, email, phone, password_hash, role) VALUES ('Momentum', 'Admin', ?, ?, ?, 'admin')")
                    ->execute([$email, COMPANY_PHONE, $hash]);
                $id = (int) $pdo->lastInsertId();
            }
            $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
            $stmt->execute([(int) $id]);
            login_user($stmt->fetch());
            $done = ['email' => $email, 'password' => $password];
            $adminCount = 1;
        }
    }
}

// A plain page: the site's header reads tables that may not exist yet.
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Set up <?= e(SITE_NAME) ?></title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Montserrat:wght@600;700;800&family=Inter:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" referrerpolicy="no-referrer">
<link rel="stylesheet" href="<?= asset('css/style.css') ?>">
<link rel="stylesheet" href="<?= asset('css/momentum.css') ?>">
</head>
<body style="background:#f4f5fb">
<div style="text-align:center;padding:2rem 1rem 0"><img src="<?= asset('img/momentum-logo.png') ?>" alt="<?= e(SITE_NAME) ?>" width="200" height="70" style="height:70px;width:auto"></div>
<?php foreach (array_filter(['success' => flash('success'), 'error' => flash('error')]) as $type => $msg): ?>
    <div class="flash-stack"><div class="flash flash-<?= e($type) ?>"><?= e($msg) ?></div></div>
<?php endforeach; ?>
<section class="section">
    <div class="container" style="max-width:720px">
        <div class="form-card">
            <h1 style="margin-top:0">Set up <?= e(SITE_NAME) ?></h1>

            <?php if ($error !== ''): ?><div class="flash flash-error mb-1"><?= e($error) ?></div><?php endif; ?>

            <?php if ($done): ?>
                <div class="callout callout-ok">
                    <h3><i class="fa-solid fa-circle-check"></i> Your admin login is ready</h3>
                    <p><strong>Email:</strong> <?= e($done['email']) ?><br>
                       <strong>Password:</strong> <code style="font-size:1.15rem;user-select:all"><?= e($done['password']) ?></code></p>
                    <p class="mb-0"><strong>Copy the password now.</strong> It is shown only on this screen. You are already logged in, and you can change it later under My account.</p>
                </div>
                <h2>Next: bring the old site's data across</h2>
                <p>Lots, photos, users, testimonials and guides from the old Momentum database, in one click.</p>
                <a class="btn btn-brand btn-lg" href="<?= url('admin/old-site.php') ?>"><i class="fa-solid fa-database"></i> Open Old site data</a>

            <?php elseif ($adminCount > 0): ?>
                <p>Setup is finished: the tables and an admin login exist, so this page is locked.</p>
                <p>Database updates after a deploy: <strong>Admin → System check → Run database update</strong>.<br>
                   The old site's data: <strong>Admin → Old site data</strong>.</p>
                <a class="btn btn-brand" href="<?= url('login.php', ['redirect' => '/admin/']) ?>">Log in to the admin</a>

            <?php elseif (!$hasTables): ?>
                <p><strong>Step 1 of 2.</strong> The database is connected (<code><?= e(DB_NAME) ?></code>) but it is empty. This creates every table the site needs.</p>
                <form method="post">
                    <?= csrf_field() ?><input type="hidden" name="step" value="tables">
                    <button class="btn btn-brand btn-lg" type="submit"><i class="fa-solid fa-table"></i> Create the tables</button>
                </form>

            <?php else: ?>
                <p><strong>Step 2 of 2.</strong> The tables are ready. Create the admin login; a strong password is generated for you.</p>
                <form method="post">
                    <?= csrf_field() ?><input type="hidden" name="step" value="admin">
                    <div class="field"><label for="email">Admin email</label>
                        <input class="input" id="email" type="email" name="email" value="<?= e(input('email', 'admin@momentumauctions.co.za')) ?>" required></div>
                    <button class="btn btn-brand btn-lg mt-1" type="submit"><i class="fa-solid fa-user-shield"></i> Create my admin login</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</section>
</body>
</html>
