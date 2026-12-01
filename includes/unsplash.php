<?php
/**
 * Stock photos for the guides, from Unsplash, used the way Unsplash's API guidelines ask:
 *   - the photo is shown straight from Unsplash's servers (hotlinked, never copied here);
 *   - it is credited "Photo by <name> on Unsplash", both linked, with utm_source=momentum_auctions;
 *   - when a photo is used, its download_location is called so the photographer's count goes
 *     up (unsplash_track()). Unsplash checks all three before approving an app for production.
 *
 * The access key goes in Admin → Guides (AI) → Settings (unsplash.com/developers → New app).
 */
declare(strict_types=1);

const UNSPLASH_API = 'https://api.unsplash.com/';
const UNSPLASH_UTM = 'utm_source=momentum_auctions&utm_medium=referral';

function unsplash_key(): string
{
    return trim(setting('unsplash_access_key', env('UNSPLASH_ACCESS_KEY')));
}

/** @return array<string, mixed> the decoded reply, or ['error' => …] */
function unsplash_get(string $path, array $query = []): array
{
    $handle = curl_init(UNSPLASH_API . ltrim($path, '/') . ($query ? '?' . http_build_query($query) : ''));
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => ['Authorization: Client-ID ' . unsplash_key(), 'Accept-Version: v1'],
    ]);
    $body = (string) curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    $reply = json_decode($body, true);
    if ($status !== 200 || !is_array($reply)) {
        return ['error' => is_array($reply) ? implode(' ', (array) ($reply['errors'] ?? ['Unsplash said no'])) : 'Unsplash did not answer (HTTP ' . $status . ')'];
    }
    return $reply;
}

/**
 * A landscape photo for a search, skipping photos already used on the site.
 *
 * @param list<string> $skipIds
 * @return array{id: string, url: string, alt: string, name: string, profile: string, download_location: string}|null
 */
function unsplash_pick(string $query, array $skipIds = [], string &$error = ''): ?array
{
    if (unsplash_key() === '') {
        $error = 'No Unsplash access key saved';
        return null;
    }
    $reply = unsplash_get('search/photos', ['query' => $query, 'orientation' => 'landscape', 'per_page' => 20, 'content_filter' => 'high']);
    if (isset($reply['error'])) {
        $error = (string) $reply['error'];
        return null;
    }
    foreach ((array) ($reply['results'] ?? []) as $photo) {
        if (in_array((string) $photo['id'], $skipIds, true) || empty($photo['urls']['raw'])) {
            continue;
        }
        return [
            'id'                => (string) $photo['id'],
            // Unsplash's own image CDN, sized for a wide header; ixid stays on as their guidelines ask.
            'url'               => $photo['urls']['raw'] . '&w=1600&h=900&fit=crop&auto=format&q=75',
            'alt'               => mb_substr((string) ($photo['alt_description'] ?? $photo['description'] ?? $query), 0, 250),
            'name'              => mb_substr((string) ($photo['user']['name'] ?? 'Unsplash'), 0, 120),
            'profile'           => (string) ($photo['user']['links']['html'] ?? 'https://unsplash.com'),
            'download_location' => (string) ($photo['links']['download_location'] ?? ''),
        ];
    }
    $error = 'No new photos found for "' . $query . '"';
    return null;
}

/** Tells Unsplash the photo is being used (its "download" event). Required by their guidelines. */
function unsplash_track(string $downloadLocation): void
{
    if ($downloadLocation === '' || unsplash_key() === '' || !str_starts_with($downloadLocation, UNSPLASH_API)) {
        return;
    }
    $handle = curl_init($downloadLocation);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_HTTPHEADER     => ['Authorization: Client-ID ' . unsplash_key()],
    ]);
    curl_exec($handle);
    curl_close($handle);
}

/** "Photo by Name on Unsplash", both linked with the referral tags Unsplash asks for. */
function unsplash_credit_html(?string $name, ?string $profile): string
{
    if (!$name || !$profile) {
        return '';
    }
    $join = str_contains($profile, '?') ? '&' : '?';
    return 'Photo by <a href="' . e($profile . $join . UNSPLASH_UTM) . '" target="_blank" rel="noopener">' . e($name) . '</a>'
        . ' on <a href="' . e('https://unsplash.com/?' . UNSPLASH_UTM) . '" target="_blank" rel="noopener">Unsplash</a>';
}
