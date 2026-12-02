<?php
/**
 * Partner dealers stay behind the scenes: their names (and the sales blurb their own website
 * writes, e.g. "2019 used Jeep Renegade for sale in Vereeniging, Gauteng from EAE Motors. Find
 * quality used and pre-owned cars for sale from EAE Motors.") must never show on Momentum's site,
 * in feeds or in social posts.
 *
 * dealer_text_clean() drops every sentence that names a dealer or is dealer website boilerplate.
 * It runs on import (dealer stock), on every vehicle read (fetch_vehicles), and once over the
 * saved descriptions (migration "dealer names removed from vehicle descriptions").
 *
 * The names come from Admin → Dealer stock (each dealer's name) plus DEALER_NAMES_ALWAYS.
 */
declare(strict_types=1);

const DEALER_NAMES_ALWAYS = ['EAE Motors', 'E.A.E Motors', 'E.A.E. Motors', 'EAE'];

/** One regex that matches any dealer name, forgiving dots and spaces (E.A.E, E A E, EAE). */
function dealer_names_regex(): string
{
    static $regex = null;
    if ($regex !== null) {
        return $regex;
    }
    $names = DEALER_NAMES_ALWAYS;
    try {
        if (has_tables('dealers')) {
            foreach (db()->query('SELECT name FROM dealers') as $row) {
                $names[] = (string) $row['name'];
            }
        }
    } catch (Throwable) {
        // no database yet: the fixed names still apply
    }
    $parts = [];
    foreach ($names as $name) {
        $core = trim((string) preg_replace('/\b(motors?|auto(motive)?|cars?|pty|ltd|\(pty\)|dealership|group)\b\.?/i', '', $name));
        foreach (array_unique([trim($name), $core]) as $n) {
            $letters = preg_replace('/[^A-Za-z0-9]/', '', $n);
            if (strlen($letters) < 3) {
                continue;   // too short to match safely
            }
            // letters with optional dots/spaces between them, as a whole word
            $parts[] = '\b' . implode('[.\s]?', array_map(static fn($c) => preg_quote($c, '/'), str_split($letters))) . '\b\.?';
        }
    }
    $parts = array_values(array_unique($parts));
    usort($parts, static fn($a, $b) => strlen($b) <=> strlen($a));
    return $regex = '/(' . implode('|', $parts) . ')/i';
}

/** Dealer website boilerplate that gives the source away even without a name. */
function dealer_boilerplate(string $sentence): bool
{
    return (bool) preg_match('/(find quality used and pre-?owned|for sale in [A-Z][\w\s,]+ from\b|used and pre-?owned (cars|vehicles) for sale'
        . '|visit our (showroom|dealership)|contact (us|our sales team) (today|now) (for|to)|finance (is )?available on approval)/i', $sentence);
}

/** The text without any sentence that names a dealer or reads like a dealer's website. */
function dealer_text_clean(?string $text): string
{
    $text = (string) $text;
    if (trim($text) === '') {
        return '';
    }
    $regex = dealer_names_regex();
    if (!preg_match($regex, $text) && !dealer_boilerplate($text)) {
        return $text;
    }
    $paragraphs = [];
    foreach (preg_split('/\n{2,}/', $text) ?: [] as $para) {
        $keep = [];
        foreach (preg_split('/(?<=[.!?])\s+(?=[A-Z0-9"\'(])/u', trim($para)) ?: [] as $sentence) {
            if ($sentence === '' || preg_match($regex, $sentence) || dealer_boilerplate($sentence)) {
                continue;
            }
            $keep[] = $sentence;
        }
        if ($keep) {
            $paragraphs[] = implode(' ', $keep);
        }
    }
    return trim(implode("\n\n", $paragraphs));
}

/** A vehicle row as the public sees it: no dealer names in its text fields. */
function vehicle_without_dealer(array $v): array
{
    foreach (['description', 'highlights', 'location', 'colour', 'body_type'] as $field) {
        if (isset($v[$field]) && is_string($v[$field]) && $v[$field] !== '') {
            $v[$field] = $field === 'description' ? dealer_text_clean($v[$field])
                : trim((string) preg_replace(dealer_names_regex(), '', $v[$field]));
        }
    }
    if (array_key_exists('description', $v) && trim((string) $v['description']) === '' && !empty($v['make'])) {
        $v['description'] = vehicle_own_description($v);   // nothing left of the dealer's text: Momentum's own words
    }
    return $v;
}

/** A short, plain description in Momentum's own words, from the vehicle's details. */
function vehicle_own_description(array $v): string
{
    $facts = array_filter([
        trim(($v['year'] ?? '') . ' ' . ($v['make'] ?? '') . ' ' . ($v['model'] ?? '')),
        !empty($v['body_type']) ? (strlen((string) $v['body_type']) <= 3 ? strtoupper((string) $v['body_type']) : strtolower(nice_label((string) $v['body_type']))) : '',
        !empty($v['transmission']) ? strtolower(nice_label((string) $v['transmission'])) : '',
        (int) ($v['mileage'] ?? 0) > 0 ? format_km($v['mileage']) : '',
        !empty($v['colour']) ? strtolower((string) $v['colour']) : '',
    ]);
    return implode(', ', $facts) . '. On auction at ' . SITE_NAME . ': inspect it on the viewing day, bid online, '
        . 'or ask about Pre-Auction and in-house finance while it has no bids.';
}
