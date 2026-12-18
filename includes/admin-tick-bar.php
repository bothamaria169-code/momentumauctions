<?php
/**
 * The bar that floats up when lots are ticked, on Vehicles & lots and in Quick edit.
 * Every button posts a bulk_action to admin/vehicles.php; {n} and {s} in a data-confirm
 * are filled in by assets/js/main.js with how many are ticked.
 */
?>
<?php $soldInView = $soldPage || in_array($filters['status'], ['sold', 'any'], true) || $filters['view'] === 'sold'; ?>
<div class="approve-float" data-approve-float hidden>
    <strong><span data-tick-count-float>0</span> ticked<span data-whole-note hidden> — the whole list</span></strong>
    <!-- One date box for the ticked lots: use it to date when they sold, or when they were added. -->
    <input class="input" type="date" name="bulk_date" max="<?= date('Y-m-d') ?>" aria-label="Date for the ticked lots" style="width:auto">
    <?php if ($soldInView): ?>
        <button class="btn btn-brand" type="submit" name="bulk_action" value="set_sold_date" data-confirm="Date {n} ticked lot{s} as sold on the date in the box?"><i class="fa-solid fa-calendar-check"></i> Sold on this date</button>
    <?php endif; ?>
    <button class="btn btn-outline" type="submit" name="bulk_action" value="set_added_date" data-confirm="Show {n} ticked lot{s} as added on the date in the box?"><i class="fa-solid fa-calendar-plus"></i> Added on this date</button>
    <?php if ($soldInView): ?>
        <button class="btn btn-outline" type="submit" name="bulk_action" value="unsell" data-confirm="Take {n} ticked vehicle{s} off the Sold list and put back on the site? The bids are kept."><i class="fa-solid fa-rotate-left"></i> Undo sold</button>
    <?php endif; ?>
    <?php if (!$soldPage): ?>
        <input type="hidden" name="open_bulk_days" value="7">
        <button class="btn btn-brand" type="submit" name="bulk_action" value="open_auction" data-confirm="Put {n} ticked vehicle{s} on auction for 7 days? Upcoming and no-bid lots get a stock number and lot number."><i class="fa-solid fa-gavel"></i> Put on auction</button>
        <select class="select" name="cards_sold_via" aria-label="How they sold" style="width:auto">
            <?php foreach (SOLD_VIA as $key => [$label]): ?><option value="<?= e($key) ?>"><?= e($label) ?></option><?php endforeach; ?>
        </select>
        <button class="btn btn-brand" type="submit" name="bulk_action" value="mark_sold_cards" data-confirm="Mark {n} ticked vehicle{s} sold?"><i class="fa-solid fa-tag"></i> Mark sold</button>
    <?php endif; ?>
    <select class="select" name="set_category" aria-label="Vehicle type for the ticked lots" style="width:auto">
        <?php foreach (CATEGORIES as $key => $label): ?><option value="<?= e($key) ?>"><?= e($label) ?></option><?php endforeach; ?>
    </select>
    <button class="btn btn-outline" type="submit" name="bulk_action" value="set_category" data-confirm="List {n} ticked vehicle{s} under the type in the box?"><i class="fa-solid fa-tags"></i> Set the type</button>
    <button class="btn btn-outline" type="submit" name="bulk_action" value="delete" data-confirm="Delete {n} ticked vehicle{s} for good? The photos, bids and watchlist entries go too, and this cannot be undone." aria-label="Delete ticked"><i class="fa-solid fa-trash"></i></button>
</div>
