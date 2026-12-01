<?php
/**
 * Admin → Import a spreadsheet. Upload a CSV of lots, see exactly what it would do,
 * then write it in.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();
require_once APP_ROOT . '/includes/csv-import.php';

if (input('template') !== '') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="momentum-vehicle-template.csv"');
    echo csv_template();
    exit;
}

$preview = null;
$parseErrors = [];

if (is_post()) {
    require_csrf();
    $action = input('action');

    if ($action === 'preview') {
        $contents = '';
        if (($_FILES['csv']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file($_FILES['csv']['tmp_name'])) {
            if (($_FILES['csv']['size'] ?? 0) > 4 * 1024 * 1024) {
                $parseErrors[] = 'That file is larger than 4 MB.';
            } else {
                $contents = (string) file_get_contents($_FILES['csv']['tmp_name']);
            }
        } elseif (trim(input('pasted')) !== '') {
            $contents = input('pasted');
        } else {
            $parseErrors[] = 'Choose a CSV file, or paste the rows into the box.';
        }

        if ($contents !== '') {
            $parsed = csv_parse($contents);
            $parseErrors = array_merge($parseErrors, $parsed['errors']);
            if ($parsed['rows']) {
                $preview = csv_preview($parsed['rows']);
                $_SESSION['csv_preview'] = $preview;
                $_SESSION['csv_event'] = (int) input('auction_event_id') ?: null;
            } elseif (!$parseErrors) {
                $parseErrors[] = 'No rows were found under the headings.';
            }
        }
    }

    if ($action === 'apply') {
        $stored = $_SESSION['csv_preview'] ?? null;
        if (!is_array($stored) || !$stored) {
            flash('error', 'That upload has expired — please upload the file again.');
        } else {
            @set_time_limit(180);
            $result = csv_apply($stored, $_SESSION['csv_event'] ?? null);
            unset($_SESSION['csv_preview'], $_SESSION['csv_event']);
            flash('success', sprintf('%d lot(s) added, %d updated, %d skipped, %d photo link(s) stored.',
                $result['added'], $result['updated'], $result['skipped'], $result['images']));
            if ($result['messages']) {
                flash('info', implode(' · ', array_slice($result['messages'], 0, 5)));
            }
        }
        redirect(url('admin/import-csv.php'));
    }
}

$events = db()->query('SELECT id, title, ends_at FROM auction_events ORDER BY ends_at DESC LIMIT 30')->fetchAll();
$summary = ['add' => 0, 'update' => 0, 'skip' => 0];
foreach ($preview ?? [] as $item) {
    $summary[$item['action']]++;
}

$admin_title = 'Import a spreadsheet';
$admin_nav = 'csv';
require APP_ROOT . '/includes/admin-header.php';
?>

<div class="form-grid" style="align-items:start">
    <form class="admin-card" method="post" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="preview">
        <h2>Upload your list</h2>
        <p>Save your spreadsheet as CSV and upload it here. Lots are matched on the <strong>stock code</strong>:
           a code we already have is updated, anything else is added as a draft.</p>
        <div class="field">
            <label for="csv">CSV file</label>
            <input class="input" id="csv" name="csv" type="file" accept=".csv,text/csv">
        </div>
        <div class="field">
            <label for="pasted">…or paste the rows</label>
            <textarea class="textarea" id="pasted" name="pasted" rows="5" spellcheck="false" placeholder="stock_code,make,model,year,opening_bid"></textarea>
        </div>
        <div class="field">
            <label for="auction_event_id">Put them in this auction (optional)</label>
            <select class="select" id="auction_event_id" name="auction_event_id">
                <option value="">Leave as they are</option>
                <?php foreach ($events as $event): ?>
                    <option value="<?= (int) $event['id'] ?>"><?= e($event['title']) ?> — <?= e(format_datetime($event['ends_at'], 'j M Y')) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="btn btn-brand mt-2" type="submit"><i class="fa-solid fa-eye"></i> Check the file</button>
        <p class="help mt-1 mb-0">Nothing is written until you have seen the summary and pressed Import.</p>
    </form>

    <div class="admin-card">
        <h2>Columns</h2>
        <p>Only <strong>make</strong> and <strong>model</strong> are required. Everything else is optional, and any
           column we do not recognise is ignored.</p>
        <ul class="spec-list">
            <li><span>stock_code</span><span>Used to match an existing lot</span></li>
            <li><span>category</span><span><?= e(implode(', ', array_keys(CATEGORIES))) ?></span></li>
            <li><span>year, mileage</span><span>Numbers</span></li>
            <li><span>fuel, transmission, colour, body_type, condition</span><span>Free text</span></li>
            <li><span>opening_bid, reserve, price</span><span>Rands; R and spaces are fine</span></li>
            <li><span>status</span><span>draft, active, coming_soon, sold, ended, withdrawn</span></li>
            <li><span>closes</span><span>e.g. 2026-11-20 10:00</span></li>
            <li><span>images</span><span>Web addresses, separated by | or a comma</span></li>
        </ul>
        <a class="btn btn-outline" href="<?= url('admin/import-csv.php', ['template' => 1]) ?>"><i class="fa-solid fa-download"></i> Download a template</a>
    </div>
</div>

<?php if ($parseErrors): ?>
    <div class="admin-card" style="border-left:4px solid var(--live)">
        <h2>That file could not be read</h2>
        <ul class="check-list mb-0"><?php foreach ($parseErrors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
    </div>
<?php endif; ?>

<?php if ($preview): ?>
    <div class="admin-card table-wrap">
        <h2>What this will do</h2>
        <p><strong><?= $summary['add'] ?></strong> to add &middot; <strong><?= $summary['update'] ?></strong> to update
           &middot; <strong><?= $summary['skip'] ?></strong> to skip</p>
        <table class="table">
            <thead><tr><th>Line</th><th>Stock code</th><th>Vehicle</th><th>Opening bid</th><th>What happens</th></tr></thead>
            <tbody>
            <?php foreach (array_slice($preview, 0, 100) as $item): $row = $item['row']; ?>
                <tr>
                    <td><?= (int) ($row['_line'] ?? 0) ?></td>
                    <td><?= e((string) ($row['stock_code'] ?? '')) ?></td>
                    <td><?= e(trim(($row['year'] ?? '') . ' ' . ($row['make'] ?? '') . ' ' . ($row['model'] ?? ''))) ?></td>
                    <td><?= $row['starting_bid'] ?? '' ? e(format_rand((float) preg_replace('/[^\d.]/', '', (string) $row['starting_bid']))) : '—' ?></td>
                    <td>
                        <span class="status-tag <?= ['add' => 'green', 'update' => 'navy', 'skip' => 'red'][$item['action']] ?>"><?= e($item['action']) ?></span>
                        <?= $item['problem'] ? '<br><span class="help">' . e($item['problem']) . '</span>' : '' ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php if (count($preview) > 100): ?><p class="help">Showing the first 100 of <?= count($preview) ?> rows.</p><?php endif; ?>
        <form method="post" class="mt-2">
            <?= csrf_field() ?>
            <button class="btn btn-brand" name="action" value="apply" data-confirm="Import these rows now?"><i class="fa-solid fa-file-import"></i> Import <?= $summary['add'] + $summary['update'] ?> lot(s)</button>
        </form>
    </div>
<?php endif; ?>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
