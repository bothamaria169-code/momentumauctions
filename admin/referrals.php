<?php
/**
 * Admin → Bring a buyer. Turn the referral programme on by typing the reward, see who
 * brought whom, and tick a reward off once it is paid (includes/referrals.php).
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

if (!has_column('users', 'referral_code')) {
    $admin_title = 'Bring a buyer';
    $admin_nav = 'referrals';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Bring a buyer');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}

if (is_post()) {
    require_csrf();
    $action = input('action');
    if ($action === 'settings') {
        set_setting('referral_reward', mb_substr(trim(input('referral_reward')), 0, 80));
        flash('success', referral_reward() !== ''
            ? 'Saved. Every bidder now has a Bring a buyer link under My account.'
            : 'Saved. Bring a buyer is switched off: the links are hidden until a reward is filled in.');
    } elseif (in_array($action, ['rewarded', 'unrewarded'], true)) {
        db()->prepare('UPDATE users SET referral_rewarded_at = ' . ($action === 'rewarded' ? 'NOW()' : 'NULL') . ' WHERE id = ? AND referred_by IS NOT NULL')
            ->execute([(int) input('id')]);
        flash('success', $action === 'rewarded' ? 'Marked as paid.' : 'Marked as not paid.');
    }
    redirect(url('admin/referrals.php'));
}

$rows = referrals_all();
$due = count(array_filter($rows, static fn(array $r): bool => (int) $r['bought'] > 0 && !$r['referral_rewarded_at']));

$admin_title = 'Bring a buyer';
$admin_nav = 'referrals';
require APP_ROOT . '/includes/admin-header.php';
?>

<form class="admin-card" method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="settings">
    <h2>Bring a buyer <?= referrals_on() ? '<span class="status-tag green">on</span>' : '<span class="status-tag">off</span>' ?></h2>
    <p>Every registered bidder gets a personal link under <em>My account → Bring a buyer</em> to share on WhatsApp.
       When somebody registers through it within 30 days and then <strong>buys a vehicle</strong> (wins on auction, or pays a
       pre-auction or finance invoice), the bidder who shared it has earned the reward below. You pay it and tick it off here.</p>
    <div class="form-grid">
        <div class="field">
            <label for="referral_reward">Reward per buyer they bring</label>
            <input class="input" id="referral_reward" name="referral_reward" value="<?= e(referral_reward()) ?>" placeholder="e.g. R500 fuel voucher" maxlength="80">
            <span class="help">Shown to bidders exactly as typed. Leave empty to switch Bring a buyer off.</span>
        </div>
    </div>
    <button class="btn btn-brand mt-2" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save</button>
</form>

<div class="admin-card table-wrap">
    <h2>Who brought whom <?= $due ? '<span class="status-tag yellow">' . $due . ' reward' . ($due === 1 ? '' : 's') . ' to pay</span>' : '' ?></h2>
    <table class="table">
        <thead><tr><th>New bidder</th><th>Brought by</th><th>Registered</th><th>Bought</th><th>Reward</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $row): $bought = (int) $row['bought']; ?>
            <tr>
                <td><strong><?= e(trim($row['first_name'] . ' ' . $row['last_name'])) ?></strong><br><small class="text-muted"><?= e($row['email']) ?></small></td>
                <td><?= e(trim($row['r_first'] . ' ' . $row['r_last'])) ?><br><small class="text-muted"><?= e($row['r_phone'] ?: $row['r_email']) ?></small></td>
                <td><?= e(format_datetime($row['created_at'], 'j M Y')) ?></td>
                <td><?= $bought > 0 ? '<span class="status-tag green">' . $bought . ' vehicle' . ($bought === 1 ? '' : 's') . '</span>' : '<span class="help">not yet</span>' ?></td>
                <td>
                    <form method="post" class="inline-form">
                        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                        <?php if ($row['referral_rewarded_at']): ?>
                            <span class="status-tag green">paid <?= e(format_datetime($row['referral_rewarded_at'], 'j M')) ?></span>
                            <button class="btn btn-outline btn-sm" name="action" value="unrewarded">Undo</button>
                        <?php elseif ($bought > 0): ?>
                            <?php $wa = wa_link_to($row['r_phone'], 'Hi ' . $row['r_first'] . ', thank you for bringing ' . $row['first_name'] . ' to ' . SITE_NAME . '! Your reward (' . referral_reward() . ') is ready. When suits you to collect it?'); ?>
                            <?php if ($wa !== ''): ?><a class="btn btn-outline btn-sm" href="<?= e($wa) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> Tell them</a><?php endif; ?>
                            <button class="btn btn-brand btn-sm" name="action" value="rewarded">Mark paid</button>
                        <?php else: ?>
                            <span class="help">due once they buy</span>
                        <?php endif; ?>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="5" class="text-muted">Nobody has registered through a Bring a buyer link yet.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
