<?php
/**
 * Momentum's Google reviews: the star rating, the number of reviews and the latest few, read
 * from Google's Places API (New) once a day and shown on the reviews page and the home page.
 *
 * Settings (Admin → Testimonials → Google reviews):
 *   google_places_api_key  — a Google Maps Platform key with "Places API (New)" switched on
 *   google_place_id        — which business; found from the review link or by searching
 *   google_review_link     — the "ask for reviews" link from Google Business Profile
 *   google_reviews_cache   — the last reply, as JSON
 *
 * Google's rules for showing these: say they come from Google, link each reviewer's name to
 * their Google profile, and keep nothing older than 30 days — so a stale cache is not shown.
 */

const GOOGLE_PLACES_API = 'https://places.googleapis.com/v1/';
const GOOGLE_REVIEWS_REFRESH = 86400;        // once a day
const GOOGLE_REVIEWS_MAX_AGE = 30 * 86400;   // Google allows 30 days of caching

function google_reviews_key(): string
{
    return trim(setting('google_places_api_key'));
}

function google_review_link(): string
{
    $link = trim(setting('google_review_link'));
    return preg_match('~^https://~i', $link) ? $link : '';
}

/** Reads a place ID out of a review link such as …/writereview?placeid=ChIJ… (the g.page/r/… short links carry none). */
function google_place_id_from_link(string $link): string
{
    return preg_match('~[?&]place_?id=([A-Za-z0-9_-]{10,})~i', $link, $m) ? $m[1] : '';
}

/** @return array{ok: bool, data: array, error: string} */
function google_places_request(string $path, string $fieldMask, ?array $body = null, string $key = ''): array
{
    $key = $key !== '' ? $key : google_reviews_key();
    if ($key === '') {
        return ['ok' => false, 'data' => [], 'error' => 'No Google API key is saved yet.'];
    }
    $handle = curl_init(GOOGLE_PLACES_API . $path);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER     => array_merge(
            ['X-Goog-Api-Key: ' . $key, 'X-Goog-FieldMask: ' . $fieldMask],
            $body !== null ? ['Content-Type: application/json'] : []
        ),
    ] + ($body !== null ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body)] : []));
    $reply = (string) curl_exec($handle);
    $error = curl_error($handle);
    curl_close($handle);
    if ($error !== '') {
        return ['ok' => false, 'data' => [], 'error' => 'Could not reach Google: ' . $error];
    }
    $data = json_decode($reply, true);
    if (!is_array($data)) {
        return ['ok' => false, 'data' => [], 'error' => 'Unexpected reply from Google.'];
    }
    if (isset($data['error'])) {
        $message = (string) ($data['error']['message'] ?? 'no reason given');
        if (str_contains($message, 'has not been used') || str_contains($message, 'is disabled')) {
            $message = 'Places API (New) is not switched on for this key\'s project. Google Cloud → APIs & Services → Library → "Places API (New)" → Enable.';
        }
        return ['ok' => false, 'data' => $data, 'error' => 'Google said: ' . $message];
    }
    return ['ok' => true, 'data' => $data, 'error' => ''];
}

/**
 * Looks the business up by name, for picking the right one.
 *
 * @return array{ok: bool, places: list<array{id: string, name: string, address: string, rating: float, count: int}>, error: string}
 */
function google_places_search(string $query, string $key = ''): array
{
    $reply = google_places_request('places:searchText',
        'places.id,places.displayName,places.formattedAddress,places.rating,places.userRatingCount',
        ['textQuery' => $query, 'regionCode' => 'ZA'], $key);
    $places = [];
    foreach ($reply['data']['places'] ?? [] as $place) {
        $places[] = [
            'id'      => (string) ($place['id'] ?? ''),
            'name'    => (string) ($place['displayName']['text'] ?? ''),
            'address' => (string) ($place['formattedAddress'] ?? ''),
            'rating'  => (float) ($place['rating'] ?? 0),
            'count'   => (int) ($place['userRatingCount'] ?? 0),
        ];
    }
    return ['ok' => $reply['ok'], 'places' => $places, 'error' => $reply['error']];
}

/**
 * Fetches the rating and latest reviews and keeps them in the cache.
 *
 * @return array{ok: bool, error: string}
 */
function google_reviews_refresh(): array
{
    $placeId = setting('google_place_id');
    if ($placeId === '') {
        return ['ok' => false, 'error' => 'Choose the business first (Find my business).'];
    }
    $reply = google_places_request('places/' . rawurlencode($placeId) . '?languageCode=en',
        'id,displayName,rating,userRatingCount,reviews,googleMapsUri');
    set_setting('google_reviews_checked', (string) time());
    if (!$reply['ok']) {
        set_setting('google_reviews_error', mb_substr($reply['error'], 0, 400));
        return ['ok' => false, 'error' => $reply['error']];
    }
    $place = $reply['data'];
    $reviews = [];
    foreach ($place['reviews'] ?? [] as $review) {
        $text = (string) ($review['originalText']['text'] ?? $review['text']['text'] ?? '');
        $reviews[] = [
            'author' => (string) ($review['authorAttribution']['displayName'] ?? 'A Google user'),
            'author_url' => (string) ($review['authorAttribution']['uri'] ?? ''),
            'photo'  => (string) ($review['authorAttribution']['photoUri'] ?? ''),
            'rating' => (int) ($review['rating'] ?? 5),
            'text'   => $text,
            'when'   => (string) ($review['relativePublishTimeDescription'] ?? ''),
            'time'   => (string) ($review['publishTime'] ?? ''),
            'url'    => (string) ($review['googleMapsUri'] ?? ''),
        ];
    }
    set_setting('google_reviews_cache', json_encode([
        'name'       => (string) ($place['displayName']['text'] ?? ''),
        'rating'     => (float) ($place['rating'] ?? 0),
        'count'      => (int) ($place['userRatingCount'] ?? 0),
        'maps_url'   => (string) ($place['googleMapsUri'] ?? ''),
        'reviews'    => $reviews,
        'fetched_at' => time(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    set_setting('google_reviews_error', '');
    return ['ok' => true, 'error' => ''];
}

/**
 * What the pages show: null until a fetch has worked, or when the last good one is over 30 days old.
 *
 * @return array{name: string, rating: float, count: int, maps_url: string, reviews: list<array>, fetched_at: int}|null
 */
function google_reviews(): ?array
{
    if (!has_tables('settings')) {
        return null;
    }
    $cache = json_decode(setting('google_reviews_cache'), true);
    if (!is_array($cache) || (int) ($cache['fetched_at'] ?? 0) < time() - GOOGLE_REVIEWS_MAX_AGE || (int) ($cache['count'] ?? 0) === 0) {
        return null;
    }
    return $cache;
}

/** Refreshes after the page has gone out, at most once a day. Called from the pages that show the reviews. */
function google_reviews_maybe_refresh(): void
{
    if (PHP_SAPI === 'cli' || !has_tables('settings') || google_reviews_key() === '' || setting('google_place_id') === ''
        || (int) setting('google_reviews_checked') > time() - GOOGLE_REVIEWS_REFRESH) {
        return;
    }
    set_setting('google_reviews_checked', (string) time());   // claim it, so two visitors do not both fetch
    register_shutdown_function(static function (): void {
        if (function_exists('litespeed_finish_request')) {
            @litespeed_finish_request();
        } elseif (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        try {
            google_reviews_refresh();
        } catch (Throwable $e) {
            error_log('Google reviews refresh failed: ' . $e->getMessage());
        }
    });
}

/** "4.8 ★ on Google · 6 reviews" with the link to Google, for strips and headings. */
function google_rating_badge(array $google): string
{
    $href = $google['maps_url'] !== '' ? $google['maps_url'] : google_review_link();
    return '<a class="google-badge" href="' . e($href) . '" target="_blank" rel="noopener">'
        . '<i class="fa-brands fa-google"></i> <strong>' . e(number_format($google['rating'], 1)) . '</strong> '
        . rating_stars((int) round($google['rating'])) . ' <span>' . number_format($google['count'])
        . ' Google review' . ($google['count'] === 1 ? '' : 's') . '</span></a>';
}
