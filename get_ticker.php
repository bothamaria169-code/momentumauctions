<?php
// ============================================================
// get_ticker.php
//  - Included by live_ticker.php  → exposes buildTickerItems()
//  - Requested directly (fetch)   → returns JSON { success, items }
// Items: leading bidders on live auctions, recently sold
//        vehicles, and manual announcements.
// ============================================================

require_once __DIR__ . '/config.php';

if (!function_exists('tickerAbbrevName')) {
    /**
     * Privacy-friendly bidder name: "John Smith" -> "John S."
     */
    function tickerAbbrevName(?string $name): string {
        $name = trim((string)$name);
        if ($name === '') return 'A bidder';
        $parts = preg_split('/\s+/', $name);
        if (count($parts) > 1) {
            return $parts[0] . ' ' . mb_strtoupper(mb_substr(end($parts), 0, 1)) . '.';
        }
        return $parts[0];
    }
}

if (!function_exists('tickerVehicleName')) {
    /**
     * Build a display name, prefixing the year only when item_name
     * does not already contain it (Momentum names usually do).
     */
    function tickerVehicleName(?string $itemName, $year): string {
        $name = trim((string)$itemName);
        $year = (int)$year;
        if ($year && strpos($name, (string)$year) === false) {
            $name = $year . ' ' . $name;
        }
        return $name;
    }
}

if (!function_exists('buildTickerItems')) {
    function buildTickerItems(PDO $pdo): array {
        $items = [];

        // 1. Leading bidder on each live auction
        try {
            $rows = $pdo->query("
                SELECT a.item_name, a.year,
                    (SELECT MAX(b.bid_amount) FROM bids b WHERE b.auction_id = a.id) AS top_bid,
                    (SELECT u.full_name FROM bids b JOIN users u ON u.id = b.user_id
                     WHERE b.auction_id = a.id ORDER BY b.bid_amount DESC LIMIT 1) AS leader
                FROM auctions a
                WHERE a.status = 'active' AND a.is_sold = 0
                  AND EXISTS (SELECT 1 FROM bids b WHERE b.auction_id = a.id)
                ORDER BY a.end_time ASC
                LIMIT 15
            ")->fetchAll();
            foreach ($rows as $r) {
                $veh = tickerVehicleName($r['item_name'], $r['year']);
                $items[] = [
                    'type' => 'lead',
                    'text' => tickerAbbrevName($r['leader']) . ' is leading on ' . $veh . ' at R' . number_format((float)$r['top_bid'], 0),
                ];
            }
        } catch (Throwable $e) { /* non-critical */ }

        // 2. Recently sold vehicles
        try {
            $rows = $pdo->query("
                SELECT item_name, year, COALESCE(final_price, sold_price) AS price
                FROM auctions
                WHERE is_sold = 1
                ORDER BY COALESCE(sold_at, sold_date) DESC
                LIMIT 8
            ")->fetchAll();
            foreach ($rows as $r) {
                $veh = tickerVehicleName($r['item_name'], $r['year']);
                $txt = $veh . ' — SOLD';
                if ((float)$r['price'] > 0) $txt .= ' for R' . number_format((float)$r['price'], 0);
                $items[] = ['type' => 'sold', 'text' => $txt];
            }
        } catch (Throwable $e) { /* non-critical */ }

        // 3. Manual announcements (existing news_announcements table)
        try {
            $rows = $pdo->query("
                SELECT message FROM news_announcements
                WHERE is_active = 1 AND (expires_at IS NULL OR expires_at > NOW())
                ORDER BY display_order ASC, created_at DESC
                LIMIT 10
            ")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($rows as $m) {
                $items[] = ['type' => 'news', 'text' => $m];
            }
        } catch (Throwable $e) { /* non-critical */ }

        // Fallback when there is nothing live yet
        if (empty($items)) {
            $items = [
                ['type' => 'news', 'text' => 'Welcome to Momentum Auctions — quality vehicles at unbeatable prices'],
                ['type' => 'news', 'text' => 'New vehicles added regularly — register today to start bidding'],
                ['type' => 'news', 'text' => 'Browse our live auctions and find your next vehicle'],
            ];
        }

        return $items;
    }
}

// Emit JSON only when this file is the requested script (not when included)
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['success' => true, 'items' => buildTickerItems($pdo)]);
}
