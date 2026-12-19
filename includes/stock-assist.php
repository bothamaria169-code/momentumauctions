<?php
/**
 * Add stock from a screenshot (Admin → Add stock → From a screenshot).
 *
 * The office gets vehicle details from partners as screenshots, PDFs-turned-pictures or pasted text,
 * full of things that must NOT land on our site: the partner's name, logo, phone numbers, branch,
 * salesperson, their stock references and their sales talk. This reads the picture (or the text),
 * keeps only the facts about the vehicle itself, and hands them to the normal Add vehicle form,
 * where the office checks every field before anything is saved. Nothing is published from here.
 *
 *  - Pictures are read by an image-reading model on the Groq key already set up for captions.
 *  - Pasted text is read by the same key, or by plain pattern matching when there is no key.
 *  - Whatever the reader says it could not see clearly (and always the VIN and mileage) is
 *    marked on the form for a second look.
 */
declare(strict_types=1);

/** The fields the reader may fill, and what they are called on the form. */
const STOCK_ASSIST_FIELDS = [
    'make' => 'Make', 'model' => 'Model', 'year' => 'Year', 'category' => 'Category', 'body_type' => 'Body type',
    'mileage' => 'Mileage', 'fuel_type' => 'Fuel', 'transmission' => 'Transmission', 'vin' => 'VIN',
];

/** The image-reading model this Groq key can use, or '' when it has none. */
function stock_assist_vision_model(): string
{
    $models = array_keys(groq_available_models());
    foreach (['meta-llama/llama-4-maverick-17b-128e-instruct', 'meta-llama/llama-4-scout-17b-16e-instruct'] as $id) {
        if (in_array($id, $models, true)) {
            return $id;
        }
    }
    foreach ($models as $id) {
        if (preg_match('~vision|llama-4|llava|pixtral~i', $id)) {
            return $id;
        }
    }
    return '';
}

/** Can pictures be read? ['ok' => bool, 'why' => string for the office]. */
function stock_assist_status(): array
{
    if (groq_config()['key'] === '') {
        return ['ok' => false, 'text_ai' => false, 'why' => 'No AI key is set up yet, so pictures cannot be read. Add your Groq key in Admin → Social media → Caption writer. Pasted text still works.'];
    }
    if (stock_assist_vision_model() === '') {
        return ['ok' => false, 'text_ai' => true, 'why' => 'Your Groq key has no image-reading model available right now, so pictures cannot be read. Pasted text still works.'];
    }
    return ['ok' => true, 'text_ai' => true, 'why' => ''];
}

/** A screenshot made small enough to send: longest side 1600px, JPEG. Returns a data: URI or ''. */
function stock_assist_image_data(string $path): string
{
    $info = @getimagesize($path);
    if (!$info) {
        return '';
    }
    $image = match ($info[2]) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
        IMAGETYPE_PNG  => @imagecreatefrompng($path),
        IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
        default        => false,
    };
    if (!$image) {
        return '';
    }
    [$w, $h] = [$info[0], $info[1]];
    $scale = min(1.0, 1600 / max($w, $h));
    $nw = max(1, (int) round($w * $scale));
    $nh = max(1, (int) round($h * $scale));
    $canvas = imagecreatetruecolor($nw, $nh);
    imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));   // transparent PNGs onto white
    imagecopyresampled($canvas, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);
    ob_start();
    imagejpeg($canvas, null, 85);
    $bytes = (string) ob_get_clean();
    imagedestroy($image);
    imagedestroy($canvas);
    return $bytes !== '' ? 'data:image/jpeg;base64,' . base64_encode($bytes) : '';
}

/** What the reader is told. The rules matter more than the format. */
function stock_assist_instructions(): string
{
    return 'You read vehicle details for a South African vehicle auction house. The input comes from a partner company '
        . '(a dealer, bank, fleet owner or another auctioneer). Extract ONLY facts about the vehicle itself. '
        . 'IGNORE and never return anything about the company it came from: company or dealer names, logos, branch, addresses, phone numbers, emails, websites, '
        . 'salesperson names, their stock, reference or lot numbers, finance offers, warranties they sell, slogans and sales talk. '
        . 'Never guess: if something is not clearly shown, use null. Copy the VIN and the mileage character by character. '
        . 'Reply with one JSON object and nothing else, with exactly these keys: '
        . '"make" (manufacturer, e.g. TOYOTA), '
        . '"model" (model and variant, e.g. HILUX 2.4 GD-6 RAIDER 4X4 A/T, without the make or the year), '
        . '"year" (4-digit number), '
        . '"category" (one of: car, bakkie, truck, trailer, plant, farm), '
        . '"body_type" (e.g. SUV, HATCHBACK, SEDAN, DOUBLE CAB, SINGLE CAB, PANEL VAN, TRUCK TRACTOR), '
        . '"mileage_km" (number only), "fuel_type" (PETROL, DIESEL, HYBRID or ELECTRIC), "transmission" (MANUAL or AUTOMATIC), '
        . '"colour", "vin" (17 characters), "engine" (e.g. 2.4L turbodiesel), '
        . '"price" (the asking or list price shown, number only), '
        . '"features" (a list of up to 8 short factual features of the vehicle, e.g. "Leather seats", "Service history", "Spare key"; no company wording), '
        . '"inspection_report" (the inspection report grade or tier exactly as shown, e.g. "DEKRA Platinum", "DEKRA Gold", "DEKRA Green", "DEKRA Grade B"; null when none is shown), '
        . '"description" (the vehicle\'s own description exactly as written, word for word, keeping its line breaks, but with every line about the company, contact details, addresses, finance offers, stock or reference numbers and prices removed; do not reword, summarise or add anything; null when there is none), '
        . '"unsure" (a list of the keys above whose value was hard to read or might be wrong).';
}

/**
 * Reads up to four screenshots. Returns the cleaned result (see stock_assist_clean) or null with $error set.
 * @param list<string> $paths files on disk
 */
function stock_assist_read_images(array $paths, string &$error = ''): ?array
{
    $model = stock_assist_vision_model();
    if ($model === '') {
        $error = stock_assist_status()['why'];
        return null;
    }
    $content = [['type' => 'text', 'text' => 'Here ' . (count($paths) === 1 ? 'is a screenshot' : 'are screenshots') . ' of one vehicle\'s details. Extract the vehicle facts as instructed.']];
    foreach (array_slice($paths, 0, 4) as $path) {
        $data = stock_assist_image_data($path);
        if ($data !== '') {
            $content[] = ['type' => 'image_url', 'image_url' => ['url' => $data]];
        }
    }
    if (count($content) < 2) {
        $error = 'Those files could not be opened as pictures. Use a JPG, PNG or WebP screenshot.';
        return null;
    }
    $reply = stock_assist_ask($model, [['role' => 'system', 'content' => stock_assist_instructions()], ['role' => 'user', 'content' => $content]], $error);
    return $reply === null ? null : stock_assist_clean($reply);
}

/** Reads pasted text: with the AI key when there is one, otherwise by pattern. */
function stock_assist_read_text(string $text, string &$error = ''): ?array
{
    $text = trim(mb_substr($text, 0, 6000));
    if ($text === '') {
        $error = 'Paste the vehicle details first.';
        return null;
    }
    if (groq_config()['key'] !== '') {
        $model = groq_best_model(groq_config()['model']);
        $reply = stock_assist_ask($model, [['role' => 'system', 'content' => stock_assist_instructions()],
            ['role' => 'user', 'content' => "Here are one vehicle's details as text. Extract the vehicle facts as instructed.\n\n" . $text]], $error);
        if ($reply !== null) {
            return stock_assist_clean($reply);
        }
        $error = '';   // the AI is slow or down: fall through to the pattern reader
    }
    return stock_assist_clean(stock_assist_patterns($text));
}

/** One request to Groq that must come back as a JSON object. */
function stock_assist_ask(string $model, array $messages, string &$error = ''): ?array
{
    $request = ['model' => $model, 'messages' => $messages, 'temperature' => 0, 'response_format' => ['type' => 'json_object']]
        + groq_reasoning_options($model, 1600);
    $handle = curl_init(GROQ_CHAT_URL);
    curl_setopt_array($handle, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 45,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . groq_config()['key'], 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    $body = (string) curl_exec($handle);
    $curlError = curl_error($handle);
    curl_close($handle);
    if ($curlError !== '') {
        $error = 'The reader could not be reached (' . $curlError . '). Try again, or paste the details as text.';
        return null;
    }
    $reply = json_decode($body, true) ?: [];
    $text = trim((string) ($reply['choices'][0]['message']['content'] ?? ''));
    if (preg_match('~\{.*\}~s', $text, $m)) {
        $data = json_decode($m[0], true);
        if (is_array($data)) {
            return $data;
        }
    }
    $error = 'The reader could not make sense of that' . (!empty($reply['error']['message']) ? ' (' . mb_substr((string) $reply['error']['message'], 0, 160) . ')' : '') . '. Try a clearer screenshot, or paste the details as text.';
    return null;
}

/** Plain pattern matching for pasted text ("Make: Toyota", "123 456 km", a 17-character VIN …). No AI needed. */
function stock_assist_patterns(string $text): array
{
    $grab = static function (string $labels) use ($text): ?string {
        return preg_match('~^\s*(?:' . $labels . ')\s*[:\-–]\s*(.+?)\s*$~mi', $text, $m) ? trim($m[1]) : null;
    };
    $out = [
        'make'         => $grab('make|manufacturer|brand'),
        'model'        => $grab('model|variant|derivative|description'),
        'year'         => $grab('year|year model|model year|first registered|first registration'),
        'body_type'    => $grab('body type|body|type'),
        'mileage_km'   => $grab('mileage|odometer|odo|kilometres|kilometers|kms?'),
        'fuel_type'    => $grab('fuel type|fuel'),
        'transmission' => $grab('transmission|gearbox|gears'),
        'colour'       => $grab('colour|color|exterior colour|exterior color'),
        'vin'          => $grab('vin|vin number|vin no\.?|chassis|chassis number|chassis no\.?'),
        'engine'       => $grab('engine|engine size|engine capacity'),
        'price'        => $grab('price|asking price|selling price|retail price|list price'),
        'features'     => [],
        'unsure'       => [],
        'description'  => stock_assist_keep_lines($text),
        'inspection_report' => preg_match('~\bdekra\b[^\n]{0,30}?\b(platinum|gold|green|grade\s*[A-E]\d?)\b~i', $text, $r) ? 'DEKRA ' . ucwords(strtolower($r[1])) : null,
    ];
    if (!$out['vin'] && preg_match('~\b(?=[A-HJ-NPR-Z0-9]{17}\b)(?=[A-HJ-NPR-Z0-9]*\d)(?=[A-HJ-NPR-Z0-9]*[A-Z])[A-HJ-NPR-Z0-9]{17}\b~i', $text, $m)) {
        $out['vin'] = $m[0];
    }
    if (!$out['mileage_km'] && preg_match('~\b(\d{1,3}(?:[ ,.]?\d{3})+|\d{4,7})\s*(?:km|kms|kilometres|kilometers)\b~i', $text, $m)) {
        $out['mileage_km'] = $m[1];
    }
    if (!$out['price'] && preg_match('~\bR\s?(\d{1,3}(?:[ ,.]?\d{3})+)~', $text, $m)) {
        $out['price'] = $m[1];
    }
    if (!$out['year'] && preg_match('~\b(19[5-9]\d|20[0-4]\d)\b~', $text, $m)) {
        $out['year'] = $m[1];
    }
    // "2019 Toyota Hilux 2.4 GD-6" on a line of its own: year, make, the rest is the model.
    if ((!$out['make'] || !$out['model']) && preg_match('~^\s*(19[5-9]\d|20[0-4]\d)\s+([A-Za-z][A-Za-z\-]+)\s+(.{2,80}?)\s*$~m', $text, $m)) {
        $out['year'] = $out['year'] ?: $m[1];
        $out['make'] = $out['make'] ?: $m[2];
        $out['model'] = $out['model'] ?: $m[3];
    }
    return $out;
}

/**
 * Whatever the reader returned, turned into what the Add vehicle form expects. Anything that does not look
 * right is dropped rather than passed on.
 * @return array{fields: array<string, string>, highlights: list<string>, price: ?float, check: list<string>, found: int}
 */
function stock_assist_clean(array $raw): array
{
    $text = static fn($v, int $max = 80): string => is_scalar($v) ? mb_substr(trim(preg_replace('~\s+~', ' ', (string) $v)), 0, $max) : '';
    $number = static function ($v): ?int {
        if (is_array($v) || $v === null) {
            return null;
        }
        $s = preg_replace('~[.,]\d{1,2}$~', '', trim((string) $v));    // "185 000.00" → cents off
        $digits = preg_replace('~\D~', '', (string) $s);
        return $digits !== '' ? (int) $digits : null;
    };
    $fields = [];
    $make = mb_strtoupper($text($raw['make'] ?? '', 40));
    $model = $text($raw['model'] ?? '', 100);
    if ($make !== '' && stripos($model, $make . ' ') === 0) {
        $model = trim(substr($model, strlen($make)));   // "TOYOTA HILUX…" given as the model
    }
    $year = $number($raw['year'] ?? null);
    if ($year !== null && preg_match('~(19[5-9]\d|20[0-4]\d)~', (string) $year, $m)) {
        $year = (int) $m[1];
    }
    if ($year !== null && ($year < 1950 || $year > (int) date('Y') + 1)) {
        $year = null;
    }
    $model = trim(preg_replace('~^' . preg_quote((string) $year, '~') . '\s+~', '', $model));
    $fields['make'] = $make;
    $fields['model'] = mb_strtoupper($model);
    $fields['year'] = $year !== null ? (string) $year : '';
    $category = strtolower($text($raw['category'] ?? '', 20));
    $fields['category'] = isset(CATEGORIES[$category]) ? $category : '';
    $fields['body_type'] = mb_strtoupper($text($raw['body_type'] ?? '', 40));
    if ($fields['category'] === '' && ($fields['make'] !== '' || $fields['model'] !== '')) {
        // Not told: a sensible start from the wording, so the form does not fall back to "Trucks". Marked for a check.
        $words = $fields['make'] . ' ' . $fields['model'] . ' ' . $fields['body_type'];
        $fields['category'] = match (true) {
            (bool) preg_match('~TRAILER|TAUTLINER|SIDE TIPPER|FLAT ?DECK TRAILER|LOWBED~', $words) => 'trailer',
            (bool) preg_match('~TRACTOR|BALER|PLANTER|HARVESTER~', $words) && !str_contains($words, 'TRUCK') => 'farm',
            (bool) preg_match('~EXCAVATOR|TLB|LOADER|GRADER|FORKLIFT|BULLDOZER|DOZER|ROLLER~', $words) => 'plant',
            (bool) preg_match('~TRUCK|HORSE|TIPPER|HINO|SCANIA|\bMAN\b|\bDAF\b|\bUD\b|FUSO|ACTROS|AXOR|FREIGHTLINER|\bFAW\b~', $words) => 'truck',
            (bool) preg_match('~HILUX|RANGER|D-?MAX|AMAROK|NAVARA|TRITON|BT-?50|NP ?[23]00|LAND CRUISER 79|\bKB\b|BAKKIE|SINGLE CAB|DOUBLE CAB|S/C|D/C|P/U~', $words) => 'bakkie',
            default => 'car',
        };
        $raw['unsure'] = array_merge((array) ($raw['unsure'] ?? []), ['category']);
    }
    $mileage = $number($raw['mileage_km'] ?? ($raw['mileage'] ?? null));
    $fields['mileage'] = $mileage !== null && $mileage < 3000000 ? (string) $mileage : '';
    $fuel = mb_strtoupper($text($raw['fuel_type'] ?? '', 20));
    $fields['fuel_type'] = preg_match('~PETROL|DIESEL|HYBRID|ELECTRIC|GAS~', $fuel, $m) ? $m[0] : '';
    $gear = mb_strtoupper($text($raw['transmission'] ?? '', 30));
    $fields['transmission'] = str_contains($gear, 'AUTO') || $gear === 'A/T' ? 'AUTOMATIC' : (str_contains($gear, 'MAN') || $gear === 'M/T' ? 'MANUAL' : '');
    $vin = strtoupper(preg_replace('~[^A-Za-z0-9]~', '', $text($raw['vin'] ?? '', 40)));
    $fields['vin'] = looks_like_vin($vin) ? $vin : '';

    $report = $text($raw['inspection_report'] ?? '', 40);
    $fields['dekra_grade'] = preg_match('~platinum|gold|green|grade\s*[A-E]~i', $report) ? $report : '';

    $highlights = [];
    foreach (['colour' => 'Colour', 'engine' => 'Engine'] as $key => $label) {
        if (($v = $text($raw[$key] ?? '', 60)) !== '') {
            $highlights[] = $label . ': ' . nice_label($v);
        }
    }
    $features = [];
    foreach ((array) ($raw['features'] ?? []) as $f) {
        // A feature is short and plain. Anything with a phone number, a link or an @ is somebody's contact details.
        if (($f = $text($f, 60)) !== '' && !preg_match('~\d{3}[\s-]?\d{3}[\s-]?\d{4}|@|https?:|www\.~i', $f)) {
            $features[] = $f;
        }
    }
    if ($features) {
        $highlights[] = 'Features: ' . implode(', ', array_slice($features, 0, 8));
    }
    $price = $number($raw['price'] ?? null);
    // The wording is kept as written; only lines that are about the company are taken out (again, in case the reader let one through).
    $description = is_string($raw['description'] ?? null) ? stock_assist_keep_lines((string) $raw['description']) : '';

    // Always look twice at the long numbers, plus whatever the reader was unsure of.
    $check = [];
    foreach ((array) ($raw['unsure'] ?? []) as $k) {
        $k = $k === 'mileage_km' ? 'mileage' : (string) $k;
        if (isset(STOCK_ASSIST_FIELDS[$k]) && $fields[$k] !== '') {
            $check[] = $k;
        }
    }
    foreach (['vin', 'mileage'] as $k) {
        if ($fields[$k] !== '') {
            $check[] = $k;
        }
    }
    $fields = array_filter($fields, static fn($v) => $v !== '');
    return ['fields' => $fields, 'highlights' => $highlights, 'description' => $description, 'price' => $price !== null && $price >= 1000 ? (float) $price : null,
        'check' => array_values(array_unique($check)), 'found' => count($fields)];
}

/**
 * A partner's description with the lines about the partner taken out: contact details, links, addresses,
 * finance offers, their stock numbers and prices. The lines that stay are not reworded.
 */
function stock_assist_keep_lines(string $text): string
{
    $keep = [];
    foreach (preg_split('~\R~', trim($text)) ?: [] as $line) {
        $line = rtrim($line);
        $t = trim($line);
        $drop = $t !== '' && (
            preg_match('~(?:\+27|\b0)\d{2}[\s\-]?\d{3}[\s\-]?\d{4}\b~', $t)                      // a phone number
            || preg_match('~@|https?:|www\.|\.co\.za\b|\.com\b~i', $t)                               // email or link
            || preg_match('~\b(call|phone|tel|cell|whatsapp|contact|enquir|visit us|find us|branch|dealership|dealer|salesman|sales ?(person|exec|consultant)|showroom)\b~i', $t)
            || preg_match('~\b(stock|ref|reference|lot)\s*(no|nr|number|#|code)?\.?\s*[:#]~i', $t)       // their stock number
            || preg_match('~\b(finance|financing|instal?ments?|per month|p/?m\b|deposit|trade[\s-]?ins?|t&c|terms and conditions|e&oe|warranty available|delivery (available|nationwide))~i', $t)
            || preg_match('~\b(price|asking|retail|selling)\b.*\bR\s?\d|^\s*R\s?\d[\d\s,.]*$~i', $t)   // prices are ours to set
            || preg_match('~\b(pty|\(pty\)|ltd|\bcc\b|motors|auto(motive)?s?|car sales|group|trading)\b~i', $t) && !preg_match('~\b(19|20)\d{2}\b~', $t) && mb_strlen($t) < 60
            || preg_match('~^\d{1,4}\s+[A-Za-z].*\b(street|st|road|rd|avenue|ave|drive|dr|lane)\b~i', $t) // a street address
        );
        if (!$drop) {
            $keep[] = $line;
        }
    }
    $out = trim(preg_replace("~\n{3,}~", "\n\n", implode("\n", $keep)));
    return mb_substr($out, 0, 4000);
}

/** Where vehicle photos uploaded on the assist page wait until the vehicle is saved. */
function stock_assist_stash_photos(array $files): array
{
    $dir = 'uploads/assist/' . bin2hex(random_bytes(6));
    $stored = [];
    foreach (array_slice($files, 0, 30) as $file) {
        if ($one = store_uploaded_image($file, $dir)) {
            $stored[] = ['path' => $one['path'], 'thumb_path' => $one['thumb_path']];
        }
    }
    return $stored;
}

/** Throws away photos that were uploaded for a vehicle that was never saved. */
function stock_assist_discard_photos(array $photos): void
{
    foreach ($photos as $photo) {
        foreach ([$photo['path'] ?? '', $photo['thumb_path'] ?? ''] as $file) {
            if ($file !== '' && str_starts_with($file, 'uploads/assist/')) {
                @unlink(APP_ROOT . '/' . $file);
            }
        }
    }
    if (!empty($photos[0]['path'])) {
        @rmdir(dirname(APP_ROOT . '/' . $photos[0]['path']));
    }
}

/** The vehicle has been saved: its waiting photos become its gallery, in the order they were uploaded. Returns how many. */
function stock_assist_attach_photos(int $vehicleId, array $photos): int
{
    $pdo = db();
    $next = $pdo->prepare('SELECT COALESCE(MAX(sort_order), -1) + 1 FROM vehicle_images WHERE vehicle_id = ?');
    $next->execute([$vehicleId]);
    $order = (int) $next->fetchColumn();
    $insert = $pdo->prepare('INSERT INTO vehicle_images (vehicle_id, path, thumb_path, sort_order) VALUES (?, ?, ?, ?)');
    $dir = 'uploads/vehicles/' . $vehicleId;
    $added = 0;
    foreach ($photos as $photo) {
        $from = APP_ROOT . '/' . ($photo['path'] ?? '');
        if (empty($photo['path']) || !str_starts_with((string) $photo['path'], 'uploads/assist/') || !is_file($from)) {
            continue;
        }
        $name = basename((string) $photo['path']);
        $fp = photo_fp_ready() ? photo_fp_bytes((string) file_get_contents($from)) : null;
        if (imagekit_ready() && ($up = imagekit_upload($from, $name, 'vehicles/' . $vehicleId)) !== null) {
            $insert->execute([$vehicleId, imagekit_variant($up['url'], IMAGEKIT_FULL), imagekit_variant($up['url'], IMAGEKIT_THUMB), $order++]);
            photo_fp_note((int) db()->lastInsertId(), $fp);
            $added++;
            continue;
        }
        if (!is_dir(APP_ROOT . '/' . $dir)) {
            @mkdir(APP_ROOT . '/' . $dir, 0755, true);
        }
        $thumbName = basename((string) ($photo['thumb_path'] ?? ''));
        if (@rename($from, APP_ROOT . "/{$dir}/{$name}")) {
            $thumb = $thumbName !== '' && @rename(APP_ROOT . '/' . $photo['thumb_path'], APP_ROOT . "/{$dir}/{$thumbName}") ? "{$dir}/{$thumbName}" : "{$dir}/{$name}";
            $insert->execute([$vehicleId, "{$dir}/{$name}", $thumb, $order++]);
            photo_fp_note((int) db()->lastInsertId(), $fp);
            $added++;
        }
    }
    stock_assist_discard_photos($photos);
    return $added;
}

/**
 * Partner names that must never show on our listings: the auction partners and the dealers we
 * import from, plus any the office adds on Admin → Add a vehicle. Used to scrub the model,
 * description and highlights.
 * @return list<string>
 */
function stock_assist_partner_names(): array
{
    $names = array_filter(array_map('trim', preg_split('/[\n,]+/', setting('partner_names', '')) ?: []));
    if (defined('AHG_NAME')) {
        $names[] = AHG_NAME;
    }
    array_push($names, 'Auction Hub', 'AuctionHub', 'Easy Auctions', 'EasyAuctions', 'AHG');
    if (has_tables('dealers')) {
        foreach (db()->query('SELECT name FROM dealers')->fetchAll(PDO::FETCH_COLUMN) as $n) {
            $names[] = (string) $n;
        }
    }
    return array_values(array_unique(array_filter($names, static fn($n) => mb_strlen($n) >= 3)));
}

/**
 * Takes partner details out of a piece of text. A sentence (or line) that names a partner, gives a
 * phone number, email or link, or says call/contact/visit is dropped whole, so nothing reads oddly.
 * Short text (a model name) just loses the name and any brackets left empty.
 */
function stock_assist_scrub(string $text): string
{
    $names = stock_assist_partner_names();
    $nameRx = $names ? '~\b(' . implode('|', array_map(static fn($n) => preg_quote($n, '~'), $names)) . ')\b~iu' : null;
    $contactRx = '~(?:\+27|\b0)\d{2}[\s\-]?\d{3}[\s\-]?\d{4}\b|\S+@\S+\.\S+|https?://\S+|www\.\S+|\.co\.za\b|\b(call|contact|whatsapp|visit|enquire|phone|sms)\b~iu';
    if (mb_strlen($text) <= 80 && !str_contains($text, "\n")) {
        $text = $nameRx ? (string) preg_replace($nameRx, '', $text) : $text;
        $text = (string) preg_replace(['~\(\s*\)|\[\s*\]~u', '~\s+[-–|·]\s*$~u', '~\s{2,}~u'], ['', '', ' '], $text);
        return trim($text, " -–|·,");
    }
    $out = [];
    foreach (preg_split('~\R~u', $text) ?: [] as $line) {
        $keep = [];
        foreach (preg_split('~(?<=[.!?])\s+~u', $line) ?: [] as $sentence) {
            if (($nameRx && preg_match($nameRx, $sentence)) || preg_match($contactRx, $sentence)) {
                continue;
            }
            $keep[] = $sentence;
        }
        $out[] = trim(implode(' ', $keep));
    }
    return trim((string) preg_replace("~\n{3,}~", "\n\n", implode("\n", $out)));
}

/**
 * Saves what the assistant read as a DRAFT vehicle (never public), after checking it is not a
 * vehicle we already have or already sold. It then waits on Approve new stock for the office.
 * @return array{ok: bool, id?: int, message: string, matches?: list<array>}
 */
function stock_assist_save_draft(array $result, bool $buyNow, array $photos, bool $notDuplicate): array
{
    $f = (array) ($result['fields'] ?? []);
    $make = mb_strtoupper(trim((string) ($f['make'] ?? '')));
    $model = stock_assist_scrub(trim((string) ($f['model'] ?? '')));
    if ($make === '' || $model === '') {
        return ['ok' => false, 'message' => 'The make and model could not be read — paste clearer details, or use "Fill in the vehicle form".'];
    }
    $vin = strtoupper(preg_replace('/[\s-]+/', '', (string) ($f['vin'] ?? '')));
    $matches = function_exists('vehicle_find_matches') ? vehicle_find_matches(['make' => $make, 'model' => $model, 'year' => $f['year'] ?? null,
        'mileage' => $f['mileage'] ?? null, 'vin' => $vin, 'stock_code' => '']) : [];
    // A duplicate is never saved. $notDuplicate only skips the check for a placeholder draft whose
    // details are still being read; stock_assist_tidy() checks it once they are, and removes it then.
    $sure = array_values(array_filter($matches, static fn($m) => $m['sure']));
    if ($sure && !$notDuplicate) {
        return ['ok' => false, 'matches' => $sure, 'message' => 'Not saved — this is ' . $sure[0]['title'] . ' (' . $sure[0]['status'] . ', ' . $sure[0]['reason']
            . '), which is already on the site. Open that one and update it instead.'];
    }
    $data = stock_assist_draft_data($result, $buyNow, $make, $model) + ['status' => 'draft', 'starting_bid' => 0];
    $price = $data['price'];
    $data['slug'] = unique_slug('vehicles', slugify("{$data['make']} {$data['model']} {$data['year']}"));
    $pdo = db();
    $pdo->prepare('INSERT INTO vehicles (' . implode(', ', array_keys($data)) . ') VALUES (' . implode(', ', array_fill(0, count($data), '?')) . ')')
        ->execute(array_values($data));
    $id = (int) $pdo->lastInsertId();
    $added = $photos ? stock_assist_attach_photos($id, $photos) : 0;
    return ['ok' => true, 'id' => $id, 'message' => vehicle_title($data) . ' saved as a draft with ' . $added . ' photo' . ($added === 1 ? '' : 's')
        . ($price ? ' and a Cash Deal price of ' . format_rand($price) : '') . '.'];
}

/** The vehicles-table columns for a draft built from what the reader found (shared by Save as draft and the background tidy). */
function stock_assist_draft_data(array $result, bool $buyNow, string $make, string $model): array
{
    $f = (array) ($result['fields'] ?? []);
    $vin = strtoupper(preg_replace('/[\s-]+/', '', (string) ($f['vin'] ?? '')));
    $highlights = [];
    foreach ((array) ($result['highlights'] ?? []) as $line) {
        if (str_contains((string) $line, ':')) {
            [$label, $value] = array_map('trim', explode(':', stock_assist_scrub((string) $line), 2));
            if ($label !== '' && $value !== '') {
                $highlights[] = [$label, $value];
            }
        }
    }
    $price = $buyNow && !empty($result['price']) ? (float) $result['price'] : null;
    $data = [
        'make' => $make, 'model' => $model,
        'year' => !empty($f['year']) ? (int) $f['year'] : null,
        'category' => isset(CATEGORIES[$f['category'] ?? '']) ? $f['category'] : 'car',
        'body_type' => mb_strtoupper((string) ($f['body_type'] ?? '')) ?: null,
        'mileage' => !empty($f['mileage']) ? (int) preg_replace('/\D/', '', (string) $f['mileage']) : null,
        'fuel_type' => mb_strtoupper((string) ($f['fuel_type'] ?? '')) ?: null,
        'transmission' => mb_strtoupper((string) ($f['transmission'] ?? '')) ?: null,
        'dekra_grade' => mb_substr((string) ($f['dekra_grade'] ?? ''), 0, 40) ?: null,
        'location' => 'Randfontein',
        'description' => stock_assist_scrub((string) ($result['description'] ?? '')) ?: null,
        'highlights' => $highlights ? json_encode($highlights, JSON_UNESCAPED_UNICODE) : null,
        'price' => $price, 'buy_now_enabled' => $price ? 1 : 0, 'starting_bid' => $price ?: 0,
    ];
    if (has_column('vehicles', 'vin')) {
        $data['vin'] = function_exists('looks_like_vin') && looks_like_vin($vin) ? $vin : null;
    }
    return $data;
}

/** The vehicle's photos in order: the front photo (the cover), the back photo, then the rest. */
function stock_assist_photo_files(): array
{
    $ok = static fn(array $f): bool => ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK;
    return array_values(array_filter(array_merge(uploaded_files('photo_front'), uploaded_files('photo_back'), uploaded_files('photos')), $ok));
}

/** Writes the description fresh in Momentum's words from the vehicle's facts (the partner's wording is not used). */
function stock_assist_rewrite(array $result): array
{
    $f = $result['fields'];
    // Only the extra facts (e.g. "One owner, full service history"): lines that just repeat the
    // name, year, mileage, fuel, gearbox, report or price are already in the fields.
    $extra = [];
    foreach (preg_split('~\R~', (string) $result['description']) ?: [] as $line) {
        $t = trim($line);
        if ($t === '' || preg_match('~\b(19|20)\d{2}\b.*\b' . preg_quote((string) ($f['make'] ?? '~'), '~') . '\b|mileage|\bkm\b|kilomet|\b(petrol|diesel|manual|automatic|auto)\b|dekra|\bprice\b|^R\s?\d~i', $t)) {
            continue;
        }
        $extra[] = rtrim($t, '. ');
    }
    $draft = ['make' => $f['make'] ?? '', 'model' => $f['model'] ?? '', 'year' => $f['year'] ?? '', 'category' => $f['category'] ?? 'car',
        'fuel_type' => $f['fuel_type'] ?? '', 'transmission' => $f['transmission'] ?? '', 'body_type' => $f['body_type'] ?? '',
        'mileage' => $f['mileage'] ?? 0, 'dekra_grade' => $f['dekra_grade'] ?? '', 'colour' => '', 'location' => '', 'description' => trim(implode('. ', $extra))];
    $writeError = '';
    $s = writer_suggest($draft, $writeError);
    if (trim((string) ($s['description'] ?? '')) !== '') {
        $result['description'] = (string) $s['description'];
        foreach ((array) ($s['highlights'] ?? []) as [$label, $val]) {
            $result['highlights'][] = $label . ': ' . $val;
        }
        $result['rewritten'] = ($s['by'] ?? '') === 'AI' ? 'ai' : 'built-in';
    }
    return $result;
}

/** Where pasted details and screenshots wait for the background tidy (never public). */
function stock_assist_queue_dir(): string
{
    $dir = APP_ROOT . '/storage/assist-queue';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
        @file_put_contents($dir . '/.htaccess', "Require all denied\n");
    }
    return $dir;
}

/**
 * Quick save: no waiting for the AI. The details are read by pattern straight away, partner
 * details are taken out, the duplicate check runs, the draft is saved with its photos, and the
 * assistant's full read and Momentum-words description are queued to run in the background.
 * @param list<array> $screenshots uploaded screenshot files (used when nothing was pasted)
 */
function stock_assist_quick_save(string $text, array $screenshots, bool $buyNow, bool $rewrite, array $photoFiles, bool $notDuplicate): array
{
    $text = trim(mb_substr($text, 0, 6000));
    if ($text === '' && !$screenshots) {
        return ['ok' => false, 'message' => 'Paste the vehicle details (or add a screenshot of them) first.'];
    }
    $result = $text !== '' ? stock_assist_clean(stock_assist_patterns($text)) : ['fields' => [], 'highlights' => [], 'description' => '', 'price' => null];
    $placeholder = empty($result['fields']['make']) || empty($result['fields']['model']);
    if ($placeholder) {
        // Not readable by pattern: a clearly-marked placeholder draft until the assistant has read it.
        $result['fields']['make'] = $result['fields']['make'] ?? 'NEW';
        $result['fields']['model'] = !empty($result['fields']['model']) ? $result['fields']['model'] : 'VEHICLE (BEING READ)';
    }
    $photos = stock_assist_stash_photos($photoFiles);
    $saved = stock_assist_save_draft($result, $buyNow, $photos, $placeholder);
    if (!$saved['ok']) {
        stock_assist_discard_photos($photos);
        return $saved;
    }
    $id = (int) $saved['id'];
    $token = $id . '-' . bin2hex(random_bytes(4));
    $dir = stock_assist_queue_dir();
    if ($text !== '') {
        file_put_contents("{$dir}/{$token}.txt", $text);
    }
    $shots = [];
    foreach (array_slice($screenshots, 0, 4) as $i => $file) {
        if (($file['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file((string) $file['tmp_name']) && (int) $file['size'] <= 12 * 1024 * 1024
            && move_uploaded_file((string) $file['tmp_name'], "{$dir}/{$token}-{$i}.img")) {
            $shots[] = "{$token}-{$i}.img";
        }
    }
    $row = db()->query('SELECT * FROM vehicles WHERE id = ' . $id)->fetch() ?: [];
    $written = array_intersect_key($row, array_flip(['make', 'model', 'year', 'category', 'body_type', 'mileage', 'fuel_type', 'transmission',
        'dekra_grade', 'description', 'highlights', 'price', 'starting_bid', 'buy_now_enabled', 'vin', 'slug']));
    job_queue('assist_tidy', ['id' => $id, 'token' => $token, 'shots' => $shots, 'buy_now' => $buyNow, 'rewrite' => $rewrite, 'written' => $written],
        'Tidy the new draft: ' . vehicle_title($row));
    return $saved + ['placeholder' => $placeholder];
}

/**
 * The background half of Quick save: the assistant reads the details properly, writes the
 * description in Momentum's words and fills the draft. A field the office already changed is left as
 * they set it. Only drafts are touched.
 * @return array{0: bool, 1: string, 2?: ?string}
 */
function stock_assist_tidy(array $a): array
{
    $id = (int) ($a['id'] ?? 0);
    $dir = stock_assist_queue_dir();
    $token = preg_replace('/[^0-9a-f-]/', '', (string) ($a['token'] ?? ''));
    $cleanup = static function () use ($dir, $token): void {
        foreach (glob("{$dir}/{$token}*") ?: [] as $file) {
            @unlink($file);
        }
    };
    $edit = url('admin/vehicle-edit.php', ['id' => $id]);
    $row = db()->query('SELECT * FROM vehicles WHERE id = ' . $id)->fetch();
    if (!$row || $row['status'] !== 'draft') {
        $cleanup();
        return [true, 'Nothing to tidy — the vehicle is no longer a draft.'];
    }
    $error = '';
    $result = null;
    $paths = array_values(array_filter(array_map(static fn($f) => $dir . '/' . basename((string) $f), (array) ($a['shots'] ?? [])), 'is_file'));
    $text = is_file("{$dir}/{$token}.txt") ? (string) file_get_contents("{$dir}/{$token}.txt") : '';
    if ($paths) {
        $result = stock_assist_read_images($paths, $error);
    }
    if ((!$result || empty($result['fields']['make'])) && $text !== '') {
        $result = stock_assist_read_text($text, $error);
    }
    if (!$result || empty($result['fields']['make']) || empty($result['fields']['model'])) {
        $cleanup();
        return [false, 'The details could not be read — open the draft and fill in the make and model. ' . $error, $edit];
    }
    if (!empty($a['rewrite'])) {
        $result = stock_assist_rewrite($result);
    }
    $make = mb_strtoupper(trim((string) $result['fields']['make']));
    $model = stock_assist_scrub(trim((string) $result['fields']['model']));
    $new = stock_assist_draft_data($result, !empty($a['buy_now']), $make, $model);
    $written = (array) ($a['written'] ?? []);
    $set = [];
    foreach ($new as $col => $value) {
        if ($col === 'location' || !array_key_exists($col, $row) || $value === null || $value === '') {
            continue;
        }
        $untouched = !array_key_exists($col, $written) || (string) $row[$col] === (string) $written[$col] || $row[$col] === null || $row[$col] === '';
        if ($untouched && (string) $row[$col] !== (string) $value) {
            $set[$col] = $value;
        }
    }
    if ((isset($set['make']) || isset($set['model']) || isset($set['year'])) && (string) $row['slug'] === (string) ($written['slug'] ?? $row['slug'])) {
        $set['slug'] = unique_slug('vehicles', slugify(($set['make'] ?? $row['make']) . ' ' . ($set['model'] ?? $row['model']) . ' ' . ($set['year'] ?? $row['year'])));
    }
    if ($set) {
        db()->prepare('UPDATE vehicles SET ' . implode(', ', array_map(static fn($c) => "{$c} = ?", array_keys($set))) . ' WHERE id = ?')
            ->execute([...array_values($set), $id]);
    }
    $cleanup();
    $title = vehicle_title(array_merge($row, $set));
    $note = '';
    if (function_exists('vehicle_find_matches')) {
        $sure = array_values(array_filter(vehicle_find_matches(['make' => $make, 'model' => $model, 'year' => $new['year'], 'mileage' => $new['mileage'],
            'vin' => (string) ($new['vin'] ?? ''), 'stock_code' => ''], $id), static fn($m) => $m['sure']));
        if ($sure) {
            // Read at last and it is a vehicle we already have: the draft goes (it was never public).
            vehicle_delete([$id]);
            return [false, 'Removed the new draft ' . $title . ': it is ' . $sure[0]['title'] . ' (' . $sure[0]['status'] . ', ' . $sure[0]['reason']
                . '), which is already on the site. Update that one instead.', $sure[0]['edit']];
        }
    }
    return [$note === '', 'Tidied ' . $title . ': ' . ($set ? count($set) . ' detail(s) filled in' : 'nothing needed changing')
        . (!empty($result['rewritten']) ? ', description written in Momentum\'s words' : '') . '.' . $note, $edit];
}
