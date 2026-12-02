<?php
/**
 * Admin → Settings & reports → Lead sources: where registrations, finance applications,
 * Pre-Auction requests and questions came from, so the office knows which effort brings buyers.
 * See includes/lead-sources.php.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

$days = in_array((int) input('days'), [7, 30, 90, 365], true) ? (int) input('days') : 30;
$report = lead_source_report($days);
$pct = static fn(int $n): string => $report['all'] > 0 ? round($n * 100 / $report['all']) . '%' : '–';

$admin_title = 'Lead sources';
$admin_nav = 'leadsources';
require APP_ROOT . '/includes/admin-header.php';
?>
<div class="admin-card">
    <form method="get" class="row" style="gap:.5rem;align-items:center;flex-wrap:wrap">
        <strong>Leads in the last</strong>
        <?php foreach ([7 => '7 days', 30 => '30 days', 90 => '3 months', 365 => '12 months'] as $d => $label): ?>
            <a class="btn btn-sm <?= $d === $days ? 'btn-brand' : 'btn-outline' ?>" href="<?= url('admin/lead-sources.php', ['days' => $d]) ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </form>
    <p class="help mt-1 mb-0">The site notes where each visitor first came from: a Google search, a Facebook or TikTok post,
        a WhatsApp link, somebody's Bring a buyer link, or "Direct" (typed the address, or an app that hides where it came from).
        Leads from before this was switched on show as "Not recorded". Tip: links you post yourself can carry
        <code>?utm_source=gumtree</code> (or facebook, whatsapp…) so they are counted under that name.</p>
</div>

<div class="admin-card">
    <?php if ($report['all'] === 0): ?>
        <p class="mb-0">No leads in this period yet.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Came from</th><?php foreach ($report['kinds'] as $label): ?><th class="text-right"><?= e($label) ?></th><?php endforeach; ?><th class="text-right">All leads</th><th class="text-right">Share</th></tr></thead>
                <tbody>
                <?php foreach ($report['rows'] as $source => $r): ?>
                    <tr<?= $source === 'Not recorded' ? ' style="color:#7a857f"' : '' ?>>
                        <td><strong><?= e($source) ?></strong></td>
                        <?php foreach (array_keys($report['kinds']) as $k): ?><td class="text-right"><?= $r[$k] ?: '·' ?></td><?php endforeach; ?>
                        <td class="text-right"><strong><?= $r['total'] ?></strong></td>
                        <td class="text-right"><?= $pct($r['total']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot><tr><th>Total</th><?php foreach ($report['totals'] as $n): ?><th class="text-right"><?= $n ?></th><?php endforeach; ?><th class="text-right"><?= $report['all'] ?></th><th></th></tr></tfoot>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
