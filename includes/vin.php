<?php
/**
 * VINs are never published (vin-policy.php explains why: cloning, owner privacy, unallocated stock,
 * fraud). A vehicle's VIN is kept in vehicles.vin, out of every public row, and shown only through
 * the verified channels: the office, registered bidders who have paid their deposit, approved
 * in-house finance clients and Pre-Auction buyers whose commitment is paid — or on site.
 *
 * Anything VIN-like in a description, the highlights or a stock code is hidden as well, because
 * dealer feeds and old listings sometimes carry it in their text.
 */
declare(strict_types=1);

/** A 17-character VIN: letters and digits without I, O or Q, with at least one of each. */
const VIN_CORE = '(?=[A-HJ-NPR-Z0-9]*\d)(?=[A-HJ-NPR-Z0-9]*[A-HJ-NPR-Z])[A-HJ-NPR-Z0-9]{17}';
const VIN_REGEX = '~\b' . VIN_CORE . '\b~';   // VINs are written in capitals; lower-case words are left alone

function looks_like_vin(string $text): bool
{
    return (bool) preg_match('~^(?=[A-HJ-NPR-Z0-9]*\d)(?=[A-HJ-NPR-Z0-9]*[A-HJ-NPR-Z])[A-HJ-NPR-Z0-9]{17}$~i', trim($text));
}

/** Text with any VIN replaced: "VIN 1HGCM82633A004352" → "VIN on request". */
function vin_scrub(string $text): string
{
    if ($text === '' || (!preg_match(VIN_REGEX, $text) && !preg_match('~\b(?:VIN|chassis)~i', $text))) {
        return $text;
    }
    $text = (string) preg_replace('~\b(?:VIN|chassis(?:\s*(?:no|number))?)\s*[:#.\-]?\s*' . VIN_CORE . '\b~i', 'VIN on request', $text);
    return (string) preg_replace(VIN_REGEX, 'VIN on request', $text);
}

/** A vehicle row as the public sees it: no VIN anywhere. Applied to every row fetch_vehicles() returns. */
function vehicle_without_vin(array $v): array
{
    unset($v['vin']);
    foreach (['description', 'highlights', 'model'] as $field) {
        if (isset($v[$field]) && is_string($v[$field])) {
            $v[$field] = vin_scrub($v[$field]);
        }
    }
    if (!empty($v['stock_code']) && looks_like_vin((string) $v['stock_code'])) {
        $v['stock_code'] = 'MA-' . (int) ($v['id'] ?? 0);
    }
    return $v;
}

/** The VIN on file for a vehicle, '' when none. Only for the verified channels below. */
function vehicle_vin(int $vehicleId): string
{
    if ($vehicleId <= 0 || !has_column('vehicles', 'vin')) {
        return '';
    }
    $stmt = db()->prepare('SELECT vin FROM vehicles WHERE id = ?');
    $stmt->execute([$vehicleId]);
    return strtoupper(trim((string) $stmt->fetchColumn()));
}

/** May the signed-in visitor see this vehicle's VIN on the lot page? The office, and registered bidders who have paid. */
function vin_visible_to_visitor(): bool
{
    if (is_admin()) {
        return true;
    }
    $user = current_user();
    return $user !== null && bidder_verified($user);
}

function vin_policy_url(?array $vehicle = null): string
{
    return url('vin-policy.php', $vehicle && !empty($vehicle['slug']) ? ['vehicle' => $vehicle['slug']] : []) . '#request';
}

/** The ways to get a VIN, for the page and the email. */
function vin_channels(): array
{
    return [
        ['fa-id-card', 'Registered bidders', 'Register and pay your refundable registration deposit — the VIN shows on the lot page once your bidder number is active.'],
        ['fa-handshake', 'Approved finance clients', 'Once your in-house finance is approved, the VIN is on your finance page and approval letter.'],
        ['fa-bolt', 'Reserved with Pre-Auction', 'Once your Pre-Auction commitment is paid, the VIN is on your Pre-Auction page.'],
        ['fa-location-dot', 'On site', 'Visit us and our team shows you the VIN on the vehicle itself.'],
    ];
}
