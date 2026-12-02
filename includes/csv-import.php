<?php
/**
 * Bulk vehicle import from a spreadsheet saved as CSV.
 *
 * Lots are matched on their stock code: an existing one is updated, a new one is added.
 * Photos can be given as web addresses, which are stored as links and can be copied onto
 * this server or ImageKit later.
 */
declare(strict_types=1);

/** Column name => the field it fills. Everything is matched without case or spaces. */
const CSV_COLUMNS = [
    'stockcode'     => 'stock_code',
    'stock'         => 'stock_code',
    'category'      => 'category',
    'make'          => 'make',
    'brand'         => 'make',
    'model'         => 'model',
    'year'          => 'year',
    'mileage'       => 'mileage',
    'km'            => 'mileage',
    'fuel'          => 'fuel_type',
    'fueltype'      => 'fuel_type',
    'transmission'  => 'transmission',
    'gearbox'       => 'transmission',
    'colour'        => 'colour',
    'color'         => 'colour',
    'bodytype'      => 'body_type',
    'body'          => 'body_type',
    'condition'     => 'vehicle_condition',
    'description'   => 'description',
    'location'      => 'location',
    'openingbid'    => 'starting_bid',
    'startingbid'   => 'starting_bid',
    'reserve'       => 'reserve_price',
    'reserveprice'  => 'reserve_price',
    'price'         => 'price',
    'status'        => 'status',
    'lot'           => 'lot_number',
    'lotnumber'     => 'lot_number',
    'closes'        => 'auction_ends_at',
    'closingtime'   => 'auction_ends_at',
    'images'        => 'images',
    'imageurl'      => 'images',
    'imageurls'     => 'images',
    'photos'        => 'images',
];

function csv_template(): string
{
    $headers = ['stock_code', 'category', 'make', 'model', 'year', 'mileage', 'fuel', 'transmission',
        'colour', 'body_type', 'condition', 'opening_bid', 'reserve', 'status', 'closes', 'location',
        'description', 'images'];
    $example = ['MA-1001', 'bakkie', 'Toyota', 'Hilux 2.4 GD-6 SR', '2021', '96000', 'Diesel', 'Manual',
        'White', 'Double Cab', 'Good', '185000', '210000', 'active', '2026-11-20 10:00', 'Randfontein',
        'One owner, full service history.', 'https://example.com/photo1.jpg|https://example.com/photo2.jpg'];
    return implode(',', $headers) . "\n" . implode(',', array_map(
        static fn(string $value): string => str_contains($value, ',') ? '"' . $value . '"' : $value,
        $example
    )) . "\n";
}

/**
 * Reads a CSV into rows keyed by our field names.
 *
 * @return array{rows: list<array<string, mixed>>, errors: list<string>, headers: list<string>}
 */
function csv_parse(string $contents): array
{
    $contents = str_replace(["\r\n", "\r"], "\n", trim($contents));
    if (str_starts_with($contents, "\xEF\xBB\xBF")) {
        $contents = substr($contents, 3);
    }
    if ($contents === '') {
        return ['rows' => [], 'errors' => ['The file is empty.'], 'headers' => []];
    }

    $handle = fopen('php://temp', 'r+');
    fwrite($handle, $contents);
    rewind($handle);

    $headerLine = fgetcsv($handle);
    if (!$headerLine) {
        fclose($handle);
        return ['rows' => [], 'errors' => ['The first line should be the column names.'], 'headers' => []];
    }

    $map = [];
    $headers = [];
    foreach ($headerLine as $index => $name) {
        $key = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $name) ?? '');
        $headers[] = trim((string) $name);
        if (isset(CSV_COLUMNS[$key])) {
            $map[$index] = CSV_COLUMNS[$key];
        }
    }

    $errors = [];
    if (!in_array('make', $map, true) || !in_array('model', $map, true)) {
        $errors[] = 'The file needs at least a "make" and a "model" column.';
    }

    $rows = [];
    $line = 1;
    while (($values = fgetcsv($handle)) !== false) {
        $line++;
        if (count(array_filter($values, static fn($v) => trim((string) $v) !== '')) === 0) {
            continue;
        }
        $row = ['_line' => $line];
        foreach ($map as $index => $field) {
            $row[$field] = trim((string) ($values[$index] ?? ''));
        }
        $rows[] = $row;
        if (count($rows) >= 1000) {
            $errors[] = 'Only the first 1000 rows were read.';
            break;
        }
    }
    fclose($handle);

    return ['rows' => $rows, 'errors' => $errors, 'headers' => $headers];
}

/**
 * Works out what each row would do, without changing anything.
 *
 * @return list<array{row: array<string, mixed>, action: string, problem: string, existing_id: ?int}>
 */
function csv_preview(array $rows): array
{
    $pdo = db();
    $find = $pdo->prepare('SELECT id FROM vehicles WHERE stock_code = ? LIMIT 1');
    $out = [];
    foreach ($rows as $row) {
        $problem = '';
        if (trim((string) ($row['make'] ?? '')) === '' || trim((string) ($row['model'] ?? '')) === '') {
            $problem = 'Make and model are both needed';
        } elseif (!empty($row['category']) && !isset(CATEGORIES[strtolower((string) $row['category'])])) {
            $problem = 'Category should be one of: ' . implode(', ', array_keys(CATEGORIES));
        } elseif (!empty($row['year']) && ((int) $row['year'] < 1950 || (int) $row['year'] > (int) date('Y') + 1)) {
            $problem = 'That year does not look right';
        }

        $existing = null;
        if (trim((string) ($row['stock_code'] ?? '')) !== '') {
            $find->execute([$row['stock_code']]);
            $existing = $find->fetchColumn() ?: null;
        }

        $out[] = [
            'row'         => $row,
            'action'      => $problem !== '' ? 'skip' : ($existing ? 'update' : 'add'),
            'problem'     => $problem,
            'existing_id' => $existing ? (int) $existing : null,
        ];
    }
    return $out;
}

/**
 * Writes the rows in.
 *
 * @return array{added: int, updated: int, skipped: int, images: int, messages: list<string>}
 */
function csv_apply(array $preview, ?int $eventId = null): array
{
    $pdo = db();
    $result = ['added' => 0, 'updated' => 0, 'skipped' => 0, 'images' => 0, 'messages' => []];
    $money = static fn(?string $value): ?float =>
        ($value === null || trim($value) === '') ? null : round((float) preg_replace('/[^\d.]/', '', $value), 2);

    foreach ($preview as $item) {
        if ($item['action'] === 'skip') {
            $result['skipped']++;
            if ($item['problem'] !== '') {
                $result['messages'][] = 'Line ' . ($item['row']['_line'] ?? '?') . ': ' . $item['problem'];
            }
            continue;
        }
        $row = $item['row'];
        $fields = array_filter([
            'stock_code'        => $row['stock_code'] ?? null,
            'category'          => !empty($row['category']) ? strtolower((string) $row['category']) : null,
            'make'              => $row['make'] ?? null,
            'model'             => $row['model'] ?? null,
            'year'              => !empty($row['year']) ? (int) $row['year'] : null,
            'mileage'           => isset($row['mileage']) && $row['mileage'] !== '' ? (int) preg_replace('/\D/', '', (string) $row['mileage']) : null,
            'fuel_type'         => $row['fuel_type'] ?? null,
            'transmission'      => $row['transmission'] ?? null,
            'colour'            => $row['colour'] ?? null,
            'body_type'         => $row['body_type'] ?? null,
            'vehicle_condition' => $row['vehicle_condition'] ?? null,
            'description'       => $row['description'] ?? null,
            'location'          => $row['location'] ?? null,
            'starting_bid'      => $money($row['starting_bid'] ?? null),
            'reserve_price'     => $money($row['reserve_price'] ?? null),
            'price'             => $money($row['price'] ?? null),
            'lot_number'        => !empty($row['lot_number']) ? (int) $row['lot_number'] : null,
        ], static fn($value) => $value !== null && $value !== '');

        if (!empty($row['status']) && in_array(strtolower((string) $row['status']), ['draft', 'coming_soon', 'active', 'ended', 'sold', 'withdrawn'], true)) {
            $fields['status'] = strtolower((string) $row['status']);
        }
        if (!empty($row['auction_ends_at']) && ($when = strtotime((string) $row['auction_ends_at'])) !== false) {
            $fields['auction_ends_at'] = date('Y-m-d H:i:s', $when);
        }
        if ($eventId !== null) {
            $fields['auction_event_id'] = $eventId;
        }

        if ($item['action'] === 'update') {
            $sets = implode(', ', array_map(static fn(string $c): string => "{$c} = ?", array_keys($fields)));
            $pdo->prepare("UPDATE vehicles SET {$sets} WHERE id = ?")
                ->execute([...array_values($fields), $item['existing_id']]);
            $vehicleId = (int) $item['existing_id'];
            $result['updated']++;
        } else {
            $fields['slug'] = unique_slug('vehicles', slugify(trim(
                ($fields['year'] ?? '') . ' ' . ($fields['make'] ?? '') . ' ' . ($fields['model'] ?? ''))));
            $fields['status'] ??= 'draft';
            // New stock is put up from Admin → Price check, once its prices are checked.
            if (price_check_ready() && in_array($fields['status'], ['active', 'coming_soon'], true)) {
                $fields['status'] = 'draft';
            }
            $fields['starting_bid'] ??= 0;
            $columns = array_keys($fields);
            $pdo->prepare('INSERT INTO vehicles (' . implode(', ', $columns) . ') VALUES ('
                . implode(', ', array_fill(0, count($columns), '?')) . ')')->execute(array_values($fields));
            $vehicleId = (int) $pdo->lastInsertId();
            $result['added']++;
        }

        // Photos given as web addresses are stored as links.
        $images = trim((string) ($row['images'] ?? ''));
        if ($images !== '' && $vehicleId > 0) {
            $insert = $pdo->prepare('INSERT IGNORE INTO vehicle_images (vehicle_id, path, thumb_path, source_url, sort_order)
                VALUES (?, ?, ?, ?, ?)');
            $position = (int) $pdo->query("SELECT COALESCE(MAX(sort_order), -1) + 1 FROM vehicle_images WHERE vehicle_id = {$vehicleId}")->fetchColumn();
            foreach (preg_split('~[|,;\s]+~', $images) ?: [] as $url) {
                $url = trim($url);
                if ($url === '' || !preg_match('~^https?://~i', $url)) {
                    continue;
                }
                $insert->execute([$vehicleId, $url, $url, $url, $position++]);
                $result['images']++;
            }
        }
    }
    return $result;
}
