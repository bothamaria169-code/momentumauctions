<?php
header('Content-Type: application/json');
require '../config.php';

$q = trim($_GET['q'] ?? '');

if (mb_strlen($q) < 2) {
    echo json_encode([]);
    exit;
}

try {
    $stmt = $pdo->prepare("
        SELECT a.id, a.item_name, a.year, a.image_url, a.start_price, a.status,
               m.name AS make_name
        FROM auctions a
        LEFT JOIN makes m ON a.make_id = m.id
        WHERE a.status IN ('active', 'upcoming')
          AND (a.item_name LIKE :q1 OR m.name LIKE :q2 OR CAST(a.year AS CHAR) LIKE :q3)
        ORDER BY (a.status = 'active') DESC, a.created_at DESC
        LIMIT 8
    ");
    $like = "%$q%";
    $stmt->execute([':q1' => $like, ':q2' => $like, ':q3' => $like]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $suggestions = array_map(static function ($row) {
        return [
            'id' => (int) $row['id'],
            'label' => trim(($row['make_name'] ?? '') . ' ' . $row['item_name']),
            'year' => $row['year'],
            'image' => $row['image_url'] ?: 'no-image.svg',
            'start_price' => (float) $row['start_price'],
            'status' => $row['status'],
        ];
    }, $rows);

    echo json_encode($suggestions);
} catch (PDOException $e) {
    error_log('search_suggestions error: ' . $e->getMessage());
    echo json_encode([]);
}
