<?php
/**
 * Admin → Announcements. The scrolling messages in the bar at the top of every page.
 * With nothing in the list the site falls back to its built-in messages.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

if (!has_tables('announcements')) {
    $admin_title = 'Announcements';
    $admin_nav = 'announcements';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Announcements');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}

$pdo = db();

if (is_post()) {
    require_csrf();
    $id = (int) input('id');
    $action = input('action');

    if ($action === 'add' && trim(input('message')) !== '') {
        $next = (int) $pdo->query('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM announcements')->fetchColumn();
        $pdo->prepare('INSERT INTO announcements (message, sort_order) VALUES (?, ?)')
            ->execute([mb_substr(trim(input('message')), 0, 255), $next]);
        flash('success', 'Message added.');
    } elseif ($action === 'save' && $id > 0) {
        $pdo->prepare('UPDATE announcements SET message = ?, sort_order = ? WHERE id = ?')
            ->execute([mb_substr(trim(input('message')), 0, 255), (int) input('sort_order'), $id]);
        flash('success', 'Message updated.');
    } elseif ($action === 'toggle' && $id > 0) {
        $pdo->prepare('UPDATE announcements SET is_active = 1 - is_active WHERE id = ?')->execute([$id]);
        flash('success', 'Message switched.');
    } elseif ($action === 'delete' && $id > 0) {
        $pdo->prepare('DELETE FROM announcements WHERE id = ?')->execute([$id]);
        flash('success', 'Message deleted.');
    } elseif ($action === 'defaults') {
        $insert = $pdo->prepare('INSERT INTO announcements (message, sort_order) VALUES (?, ?)');
        foreach (announcement_defaults() as $index => $message) {
            $insert->execute([$message, ($index + 1) * 10]);
        }
        flash('success', 'The built-in messages were copied in — edit them as you like.');
    }
    redirect(url('admin/announcements.php'));
}

$rows = $pdo->query('SELECT * FROM announcements ORDER BY sort_order, id')->fetchAll();

$admin_title = 'Announcements';
$admin_nav = 'announcements';
require APP_ROOT . '/includes/admin-header.php';
?>

<div class="form-grid" style="align-items:start">
    <form class="admin-card" method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add">
        <h2>Add a message</h2>
        <p>These scroll across the green bar at the very top of the website. Keep them short — a sale date,
           a reminder about the deposit, viewing times.</p>
        <div class="field">
            <label for="message">Message</label>
            <input class="input" id="message" name="message" maxlength="255" required placeholder="Next live auction: Saturday 10:00 at the warehouse">
        </div>
        <button class="btn btn-brand mt-2" type="submit"><i class="fa-solid fa-plus"></i> Add message</button>
        <?php if (!$rows): ?>
            <hr class="divider">
            <p class="mb-0">The list is empty, so the site is showing its built-in messages.</p>
            <button class="btn btn-outline mt-2" type="submit" name="action" value="defaults">Copy the built-in messages in</button>
        <?php endif; ?>
    </form>

    <div class="admin-card table-wrap">
        <h2>Messages (<?= count($rows) ?>)</h2>
        <table class="table">
            <thead><tr><th>Order</th><th>Message</th><th>Shown</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <form method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                        <td><input class="input" name="sort_order" type="number" value="<?= (int) $row['sort_order'] ?>" style="width:80px"></td>
                        <td><input class="input" name="message" value="<?= e($row['message']) ?>" maxlength="255"></td>
                        <td><span class="status-tag <?= $row['is_active'] ? 'green' : 'red' ?>"><?= $row['is_active'] ? 'yes' : 'no' ?></span></td>
                        <td class="row" style="flex-wrap:nowrap">
                            <button class="btn btn-brand btn-sm" name="action" value="save">Save</button>
                            <button class="btn btn-outline btn-sm" name="action" value="toggle"><?= $row['is_active'] ? 'Hide' : 'Show' ?></button>
                            <button class="btn btn-outline btn-sm" name="action" value="delete" data-confirm="Delete this message?">Delete</button>
                        </td>
                    </form>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="4" class="text-muted">No messages — the built-in ones are being used.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
