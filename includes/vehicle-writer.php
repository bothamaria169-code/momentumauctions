<?php
/**
 * Descriptions assistant (Admin → Descriptions). Finds stock with a thin or missing description
 * or empty details, writes a suggestion (with Groq when it is set up, else a built-in writer),
 * and keeps it until the office ticks it and saves. Nothing on the site changes before that.
 *
 * It only fills what the model name gives away (fuel, gearbox, body, 4x4). Mileage, colour,
 * service history and condition are facts only the office knows: those are listed, never made up.
 */
declare(strict_types=1);

const WRITER_MIN_DESCRIPTION = 220;   // shorter than this counts as thin
const WRITER_STATUSES = "'active','coming_soon','ended'";

/** Fuel, gearbox, body and drive read from the make and model, e.g. "Hilux 2.4 GD-6 SRX 4x4 D/C Auto". */
function vehicle_infer_facts(array $v): array
{
    $m = ' ' . strtolower(trim(($v['make'] ?? '') . ' ' . ($v['model'] ?? '') . ' ' . ($v['body_type'] ?? ''))) . ' ';
    $has = static fn(string $re): bool => (bool) preg_match('~' . $re . '~', $m);
    $out = [];

    if ($has('\b(hybrid|hev|phev)\b')) {
        $out['fuel_type'] = 'hybrid';
    } elseif ($has('\b(ev|electric|e-tron|eqa|eqb|eqc|ioniq 5|id\.\d)\b')) {
        $out['fuel_type'] = 'electric';
    } elseif ($has('(\bd-?4d\b|\bgd-?6\b|\bgd\b|\btdi\b|\bcrdi\b|\bdci\b|\bhdi\b|\bcdti\b|\d\.\dd\b|\btd\b|\btdci\b|\bddi\b|\bjtd|\bmjt|\bd-?id\b|\bdi-?d\b|diesel|\bbluetec\b|\bcdi\b|\b\d{3}d\b|\bsdv\d|\btdv\d|\bxdrive\d+d\b|\bmultijet\b)')) {
        $out['fuel_type'] = 'diesel';
    } elseif ($has('\b(tsi|tfsi|vvt-?i|\bi-?vtec|vtec|gti|mpi|t-?gdi|ecoboost|petrol|turbo|\d\.\d\s?i\b|\d\.\di\b)')) {
        $out['fuel_type'] = 'petrol';
    }
    if (in_array($v['category'] ?? '', ['truck', 'plant', 'farm'], true) && empty($out['fuel_type'])) {
        $out['fuel_type'] = 'diesel';   // trucks, yellow metal and tractors in SA are diesel
    }

    if ($has('\b(auto|automatic|a/t|at|dsg|cvt|tiptronic|steptronic|s tronic|s-tronic|edc|dct|pdk|eat\d?|\d-?spd auto|xtronic)\b')) {
        $out['transmission'] = 'automatic';
    } elseif ($has('\b(manual|m/t|mt|\d-?spd|\d speed)\b')) {
        $out['transmission'] = 'manual';
    }

    $body = match (true) {
        $has('\b(wildtrak|raptor|d/c|dc|double cab|double-cab|dbl cab|4dr cab|crew cab)\b') => 'double cab',
        $has('\b(e/cab|ecab|extended cab|super cab|supercab|xtra cab|x-?cab|freestyle|club cab|king cab|space cab)\b') => 'extended cab',
        $has('\b(s/c|sc|single cab|p/u|pick ?up|chassis cab|c/c)\b') && ($v['category'] ?? '') === 'bakkie' => 'single cab',
        $has('\b(h/b|hatch|hatchback|\d ?dr hb|5dr|3dr)\b') => 'hatchback',
        $has('\b(sedan|saloon|4dr)\b') => 'sedan',
        $has('\b(cab ?rio|cabriolet|convertible|roadster|spider|spyder)\b') => 'convertible',
        $has('\b(coupe|coupé)\b') => 'coupe',
        $has('\b(station wagon|estate|touring|avant|variant|wagon|sportswagon)\b') => 'station wagon',
        $has('\b(panel van|p/v|van|crafter|quantum|h-?1|transporter|sprinter)\b') && !in_array($v['category'] ?? '', ['truck'], true) => 'panel van / bus',
        $has('\b(tipper)\b') => 'tipper',
        $has('\b(horse|truck tractor|tt)\b') && ($v['category'] ?? '') === 'truck' => 'truck tractor (horse)',
        $has('\b(flat ?deck|dropside)\b') => 'dropside / flatdeck',
        $has('\b(tautliner|taut liner|curtain ?side)\b') => 'tautliner',
        $has('\b(fortuner|everest|pajero|prado|land cruiser|rav4|tiguan|x-?trail|qashqai|tucson|sportage|cx-?5|creta|duster|ecosport|renegade|compass|wrangler|grand cherokee|x[1-7]\b|q[2-8]\b|glc|gle|gla|rav|kuga|haval|h6|jolion|chery tiggo|tiggo|outlander|asx|cr-?v|hr-?v|venue|seltos|t-?cross|t-?roc|urban cruiser|rush|corolla cross|fronx|vitara|jimny|terra|mux|mu-x|discovery|range rover|evoque|defender|velar|xc\d0|macan|cayenne|touareg)\b') => 'suv',
        default => '',
    };
    if ($body !== '') {
        $out['body_type'] = $body;
    }
    if ($has('\b(4x4|4wd|awd|4matic|quattro|xdrive|4motion|all4|4x4 auto)\b')) {
        $out['drive'] = '4x4';
    } elseif ($has('\b(4x2|2wd|rwd|raised body|rb)\b') && in_array($v['category'] ?? '', ['bakkie', 'car'], true)) {
        $out['drive'] = '4x2';
    }
    return $out;
}

/** What a lot is missing. 'fill' = the assistant can suggest it; 'you' = only the office knows. */
function vehicle_gaps(array $v): array
{
    $gaps = ['fill' => [], 'you' => []];
    $desc = trim(dealer_text_clean((string) ($v['description'] ?? '')));
    if ($desc === '') {
        $gaps['fill']['description'] = 'No description';
    } elseif (str_contains($desc, 'On auction at ' . SITE_NAME . ': inspect it on the viewing day')) {
        $gaps['fill']['description'] = 'No description';   // the stock sentence the site shows when there is none
    } elseif (isset(writer_done()[(int) ($v['id'] ?? 0)])) {
        // saved through the assistant: the office has checked it
    } elseif (mb_strlen($desc) < WRITER_MIN_DESCRIPTION) {
        $gaps['fill']['description'] = 'Short description';
    }
    $guess = vehicle_infer_facts($v);
    foreach (['fuel_type' => 'Fuel', 'transmission' => 'Gearbox', 'body_type' => 'Body type'] as $field => $label) {
        if (trim((string) ($v[$field] ?? '')) === '') {
            if (isset($guess[$field]) || groq_ready()) {
                $gaps['fill'][$field] = $label . ' missing';
            } else {
                $gaps['you'][$field] = $label;
            }
        }
    }
    if ((int) ($v['mileage'] ?? 0) <= 0 && !in_array($v['category'] ?? '', ['trailer'], true)) {
        $gaps['you']['mileage'] = in_array($v['category'] ?? '', ['plant', 'farm'], true) ? 'Hours / km' : 'Mileage';
    }
    if (trim((string) ($v['colour'] ?? '')) === '' && in_array($v['category'] ?? '', ['car', 'bakkie'], true)) {
        $gaps['you']['colour'] = 'Colour';
    }
    if ((int) ($v['year'] ?? 0) <= 0) {
        $gaps['you']['year'] = 'Year';
    }
    return $gaps;
}

/** Stock the assistant can help with: open, upcoming or closed unsold lots with something to fill. */
function writer_candidates(int $limit = 200): array
{
    $out = [];
    foreach (fetch_vehicles("v.status IN (" . WRITER_STATUSES . ")", [], "FIELD(v.status,'active','coming_soon','ended'), v.auction_ends_at, v.id", $limit) as $v) {
        $gaps = vehicle_gaps($v);
        if ($gaps['fill'] || $gaps['you']) {
            $out[] = ['lot' => $v, 'gaps' => $gaps];
        }
    }
    return $out;
}

function writer_pending_count(): int
{
    try {
        return (int) db()->query("SELECT COUNT(*) FROM vehicles WHERE status IN (" . WRITER_STATUSES . ")
            AND (description IS NULL OR description = '' OR (CHAR_LENGTH(description) < " . WRITER_MIN_DESCRIPTION
            . (($done = array_map('intval', array_keys(writer_done()))) ? ' AND id NOT IN (' . implode(',', $done) . ')' : '') . '))')->fetchColumn();
    } catch (Throwable) {
        return 0;
    }
}

/** @return array<int, string> lots whose description the office saved through the assistant => when */
function writer_done(): array
{
    static $done = null;
    if ($done === null) {
        $done = json_decode(setting('writer_done', '{}'), true) ?: [];
    }
    return $done;
}

/**
 * @return array<int, array> saved suggestions, vehicle id => suggestion
 * Each suggestion is its own setting (writer_s_<id>): one shared setting overflowed after ~40 lots,
 * so suggestions were lost and "Write all" kept writing the same lots again.
 */
function writer_suggestions(): array
{
    $all = [];
    $legacy = json_decode(setting('writer_suggestions', '{}'), true);
    foreach (is_array($legacy) ? $legacy : [] as $id => $s) {
        if (is_array($s)) {
            $all[(int) $id] = $s;
        }
    }
    foreach (settings_all() as $name => $value) {
        if (str_starts_with($name, 'writer_s_') && $value !== '' && is_array($s = json_decode($value, true))) {
            $all[(int) substr($name, 9)] = $s;
        }
    }
    ksort($all);
    return $all;
}

/** Saves the set: writes changed suggestions, clears removed ones. */
function writer_suggestions_save(array $all): void
{
    $now = writer_suggestions();
    foreach ($all as $id => $s) {
        if (!isset($now[(int) $id]) || $now[(int) $id] !== $s) {
            writer_suggestion_put((int) $id, $s);
        }
    }
    foreach (array_diff_key($now, $all) as $id => $_) {
        writer_suggestion_put((int) $id, null);
    }
    if (setting('writer_suggestions', '{}') !== '{}') {
        set_setting('writer_suggestions', '{}');   // moved into writer_s_<id>
    }
}

/** One lot's suggestion: save it, or clear it with null. */
function writer_suggestion_put(int $id, ?array $s): void
{
    set_setting('writer_s_' . $id, $s === null ? '' : (string) json_encode($s, JSON_UNESCAPED_UNICODE));
}

/** Every unsold lot (open, upcoming, closed unsold) the assistant has not written for yet: for "Write all". */
function writer_all_unsold(int $limit = 1000): array
{
    $done = writer_done();
    $out = [];
    foreach (fetch_vehicles("v.status IN (" . WRITER_STATUSES . ")", [], "FIELD(v.status,'active','coming_soon','ended'), v.auction_ends_at, v.id", $limit) as $v) {
        if (!isset($done[(int) $v['id']]) && !isset($done[(string) $v['id']])) {
            $gaps = vehicle_gaps($v);
            $gaps['fill'] = $gaps['fill'] ?: ['description' => 'Sales description'];
            $out[] = ['lot' => $v, 'gaps' => $gaps];
        }
    }
    return $out;
}

/** The facts we hand the writer, one per line, with what the office already wrote kept word for word. */
function writer_facts(array $v, array $guess): string
{
    $lines = [
        'Vehicle: ' . trim(($v['year'] ?: '') . ' ' . $v['make'] . ' ' . $v['model']),
        'Type: ' . (CATEGORIES[$v['category']] ?? $v['category']),
    ];
    foreach (['fuel_type' => 'Fuel', 'transmission' => 'Gearbox', 'body_type' => 'Body', 'colour' => 'Colour', 'vehicle_condition' => 'Condition', 'dekra_grade' => 'DEKRA', 'location' => 'Location'] as $f => $label) {
        $val = trim((string) ($v[$f] ?? '')) ?: (string) ($guess[$f] ?? '');
        if ($val !== '') {
            $lines[] = $label . ': ' . $val;
        }
    }
    if (!empty($guess['drive'])) {
        $lines[] = 'Drive: ' . $guess['drive'];
    }
    if ((int) ($v['mileage'] ?? 0) > 0) {
        $lines[] = 'Mileage: ' . format_km($v['mileage']);
    }
    foreach (vehicle_highlights($v) as $h) {
        $lines[] = $h[0] . ': ' . $h[1];
    }
    $own = trim(dealer_text_clean((string) ($v['description'] ?? '')));
    if ($own !== '' && !str_contains($own, 'On auction at ' . SITE_NAME)) {
        $lines[] = 'Notes from the office (keep every fact): ' . $own;
    }
    return implode("\n", $lines);
}

/**
 * A suggestion for one lot: ['description', 'highlights' => [[label, value]], 'fields' => [...], 'by', 'at'].
 * Groq first; the built-in writer when Groq is not set up or fails.
 */
function writer_suggest(array $v, string &$error = ''): array
{
    $guess = vehicle_infer_facts($v);
    $fields = [];
    foreach (['fuel_type', 'transmission', 'body_type'] as $f) {
        if (trim((string) ($v[$f] ?? '')) === '' && !empty($guess[$f])) {
            $fields[$f] = $guess[$f];
        }
    }
    $s = null;
    if (groq_ready()) {
        $s = writer_suggest_ai($v, $guess, $error);
    }
    if (!$s) {
        $s = ['description' => writer_template($v, $guess), 'highlights' => [], 'fields' => [], 'by' => 'built-in'];
    }
    $s['fields'] = $fields + array_filter($s['fields'] ?? [], static fn($val, $f) => trim((string) ($v[$f] ?? '')) === '', ARRAY_FILTER_USE_BOTH);
    $s['description'] = dealer_text_clean($s['description']);
    $s['at'] = date('Y-m-d H:i');
    return $s;
}

function writer_suggest_ai(array $v, array $guess, string &$error): ?array
{
    $system = "You write vehicle listings for " . SITE_NAME . ", a South African online vehicle auction, as its best salesperson. "
        . "Sell the vehicle honestly: open with why this make and model is a smart buy (what it is known for: reliability, economy, space, towing, resale, parts availability), "
        . "then what the model typically offers (engine options, comfort and safety features usual for that model and year), and who it suits (family, business, first car, farm, fleet). "
        . "Point out that buying at auction can mean a price below dealer prices, and that Momentum offers Pre-Auction and in-house finance. "
        . "Write in plain South African English: warm, confident, specific, no exclamation marks, no emojis, no pressure or false urgency. "
        . "Rules: use only the facts given plus well-known, general facts about this model (typical engine, what it is good at, who buys it). "
        . "Never invent mileage, colour, condition, owners, service history, accident history, extras or warranty. "
        . "If notes from the office are given, keep every fact in them. Never mention any dealer or company name other than " . SITE_NAME . ". "
        . "Do not mention prices or bids. End with one short line inviting them to view it on the viewing day or ask about Pre-Auction and finance. "
        . "Reply with JSON only: {\"description\": \"90 to 150 words in 2 or 3 short paragraphs\", "
        . "\"highlights\": [[\"Label\", \"value\"], ...] (3 to 5 general model facts such as Engine, Drive, Seats, Towing, Load bay; leave out anything unsure), "
        . "\"fuel_type\": \"petrol|diesel|hybrid|electric or empty\", \"transmission\": \"automatic|manual or empty\", \"body_type\": \"short lower-case body type or empty\"}";
    $text = groq_chat([
        ['role' => 'system', 'content' => $system],
        ['role' => 'user', 'content' => writer_facts($v, $guess)],
    ], $error, 600, ['json' => true, 'temperature' => 0.5, 'timeout' => 25]);
    $json = json_decode((string) preg_replace('~^```(?:json)?|```$~m', '', $text), true);
    if (!is_array($json) || trim((string) ($json['description'] ?? '')) === '') {
        $error = $error ?: 'The AI reply could not be read';
        return null;
    }
    $highlights = [];
    foreach ((array) ($json['highlights'] ?? []) as $h) {
        if (is_array($h) && count($h) >= 2 && trim((string) $h[0]) !== '' && trim((string) $h[1]) !== '') {
            $highlights[] = [mb_substr(trim((string) $h[0]), 0, 40), mb_substr(dealer_text_clean((string) $h[1]), 0, 120)];
        }
    }
    $fields = [];
    foreach (['fuel_type' => ['petrol', 'diesel', 'hybrid', 'electric'], 'transmission' => ['automatic', 'manual'], 'body_type' => null] as $f => $allowed) {
        $val = strtolower(trim((string) ($json[$f] ?? '')));
        if ($val !== '' && ($allowed === null ? mb_strlen($val) <= 40 : in_array($val, $allowed, true))) {
            $fields[$f] = $val;
        }
    }
    return ['description' => trim((string) $json['description']), 'highlights' => array_slice($highlights, 0, 5), 'fields' => $fields, 'by' => 'AI'];
}

/** The built-in writer: sound sentences from the facts we have, no AI needed. */
function writer_template(array $v, array $guess): string
{
    $get = static fn(string $f): string => strtolower(trim((string) ($v[$f] ?? '')) ?: (string) ($guess[$f] ?? ''));
    $name = trim(($v['year'] ?: '') . ' ' . $v['make'] . ' ' . $v['model']);
    $bits = array_filter([
        $get('body_type') !== '' ? (strlen($get('body_type')) <= 3 ? strtoupper($get('body_type')) : $get('body_type')) : '',
        $get('fuel_type'),
        $get('transmission'),
        $guess['drive'] ?? '',
    ]);
    $first = (string) (array_values($bits)[0] ?? '');
    $p1 = $bits ? 'This ' . $name . ' is ' . (preg_match('/^[aeiou]|^SUV|^MPV/i', $first) ? 'an ' : 'a ') . implode(', ', $bits) . '.'
        : 'On auction: a ' . $name . '.';
    $facts = [];
    if ((int) ($v['mileage'] ?? 0) > 0) {
        $facts[] = 'it has ' . format_km($v['mileage']) . ' on the clock';
    }
    if (trim((string) ($v['colour'] ?? '')) !== '') {
        $facts[] = 'it is finished in ' . strtolower((string) $v['colour']);
    }
    if (trim((string) ($v['dekra_grade'] ?? '')) !== '') {
        $facts[] = 'it carries a ' . $v['dekra_grade'] . ' report';
    }
    if ($facts) {
        $last = array_pop($facts);
        $p1 .= ' ' . ucfirst($facts ? implode(', ', $facts) . ' and ' . $last : $last) . '.';
    }
    $use = match ($v['category'] ?? 'car') {
        'bakkie' => 'A practical choice for work, towing and weekends away.',
        'truck'  => 'Ready for a working life: ask us for its papers and inspect it at the yard before you bid.',
        'trailer' => 'Check the papers, axles and tyres on the viewing day.',
        'plant', 'farm' => 'Come and see it run on the viewing day, and ask us for its hours and service records.',
        default  => 'A sensible buy for daily driving.',
    };
    $own = trim(dealer_text_clean((string) ($v['description'] ?? '')));
    $own = str_contains($own, 'On auction at ' . SITE_NAME . ': inspect') ? '' : $own;
    $p2 = ($own !== '' ? rtrim($own, '. ') . '. ' : '') . $use;
    $p3 = 'View it on the viewing day, bid online at ' . SITE_NAME . ', or ask us about Pre-Auction and in-house finance while it has no bids.';
    return $p1 . "\n\n" . $p2 . "\n\n" . $p3;
}

/** Saves the office's (possibly edited) suggestion to the lot. Empty fields only; highlights are merged by label. */
function writer_apply(int $id, string $description, array $fields, array $highlights): bool
{
    $v = find_vehicle(null, $id);
    if (!$v) {
        return false;
    }
    $set = ['description = ?'];
    $params = [dealer_text_clean($description)];
    foreach (['fuel_type', 'transmission', 'body_type'] as $f) {
        $val = strtolower(trim((string) ($fields[$f] ?? '')));
        if ($val !== '' && trim((string) ($v[$f] ?? '')) === '') {
            $set[] = "{$f} = ?";
            $params[] = mb_substr($val, 0, $f === 'body_type' ? 80 : 30);
        }
    }
    if ($highlights) {
        $merged = vehicle_highlights($v);
        $labels = array_map(static fn($h) => strtolower((string) $h[0]), $merged);
        foreach ($highlights as $h) {
            if (!in_array(strtolower($h[0]), $labels, true)) {
                $merged[] = $h;
            }
        }
        $set[] = 'highlights = ?';
        $params[] = json_encode($merged, JSON_UNESCAPED_UNICODE);
    }
    $done = json_decode(setting('writer_done', '{}'), true) ?: [];
    $done[$id] = date('Y-m-d');
    set_setting('writer_done', json_encode($done));
    $params[] = $id;
    db()->prepare('UPDATE vehicles SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($params);
    return true;
}

/** "Engine: 2.4 diesel" lines → [[label, value]]. */
function writer_parse_highlights(string $text): array
{
    $out = [];
    foreach (preg_split('/\R/', $text) ?: [] as $line) {
        if (str_contains($line, ':')) {
            [$label, $value] = array_map('trim', explode(':', $line, 2));
            if ($label !== '' && $value !== '') {
                $out[] = [mb_substr($label, 0, 40), mb_substr($value, 0, 120)];
            }
        }
    }
    return $out;
}

/**
 * What this listing still needs before a buyer has the full picture. Shown on the vehicle form, so the
 * office can see at a glance what only they can supply. Nothing is blocked: it is a list to work down.
 * @return list<array{0: string, 1: string}> [what is missing, why or how]
 */
function listing_checklist(array $v, int $photos): array
{
    $gaps = vehicle_gaps($v);
    $list = [];
    foreach ($gaps['you'] as $label) {
        $list[] = [$label, 'Only you know this. Fill it in under Vehicle details.'];
    }
    foreach (['fuel_type' => 'Fuel', 'transmission' => 'Gearbox', 'body_type' => 'Body type'] as $field => $label) {
        if (isset($gaps['fill'][$field])) {
            $list[] = [$label, 'Empty. Fill it in, or let Admin → Descriptions suggest it from the model name.'];
        }
    }
    if (isset($gaps['fill']['description'])) {
        $list[] = [$gaps['fill']['description'], 'Admin → Descriptions writes one from the details for you to check. Add anything a buyer should know: condition, faults, extras.'];
    }
    $have = strtolower(implode(' ', array_map(static fn($h) => $h[0] . ' ' . $h[1], vehicle_highlights($v))) . ' ' . ($v['description'] ?? ''));
    if (!in_array($v['category'] ?? '', ['trailer'], true)) {
        if (!preg_match('~service|fsh|serviced~', $have)) {
            $list[] = ['Service history', 'Add a highlight, e.g. "Service history: Full, with agents" or "Service history: None on file".'];
        }
        if (!preg_match('~\bkeys?\b~', $have)) {
            $list[] = ['Keys', 'Add a highlight, e.g. "Keys: 2" or "Keys: 1, no spare".'];
        }
    }
    if (!preg_match('~condition|runner|non-?runner|starts|accident|damage|scratch|dent~', $have)) {
        $list[] = ['Condition', 'Say how it is: "Condition: Runs and drives", "Non-runner", or the damage a buyer will see.'];
    }
    if ($photos < 6) {
        $list[] = ['Photos: ' . $photos . ' of at least 6', 'Front, back, both sides, interior and the dashboard showing the mileage.'];
    }
    if (trim((string) ($v['dekra_grade'] ?? '')) === '') {
        $list[] = ['Inspection report', 'If the vehicle has one, choose it under Inspection report so the seal shows on its photos.'];
    }
    if (trim((string) ($v['vin'] ?? '')) === '') {
        $list[] = ['VIN', 'Kept private, never shown on the site. Needed for the papers and to stop the same vehicle being listed twice.'];
    }
    if ((float) ($v['starting_bid'] ?? 0) <= 0) {
        $list[] = ['Opening bid', 'Without it the lot cannot go on Pre-Auction or in-house finance.'];
    }
    return $list;
}

/** Lots whose mileage the office marked "Not known" (odometer unreadable): id => date. */
function missing_mileage_unknown(): array
{
    $rows = json_decode(setting('mileage_unknown', '{}'), true);
    return is_array($rows) ? array_map('strval', $rows) : [];
}

/**
 * Lots on sale missing what only the office can supply (Admin → Stock → Missing details).
 * $mileageOnly: just the ones without mileage. @return list<array{0: array, 1: array<string, string>}> [lot, missing field => label]
 */
/** Lots marked "no DEKRA report" on Missing details: id => date. */
function missing_dekra_none(): array
{
    $rows = json_decode(setting('dekra_none', '{}'), true);
    return is_array($rows) ? array_map('strval', $rows) : [];
}

/**
 * Lots on sale missing what only the office can supply, each with only its missing fields.
 * $mode: true / 'mileage' = no mileage, 'dekra' = no DEKRA grade, false / 'all' = anything.
 */
function missing_details_lots(bool|string $mode = false): array
{
    $mode = $mode === true ? 'mileage' : ($mode === false ? 'all' : $mode);
    static $cache = [];
    if (isset($cache[$mode])) {
        return $cache[$mode];
    }
    $unknown = missing_mileage_unknown();
    $noDekra = missing_dekra_none();
    $out = [];
    foreach (fetch_vehicles('v.status IN (' . WRITER_STATUSES . ')', [], "FIELD(v.status,'active','coming_soon','ended'), v.auction_ends_at, v.id", 500) as $v) {
        $you = vehicle_gaps($v)['you'];
        if (isset($unknown[(int) $v['id']])) {
            unset($you['mileage']);
        }
        if (function_exists('dekra_status') && dekra_status($v)['tier'] === '' && !isset($noDekra[(int) $v['id']])
            && in_array($v['category'] ?? '', ['car', 'bakkie', 'truck'], true)) {
            $you['dekra'] = 'DEKRA grade';
        }
        $pick = match ($mode) {
            'mileage' => isset($you['mileage']) ? ['mileage' => $you['mileage']] : [],
            'dekra'   => isset($you['dekra']) ? ['dekra' => $you['dekra']] : [],
            default   => $you,
        };
        if ($pick) {
            $out[] = [$v, $pick];
        }
    }
    return $cache[$mode] = $out;
}
