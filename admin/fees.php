<?php
/**
 * Admin → Fees & terms. The fees and deadlines quoted in the auction terms, the auction
 * calculator, the bidder dashboard and pre-auction invoices (includes/auction-terms.php).
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

if (!has_tables('settings')) {
    $admin_title = 'Fees & terms';
    $admin_nav = 'fees';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Fees & terms');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}

if (is_post() && input('action') === 'assistant_claude') {
    require_csrf();
    if (input('remove') === '1') {
        set_setting('claude_api_key', '');
        flash('success', 'Claude key removed — Ask Momentum uses the Groq connection again.');
    } else {
        if (trim((string) ($_POST['claude_api_key'] ?? '')) !== '') {
            set_setting('claude_api_key', trim((string) $_POST['claude_api_key']));
        }
        if (isset(CLAUDE_MODELS[input('claude_model')])) {
            set_setting('claude_model', input('claude_model'));
        }
        $err = '';
        $ok = claude_key() !== '' && claude_chat([['role' => 'user', 'content' => 'Reply with the single word: ready']], $err, 20) !== '';
        flash($ok ? 'success' : 'error', $ok ? 'Claude is connected — Ask Momentum now runs on Claude.' : 'Claude did not answer: ' . ($err ?: 'no key saved') . '. Check the key and try again.');
    }
    redirect(url('admin/fees.php') . '#assistant');
}
if (is_post() && input('action') === 'assistant_learn') {
    require_csrf();
    $n = assistant_site_faqs_refresh();
    flash($n ? 'success' : 'error', $n ? 'Ask Momentum has read the site again: ' . $n . ' published answers learned.' : 'The site pages could not be read just now — try again in a minute.');
    redirect(url('admin/fees.php') . '#assistant');
}
if (is_post() && input('action') === 'assistant') {
    require_csrf();
    set_setting('assistant_on', setting('assistant_on', '1') === '1' ? '0' : '1');
    flash('success', setting('assistant_on', '1') === '1' ? 'Ask Momentum is on: the chat assistant shows on the website.' : 'Ask Momentum is off.');
    redirect(url('admin/fees.php') . '#assistant');
}
if (is_post()) {
    require_csrf();
    foreach (array_keys(AUCTION_TERMS) as $name) {
        $value = str_replace([' ', ','], ['', '.'], (string) input($name));
        set_setting('terms_' . $name, is_numeric($value) ? (string) max(0, round((float) $value, 2)) : '');
    }
    flash('success', 'Saved. The terms page, the auction calculator and new invoices use these figures from now on.');
    redirect(url('admin/fees.php'));
}

$admin_title = 'Fees & terms';
$admin_nav = 'fees';
require APP_ROOT . '/includes/admin-header.php';
?>

<form class="admin-card" method="post">
    <?= csrf_field() ?>
    <h2>Fees and deadlines</h2>
    <p>These figures appear in the <a href="<?= url('terms.php') ?>" target="_blank">auction terms</a>, the auction
       calculator on every lot page, the bidder dashboard and pre-auction invoices. Change one here and it changes everywhere.
       Invoices already sent keep the fee they were made with.</p>
    <div class="form-grid">
        <?php foreach (AUCTION_TERMS as $name => [$default, $label, $unit, $help]): ?>
            <div class="field">
                <label for="<?= $name ?>"><?= e($label) ?> <span class="help">(<?= e($unit) ?>)</span></label>
                <input class="input" id="<?= $name ?>" name="<?= $name ?>" inputmode="decimal"
                       value="<?= e(rtrim(rtrim(number_format(auction_term($name), 2, '.', ''), '0'), '.')) ?>">
                <span class="help"><?= e($help) ?></span>
            </div>
        <?php endforeach; ?>
    </div>
    <button class="btn btn-brand mt-2" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save</button>
</form>

<div class="admin-card">
    <h2>Set elsewhere</h2>
    <ul class="mb-0">
        <li><strong>Registration deposit:</strong> <?= e(registration_deposit_range()) ?> (BIDDER_DEPOSIT in the server's .env).</li>
        <li><strong>Cash deal reservation:</strong> 50% of the price under R100 000, 30% from R100 000 (Admin → Invoices can change it per quote).</li>
        <li><strong>VAT:</strong> <?= (int) round(VAT_RATE * 100) ?>%.</li>
        <li><strong>Company details:</strong> <?= e(COMPANY_LEGAL_NAME) ?> · <?= e(COMPANY_REGISTRATION) ?>.</li>
    </ul>
</div>

<div class="admin-card" id="assistant">
    <h2><i class="fa-solid fa-comments"></i> Ask Momentum — the website assistant</h2>
    <p class="help">A chat bubble on every public page. It answers questions about bidding, Cash Deal, in-house finance and costs using the figures on this page
        (they update it automatically), knows the vehicle a visitor is looking at, and turns call-back requests into enquiries in your Inbox.
        It uses the AI connection set under Social media.
        <?php if (!assistant_ready() && setting('assistant_on', '1') === '1'): ?><br><strong>No AI is connected yet, so the assistant is hidden: add a Claude key below (or set up Groq under Social media).</strong><?php endif; ?></p>
    <?php $aOk = json_decode(setting('assistant_last_ok', ''), true); $aErr = json_decode(setting('assistant_last_error', ''), true); ?>
    <p class="help">Last answer: <strong><?= $aOk ? e(format_datetime(date('Y-m-d H:i:s', (int) $aOk['at']), 'j M H:i')) . ' (' . e((string) $aOk['model']) . ')' : 'none yet' ?></strong>
        <?php if ($aErr && (!$aOk || $aErr['at'] > $aOk['at'])): ?><br><span style="color:#b42318">Last problem, <?= e(format_datetime(date('Y-m-d H:i:s', (int) $aErr['at']), 'j M H:i')) ?>: <?= e((string) $aErr['error']) ?></span><?php endif; ?></p>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="assistant">
        Status: <strong><?= setting('assistant_on', '1') === '1' ? 'On' : 'Off' ?></strong>
        <button class="btn btn-outline btn-sm"><?= setting('assistant_on', '1') === '1' ? 'Switch off' : 'Switch on' ?></button></form>
    <form method="post" class="mt-1 form-grid" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="action" value="assistant_claude">
        <p class="help field-full mb-0"><strong>Run it on Claude:</strong> <?= assistant_provider() === 'claude' ? 'connected ✓ — Ask Momentum is running on Claude.' : 'paste a Claude API key from console.anthropic.com (Settings → API keys). Until then it uses the Groq connection.' ?></p>
        <div class="field"><label>Claude API key</label><input class="input" type="password" name="claude_api_key" placeholder="<?= claude_key() !== '' ? 'Saved — leave empty to keep it' : 'sk-ant-…' ?>"></div>
        <div class="field"><label>Model</label><select class="select" name="claude_model"><?php foreach (CLAUDE_MODELS as $id => $label): ?><option value="<?= e($id) ?>"<?= setting('claude_model', 'claude-sonnet-5-5') === $id ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
        <div class="field-full row" style="gap:.5rem"><button class="btn btn-brand btn-sm">Save &amp; test Claude</button>
            <?php if (claude_key() !== ''): ?><button class="btn btn-outline btn-sm" name="remove" value="1">Remove the key</button><?php endif; ?></div>
    </form>
    <?php $kb = json_decode(setting('assistant_kb', ''), true); ?>
    <form method="post" class="mt-1"><?= csrf_field() ?><input type="hidden" name="action" value="assistant_learn">
        <span class="help">What it knows: every fee and rule on this page, the vehicles on sale now, and the questions answered on How it works, Live auction, Cash Deal and In-house finance
            <?= is_array($kb) ? '(' . (int) ($kb['count'] ?? 0) . ' answers, read ' . e(format_datetime(date('Y-m-d H:i:s', (int) $kb['at']), 'j M H:i')) . '; it re-reads them daily)' : '(not read yet)' ?>.</span>
        <button class="btn btn-outline btn-sm">Read the site again now</button></form>
</div>
<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
