<?php
// ============================================================
// process_testimonials.php — admin CRUD for testimonials
// ============================================================
session_start();
require 'config.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'admin') {
    echo json_encode(['success' => false, 'message' => 'Unauthorised.']);
    exit;
}

$action = $_POST['action'] ?? '';

if ($action === 'create' || $action === 'update') {
    $id          = (int)($_POST['id'] ?? 0);
    $author_name = trim($_POST['author_name'] ?? '');
    $author_role = trim($_POST['author_role'] ?? '');
    $content     = trim($_POST['content'] ?? '');
    $rating      = max(1, min(5, (int)($_POST['rating'] ?? 5)));
    $image_url   = trim($_POST['image_url'] ?? '');
    $sort_order  = (int)($_POST['sort_order'] ?? 0);

    if ($author_name === '' || $content === '') {
        echo json_encode(['success' => false, 'message' => 'Author name and testimonial text are required.']);
        exit;
    }

    try {
        if ($action === 'update' && $id) {
            $stmt = $pdo->prepare("
                UPDATE testimonials
                SET author_name = ?, author_role = ?, content = ?, rating = ?, image_url = ?, sort_order = ?
                WHERE id = ?
            ");
            $stmt->execute([$author_name, $author_role ?: null, $content, $rating, $image_url ?: null, $sort_order, $id]);
            echo json_encode(['success' => true, 'message' => 'Testimonial updated.']);
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO testimonials (author_name, author_role, content, rating, image_url, sort_order)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$author_name, $author_role ?: null, $content, $rating, $image_url ?: null, $sort_order]);
            echo json_encode(['success' => true, 'message' => 'Testimonial added.']);
        }
    } catch (Throwable $e) {
        error_log('testimonial save: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Could not save the testimonial.']);
    }
    exit;
}

if ($action === 'toggle') {
    $id = (int)($_POST['id'] ?? 0);
    try {
        $pdo->prepare("UPDATE testimonials SET is_active = 1 - is_active WHERE id = ?")->execute([$id]);
        echo json_encode(['success' => true, 'message' => 'Visibility toggled.']);
    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'message' => 'Could not update visibility.']);
    }
    exit;
}

if ($action === 'delete') {
    $id = (int)($_POST['id'] ?? 0);
    try {
        $pdo->prepare("DELETE FROM testimonials WHERE id = ?")->execute([$id]);
        echo json_encode(['success' => true, 'message' => 'Testimonial deleted.']);
    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'message' => 'Could not delete the testimonial.']);
    }
    exit;
}

echo json_encode(['success' => false, 'message' => 'Unknown action.']);
