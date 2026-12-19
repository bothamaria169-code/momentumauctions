<?php
/**
 * Duplicate vehicles and deleting vehicles.
 *
 * The same vehicle can come in twice: from two dealer links, from a dealer and our own stock,
 * or from a spreadsheet loaded again. Two lots are the same vehicle when they share photos
 * (the photo's original web address) or have the same year, make, model and kilometres.
 * Those are "exact" and are removed automatically (Admin → Duplicates, and every night).
 * Lots that only match on year, make, model and price — no kilometres to compare — are
 * "possible" duplicates, listed for an admin to check.
 *
 * Sold lots are history and never touched; a lot with bids is never removed automatically.
 */

/**
 * @return list<array{exact: bool, reason: string, ids: list<int>}> each group with the lot to keep first
 */
function vehicle_duplicate_groups(): array
{
    $pdo = db();
    $parent = [];
    $find = static function (int $id) use (&$parent, &$find): int {
        return ($parent[$id] ?? $id) === $id ? $id : ($parent[$id] = $find($parent[$id]));
    };
    $join = static function (int $a, int $b) use (&$parent, $find): void {
        [$a, $b] = [$find($a), $find($b)];
        if ($a !== $b) {
            $parent[max($a, $b)] = min($a, $b);
        }
    };
    $reasons = [];

    // Shared photos: two lots that share two photos, or both open on the same one.
    $byPhoto = [];
    foreach ($pdo->query("SELECT i.vehicle_id, i.source_url, i.sort_order FROM vehicle_images i JOIN vehicles v ON v.id = i.vehicle_id
        WHERE v.status <> 'sold' AND i.source_url IS NOT NULL AND i.source_url <> ''") as $row) {
        $byPhoto[(string) $row['source_url']][(int) $row['vehicle_id']] = (int) $row['sort_order'];
    }
    $shared = [];
    foreach ($byPhoto as $owners) {
        if (count($owners) < 2 || count($owners) > 6) {
            continue;   // one lot, or a stock picture ("photo coming soon") many lots use
        }
        $ids = array_keys($owners);
        sort($ids);
        foreach ($ids as $i => $a) {
            foreach (array_slice($ids, $i + 1) as $b) {
                $shared["{$a}-{$b}"] = ($shared["{$a}-{$b}"] ?? 0) + ($owners[$a] === 0 && $owners[$b] === 0 ? 2 : 1);
            }
        }
    }
    // Shared photos alone are not enough — some sites reuse brochure pictures for every car of a
    // model — so the year and make must match too, and the km (unless one has none).
    $facts = [];
    if ($shared) {
        $pairIds = array_unique(array_merge(...array_map(static fn($p) => explode('-', $p), array_keys($shared))));
        foreach ($pdo->query('SELECT id, year, UPPER(TRIM(make)) AS make, COALESCE(mileage, 0) AS km FROM vehicles WHERE id IN (' . implode(',', array_map('intval', $pairIds)) . ')') as $row) {
            $facts[(int) $row['id']] = $row;
        }
    }
    $sameVehicle = static function (int $a, int $b) use ($facts): bool {
        [$x, $y] = [$facts[$a] ?? null, $facts[$b] ?? null];
        return $x && $y && (int) $x['year'] === (int) $y['year'] && $x['make'] === $y['make']
            && ((int) $x['km'] === (int) $y['km'] || (int) $x['km'] === 0 || (int) $y['km'] === 0);
    };
    foreach ($shared as $pair => $score) {
        [$a, $b] = array_map('intval', explode('-', $pair));
        if ($score >= 2 && $sameVehicle($a, $b)) {
            $join($a, $b);
            $reasons[$a] ??= 'same photos';
            $reasons[$b] ??= 'same photos';
        }
    }

    // Same year, make, model and kilometres.
    $same = $pdo->query("SELECT GROUP_CONCAT(id ORDER BY id) FROM vehicles
        WHERE status <> 'sold' AND mileage > 1000 AND year IS NOT NULL
        GROUP BY year, UPPER(TRIM(make)), UPPER(TRIM(model)), mileage HAVING COUNT(*) > 1")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($same as $list) {
        $ids = array_map('intval', explode(',', (string) $list));
        foreach (array_slice($ids, 1) as $id) {
            $join($ids[0], $id);
            $reasons[$ids[0]] ??= 'same year, model and km';
            $reasons[$id] ??= 'same year, model and km';
        }
    }

    $groups = [];
    foreach (array_keys($parent) as $id) {
        $groups[$find($id)][] = $id;
    }
    foreach ($groups as $root => $ids) {
        $groups[$root] = ['exact' => true, 'reason' => '', 'ids' => array_values(array_unique(array_merge([$root], $ids)))];
    }

    // Possible: same year, make, model and price, no kilometres to tell them apart.
    $inExact = array_fill_keys(array_merge([], ...array_column($groups, 'ids')), true);
    $maybe = $pdo->query("SELECT GROUP_CONCAT(id ORDER BY id) FROM vehicles
        WHERE status NOT IN ('sold','withdrawn') AND (mileage IS NULL OR mileage <= 1000) AND year IS NOT NULL
        GROUP BY year, UPPER(TRIM(make)), UPPER(TRIM(model)), COALESCE(NULLIF(market_value, 0), NULLIF(price, 0), starting_bid) HAVING COUNT(*) > 1")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($maybe as $list) {
        $ids = array_values(array_filter(array_map('intval', explode(',', (string) $list)), static fn($id) => !isset($inExact[$id])));
        if (count($ids) > 1) {
            $groups['m' . $ids[0]] = ['exact' => false, 'reason' => 'same year, model and price — no km to compare', 'ids' => $ids];
        }
    }

    // The lot to keep goes first: bids, then live, then price-checked, then most photos, then oldest.
    $all = array_merge([], ...array_column($groups, 'ids'));
    if (!$all) {
        return [];
    }
    $rank = [];
    $in = implode(',', array_map('intval', $all));
    foreach ($pdo->query("SELECT v.id, v.bid_count, v.status, v.price_checked_at, (SELECT COUNT(*) FROM vehicle_images i WHERE i.vehicle_id = v.id) AS photos
        FROM vehicles v WHERE v.id IN ({$in})") as $row) {
        $rank[(int) $row['id']] = [(int) $row['bid_count'], (int) in_array($row['status'], ['active', 'coming_soon', 'ended'], true),
            (int) ($row['price_checked_at'] !== null), (int) $row['photos'], -(int) $row['id']];
    }
    foreach ($groups as &$group) {
        $group['ids'] = array_values(array_filter($group['ids'], static fn($id) => isset($rank[$id])));
        usort($group['ids'], static fn($a, $b) => $rank[$b] <=> $rank[$a]);
        if ($group['exact']) {
            $group['reason'] = implode(' / ', array_unique(array_filter(array_map(static fn($id) => $reasons[$id] ?? '', $group['ids'])))) ?: 'same vehicle';
        }
    }
    unset($group);
    return array_values(array_filter($groups, static fn($g) => count($g['ids']) > 1));
}

/**
 * Removes duplicates automatically, at most once an hour (the every-15-minutes cron, and
 * "Run database update"). Returns how many were removed, or null when it was not time yet.
 */
function vehicle_duplicates_maybe(bool $now = false): ?int
{
    if (!has_tables('vehicles', 'vehicle_images', 'settings')) {
        return null;
    }
    $hour = date('Y-m-d H');
    if (!$now && setting('duplicates_checked_hour') === $hour) {
        return null;
    }
    set_setting('duplicates_checked_hour', $hour);
    return vehicle_remove_duplicates();
}

/** Removes the exact duplicates (never sold lots or lots with bids). Returns how many were removed. */
function vehicle_remove_duplicates(): int
{
    $remove = [];
    foreach (vehicle_duplicate_groups() as $group) {
        if ($group['exact']) {
            array_push($remove, ...array_slice($group['ids'], 1));
        }
    }
    if (!$remove) {
        return 0;
    }
    $in = implode(',', array_map('intval', $remove));
    $safe = db()->query("SELECT id FROM vehicles WHERE id IN ({$in}) AND status <> 'sold' AND bid_count = 0")->fetchAll(PDO::FETCH_COLUMN);
    return vehicle_delete(array_map('intval', $safe));
}

/**
 * Deletes vehicles for good: the lot, its photos on this server, and — for a dealer's
 * vehicle — a note so the nightly sync does not bring it back.
 *
 * @param list<int> $ids
 */
function vehicle_delete(array $ids): int
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) {
        return 0;
    }
    $pdo = db();
    $in = implode(',', array_fill(0, count($ids), '?'));
    if (has_tables('dealer_skips') && has_column('vehicles', 'dealer_id')) {
        $refs = $pdo->prepare("SELECT dealer_id, dealer_ref FROM vehicles WHERE id IN ({$in}) AND dealer_id IS NOT NULL AND dealer_ref IS NOT NULL");
        $refs->execute($ids);
        $skip = $pdo->prepare('INSERT IGNORE INTO dealer_skips (dealer_id, dealer_ref) VALUES (?, ?)');
        foreach ($refs as $row) {
            $skip->execute([(int) $row['dealer_id'], (string) $row['dealer_ref']]);
        }
    }
    $stmt = $pdo->prepare("DELETE FROM vehicles WHERE id IN ({$in})");
    $stmt->execute($ids);
    foreach ($ids as $id) {
        foreach (glob(APP_ROOT . "/uploads/vehicles/{$id}/*") ?: [] as $file) {
            @unlink($file);
        }
        @rmdir(APP_ROOT . "/uploads/vehicles/{$id}");
    }
    return $stmt->rowCount();
}

/**
 * Whether a dealer's vehicle is already on the site (shares photos with a lot, or has the same
 * year, make, model and km), so it is not brought in twice. Returns that lot's id, or 0.
 *
 * @param array<string, mixed> $v a normalised dealer row
 */
function vehicle_already_listed(array $v): int
{
    $pdo = db();
    $photos = array_slice(array_values(array_filter((array) ($v['images'] ?? []))), 0, 6);
    if ($photos) {
        $in = implode(',', array_fill(0, count($photos), '?'));
        $stmt = $pdo->prepare("SELECT i.vehicle_id FROM vehicle_images i JOIN vehicles v ON v.id = i.vehicle_id
            WHERE i.source_url IN ({$in}) AND v.status <> 'sold' AND v.year = ? AND UPPER(TRIM(v.make)) = UPPER(TRIM(?))
              AND (COALESCE(v.mileage, 0) = 0 OR ? = 0 OR v.mileage = ?)
            GROUP BY i.vehicle_id HAVING COUNT(*) >= LEAST(2, ?) LIMIT 1");
        $km = (int) ($v['mileage'] ?? 0);
        $stmt->execute([...$photos, (int) ($v['year'] ?? 0), (string) ($v['make'] ?? ''), $km, $km, count($photos)]);
        if ($id = (int) $stmt->fetchColumn()) {
            return $id;
        }
    }
    if ((int) ($v['mileage'] ?? 0) > 1000 && (int) ($v['year'] ?? 0) > 0) {
        $stmt = $pdo->prepare("SELECT id FROM vehicles WHERE status <> 'sold' AND year = ? AND mileage = ?
            AND UPPER(TRIM(make)) = UPPER(TRIM(?)) AND UPPER(TRIM(model)) = UPPER(TRIM(?)) LIMIT 1");
        $stmt->execute([(int) $v['year'], (int) $v['mileage'], (string) $v['make'], (string) $v['model']]);
        return (int) $stmt->fetchColumn();
    }
    return 0;
}

/** The dealer vehicles an admin deleted, so they are not brought in again: ref => true. */
function dealer_skipped_refs(int $dealerId): array
{
    if (!has_tables('dealer_skips')) {
        return [];
    }
    $stmt = db()->prepare('SELECT dealer_ref FROM dealer_skips WHERE dealer_id = ?');
    $stmt->execute([$dealerId]);
    return array_fill_keys(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
}

/** A make written the way the comparison wants it: "VW" and "Volkswagen", "Mercedes Benz" and "MERCEDES-BENZ" are one make. */
function vehicle_make_key(string $make): string
{
    $m = preg_replace('~[^A-Z0-9]~', '', mb_strtoupper($make));
    return match ($m) {
        'VW', 'VOLKSWAGON' => 'VOLKSWAGEN',
        'MERCEDES', 'MERC', 'MB', 'MERCEDESBENZ', 'BENZ' => 'MERCEDESBENZ',
        'LANDROVER', 'RANGEROVER' => 'LANDROVER',
        'CHEV', 'CHEVY' => 'CHEVROLET',
        'UDTRUCKS', 'NISSANUD', 'NISSANDIESEL' => 'UD',
        'MAHINDRAMAHINDRA' => 'MAHINDRA',
        default => (string) $m,
    };
}

/** The first word of a model, letters and digits only: "HILUX 2.4GD-6" → HILUX, "A250 AMG" → A250. */
function vehicle_model_key(string $model): string
{
    $first = preg_split('~[\s/,(]+~', trim(mb_strtoupper($model)))[0] ?? '';
    return (string) preg_replace('~[^A-Z0-9]~', '', $first);
}

/**
 * Vehicles already on the site that look like this one, for Add stock and the vehicle form, so the
 * same vehicle is not listed twice. $f: make, model, year, mileage, vin, stock_code (any may be empty).
 * "sure" matches (same VIN or stock code, or same year, make, model and km within 500, sold ones
 * included) stop the save outright: the office opens the vehicle already there instead. Makes are
 * compared by vehicle_make_key(), so "VW" finds "Volkswagen".
 * @return list<array{id: int, title: string, status: string, url: string, edit: string, reason: string, sure: bool}>
 */
function vehicle_find_matches(array $f, int $excludeId = 0): array
{
    $pdo = db();
    $out = [];
    $add = static function (array $v, string $reason, bool $sure) use (&$out, $excludeId): void {
        $id = (int) $v['id'];
        if ($id === $excludeId || (isset($out[$id]) && $out[$id]['sure'])) {
            return;
        }
        $out[$id] = ['id' => $id, 'title' => vehicle_title($v), 'status' => (string) $v['status'], 'url' => vehicle_url($v),
            'edit' => url('admin/vehicle-edit.php', ['id' => $id]), 'reason' => $reason, 'sure' => $sure];   // a sold car counts too: it must not come back as new stock
    };
    $cols = 'id, slug, year, make, model, mileage, status, stock_code' . (has_column('vehicles', 'vin') ? ', vin' : '');
    $vin = strtoupper(preg_replace('~[^A-Za-z0-9]~', '', (string) ($f['vin'] ?? '')));
    if (strlen($vin) >= 11 && has_column('vehicles', 'vin')) {
        $q = $pdo->prepare("SELECT {$cols} FROM vehicles WHERE UPPER(REPLACE(REPLACE(vin, ' ', ''), '-', '')) = ?");
        $q->execute([$vin]);
        foreach ($q->fetchAll() as $v) {
            $add($v, 'same VIN', true);
        }
    }
    $code = trim((string) ($f['stock_code'] ?? ''));
    if ($code !== '') {
        $q = $pdo->prepare("SELECT {$cols} FROM vehicles WHERE UPPER(TRIM(stock_code)) = UPPER(?)");
        $q->execute([$code]);
        foreach ($q->fetchAll() as $v) {
            $add($v, 'same stock code', true);
        }
    }
    $makeKey = vehicle_make_key((string) ($f['make'] ?? ''));
    $year = (int) ($f['year'] ?? 0);
    $modelKey = vehicle_model_key((string) ($f['model'] ?? ''));
    if ($makeKey !== '' && $year > 0 && $modelKey !== '') {
        // Same year, same make however it is spelt, and the same first word of the model ("HILUX",
        // "POLO", "QUANTUM"); versions are written many ways, so the km decides between those.
        $km = (int) preg_replace('~\D~', '', (string) ($f['mileage'] ?? ''));
        $q = $pdo->prepare("SELECT {$cols} FROM vehicles WHERE year = ? AND status <> 'withdrawn' ORDER BY id DESC");
        $q->execute([$year]);
        foreach ($q->fetchAll() as $v) {
            if (vehicle_make_key((string) $v['make']) !== $makeKey || vehicle_model_key((string) $v['model']) !== $modelKey) {
                continue;
            }
            $vkm = (int) $v['mileage'];
            if ($km > 1000 && $vkm > 1000) {
                if (abs($km - $vkm) <= 500) {
                    $add($v, 'same year, model and km (' . format_km($vkm) . ')', true);
                }
                continue;   // both have km and they differ: a different vehicle
            }
            $add($v, 'same year and model' . ($km > 1000 || $vkm > 1000 ? ', km missing on one of them' : ', no km to compare'), false);
        }
    }
    usort($out, static fn($a, $b) => [$b['sure'], $b['id']] <=> [$a['sure'], $a['id']]);
    return array_values($out);
}

/** The warning box with the matching vehicles, for the vehicle form. */
function vehicle_matches_html(array $matches, bool $askToConfirm): string
{
    if (!$matches) {
        return '';
    }
    $sure = array_filter($matches, static fn($m) => $m['sure']);
    $status = ['draft' => 'Draft', 'coming_soon' => 'Coming soon', 'active' => 'On auction', 'ended' => 'Closed', 'sold' => 'Sold', 'withdrawn' => 'Withdrawn'];
    $html = '<div class="admin-card dup-warn' . ($sure ? ' is-sure' : '') . '"><h2><i class="fa-solid fa-clone"></i> '
        . ($sure ? 'This vehicle may already be on the site' : 'Similar vehicles already on the site') . '</h2>'
        . '<p class="help">' . ($sure ? 'Check these before saving, so the same vehicle is not listed twice.' : 'Probably different vehicles, but have a quick look.') . '</p><ul class="dup-list">';
    foreach (array_slice($matches, 0, 6) as $m) {
        $html .= '<li><strong>' . e($m['title']) . '</strong> <span class="tag' . ($m['sure'] ? ' red' : '') . '">' . e($m['reason']) . '</span> <span class="help">'
            . e($status[$m['status']] ?? $m['status']) . '</span> <a href="' . e($m['edit']) . '" target="_blank" rel="noopener">Open it</a>'
            . (in_array($m['status'], ['active', 'coming_soon', 'ended'], true) ? ' · <a href="' . e($m['url']) . '" target="_blank" rel="noopener">See on the site</a>' : '') . '</li>';
    }
    $html .= '</ul>';
    if ($askToConfirm && $sure) {
        $html .= '<p class="mb-0"><strong>It cannot be saved as a new vehicle.</strong> Open the one already on the site and update it there. '
            . 'If it really is another vehicle, correct the details that differ (the kilometres, the year or the stock code) and save again.</p>';
    }
    return $html . '</div>';
}
