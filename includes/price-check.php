<?php
/**
 * The approval every new lot goes through before it is put up for auction (Admin → Approve
 * new stock).
 *
 * New stock — from dealer links, a spreadsheet or added by hand — arrives as a draft with
 * vehicles.price_checked_at empty, and only admins can see it. Its opening bid is the price it
 * came with (a dealer's price as extracted, as it is); an admin confirms or changes it and puts
 * the lot up. Stock that was on the site before approvals existed counts as approved.
 */
declare(strict_types=1);

/** The opening bid to confirm: the one the lot has, else the price it came with. */
function price_check_opening(array $v): float
{
    foreach (['starting_bid', 'price'] as $field) {
        if ((float) ($v[$field] ?? 0) > 0) {
            return (float) $v[$field];
        }
    }
    return 0.0;
}

function price_check_ready(): bool
{
    return has_column('vehicles', 'price_checked_at');
}

/** Lots waiting for their price check. */
function price_check_pending_count(): int
{
    return price_check_ready()
        ? (int) db()->query("SELECT COUNT(*) FROM vehicles WHERE price_checked_at IS NULL AND status IN ('draft','coming_soon','active')")->fetchColumn()
        : 0;
}

/**
 * Saves a lot's confirmed opening bid (and reserve) and puts it up: active when it has a
 * closing time still to come, otherwise coming soon (it goes live once an auction schedule
 * gives it one).
 */
function price_check_approve(int $id, float $opening, ?float $reserve, string $publish = 'auto'): string
{
    $v = db()->prepare('SELECT auction_ends_at FROM vehicles WHERE id = ?');
    $v->execute([$id]);
    $endsAt = $v->fetchColumn();
    $status = match ($publish) {
        'draft' => 'draft',
        'coming_soon' => 'coming_soon',
        default => ($endsAt && strtotime((string) $endsAt) > time()) ? 'active' : 'coming_soon',
    };
    db()->prepare('UPDATE vehicles SET starting_bid = ?, reserve_price = ?, price_checked_at = NOW(), status = ? WHERE id = ?')
        ->execute([$opening, $reserve, $status, $id]);
    return $status;
}

/**
 * Takes lots off the Sold list when they were marked sold by mistake: the sold price, route
 * and date are cleared and each goes back to the status it had — the one given in $previous
 * (the close-out remembers it), otherwise live if its auction has not closed yet, else
 * "closed below reserve". Bids are kept. Returns how many changed.
 *
 * @param list<int> $ids
 * @param array<int, string> $previous id => status before it was marked sold
 */
function vehicle_unsell(array $ids, array $previous = []): int
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) {
        return 0;
    }
    $allowed = ['draft', 'coming_soon', 'active', 'ended', 'withdrawn'];
    $stmt = db()->prepare("UPDATE vehicles SET
            status = COALESCE(?, CASE WHEN auction_ends_at > NOW() THEN 'active' ELSE 'ended' END),
            sold_price = NULL, sold_via = NULL, sold_at = NULL
        WHERE id = ? AND status = 'sold'");
    $changed = 0;
    foreach ($ids as $id) {
        $was = $previous[$id] ?? null;
        $stmt->execute([in_array($was, $allowed, true) ? $was : null, $id]);
        $changed += $stmt->rowCount();
    }
    return $changed;
}