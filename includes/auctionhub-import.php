<?php
/**
 * Brings Auction Hub Group's stock across into Momentum: the lots Momentum does not already
 * have, with their photos. Used by Admin → Bulk tools → Auction Hub stock.
 *
 * Auction Hub runs the same family of code as the old Momentum site, so its vehicles sit in a
 * table called `auctions` (not `vehicles`), its photos in `auction_gallery`, and its makes in
 * `makes`. Its database is only read, never written to.
 *
 * Telling "the same car" from "another car of the same model" is the whole job here, and
 * neither site records a VIN, so the title cannot be trusted on its own: Auction Hub really
 * does hold several separate Polos with the same name. So a lot counts as already here when
 *
 *   1. it was brought across before — source_id "ahg-<its id>", which makes a second run
 *      update rather than double, or
 *   2. it pairs with a lot of the OLD Momentum site that is already a vehicle here. Both
 *      databases carry the same title text, so this match is source to source, and one
 *      Auction Hub lot is paired off against each old Momentum lot — the spares are real
 *      extra stock and do come across.
 *
 * Without the old database to pair against, the titles are rebuilt from make and model
 * instead, which matched 272 of 283 when it was measured, so a handful can come in twice.
 * Admin → Duplicates finds those.
 */
declare(strict_types=1);

require_once __DIR__ . '/momentum-import.php';   // category, model, photo-url and name helpers

/** Shown on the lot, and what includes/imagekit.php reads to fetch a partner's photo full size. */
const AUCTIONHUB_PARTNER = 'Auction Hub Group';

/** The key both databases can be compared on: the year and the listing title, letters and digits only. */
function auctionhub_key(?int $year, string $name): string
{
    return strtoupper((string) preg_replace('/[^A-Z0-9]/i', '', ($year ?: '') . $name));
}

/** The fleet code the office writes in brackets at the end: "... TRUCK TRACTOR (SN5820)" → MA-SN5820. */
function auctionhub_stock_code(string $name, int $id): string
{
    if (preg_match('/\(([A-Za-z0-9][A-Za-z0-9 \/-]{2,20})\)\s*$/', trim($name), $m)) {
        return 'MA-' . strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $m[1]));
    }
    return sprintf('MA-H%04d', $id);
}

/** Auction Hub's "A" or "Grade B" in Momentum's words. */
function auctionhub_grade(?string $grade): ?string
{
    $grade = strtoupper(trim((string) $grade));
    if ($grade === '') {
        return null;
    }
    $letter = preg_match('/\b([A-E])\b/', $grade, $m) ? $m[1] : '';
    return $letter !== '' ? 'DEKRA Grade ' . $letter : mb_substr(ucfirst(strtolower($grade)), 0, 40);
}

/**
 * Auction Hub writes some makes in capitals ("SCANIA", "HENRED FRUEHAUF"); the rest of the site
 * writes them as names, so the Makes page does not split into Scania and SCANIA. Short names and
 * the ones that really are initials are left exactly as they are.
 */
function auctionhub_make(string $make): string
{
    $make = trim((string) preg_replace('/\s+/', ' ', $make));
    $initials = ['BAIC', 'BMW', 'BYD', 'DAF', 'DFSK', 'FAW', 'GAC', 'GWM', 'JAC', 'JCB', 'JMC', 'KIA', 'MAN', 'MG', 'SAIC', 'UD', 'VW'];
    if ($make === '' || in_array(strtoupper($make), $initials, true) || $make !== mb_strtoupper($make)) {
        return $make;
    }
    return implode(' ', array_map(
        static fn(string $word): string => in_array($word, $initials, true) ? $word : mb_convert_case($word, MB_CASE_TITLE, 'UTF-8'),
        explode(' ', $make)
    ));
}

/** A slug of its own, so a Polo already on the site keeps its link and this one still gets one. */
function auctionhub_slug(PDO $pdo, string $title, string $sourceId, int $ahgId): string
{
    $base = slugify($title) ?: 'lot-' . $ahgId;
    $taken = $pdo->prepare('SELECT 1 FROM vehicles WHERE slug = ? AND (source_id IS NULL OR source_id <> ?)');
    $taken->execute([$base, $sourceId]);
    if (!$taken->fetchColumn()) {
        return $base;
    }
    $try = $base . '-h' . $ahgId;
    $taken->execute([$try, $sourceId]);
    return $taken->fetchColumn() ? $try . '-' . substr(md5($sourceId), 0, 4) : $try;
}

/**
 * Auction Hub's stock as the importer wants it: lots, make names, branch towns and photo paths
 * per lot. Also the shape of an export file (see auctionhub_from_file).
 *
 * @return array{lots: array, makes: array, branches: array, gallery: array}
 */
function auctionhub_read(PDO $ahg): array
{
    $has = static function (string $table) use ($ahg): bool {
        $stmt = $ahg->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $stmt->execute([$table]);
        return (bool) $stmt->fetchColumn();
    };
    if (!$has('auctions')) {
        throw new RuntimeException('That database has no "auctions" table, so it is not an Auction Hub database.');
    }
    $gallery = [];
    if ($has('auction_gallery')) {
        foreach ($ahg->query('SELECT auction_id, file_path FROM auction_gallery ORDER BY auction_id, is_primary DESC, sort_order, id') as $g) {
            $gallery[(int) $g['auction_id']][] = $g['file_path'];
        }
    }
    return [
        'lots' => $ahg->query('SELECT * FROM auctions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        'makes' => $has('makes') ? $ahg->query('SELECT id, name FROM makes')->fetchAll(PDO::FETCH_KEY_PAIR) : [],
        'branches' => $has('branches')
            ? $ahg->query('SELECT id, CONCAT_WS(", ", NULLIF(city, ""), NULLIF(province, "")) FROM branches')->fetchAll(PDO::FETCH_KEY_PAIR)
            : [],
        'gallery' => $gallery,
    ];
}

/**
 * An export file, decoded: the same four lists auctionhub_read() gives, written out as JSON. Used
 * for a one-off pull of lots that no live database holds any more (Auction Hub deleted them, and
 * only an older copy still has them). The file is read once and not kept.
 *
 * @return array{lots: array, makes: array, branches: array, gallery: array}
 */
function auctionhub_from_file(array $data): array
{
    if (!isset($data['lots']) || !is_array($data['lots']) || !$data['lots']) {
        throw new RuntimeException('That file holds no lots. It should be an Auction Hub export (.json).');
    }
    foreach ($data['lots'] as $lot) {
        if (!is_array($lot) || !isset($lot['id'], $lot['item_name'])) {
            throw new RuntimeException('That file is not an Auction Hub export: a lot has no id or name.');
        }
    }
    $keyed = static fn($list): array => is_array($list) ? array_combine(array_map('intval', array_keys($list)), array_values($list)) : [];
    return [
        'lots' => array_values($data['lots']),
        'makes' => $keyed($data['makes'] ?? []),
        'branches' => $keyed($data['branches'] ?? []),
        'gallery' => array_map(static fn($paths): array => array_values(array_filter((array) $paths, 'is_string')), $keyed($data['gallery'] ?? [])),
    ];
}

/**
 * Reads Auction Hub and writes the lots Momentum is missing.
 *
 * @param PDO      $ahg Auction Hub's database — read only.
 * @param array{pretend?: bool, status?: string, old?: ?PDO, location?: string} $o
 * @param callable $say one line of plain-English progress at a time
 * @return array{read: int, here: int, added: int, updated: int, photos: int, paired: int}
 */
function auctionhub_import(PDO|array $ahg, array $o, callable $say): array
{
    $pdo = db();
    $pretend = !empty($o['pretend']);
    $newStatus = in_array($o['status'] ?? '', ['draft', 'coming_soon', 'active'], true) ? $o['status'] : 'coming_soon';
    $old = $o['old'] ?? null;

    $has = static function (PDO $db, string $table): bool {
        $stmt = $db->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $stmt->execute([$table]);
        return (bool) $stmt->fetchColumn();
    };
    ['lots' => $lots, 'makes' => $makes, 'branches' => $branches, 'gallery' => $gallery] =
        is_array($ahg) ? auctionhub_from_file($ahg) : auctionhub_read($ahg);
    $say(sprintf('Auction Hub holds %s lots, %s photos and %s makes.',
        number_format(count($lots)), number_format(array_sum(array_map('count', $gallery))), number_format(count($makes))));

    // What Momentum already has, so nothing comes in twice.
    $mine = $pdo->query("SELECT source_id FROM vehicles WHERE source_id LIKE 'ahg-%'")->fetchAll(PDO::FETCH_COLUMN);
    $brought = array_flip(array_map(static fn($s): string => (string) $s, $mine));
    $quota = [];   // title key => how many of these Momentum already holds from elsewhere
    if ($old instanceof PDO && $has($old, 'auctions')) {
        $oldIds = array_flip(array_map(
            static fn($s): int => (int) substr((string) $s, 4),
            $pdo->query("SELECT source_id FROM vehicles WHERE source_id LIKE 'mom-%'")->fetchAll(PDO::FETCH_COLUMN)
        ));
        $paired = 0;
        foreach ($old->query('SELECT id, year, item_name FROM auctions') as $r) {
            if (isset($oldIds[(int) $r['id']])) {
                $quota[auctionhub_key($r['year'] ? (int) $r['year'] : null, (string) $r['item_name'])] ??= 0;
                $quota[auctionhub_key($r['year'] ? (int) $r['year'] : null, (string) $r['item_name'])]++;
                $paired++;
            }
        }
        $say($paired . ' lot(s) here were matched to the old Momentum site by name, so their Auction Hub twin is left out.');
    } else {
        foreach ($pdo->query('SELECT year, make, model FROM vehicles') as $v) {
            $key = auctionhub_key($v['year'] ? (int) $v['year'] : null, trim($v['make'] . ' ' . $v['model']));
            $quota[$key] = ($quota[$key] ?? 0) + 1;
        }
        $say('Without the old Momentum database to pair against, lots here were matched on their rebuilt name. Check Admin → Duplicates afterwards.');
    }

    $upsert = $pdo->prepare('INSERT INTO vehicles
        (source_id, partner, slug, stock_code, category, body_type, colour, make, model, year, mileage, fuel_type,
         transmission, dekra_grade, description, location, starting_bid, reserve_price,
         auction_starts_at, auction_ends_at, status, sold_price, sold_via, sold_at, source_created_at, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE partner = VALUES(partner), stock_code = VALUES(stock_code), category = VALUES(category),
            body_type = VALUES(body_type), colour = VALUES(colour), make = VALUES(make), model = VALUES(model),
            year = VALUES(year), mileage = VALUES(mileage), fuel_type = VALUES(fuel_type),
            transmission = VALUES(transmission), dekra_grade = VALUES(dekra_grade), description = VALUES(description),
            location = VALUES(location), starting_bid = VALUES(starting_bid), reserve_price = VALUES(reserve_price),
            source_created_at = VALUES(source_created_at), id = LAST_INSERT_ID(id)');
    $addImage = $pdo->prepare('INSERT IGNORE INTO vehicle_images (vehicle_id, path, source_url, sort_order) VALUES (?, ?, ?, ?)');
    $takenBy = $pdo->prepare('SELECT vehicle_id FROM vehicle_images WHERE source_url = ? AND vehicle_id <> ? LIMIT 1');
    $mainUse = array_count_values(array_filter(array_map(static fn($l): string => trim((string) ($l['image_url'] ?? '')), $lots)));

    $out = ['read' => count($lots), 'here' => 0, 'added' => 0, 'updated' => 0, 'photos' => 0, 'paired' => array_sum($quota)];
    $byType = [];
    foreach ($lots as $a) {
        $id = (int) $a['id'];
        $name = trim((string) $a['item_name']);
        $sourceId = 'ahg-' . $id;
        $year = $a['year'] ? (int) $a['year'] : (preg_match('/^(19|20)\d{2}\b/', $name, $m) ? (int) $m[0] : null);
        $key = auctionhub_key($year, $name);

        if (!isset($brought[$sourceId]) && ($quota[$key] ?? 0) > 0) {
            $quota[$key]--;            // Momentum already holds this one from the old site
            $out['here']++;
            continue;
        }
        $isRerun = isset($brought[$sourceId]);
        $make = trim((string) ($makes[$a['make_id']] ?? ''));
        if ($make === '') {
            $make = ucfirst(strtolower((string) strtok((string) preg_replace('/^\d{4}\s+/', '', $name), ' ')));
        }
        $make = auctionhub_make($make);
        $category = momentum_category($name);
        $byType[$category] = ($byType[$category] ?? 0) + 1;
        $sold = (int) ($a['is_sold'] ?? 0) === 1 || ($a['final_price'] ?? null) !== null;
        $status = $sold ? 'sold' : $newStatus;
        // Auction Hub's closing times belong to Auction Hub's auction: only a lot coming in
        // live keeps them, and an upcoming lot gets its times when the office opens the auction.
        $keepTimes = $sold || $status === 'active';
        $notes = array_filter([
            trim((string) ($a['description'] ?? '')),
            trim((string) ($a['service_history'] ?? '')) !== '' ? 'Service history: ' . trim((string) $a['service_history']) : '',
            trim((string) ($a['engine_size'] ?? '')) !== '' ? 'Engine: ' . trim((string) $a['engine_size']) : '',
        ]);

        if ($pretend) {
            $out[$isRerun ? 'updated' : 'added']++;
            continue;
        }
        $upsert->execute([
            $sourceId, AUCTIONHUB_PARTNER, auctionhub_slug($pdo, $name, $sourceId, $id),
            auctionhub_stock_code($name, $id), $category,
            mb_substr(trim((string) ($a['body_type'] ?? '')), 0, 80) ?: null,
            mb_substr(trim((string) ($a['color'] ?? '')), 0, 40) ?: null,
            mb_substr($make, 0, 80), mb_substr(momentum_model($name, $make, $year), 0, 150), $year,
            $a['mileage'] !== null ? max(0, (int) $a['mileage']) : null,
            trim((string) ($a['fuel_type'] ?? '')) !== '' ? ucfirst(strtolower((string) $a['fuel_type'])) : null,
            trim((string) ($a['transmission'] ?? '')) !== '' ? ucfirst(strtolower((string) $a['transmission'])) : null,
            auctionhub_grade($a['condition_grade'] ?? null),
            $notes ? implode("\n\n", $notes) : null,
            mb_substr((string) ($branches[$a['branch_id']] ?? ($o['location'] ?? 'Randfontein, Gauteng')), 0, 120),
            (float) ($a['start_price'] ?? 0),
            ($a['reserve_price'] ?? null) !== null ? (float) $a['reserve_price'] : null,
            $keepTimes ? ($a['start_time'] ?: null) : null,
            $keepTimes ? ($a['end_time'] ?: null) : null,
            $status,
            $sold ? (float) ($a['final_price'] ?? $a['current_price'] ?? 0) : null,
            $sold ? 'auction' : null,
            $sold ? ($a['sold_date'] ?: $a['end_time'] ?: null) : null,
            $a['created_at'] ?: null,
        ]);
        $vehicleId = (int) $pdo->lastInsertId();
        $out[$isRerun ? 'updated' : 'added']++;
        $brought[$sourceId] = true;

        // Auction Hub names a lot's main photo after its title ("lot-000-suzuki-ertiga-1-5-ga-2023-main.jpg"),
        // so two lots with the same title share one file and the later upload overwrote the earlier:
        // that file shows only one of the two vehicles. Such a main photo is left out, and so is any photo
        // another vehicle on Momentum already has; the lot's own gallery supplies its cover instead.
        $photos = $gallery[$id] ?? [];
        $main = trim((string) ($a['image_url'] ?? ''));
        if ($main !== '' && ($mainUse[$main] ?? 0) < 2) {
            array_unshift($photos, $main);
        }
        $sort = 0;
        foreach (array_unique(array_filter(array_map('momentum_photo_url', $photos))) as $photo) {
            $takenBy->execute([$photo, $vehicleId]);
            if ($takenBy->fetchColumn()) {
                continue;
            }
            $addImage->execute([$vehicleId, $photo, $photo, $sort++]);
            $out['photos'] += $addImage->rowCount();
        }
    }

    arsort($byType);
    $say(sprintf('%s already on Momentum and left alone. %s %s%s, %s photo(s).',
        number_format($out['here']),
        $pretend ? 'Would bring across' : 'Brought across',
        number_format($out['added']) . ' new lot(s)',
        $out['updated'] ? ' and refresh ' . number_format($out['updated']) . ' brought over before' : '',
        number_format($out['photos'])));
    if ($byType) {
        $say('By type: ' . implode(', ', array_map(
            static fn($k, $n): string => mb_strtolower(CATEGORIES[$k] ?? $k) . ' ' . $n,
            array_keys($byType), $byType
        )) . '.');
    }
    if (!$pretend && $out['added'] > 0 && $newStatus === 'coming_soon') {
        $say('They are Upcoming, not on auction. Vehicles & lots → "Put on auction" starts them (all, or a random share) when you are ready.');
    }
    return $out;
}
