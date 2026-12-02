<?php
/**
 * Dealer stock: vehicles from the dealerships Momentum supplies, taken from the dealer's own
 * stock export (Admin → Dealer stock). The dealer sends the file their dealer system makes —
 * or a feed link — with their own photos; an admin picks which vehicles to take, and those
 * come in as drafts waiting on Admin → Price check, with the dealer's price as the market value.
 *
 * Reads CSV (comma, semicolon or tab), Excel (.xlsx), XML and JSON, and works out the columns
 * from their names, which differ from one dealer system to the next.
 */
declare(strict_types=1);

/** A column / element name (lower case, letters and digits only) => our field. */
const DEALER_FIELDS = [
    'stockno' => 'ref', 'stocknumber' => 'ref', 'stockcode' => 'ref', 'stock' => 'ref', 'stockid' => 'ref', 'ref' => 'ref',
    'reference' => 'ref', 'refno' => 'ref', 'id' => 'ref', 'vehicleid' => 'ref', 'listingid' => 'ref', 'advertid' => 'ref',
    'vin' => 'vin', 'vinnumber' => 'vin', 'chassis' => 'vin', 'chassisno' => 'vin',
    'make' => 'make', 'brand' => 'make', 'manufacturer' => 'make',
    'model' => 'model', 'series' => 'model', 'range' => 'model',
    'variant' => 'variant', 'derivative' => 'variant', 'version' => 'variant', 'trim' => 'variant', 'modeldescription' => 'variant',
    'title' => 'title', 'name' => 'title', 'description' => 'description', 'comments' => 'description', 'notes' => 'description',
    'sellerscomments' => 'description', 'extras' => 'description',
    'year' => 'year', 'modelyear' => 'year', 'regyear' => 'year', 'yearmodel' => 'year',
    'mileage' => 'mileage', 'km' => 'mileage', 'kms' => 'mileage', 'odometer' => 'mileage', 'odo' => 'mileage',
    'price' => 'price', 'sellingprice' => 'price', 'retailprice' => 'price', 'askingprice' => 'price', 'amount' => 'price',
    'cashprice' => 'price', 'priceincl' => 'price', 'priceinclvat' => 'price',
    'colour' => 'colour', 'color' => 'colour', 'exteriorcolour' => 'colour', 'exteriorcolor' => 'colour',
    'fuel' => 'fuel', 'fueltype' => 'fuel', 'transmission' => 'transmission', 'gearbox' => 'transmission',
    'body' => 'body', 'bodytype' => 'body', 'bodystyle' => 'body', 'category' => 'category', 'type' => 'category',
    'condition' => 'condition', 'newused' => 'condition',
    'images' => 'images', 'image' => 'images', 'imageurl' => 'images', 'imageurls' => 'images', 'photos' => 'images',
    'photo' => 'images', 'photourl' => 'images', 'pictures' => 'images', 'picture' => 'images', 'media' => 'images',
    'registration' => 'reg', 'regno' => 'reg', 'registrationnumber' => 'reg',
    'kilometres' => 'mileage', 'kilometers' => 'mileage', 'kmdriven' => 'mileage',
    'location' => 'location', 'branch' => 'location', 'city' => 'location', 'town' => 'location',
];

/**
 * A money or distance figure as written by South African sites and exports: "R129.900",
 * "R 129 900", "129,900.00", "84 500 km". A dot or comma followed by exactly three digits is a
 * thousands separator, not decimals.
 */
function dealer_number(string $text): float
{
    $text = preg_replace('/[^\d.,]/', '', $text) ?? '';
    if (preg_match('/^\d{1,3}([.,]\d{3})+$/', $text)) {
        return (float) preg_replace('/[.,]/', '', $text);
    }
    if (preg_match('/^(\d[\d.,]*?)[.,](\d{1,2})$/', $text, $m)) {   // "129900.50" / "129 900,50"
        return (float) (preg_replace('/[.,]/', '', $m[1]) . '.' . $m[2]);
    }
    return (float) preg_replace('/[.,]/', '', $text);
}

function dealer_key(string $name): string
{
    return strtolower(preg_replace('/[^a-z0-9]/i', '', $name) ?? '');
}

// ── Reading a file ────────────────────────────────────────────

/**
 * Turns an export into rows of raw name => value pairs, whatever the format.
 *
 * @return array{rows: list<array<string, string|list<string>>>, format: string, error: string}
 */
function dealer_read(string $contents, string $fileName = ''): array
{
    $trimmed = ltrim($contents, "\xEF\xBB\xBF \t\r\n");
    $result = static fn(array $rows, string $format, string $error = ''): array => ['rows' => $rows, 'format' => $format, 'error' => $error];
    if ($trimmed === '') {
        return $result([], '', 'The file is empty.');
    }
    if (str_starts_with($contents, "PK") || str_ends_with(strtolower($fileName), '.xlsx')) {
        return $result(dealer_read_xlsx($contents), 'Excel');
    }
    if ($trimmed[0] === '{' || $trimmed[0] === '[') {
        $data = json_decode($trimmed, true);
        return is_array($data) ? $result(dealer_read_json($data), 'JSON') : $result([], 'JSON', 'That JSON could not be read.');
    }
    if ($trimmed[0] === '<') {
        // A web page is not a stock feed: say so plainly instead of "no vehicles found".
        if (preg_match('~<!doctype html|<html[\s>]~i', substr($trimmed, 0, 2000))) {
            return $result([], 'web page', 'That link is a web page (a website listing), not a stock feed. Ask the dealer for the feed link '
                . 'or export from their dealer system — the same one that sends their stock to the classifieds.');
        }
        return $result(dealer_read_xml($trimmed), 'XML');
    }
    if (str_ends_with(strtolower($fileName), '.xls')) {
        return $result([], '', 'Old Excel files (.xls) cannot be read — open it in Excel and save it as .xlsx or CSV.');
    }
    return $result(dealer_read_csv($trimmed), 'CSV');
}

/** @return list<array<string, string>> */
function dealer_read_csv(string $text): array
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $first = strtok($text, "\n") ?: '';
    // Excel in South Africa often saves with semicolons; some systems use tabs.
    $delimiter = array_search(max($counts = [',' => substr_count($first, ','), ';' => substr_count($first, ';'), "\t" => substr_count($first, "\t")]), $counts, true);
    $handle = fopen('php://temp', 'r+');
    fwrite($handle, $text);
    rewind($handle);
    $headers = array_map(static fn($h) => trim((string) $h), fgetcsv($handle, null, (string) $delimiter) ?: []);
    $rows = [];
    while (($values = fgetcsv($handle, null, (string) $delimiter)) !== false && count($rows) < 2000) {
        if (count(array_filter($values, static fn($v) => trim((string) $v) !== '')) === 0) {
            continue;
        }
        $row = [];
        foreach ($headers as $i => $header) {
            $row[$header] = trim((string) ($values[$i] ?? ''));
        }
        $rows[] = $row;
    }
    fclose($handle);
    return $rows;
}

/** The first sheet of an .xlsx, first row as the column names. @return list<array<string, string>> */
function dealer_read_xlsx(string $contents): array
{
    $file = tempnam(sys_get_temp_dir(), 'xlsx');
    file_put_contents($file, $contents);
    $zip = new ZipArchive();
    if ($zip->open($file) !== true) {
        @unlink($file);
        return [];
    }
    $strings = [];
    if (($shared = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
        $xml = @simplexml_load_string($shared);
        foreach ($xml ? $xml->si : [] as $si) {
            $strings[] = trim(isset($si->t) ? (string) $si->t : implode('', array_map('strval', $si->xpath('.//*[local-name()="t"]') ?: [])));
        }
    }
    $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    @unlink($file);
    $xml = $sheet !== false ? @simplexml_load_string($sheet) : false;
    if (!$xml) {
        return [];
    }
    $grid = [];
    foreach ($xml->sheetData->row as $row) {
        $cells = [];
        foreach ($row->c as $c) {
            $column = preg_replace('/\d+/', '', (string) $c['r']);
            $index = 0;
            foreach (str_split((string) $column) as $letter) {
                $index = $index * 26 + (ord($letter) - 64);
            }
            $value = (string) $c->v;
            if ((string) $c['t'] === 's') {
                $value = $strings[(int) $value] ?? '';
            } elseif ((string) $c['t'] === 'inlineStr') {
                $value = (string) $c->is->t;
            }
            $cells[$index - 1] = trim($value);
        }
        $grid[] = $cells;
    }
    $headers = array_shift($grid) ?? [];
    $rows = [];
    foreach (array_slice($grid, 0, 2000) as $cells) {
        $row = [];
        foreach ($headers as $i => $header) {
            $row[(string) $header] = (string) ($cells[$i] ?? '');
        }
        if (array_filter($row, static fn($v) => $v !== '')) {
            $rows[] = $row;
        }
    }
    return $rows;
}

/** A list of vehicle objects, wherever in the JSON it sits. @return list<array<string, mixed>> */
function dealer_read_json(array $data): array
{
    if (array_is_list($data) && isset($data[0]) && is_array($data[0])) {
        return array_map('dealer_flatten', array_slice($data, 0, 2000));
    }
    foreach ($data as $value) {   // {"vehicles": [...]}, {"data": {"items": [...]}} …
        if (is_array($value) && ($found = dealer_read_json($value))) {
            return $found;
        }
    }
    return [];
}

/** Nested objects become "parent child" keys; lists of photo addresses stay lists. */
function dealer_flatten(array $item, string $prefix = ''): array
{
    $out = [];
    foreach ($item as $key => $value) {
        $name = trim($prefix . ' ' . $key);
        if (is_array($value) && array_is_list($value)) {
            $urls = dealer_urls($value);
            if ($urls) {
                $out[$name] = $urls;
            }
        } elseif (is_array($value)) {
            $out += dealer_flatten($value, (string) $key);
        } else {
            $out[$name] = trim((string) $value);
        }
    }
    return $out;
}

/** Every photo address in a value (string, list, or nested structure). @return list<string> */
function dealer_urls(mixed $value): array
{
    $text = is_array($value) ? json_encode($value, JSON_UNESCAPED_SLASHES) : (string) $value;
    preg_match_all('~https?://[^\s"\'<>|,;]+~i', (string) $text, $m);
    return array_values(array_unique(array_filter($m[0], static fn($u) => preg_match('~\.(jpe?g|png|webp)(\?|$)|/image|/photo|imagekit|cloudinary|img~i', $u))));
}

/** The repeated element that holds the vehicles, read as flat rows. @return list<array<string, mixed>> */
function dealer_read_xml(string $text): array
{
    $xml = @simplexml_load_string($text, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET);
    if (!$xml) {
        return [];
    }
    // The vehicles are the most numerous elements that have children.
    $counts = [];
    foreach ($xml->xpath('//*[*]') ?: [] as $node) {
        $counts[$node->getName()] = ($counts[$node->getName()] ?? 0) + 1;
    }
    arsort($counts);
    foreach (array_keys($counts) as $name) {
        $rows = [];
        foreach ($xml->xpath('//*[local-name()="' . $name . '"]') ?: [] as $node) {
            $row = [];
            foreach ($node->attributes() as $attr => $value) {
                $row[(string) $attr] = trim((string) $value);
            }
            foreach ($node->children() as $child) {
                $key = $child->getName();
                $row[$key] = $child->count() > 0 || dealer_urls($child->asXML()) ? (dealer_urls($child->asXML()) ?: trim((string) $child)) : trim((string) $child);
            }
            $rows[] = $row;
        }
        $mapped = array_map('dealer_normalise', array_slice($rows, 0, 3));
        if ($rows && array_filter($mapped, static fn($r) => $r['make'] !== '')) {
            return array_slice($rows, 0, 2000);
        }
    }
    return [];
}

// ── Making sense of a row ─────────────────────────────────────

/**
 * Raw dealer row => the fields we use.
 *
 * @return array{ref: string, vin: string, make: string, model: string, variant: string, year: int, mileage: int, price: float,
 *   colour: string, fuel: string, transmission: string, body: string, category: string, condition: string, description: string,
 *   images: list<string>, reg: string}
 */
function dealer_normalise(array $raw): array
{
    $v = ['ref' => '', 'vin' => '', 'make' => '', 'model' => '', 'variant' => '', 'title' => '', 'year' => '', 'mileage' => '', 'price' => '',
        'colour' => '', 'fuel' => '', 'transmission' => '', 'body' => '', 'category' => '', 'condition' => '', 'description' => '', 'images' => [], 'reg' => '', 'location' => ''];
    foreach ($raw as $name => $value) {
        $key = dealer_key((string) $name);
        $last = dealer_key((string) preg_replace('/^.*\s/', '', (string) $name));   // "specs transmission" → "transmission"
        $field = DEALER_FIELDS[$key] ?? DEALER_FIELDS[preg_replace('/^(vehicle|car|stock|ad)/', '', $key)] ?? DEALER_FIELDS[$last] ?? null;
        if ($field === null) {
            if (dealer_urls($value)) {
                $v['images'] = array_merge($v['images'], dealer_urls($value));   // a photo column with an odd name
            }
            continue;
        }
        if ($field === 'images') {
            $v['images'] = array_merge($v['images'], is_array($value) ? dealer_urls($value) : dealer_urls(str_replace(['|', ';', ' '], ',', (string) $value)));
        } elseif (!is_array($value) && $v[$field] === '') {
            $v[$field] = trim((string) $value);
        }
    }
    // A title like "2021 Toyota Hilux 2.8 GD-6" fills what is missing.
    if (($v['make'] === '' || $v['year'] === '') && $v['title'] !== '' && preg_match('/^(?:(\d{4})\s+)?(\S+)\s+(.+)$/', $v['title'], $m)) {
        $v['year'] = $v['year'] !== '' ? $v['year'] : ($m[1] ?? '');
        $v['make'] = $v['make'] !== '' ? $v['make'] : $m[2];
        $v['model'] = $v['model'] !== '' ? $v['model'] : $m[3];
    }
    $number = static fn(string $s): float => dealer_number($s);
    $v['variant'] = implode(', ', array_unique(array_map('trim', explode(',', $v['variant']))));
    $v['model'] = implode(', ', array_unique(array_map('trim', explode(',', $v['model']))));
    $model = trim($v['model'] . ($v['variant'] !== '' && !str_contains(mb_strtolower($v['model']), mb_strtolower($v['variant'])) ? ' ' . $v['variant'] : ''));
    $text = mb_strtolower($v['body'] . ' ' . $v['category'] . ' ' . $model);
    $category = match (true) {
        (bool) preg_match('/\btractors?\b(?! unit)|massey|john deere|new holland|landini|kubota|case ih|deutz|claas|baler|harvester|planter|plough|mower|sprayer|\bfarm/', $text . ' ' . mb_strtolower($v['make'])) => 'farm',
        (bool) preg_match('/excavator|dozer|crusher|grader|\btlb\b|backhoe|forklift|telehandler|\badt\b/', $text) => 'plant',
        (bool) preg_match('/\blink\b|lowbed|flatdeck|superlink|\btrailers?\b/', $text) => 'trailer',   // "side tipper link" is towed
        (bool) preg_match('/bakkie|pick-?up|pik-? ?up|double cab|single cab|d\/cab|s\/cab|extended cab|super ?cab|hilux|ranger|d-max|navara|amarok|triton|bt-50|np200|np300|ldv/', $text) => 'bakkie',
        (bool) preg_match('/truck|tipper|horse|rigid|tractor unit|canter|npr|nqr|fvz|ftr|frr|fsr|fvr|actros|axor|atego|quon|quester|\bud\s?\d|\b(hino|fuso|faw|scania|iveco|tata|daf|powerstar)\b|\bman tg|volvo f[hm]/', $text . ' ' . mb_strtolower($v['make'])) => 'truck',
        (bool) preg_match('/trailer|superlink|tautliner|flatdeck|lowbed/', $text) => 'trailer',
        (bool) preg_match('/\bford \d{4}\b/', $text . ' ' . mb_strtolower($v['make'] . ' ' . $v['model'])) => 'farm',   // old Ford tractors (Ford 6610)
        (bool) preg_match('/tlb|excavator|loader|grader|forklift|bobcat|backhoe|machine|dozer|crusher|compactor|telehandler/', $text . ' ' . mb_strtolower($v['make'] . ' ' . $v['model'])) => 'plant',
        default => 'car',
    };
    $year = (int) preg_replace('/\D/', '', substr($v['year'], 0, 4));
    return [
        'ref' => mb_substr($v['ref'] !== '' ? $v['ref'] : ($v['vin'] !== '' ? $v['vin'] : ($v['reg'] !== '' ? $v['reg'] : md5(json_encode($raw)))), 0, 80),
        'vin' => $v['vin'],
        'make' => mb_strtoupper(trim($v['make'])),
        'model' => mb_strtoupper(mb_substr($model, 0, 150)),
        'variant' => $v['variant'],
        'year' => $year >= 1950 && $year <= (int) date('Y') + 1 ? $year : 0,
        'mileage' => (int) $number($v['mileage']),
        'price' => $number($v['price']),
        'colour' => mb_substr($v['colour'], 0, 40),
        'fuel' => mb_strtoupper(mb_substr($v['fuel'], 0, 30)),
        'transmission' => mb_strtoupper(mb_substr($v['transmission'], 0, 30)),
        'body' => mb_substr($v['body'], 0, 60),
        'category' => $category,
        'condition' => mb_strtoupper(mb_substr($v['condition'] ?: 'Used', 0, 30)),
        'description' => mb_substr(dealer_text_clean(strip_tags($v['description'])), 0, 5000),   // never the dealer's name or website blurb
        'images' => array_slice(array_values(array_unique($v['images'])), 0, 30),
        'reg' => $v['reg'],
        'location' => mb_substr(trim($v['location']), 0, 80),
    ];
}

// ── Loading and importing ─────────────────────────────────────

/** Where a loaded file waits for the picker (storage is not served to the web). */
function dealer_batch_file(string $batch): string
{
    $dir = APP_ROOT . '/storage/dealer-stock';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir . '/' . preg_replace('/[^a-z0-9-]/', '', $batch) . '.json';
}

/**
 * Reads an export and keeps its vehicles for the picker. Returns the batch name, or '' with $error.
 */
function dealer_load(int $dealerId, string $contents, string $fileName, string &$error = ''): string
{
    $read = dealer_read($contents, $fileName);
    if ($read['error'] !== '' && !$read['rows']) {
        $error = $read['error'];
        return '';
    }
    return dealer_save_batch($dealerId, $read['rows'], $read['format'], $fileName, $error);
}

/**
 * Loads a dealer's link: a stock feed (CSV/XML/JSON) when it is one, otherwise — when the link
 * is a page on their own website — the vehicles on that website (see dealer_read_site()).
 */
function dealer_load_link(int $dealerId, string $url, string &$error = ''): string
{
    $fetched = dealer_fetch_feed($url, $error);
    if ($fetched === null) {
        return '';
    }
    $read = dealer_read($fetched[0], $fetched[1]);
    if ($read['format'] !== 'web page') {
        if (!$read['rows']) {
            $error = $read['error'] ?: 'No vehicles found at that link.';
            return '';
        }
        return dealer_save_batch($dealerId, $read['rows'], $read['format'], $fetched[1] ?: $url, $error);
    }
    $rows = dealer_read_site($url, $error);
    return $rows ? dealer_save_batch($dealerId, $rows, 'their website', (string) parse_url($url, PHP_URL_HOST) . (dealer_site_location($url) ? ' · ' . dealer_site_location($url) : ''), $error) : '';
}

/** The oldest model year taken from dealers (Admin → Dealer stock). Vehicles with no year are left out too. */
function dealer_min_year(): int
{
    return max(1950, min((int) date('Y'), (int) setting('dealer_min_year', '2015')));
}

/** Keeps rows (raw, any format) as a batch for the picker. Returns the batch name, or '' with $error. */
function dealer_save_batch(int $dealerId, array $rows, string $format, string $label, string &$error = ''): string
{
    $all = array_values(array_filter(array_map('dealer_normalise', $rows), static fn($v) => $v['make'] !== '' && $v['model'] !== ''));
    $minYear = dealer_min_year();
    $vehicles = array_values(array_filter($all, static fn($v) => $v['year'] >= $minYear));
    if (!$vehicles) {
        $error = $all
            ? 'None of the vehicles there are from ' . $minYear . ' or newer (' . count($all) . ' read, all older or with no year).'
            : 'No vehicles found in that ' . ($format ?: 'file') . ' — it needs at least a make and a model for each vehicle.';
        return '';
    }
    // Safety net for any link, file or feed: when most vehicles carry one and the same price, it
    // was not read from each vehicle — leave those prices empty for an admin to fill in rather
    // than open every vehicle at the same bid.
    $samePrice = null;
    $priced = array_filter(array_map(static fn($v) => (int) $v['price'], $vehicles));
    if (count($vehicles) >= 8 && $priced) {
        $counts = array_count_values($priced);
        arsort($counts);
        [$top, $n] = [(int) array_key_first($counts), (int) reset($counts)];
        if ($n >= count($vehicles) * 0.7) {
            foreach ($vehicles as $i => $v) {
                if ((int) $v['price'] === $top) {
                    $vehicles[$i]['price'] = 0;
                }
            }
            $samePrice = ['price' => $top, 'count' => $n];
        }
    }
    $batch = date('Ymd-His') . '-' . $dealerId . '-' . bin2hex(random_bytes(3));
    // all_refs: every vehicle the dealer still has, old ones too, so the nightly sync does not
    // mistake a pre-2015 vehicle it was told to skip for one the dealer has sold.
    file_put_contents(dealer_batch_file($batch), json_encode(['dealer' => $dealerId, 'format' => $format, 'file' => $label,
        'loaded' => date('Y-m-d H:i:s'), 'vehicles' => $vehicles, 'skipped_old' => count($all) - count($vehicles), 'min_year' => $minYear,
        'same_price' => $samePrice, 'all_refs' => array_column($all, 'ref')], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    db()->prepare('UPDATE dealers SET last_loaded_at = NOW(), last_batch = ? WHERE id = ?')->execute([$batch, $dealerId]);
    foreach (glob(dirname(dealer_batch_file('x')) . '/*.json') ?: [] as $old) {
        if (filemtime($old) < time() - 7 * 86400) {
            @unlink($old);
        }
    }
    return $batch;
}

/** Fetches a dealer's feed link. Returns [contents, file name] or null with $error. */
function dealer_fetch_feed(string $url, string &$error = ''): ?array
{
    if (!preg_match('~^https?://~i', $url)) {
        $error = 'The feed link must start with http:// or https://';
        return null;
    }
    $handle = curl_init($url);
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_TIMEOUT => 60,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_USERAGENT => SITE_NAME . ' stock import']);
    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    if (!is_string($body) || $status !== 200) {
        $error = 'The feed did not answer (HTTP ' . $status . ').';
        return null;
    }
    return [$body, basename((string) parse_url($url, PHP_URL_PATH))];
}

/** @return array<string, mixed>|null */
function dealer_batch(string $batch): ?array
{
    $file = dealer_batch_file($batch);
    return is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: null) : null;
}

/** The dealer's vehicles already on our books, by their stock number: ref => [id, status]. @return array<string, array{0: int, 1: string}> */
function dealer_existing(int $dealerId): array
{
    $stmt = db()->prepare('SELECT dealer_ref, id, status FROM vehicles WHERE dealer_id = ?');
    $stmt->execute([$dealerId]);
    $out = [];
    foreach ($stmt as $row) {
        $out[(string) $row['dealer_ref']] = [(int) $row['id'], (string) $row['status']];
    }
    return $out;
}

/**
 * Brings the chosen vehicles in. New ones arrive as drafts on Approve new stock, with the
 * dealer's price — as extracted, as it is — as their opening bid for an admin to confirm; ones
 * already taken are updated (details and photos), leaving their status alone.
 *
 * @param list<array<string, mixed>> $vehicles normalised rows
 * A vehicle an admin deleted is not brought in again, nor one already on the site (from another
 * dealer or our own stock — see vehicle_already_listed()).
 *
 * @return array{added: int, updated: int, photos: int, duplicates: int, deleted: int}
 */
function dealer_import(int $dealerId, array $vehicles): array
{
    $pdo = db();
    $existing = dealer_existing($dealerId);
    $skipped = dealer_skipped_refs($dealerId);
    $stats = ['added' => 0, 'updated' => 0, 'photos' => 0, 'duplicates' => 0, 'deleted' => 0];
    $photo = $pdo->prepare('INSERT IGNORE INTO vehicle_images (vehicle_id, path, thumb_path, source_url, sort_order) VALUES (?, ?, ?, ?, ?)');
    foreach ($vehicles as $v) {
        $details = [
            'category' => $v['category'], 'make' => $v['make'], 'model' => $v['model'], 'year' => $v['year'] ?: null,
            'mileage' => $v['mileage'] ?: null, 'colour' => $v['colour'] ?: null, 'fuel_type' => $v['fuel'] ?: null,
            'transmission' => $v['transmission'] ?: null, 'body_type' => $v['body'] ?: null, 'vehicle_condition' => $v['condition'] ?: null,
            'description' => $v['description'] ? vin_scrub($v['description']) : null,
        ];
        if (has_column('vehicles', 'vin') && looks_like_vin((string) ($v['vin'] ?? ''))) {
            $details['vin'] = strtoupper((string) $v['vin']);   // private
        }
        if (isset($existing[$v['ref']])) {
            $id = $existing[$v['ref']][0];
            $sets = implode(', ', array_map(static fn($c) => "{$c} = ?", array_keys($details)));
            $pdo->prepare("UPDATE vehicles SET {$sets} WHERE id = ?")->execute([...array_values($details), $id]);
            // Still waiting approval: its opening bid follows the dealer's price as it is; with no
            // price known, it is left for an admin to fill in.
            $pdo->prepare("UPDATE vehicles SET starting_bid = ? WHERE id = ? AND status = 'draft' AND price_checked_at IS NULL")
                ->execute([$v['price'] > 0 ? $v['price'] : 0, $id]);
            $stats['updated']++;
        } elseif (isset($skipped[$v['ref']])) {
            $stats['deleted']++;
            continue;
        } elseif (vehicle_already_listed($v)) {
            $stats['duplicates']++;
            continue;
        } else {
            $row = $details + [
                'slug' => unique_slug('vehicles', slugify(trim($v['year'] . ' ' . $v['make'] . ' ' . $v['model']))),
                // The dealer's own stock number when it fits (30 characters); a long one (a web
                // address) gets a short code of its own — the full reference stays in dealer_ref.
                // Never the VIN or the registration number: those stay private (includes/vin.php).
                'stock_code' => mb_strlen($v['ref']) <= 30 && $v['ref'] !== ($v['vin'] ?? '') && $v['ref'] !== ($v['reg'] ?? '') && !looks_like_vin($v['ref'])
                    ? $v['ref'] : 'D' . $dealerId . '-' . strtoupper(substr(md5($v['ref']), 0, 8)),
                'location' => ($v['location'] ?? '') !== '' ? $v['location'] : 'Randfontein',
                'starting_bid' => $v['price'] > 0 ? $v['price'] : 0,   // the dealer's price, as it is
                'buy_now_enabled' => 0,
                'status' => 'draft',
                'dealer_id' => $dealerId,
                'dealer_ref' => $v['ref'],
            ];
            $columns = array_keys($row);
            $pdo->prepare('INSERT INTO vehicles (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')')
                ->execute(array_values($row));
            $id = (int) $pdo->lastInsertId();
            $stats['added']++;
        }
        // Photos are linked first and copied onto ImageKit afterwards (imagekit_transfer).
        foreach ($v['images'] as $order => $url) {
            $photo->execute([$id, $url, $url, mb_substr($url, 0, 500), $order]);
            $stats['photos'] += $photo->rowCount();
        }
    }
    return $stats;
}

/** The message asking a dealership for its stock export (Admin → Dealer stock). */
function dealer_message(): string
{
    return "Hi [name],\n\n"
        . "We'd like to start putting some of your stock up on auction at " . SITE_NAME . " (" . parse_url(absolute_url(''), PHP_URL_HOST) . "), "
        . "alongside the vehicles we already supply you.\n\n"
        . "Could you send us your current stock export from your dealer system, with photos? Any of these works:\n"
        . "• the CSV or Excel export from your DMS (the same stock you send to the classifieds), or\n"
        . "• a stock feed link (XML, CSV or JSON) if your system has one, so we can refresh it ourselves.\n\n"
        . "Ideally it includes for each vehicle: stock number, make, model and variant, year, mileage, price, colour, "
        . "transmission, fuel, and the photo links.\n\n"
        . "We only list the vehicles you're happy for us to auction, and we check every price with you before a lot goes live. "
        . "Photos are only used for these listings.\n\n"
        . "Thanks,\n" . (current_user()['first_name'] ?? '') . "\n" . SITE_NAME . " · " . COMPANY_PHONE;
}
// ── Nightly sync ──────────────────────────────────────────────

/** Statuses a dealer vehicle can be withdrawn from when the dealer has sold it. */
const DEALER_SYNC_WITHDRAW_FROM = ['draft', 'coming_soon', 'active', 'ended'];

/**
 * Brings one dealer up to date from their feed link:
 *   - vehicles already taken are refreshed (details, photos; prices only while unchecked);
 *   - new vehicles are flagged for the picker, or brought in as drafts (dealers.new_mode);
 *   - vehicles gone from the feed — sold by the dealer — are withdrawn, except lots with
 *     bids, which are left for an admin; a withdrawn one that comes back returns as a draft.
 * A feed that comes back empty or with less than half of last time's vehicles is treated
 * as broken: nothing is withdrawn.
 *
 * @return array{ok: bool, report: string}
 */
function dealer_sync(array $dealer): array
{
    $pdo = db();
    $id = (int) $dealer['id'];
    $finish = static function (bool $ok, string $report) use ($pdo, $id): array {
        $pdo->prepare('UPDATE dealers SET last_synced_at = NOW(), last_sync_report = ? WHERE id = ?')->execute([mb_substr($report, 0, 600), $id]);
        return ['ok' => $ok, 'report' => $report];
    };
    if (empty($dealer['feed_url'])) {
        return $finish(false, 'No feed link saved.');
    }
    $error = '';
    $batch = dealer_load_link($id, (string) $dealer['feed_url'], $error);
    $loaded = $batch !== '' ? (dealer_batch($batch) ?? []) : [];
    $vehicles = $loaded['vehicles'] ?? [];

    // Broken or empty feed: change nothing.
    $previous = (int) ($dealer['feed_count'] ?? 0);
    if (!$vehicles) {
        return $finish(false, 'Feed not read: ' . rtrim($error ?: 'no vehicles in it', '.') . '. Nothing was changed.');
    }
    $suspicious = $previous > 0 && count($vehicles) < $previous * 0.5;
    if ($suspicious) {
        // Keep the last good list for the picker; this one is probably cut short.
        $pdo->prepare('UPDATE dealers SET last_batch = ? WHERE id = ?')->execute([$dealer['last_batch'], $id]);
    }

    $existing = dealer_existing($id);
    $inFeed = array_flip(array_map('strval', $loaded['all_refs'] ?? array_column($vehicles, 'ref')));
    $taken = array_values(array_filter($vehicles, static fn($v) => isset($existing[$v['ref']])));
    $skippedRefs = dealer_skipped_refs($id);   // deleted by an admin: not new, not wanted
    $new = array_values(array_filter($vehicles, static fn($v) => !isset($existing[$v['ref']]) && !isset($skippedRefs[$v['ref']])));

    // Back in the feed after being withdrawn: a draft again, waiting on a fresh price check.
    $returned = 0;
    foreach ($taken as $v) {
        if ($existing[$v['ref']][1] === 'withdrawn') {
            $pdo->prepare("UPDATE vehicles SET status = 'draft', price_checked_at = NULL WHERE id = ? AND status = 'withdrawn'")->execute([$existing[$v['ref']][0]]);
            $returned++;
        }
    }
    $refreshed = $taken ? dealer_import($id, $taken) : ['updated' => 0, 'photos' => 0, 'added' => 0];

    $added = $duplicates = 0;
    if ($dealer['new_mode'] === 'draft' && $new) {
        $imported = dealer_import($id, $new);
        [$added, $duplicates] = [$imported['added'], $imported['duplicates']];
        $new = [];
    }

    // Sold by the dealer: gone from the feed.
    $withdrawn = $held = 0;
    if (!$suspicious) {
        $check = $pdo->prepare('SELECT id, status, bid_count FROM vehicles WHERE id = ?');
        foreach ($existing as $ref => [$vehicleId, $status]) {
            if (isset($inFeed[$ref]) || !in_array($status, DEALER_SYNC_WITHDRAW_FROM, true)) {
                continue;
            }
            $check->execute([$vehicleId]);
            $lot = $check->fetch();
            if ($lot && (int) $lot['bid_count'] > 0) {
                $held++;   // bidders are involved: an admin decides
                continue;
            }
            $pdo->prepare("UPDATE vehicles SET status = 'withdrawn' WHERE id = ?")->execute([$vehicleId]);
            $withdrawn++;
        }
    }
    if (!$suspicious) {
        $pdo->prepare('UPDATE dealers SET new_waiting = ?, feed_count = ? WHERE id = ?')->execute([count($new), count($vehicles), $id]);
    }

    $report = implode(' · ', array_filter([
        count($vehicles) . ' in the feed',
        !empty($loaded['skipped_old']) ? $loaded['skipped_old'] . ' older than ' . $loaded['min_year'] . ' left out' : '',
        !empty($loaded['same_price']) ? $loaded['same_price']['count'] . ' had the same price (R' . number_format($loaded['same_price']['price'], 0, '.', ' ') . ') — not the vehicles\' own, so left empty for you' : '',
        $refreshed['updated'] ? $refreshed['updated'] . ' refreshed' : '',
        $refreshed['photos'] ? $refreshed['photos'] . ' new photos' : '',
        $added ? $added . ' new brought in as drafts' : '',
        $duplicates ? $duplicates . ' already on the site (duplicates, not brought in)' : '',
        $new ? count($new) . ' new waiting for you to pick' : '',
        $withdrawn ? $withdrawn . ' withdrawn (sold by the dealer)' : '',
        $held ? $held . ' gone from the feed but has bids — check with the dealer' : '',
        $returned ? $returned . ' back in stock (drafts again)' : '',
        $suspicious ? 'the feed had far fewer vehicles than last time (' . $previous . '), so nothing was withdrawn' : '',
    ]));
    return $finish(true, $report);
}

/**
 * The nightly run, from the every-15-minutes cron (scripts/social_autopost.php --schedule):
 * once a day after 02:00, every dealer with a feed link and syncing switched on.
 *
 * @return array<string, string>|null dealer => report, or null when it is not time
 */
function dealer_sync_nightly(?int $now = null): ?array
{
    $now ??= time();
    if (!has_tables('dealers') || !has_column('dealers', 'sync_enabled') || (int) date('G', $now) < 2
        || setting('dealer_sync_day') === date('Y-m-d', $now)) {
        return null;
    }
    set_setting('dealer_sync_day', date('Y-m-d', $now));   // claimed first: once a day
    $report = [];
    foreach (db()->query("SELECT * FROM dealers WHERE sync_enabled = 1 AND feed_url IS NOT NULL AND feed_url <> ''")->fetchAll() as $dealer) {
        $report[$dealer['name']] = dealer_sync($dealer)['report'];
    }
    if ($report && function_exists('imagekit_ready') && imagekit_ready()) {
        imagekit_transfer(120, 500);   // copy the night's new photos onto ImageKit
    }
    return $report;
}

/** New vehicles waiting to be picked, across all dealers (the menu badge). */
function dealer_new_waiting(): int
{
    return has_tables('dealers') && has_column('dealers', 'new_waiting')
        ? (int) db()->query('SELECT COALESCE(SUM(new_waiting), 0) FROM dealers')->fetchColumn() : 0;
}
// ── A dealer's own website ────────────────────────────────────

/**
 * The location a dealer's link narrows to, e.g. "nelspruit" from
 * …/?taxonomy=location&term=nelspruit or …/location/nelspruit/. '' for all of them.
 */
function dealer_site_location(string $url): string
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    if (($query['taxonomy'] ?? '') === 'location' && !empty($query['term'])) {
        return (string) $query['term'];
    }
    return preg_match('~/location/([a-z0-9-]+)~i', (string) parse_url($url, PHP_URL_PATH), $m) ? $m[1] : '';
}

/**
 * The vehicles on a dealer's own website. Two kinds of site are read:
 *  - the WordPress "Motors" car-dealership plugin (StylemixThemes), common among South African
 *    dealers: its sitemap (listings-sitemap.xml) lists every vehicle page. A link to one
 *    location (?taxonomy=location&term=nelspruit) keeps just the vehicles at that branch.
 *  - any other dealer site whose stock pages link to a page per vehicle (WooCommerce and most
 *    dealer-website builders): the stock pages are followed page by page (page 2, 3…), then each
 *    vehicle page is read — its product data, its spec list and its photo gallery.
 * Vehicle pages are fetched a few at a time, and the site's robots.txt is respected.
 *
 * Use it for dealers who have agreed to their stock being listed on Momentum.
 *
 * @return list<array<string, mixed>> raw rows for dealer_normalise()
 */
function dealer_read_site(string $url, string &$error = ''): array
{
    $parts = parse_url($url);
    $host = (string) ($parts['host'] ?? 'the site');
    $base = ($parts['scheme'] ?? 'https') . '://' . $host;
    $sitemap = dealer_http_get($base . '/listings-sitemap.xml');
    preg_match_all('~<loc>\s*(' . preg_quote($base, '~') . '/listings/[^<\s]+)\s*</loc>~i', (string) $sitemap, $m);
    $pages = array_values(array_unique($m[1] ?? []));
    $motors = (bool) $pages;
    if (!$motors) {
        $pages = dealer_site_vehicle_pages($url, $error);
        if (!$pages) {
            return [];
        }
    }
    $location = $motors ? dealer_site_location($url) : '';
    $rows = [];
    foreach (dealer_fetch_pages(array_slice($pages, 0, 400)) as $pageUrl => $html) {
        $row = $html ? ($motors ? dealer_parse_motors_page($html, $pageUrl) : dealer_parse_vehicle_page($html, $pageUrl)) : null;
        if ($row === null) {
            continue;
        }
        if ($location !== '' && slugify((string) ($row['Location'] ?? '')) !== slugify($location)) {
            continue;   // another branch
        }
        $rows[] = $row;
    }
    if (!$rows) {
        $error = 'Read ' . count($pages) . ' vehicle pages on ' . $host . ', but none ' . ($location !== '' ? 'at ' . $location : 'had a make and model') . '.';
    }
    return dealer_drop_sitewide_prices($rows);
}

/**
 * A price read from a page's text that most of the dealer's pages share is the site's, not the
 * vehicle's (a banner, a filter): each such vehicle takes the next amount on its page, or none.
 *
 * @param list<array<string, mixed>> $rows
 * @return list<array<string, mixed>>
 */
function dealer_drop_sitewide_prices(array $rows): array
{
    $fromText = array_filter($rows, static fn($r) => isset($r['_price_candidates']));
    if (count($rows) >= 4 && $fromText) {
        $seen = [];
        foreach ($fromText as $r) {
            foreach ($r['_price_candidates'] as $amount) {
                $seen[$amount] = ($seen[$amount] ?? 0) + 1;
            }
        }
        $siteWide = array_keys(array_filter($seen, static fn($n) => $n >= max(3, count($rows) * 0.5)));
        foreach ($rows as $i => $r) {
            if (isset($r['_price_candidates'])) {
                $own = array_values(array_diff($r['_price_candidates'], $siteWide));
                $rows[$i]['Price'] = $own[0] ?? '';
            }
        }
    }
    foreach ($rows as $i => $r) {
        unset($rows[$i]['_price_candidates']);
    }
    return $rows;
}

/**
 * Vehicle pages read in the last hour are kept (storage/dealer-stock/pages), so a second branch
 * of the same site, or the nightly run doing both, does not download everything again.
 *
 * @param list<string> $pages
 * @return array<string, ?string> url => html
 */
function dealer_fetch_pages(array $pages): array
{
    $cacheDir = dirname(dealer_batch_file('x')) . '/pages';
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0775, true);
    }
    $cached = static fn(string $page): string => $cacheDir . '/' . md5($page) . '.html';
    foreach (glob($cacheDir . '/*.html') ?: [] as $old) {
        if (filemtime($old) < time() - 3600) {
            @unlink($old);
        }
    }
    $bodies = [];
    foreach (array_chunk($pages, 8) as $chunk) {
        $missing = [];
        foreach ($chunk as $page) {
            if (is_file($cached($page))) {
                $bodies[$page] = (string) file_get_contents($cached($page));
            } else {
                $missing[] = $page;
            }
        }
        foreach ($missing ? dealer_http_get_many($missing) : [] as $page => $html) {
            $bodies[$page] = $html;
            if ($html) {
                @file_put_contents($cached($page), $html);
            }
        }
    }
    return $bodies;
}

/**
 * The vehicle pages a dealer's stock page links to, following its pages (…/page/2/, ?page=2)
 * to the end. A vehicle page is a link on the same site whose address names a year
 * ("/usedcars/2021-ford-ranger-wildtrak-…/"); the folder most of them share is taken, so menu
 * and blog links are left out.
 *
 * @return list<string>
 */
function dealer_site_vehicle_pages(string $url, string &$error = ''): array
{
    $host = (string) parse_url($url, PHP_URL_HOST);
    $base = (parse_url($url, PHP_URL_SCHEME) ?: 'https') . '://' . $host;
    $blocked = dealer_robots_disallow($base);
    $allowed = static function (string $link) use ($blocked): bool {
        $path = (string) parse_url($link, PHP_URL_PATH) . (parse_url($link, PHP_URL_QUERY) ? '?' . parse_url($link, PHP_URL_QUERY) : '');
        foreach ($blocked as $rule) {
            if (preg_match($rule, $path)) {
                return false;
            }
        }
        return true;
    };
    if (!$allowed($url)) {
        $error = $host . ' asks robots not to read that page (robots.txt). Ask the dealer for the feed link or export from their dealer system.';
        return [];
    }
    $listPath = rtrim((string) preg_replace('~/page/\d+/?$~', '/', (string) parse_url($url, PHP_URL_PATH)), '/');
    $queue = [$url];
    $seen = [];
    $vehicles = [];   // folder => [link => true]
    while ($queue && count($seen) < 60) {
        $page = array_shift($queue);
        $seen[$page] = true;
        $html = dealer_http_get($page);
        if (!$html) {
            continue;
        }
        preg_match_all('~href\s*=\s*["\']([^"\'#]+)["\']~i', $html, $links);
        $before = array_sum(array_map('count', $vehicles));
        foreach (array_unique($links[1]) as $link) {
            $link = html_entity_decode(trim($link), ENT_QUOTES);
            if (str_starts_with($link, '/') && !str_starts_with($link, '//')) {
                $link = $base . $link;
            }
            if ((string) parse_url($link, PHP_URL_HOST) !== $host || !$allowed($link)) {
                continue;
            }
            $path = (string) parse_url($link, PHP_URL_PATH);
            // Another stock page: …/used-cars/page/3/ or …/used-cars/?page=3
            parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
            $isNext = preg_match('~^' . preg_quote($listPath, '~') . '/page/\d+/?$~', $path)
                || ($path !== '' && rtrim($path, '/') === $listPath && (isset($query['page']) || isset($query['paged']) || isset($query['pg'])));
            if ($isNext) {
                if (!isset($seen[$link]) && !in_array($link, $queue, true)) {
                    $queue[] = $link;
                }
                continue;
            }
            $slug = basename(rtrim($path, '/'));
            if (preg_match('/(?:^|[-_])(19[5-9]\d|20[0-4]\d)(?:[-_]|$)/', $slug) && preg_match('/[a-z]{3}/i', $slug) && rtrim($path, '/') !== $listPath) {
                $vehicles[dirname(rtrim($path, '/'))][$base . $path] = true;
            }
        }
        if ($page !== $url && array_sum(array_map('count', $vehicles)) === $before) {
            break;   // a stock page with nothing new: past the last page
        }
    }
    uasort($vehicles, static fn($a, $b) => count($b) <=> count($a));
    $pages = array_keys((array) reset($vehicles));
    if (count($pages) < 2) {
        $error = 'That link is a web page, but no vehicles were found on it. Paste the dealer\'s stock page (the page listing all their vehicles), '
            . 'or ask the dealer for the feed link or export from their dealer system.';
        return [];
    }
    return $pages;
}

/**
 * The paths a site's robots.txt asks every robot to stay out of, as patterns.
 *
 * @return list<string>
 */
function dealer_robots_disallow(string $base): array
{
    $rules = [];
    $applies = false;
    $inRules = false;
    foreach (preg_split('/\R/', (string) dealer_http_get($base . '/robots.txt', 15)) ?: [] as $line) {
        $line = trim((string) preg_replace('/#.*/', '', $line));
        if (!preg_match('/^([a-z-]+)\s*:\s*(.*)$/i', $line, $m)) {
            continue;
        }
        $field = strtolower($m[1]);
        if ($field === 'user-agent') {
            $applies = $inRules ? $m[2] === '*' : ($applies || $m[2] === '*');
            $inRules = false;
        } elseif ($field === 'disallow' || $field === 'allow') {
            $inRules = true;
            if ($applies && $field === 'disallow' && $m[2] !== '') {
                $rules[] = '~^' . str_replace(['\*', '\$'], ['.*', '$'], preg_quote($m[2], '~')) . '~';
            }
        }
    }
    return $rules;
}

/**
 * One vehicle page of any dealer site → a raw row. Read from, in turn: the page's product data
 * (schema.org Product/Car/Vehicle), its spec list ("Fuel Type: Diesel", "Mileage 84 000 km"),
 * its heading, and its largest photo gallery.
 */
function dealer_parse_vehicle_page(string $html, string $pageUrl): ?array
{
    $previous = libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $x = new DOMXPath($doc);
    $clean = static fn(string $s): string => trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    $row = [];
    $photos = [];

    // 1. Product data: <script type="application/ld+json"> with a Product, Car or Vehicle.
    foreach ($x->query('//script[@type="application/ld+json"]') ?: [] as $script) {
        $data = json_decode($script->textContent, true);
        $stack = is_array($data) ? [$data] : [];
        while ($stack) {
            $item = array_pop($stack);
            foreach ($item as $child) {
                if (is_array($child)) {
                    $stack[] = $child;
                }
            }
            $types = array_map('strtolower', (array) ($item['@type'] ?? []));
            if (!array_intersect($types, ['product', 'car', 'vehicle', 'motorizedbicycle', 'individualproduct'])) {
                continue;
            }
            $offers = isset($item['offers']['@type']) || isset($item['offers']['price']) ? [$item['offers']] : (array) ($item['offers'] ?? []);
            $prices = [];
            foreach ($offers as $offer) {
                foreach ([$offer['price'] ?? null, $offer['lowPrice'] ?? null, $offer['priceSpecification'][0]['price'] ?? null] as $price) {
                    if (is_scalar($price) && dealer_number((string) $price) > 0) {
                        $prices[] = dealer_number((string) $price);
                    }
                }
            }
            $brand = $item['brand'] ?? $item['manufacturer'] ?? '';
            $row += array_filter([
                'Title' => $clean((string) ($item['name'] ?? '')),
                'Stock No' => (string) ($item['sku'] ?? $item['productID'] ?? $item['vehicleIdentificationNumber'] ?? ''),
                'VIN' => (string) ($item['vehicleIdentificationNumber'] ?? ''),
                'Make' => $clean(is_array($brand) ? (string) ($brand['name'] ?? '') : (string) $brand),
                'Model' => $clean(is_scalar($item['model'] ?? null) ? (string) $item['model'] : (string) ($item['model']['name'] ?? '')),
                'Year' => (string) ($item['vehicleModelDate'] ?? $item['modelDate'] ?? $item['productionDate'] ?? ''),
                'Mileage' => (string) (is_array($item['mileageFromOdometer'] ?? null) ? ($item['mileageFromOdometer']['value'] ?? '') : ($item['mileageFromOdometer'] ?? '')),
                'Colour' => is_scalar($item['color'] ?? null) ? (string) $item['color'] : '',
                'Fuel' => is_scalar($item['fuelType'] ?? null) ? (string) $item['fuelType'] : '',
                'Transmission' => is_scalar($item['vehicleTransmission'] ?? null) ? (string) $item['vehicleTransmission'] : '',
                'Body' => is_scalar($item['bodyType'] ?? null) ? (string) $item['bodyType'] : '',
                'Price' => $prices ? (string) min($prices) : '',
                'Description' => mb_strlen($clean((string) ($item['description'] ?? ''))) > 40 ? $clean((string) $item['description']) : '',
            ], static fn($v) => $v !== '');
            foreach ((array) ($item['image'] ?? []) as $image) {
                $photos[] = is_array($image) ? (string) ($image['url'] ?? $image['contentUrl'] ?? '') : (string) $image;
            }
        }
    }

    // 2. The spec list: a label ("Fuel Type:") followed by its value, in the page's text.
    $labels = ['make' => 'Make', 'brand' => 'Make', 'model' => 'Model', 'variant' => 'Variant', 'derivative' => 'Variant',
        'year' => 'Year', 'modelyear' => 'Year', 'registrationyear' => 'Year', 'mileage' => 'Mileage', 'kilometres' => 'Mileage',
        'kilometers' => 'Mileage', 'odometer' => 'Mileage', 'kms' => 'Mileage', 'km' => 'Mileage', 'fueltype' => 'Fuel', 'fuel' => 'Fuel',
        'transmission' => 'Transmission', 'transmissiontype' => 'Transmission', 'gearbox' => 'Transmission', 'bodytype' => 'Body',
        'body' => 'Body', 'colour' => 'Colour', 'color' => 'Colour', 'exteriorcolour' => 'Colour', 'sku' => 'Stock No',
        'stockno' => 'Stock No', 'stocknumber' => 'Stock No', 'stockcode' => 'Stock No', 'stockid' => 'Stock No', 'reference' => 'Stock No',
        'vin' => 'VIN', 'location' => 'Location', 'branch' => 'Location', 'condition' => 'Condition'];
    $body = $x->query('//body')->item(0);
    $lines = [];
    if ($body) {
        foreach ($x->query('.//text()[not(ancestor::script) and not(ancestor::style) and not(ancestor::noscript)]', $body) ?: [] as $node) {
            $line = trim(preg_replace('/\s+/u', ' ', $node->nodeValue) ?? '');
            if ($line !== '') {
                $lines[] = $line;
            }
        }
    }
    foreach ($lines as $i => $line) {
        if (mb_strlen($line) > 40) {
            continue;
        }
        // "Fuel Type:" then "Diesel" on the next line, or "Fuel Type: Diesel" on one.
        if (preg_match('/^([A-Za-z .\/]{2,30}?)\s*:\s*(.*)$/u', $line, $m) || isset($labels[dealer_key($line)])) {
            $label = $m[1] ?? $line;
            $value = trim($m[2] ?? '') !== '' ? trim($m[2]) : ($lines[$i + 1] ?? '');
            $column = $labels[dealer_key($label)] ?? null;
            // Not a search filter's heading ("Make", "Model", then "Toyota (12)") or another label.
            if ($column !== null && $value !== '' && mb_strlen($value) <= 80 && !isset($row[$column]) && !preg_match('/:\s*$|\(\d+\)$/', $value)
                && !isset($labels[dealer_key($value)])) {
                $row[$column] = $value;
            }
        }
    }

    // 3. The heading, and what it says: "2021 Ford Ranger Wildtrak 2.0 Bi Turbo…".
    $h1 = $clean((string) ($x->query('//h1')->item(0)?->textContent ?? ''));
    $title = $h1 !== '' && preg_match('/\d{4}|[a-z]{3}/i', $h1) ? $h1 : ($row['Title'] ?? $clean((string) ($x->query('//meta[@property="og:title"]/@content')->item(0)?->nodeValue ?? '')));
    $row['Title'] = $title;
    if (!isset($row['Year']) && preg_match('/\b(19[5-9]\d|20[0-4]\d)\b/', $title . ' ' . basename(rtrim($pageUrl, '/')), $y)) {
        $row['Year'] = $y[1];
    }
    // The price — this vehicle's own, never a figure every page carries (a "finance from R…"
    // banner, a price filter, another vehicle further down):
    $isPrice = static fn(float $n): bool => $n >= 5000 && $n <= 50000000;
    $outside = 'not(ancestor::header) and not(ancestor::footer) and not(ancestor::nav) and not(ancestor::aside) and not(ancestor::form)'
        . ' and not(ancestor::*[contains(@class,"related") or contains(@class,"sidebar") or contains(@class,"widget") or contains(@class,"filter")'
        . ' or contains(@class,"menu") or contains(@class,"footer") or contains(@class,"header") or contains(@class,"similar") or contains(@class,"finance")])';
    // a) price tags (<meta property="product:price:amount">, itemprop="price");
    if (!isset($row['Price'])) {
        foreach ($x->query('//meta[@property="product:price:amount" or @property="og:price:amount" or @itemprop="price"]/@content | //*[@itemprop="price"]/@content') ?: [] as $attr) {
            if ($isPrice(dealer_number($attr->nodeValue))) {
                $row['Price'] = (string) dealer_number($attr->nodeValue);
                break;
            }
        }
    }
    // b) the page's own price element (class "price"), outside headers, sidebars and related vehicles;
    if (!isset($row['Price'])) {
        foreach ($x->query('//*[contains(translate(@class,"PRICE","price"),"price") and ' . $outside . ']') ?: [] as $node) {
            preg_match_all('/R\s?(\d[\d ,.]*\d)/u', $clean($node->textContent), $found);
            $amounts = array_values(array_filter(array_map('dealer_number', $found[1] ?? []), $isPrice));
            if ($amounts) {
                $row['Price'] = (string) min($amounts);   // a sale shows the old and new price: the lower
                break;
            }
        }
    }
    // c) else the rand amounts in the page's main text, in order — dealer_read_site() drops any
    //    that most of the dealer's pages share before taking the first.
    $candidates = [];
    if ($body) {
        $mainLines = [];
        foreach ($x->query('.//text()[not(ancestor::script) and not(ancestor::style) and ' . $outside . ']', $body) ?: [] as $node) {
            $line = trim(preg_replace('/\s+/u', ' ', $node->nodeValue) ?? '');
            if ($line !== '') {
                $mainLines[] = $line;
            }
        }
        foreach ($mainLines as $i => $line) {   // "R 459 950", or "R" then "459 950"
            $amount = preg_match('/^R\s?(\d[\d ,.]*\d)$/u', $line, $p) ? $p[1] : ($line === 'R' && preg_match('/^\d[\d ,.]*\d$/', $mainLines[$i + 1] ?? '') ? $mainLines[$i + 1] : '');
            if ($amount !== '' && $isPrice(dealer_number($amount))) {
                $candidates[] = (string) dealer_number($amount);
            }
        }
    }
    if (!isset($row['Price']) && $candidates) {
        $row['Price'] = $candidates[0];
        $row['_price_candidates'] = array_values(array_unique($candidates));
    }
    if (!isset($row['Mileage'])) {
        foreach ($lines as $line) {
            if (preg_match('/^(\d[\d ,.]*)\s?km$/iu', $line, $km)) {
                $row['Mileage'] = $km[1];
                break;
            }
        }
    }
    if (!isset($row['Make']) && $title !== '') {
        // "2021 Ford Ranger Wildtrak…" → make Ford, model Ranger Wildtrak…; two-word makes kept whole.
        $words = preg_split('/\s+/', trim((string) preg_replace('/^\s*(19|20)\d{2}\s+/', '', $title))) ?: [];
        $two = mb_strtolower(implode(' ', array_slice($words, 0, 2)));
        $take = in_array($two, ['mercedes benz', 'mercedes-benz amg', 'land rover', 'alfa romeo', 'aston martin', 'rolls royce', 'great wall', 'range rover', 'john deere', 'new holland', 'massey ferguson', 'sa truck'], true) ? 2 : 1;
        $row['Make'] = implode(' ', array_slice($words, 0, $take));
        $row['Model'] = $row['Model'] ?? implode(' ', array_slice($words, $take));
    } elseif (isset($row['Make']) && !isset($row['Model']) && $title !== '') {
        $row['Model'] = trim((string) preg_replace('/^.*?\b' . preg_quote($row['Make'], '/') . '\b/i', '', $title)) ?: $title;
    }
    if (empty($row['Make']) || empty($row['Model'])) {
        return null;
    }
    // The shop's categories ("Used Trucks", "Used Machines") tell trucks, trailers and machines apart.
    if (!isset($row['Category'])) {
        $row['Category'] = implode(', ', array_unique(array_filter(array_map(static fn($n) => $clean($n->textContent),
            iterator_to_array($x->query('//*[contains(@class,"posted_in")]//a | //nav[contains(@class,"breadcrumb")]//a') ?: [])),
            static fn($c) => $c !== '' && !preg_match('/^(home|shop|uncategori[sz]ed|product catalogue|used cars|stock)$/i', $c))));
    }
    if (!isset($row['Stock No'])) {
        $short = $x->query('//link[@rel="shortlink"]/@href')->item(0);
        $row['Stock No'] = $short && preg_match('/[?&]p=(\d+)/', $short->nodeValue, $p) ? 'WP' . $p[1] : basename(rtrim($pageUrl, '/'));
    }
    if (!isset($row['Description'])) {
        // The dealer's own write-up: the longest paragraph on the page, else the page summary.
        $paragraphs = array_filter(array_map(static fn($p) => $clean($p->textContent), iterator_to_array($x->query('//p[not(ancestor::footer) and not(ancestor::header)'
            . ' and not(ancestor::nav) and not(ancestor::aside) and not(ancestor::*[contains(@class,"footer") or contains(@class,"related") or contains(@class,"sidebar")])]') ?: [])),
            static fn($p) => mb_strlen($p) >= 150);
        usort($paragraphs, static fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $row['Description'] = $paragraphs[0] ?? $clean((string) ($x->query('//meta[@property="og:description" or @name="description"]/@content')->item(0)?->nodeValue ?? ''));
    }

    // 4. Photos: the largest set of pictures kept together in one folder is the vehicle's gallery
    //    (logos, icons and other vehicles' thumbnails are single pictures elsewhere).
    foreach ($x->query('//img/@src | //img/@data-src | //img/@data-lazy-src | //img/@data-original | //a/@href | //img/@srcset | //source/@srcset | //*/@data-thumb | //*/@data-image') ?: [] as $attr) {
        foreach (preg_split('/\s*,\s*/', trim($attr->nodeValue)) ?: [] as $candidate) {
            $photos[] = preg_replace('/\s+\d+[wx]$/', '', trim($candidate));
        }
    }
    $folders = [];
    foreach ($photos as $photo) {
        $photo = html_entity_decode((string) $photo, ENT_QUOTES);
        if (str_starts_with($photo, '//')) {
            $photo = 'https:' . $photo;
        } elseif (str_starts_with($photo, '/')) {
            $photo = (parse_url($pageUrl, PHP_URL_SCHEME) ?: 'https') . '://' . parse_url($pageUrl, PHP_URL_HOST) . $photo;
        }
        if (!preg_match('~^https?://[^?#]+\.(jpe?g|png|webp)(\?[^#]*)?$~i', $photo)
            || preg_match('~logo|icon|favicon|button|banner|placeholder|qr-?code|whatsapp|avatar|cropped-|/plugins/|/themes/~i', $photo)) {
            continue;
        }
        $photo = (string) preg_replace('~-\d+x\d+(\.(?:jpe?g|png|webp))$~i', '$1', $photo);   // WordPress thumbnail → full size
        $folders[dirname((string) parse_url($photo, PHP_URL_HOST) . parse_url($photo, PHP_URL_PATH))][$photo] = true;
    }
    uasort($folders, static fn($a, $b) => count($b) <=> count($a));
    $row['Photos'] = array_slice(array_keys((array) reset($folders) ?: []), 0, 30);
    $row['Source page'] = $pageUrl;
    return $row;
}
/** One vehicle page of a Motors site → a raw row (details list, title, price, photos). */
function dealer_parse_motors_page(string $html, string $pageUrl): ?array
{
    $previous = libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $x = new DOMXPath($doc);
    $text = static fn(?DOMNode $n): string => $n ? trim(preg_replace('/\s+/u', ' ', $n->textContent) ?? '') : '';

    // The details list: <li class="data-list-item"><span class="item-label">Make</span><span title="Volvo">Volvo</span></li>
    $row = [];
    foreach ($x->query('//*[contains(@class,"stm-single-car-listing-data")]//li | //*[contains(@class,"car-listing-data")]//tr') ?: [] as $item) {
        $label = $text($x->query('.//*[contains(@class,"item-label") or contains(@class,"t-label")]', $item)->item(0));
        $valueNode = $x->query('.//*[contains(@class,"heading-font") or contains(@class,"t-value")]', $item)->item(0);
        $value = $valueNode instanceof DOMElement && $valueNode->getAttribute('title') !== '' ? trim($valueNode->getAttribute('title')) : $text($valueNode);
        if ($label !== '' && $value !== '' && !isset($row[$label])) {
            $row[$label] = $value;
        }
    }
    if (!isset($row['Make'])) {
        return null;
    }
    $row['Title'] = $text($x->query('//h1')->item(0));
    // A discounted vehicle shows the old and the sale price together: take the lower one.
    $price = $text($x->query('//*[contains(@class,"single-car-prices") or contains(@class,"single-regular-price")]')->item(0));
    preg_match_all('/R\s?(\d[\d .,]*\d)/u', $price, $amounts);
    $amounts = array_filter(array_map('dealer_number', $amounts[1] ?? []));
    $row['Price'] = $amounts ? (string) min($amounts) : '';
    // Stable stock number: WordPress's own post id (shortlink ?p=123), else the page address.
    $short = $x->query('//link[@rel="shortlink"]/@href')->item(0);
    $row['Stock No'] = $short && preg_match('/[?&]p=(\d+)/', $short->nodeValue, $p) ? 'WP' . $p[1] : basename(rtrim($pageUrl, '/'));
    $row['Description'] = $text($x->query('//*[contains(@class,"stm-car-listing-description") or contains(@class,"listing-description")]')->item(0))
        ?: (string) ($x->query('//meta[@property="og:description"]/@content')->item(0)?->nodeValue ?? '');

    // Photos: the main gallery only (not the logo or other vehicles further down), full size.
    $photos = [];
    foreach ($x->query('//*[contains(@class,"motors-elementor-big-gallery") or contains(@class,"stm-big-car-gallery")]//a/@href'
        . ' | //*[contains(@class,"motors-elementor-big-gallery") or contains(@class,"stm-big-car-gallery")]//img/@src'
        . ' | //*[contains(@class,"motors-elementor-big-gallery") or contains(@class,"stm-big-car-gallery")]//img/@data-src') ?: [] as $attr) {
        $photo = preg_replace('~-\d+x\d+(\.(?:jpe?g|png|webp))$~i', '$1', trim($attr->nodeValue));
        if (preg_match('~/wp-content/uploads/.+\.(jpe?g|png|webp)$~i', $photo)) {
            $photos[] = $photo;
        }
    }
    $row['Photos'] = array_values(array_unique($photos));
    $row['Source page'] = $pageUrl;
    return $row;
}

function dealer_http_get(string $url, int $timeout = 30): ?string
{
    return dealer_http_get_many([$url], $timeout)[$url] ?? null;
}

/**
 * Fetches several pages at once (a handful, to be gentle on the dealer's server).
 *
 * @param list<string> $urls
 * @return array<string, ?string> url => body (null on failure)
 */
function dealer_http_get_many(array $urls, int $timeout = 30): array
{
    $multi = curl_multi_init();
    $handles = [];
    foreach ($urls as $url) {
        $handle = curl_init($url);
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
            CURLOPT_TIMEOUT => $timeout, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; ' . SITE_NAME . ' stock sync; +' . absolute_url('') . ')']);
        curl_multi_add_handle($multi, $handle);
        $handles[$url] = $handle;
    }
    do {
        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 1.0);
    } while ($running > 0);
    $out = [];
    foreach ($handles as $url => $handle) {
        $body = curl_multi_getcontent($handle);
        $out[$url] = curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 200 && is_string($body) ? $body : null;
        curl_multi_remove_handle($multi, $handle);
        curl_close($handle);
    }
    curl_multi_close($multi);
    return $out;
}
// ── Downloading a list of vehicles ────────────────────────────

const DEALER_EXPORT_COLUMNS = ['ref' => 'Stock No', 'make' => 'Make', 'model' => 'Model', 'variant' => 'Variant', 'year' => 'Year',
    'mileage' => 'Mileage', 'price' => 'Price', 'colour' => 'Colour', 'fuel' => 'Fuel', 'transmission' => 'Transmission',
    'body' => 'Body', 'category' => 'Category', 'location' => 'Location', 'condition' => 'Condition', 'description' => 'Description', 'images' => 'Photos'];

/**
 * A loaded list of vehicles as a file: CSV, Excel (.xlsx), XML or JSON. The same columns
 * every time, so the file can be uploaded again on Dealer stock or opened in Excel.
 *
 * @param list<array<string, mixed>> $vehicles normalised rows
 * @return array{0: string, 1: string, 2: string} contents, MIME type, file extension
 */
function dealer_export(array $vehicles, string $format): array
{
    $rows = array_map(static function (array $v): array {
        $row = [];
        foreach (DEALER_EXPORT_COLUMNS as $key => $label) {
            $value = $v[$key] ?? '';
            $row[$label] = is_array($value) ? implode('|', $value) : (string) $value;
        }
        return $row;
    }, $vehicles);
    $headers = array_values(DEALER_EXPORT_COLUMNS);

    if ($format === 'json') {
        return [json_encode(array_map(static fn($v) => array_intersect_key($v, DEALER_EXPORT_COLUMNS), $vehicles),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'application/json', 'json'];
    }
    if ($format === 'xml') {
        $xml = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><Vehicles/>');
        foreach ($vehicles as $v) {
            $node = $xml->addChild('Vehicle');
            foreach (DEALER_EXPORT_COLUMNS as $key => $label) {
                $tag = str_replace(' ', '', $label);
                if ($key === 'images') {
                    $photos = $node->addChild('Photos');
                    foreach ((array) ($v['images'] ?? []) as $url) {
                        $photos->addChild('Photo', htmlspecialchars((string) $url, ENT_XML1));
                    }
                } else {
                    $node->addChild($tag, htmlspecialchars((string) ($v[$key] ?? ''), ENT_XML1));
                }
            }
        }
        $dom = dom_import_simplexml($xml)->ownerDocument;
        $dom->formatOutput = true;
        return [(string) $dom->saveXML(), 'application/xml', 'xml'];
    }
    if ($format === 'xlsx') {
        return [dealer_xlsx([$headers, ...array_map('array_values', $rows)]), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xlsx'];
    }
    // CSV, with a byte-order mark so Excel opens the accents and "R" amounts correctly.
    $handle = fopen('php://temp', 'r+');
    fwrite($handle, "\xEF\xBB\xBF");
    fputcsv($handle, $headers);
    foreach ($rows as $row) {
        fputcsv($handle, array_values($row));
    }
    rewind($handle);
    $csv = (string) stream_get_contents($handle);
    fclose($handle);
    return [$csv, 'text/csv; charset=utf-8', 'csv'];
}

/**
 * A one-sheet Excel workbook from rows of values (first row = headings), written with
 * ZipArchive alone. Numbers stay numbers; everything else is text.
 *
 * @param list<list<string>> $rows
 */
function dealer_xlsx(array $rows): string
{
    $cell = static function (int $col, int $row, string $value): string {
        $ref = '';
        for ($n = $col + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $ref = chr(65 + ($n - 1) % 26) . $ref;
        }
        $ref .= $row;
        if ($row > 1 && preg_match('/^-?\d{1,15}(\.\d+)?$/', $value)) {
            return '<c r="' . $ref . '"><v>' . $value . '</v></c>';
        }
        return '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</t></is></c>';
    };
    $sheet = '';
    foreach ($rows as $r => $values) {
        $sheet .= '<row r="' . ($r + 1) . '">';
        foreach (array_values($values) as $c => $value) {
            $sheet .= $cell($c, $r + 1, (string) $value);
        }
        $sheet .= '</row>';
    }
    $file = tempnam(sys_get_temp_dir(), 'xlsx');
    $zip = new ZipArchive();
    $zip->open($file, ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
        . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Vehicles" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
    $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetData>' . $sheet . '</sheetData></worksheet>');
    $zip->close();
    $contents = (string) file_get_contents($file);
    @unlink($file);
    return $contents;
}