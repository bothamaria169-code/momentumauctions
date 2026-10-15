<?php
session_start();
require 'config.php';

// --------------------------------------------------
// ADMIN ONLY
// --------------------------------------------------
if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'admin') {
    header('Location: login.php');
    exit;
}

$action = $_POST['action'] ?? '';

// --------------------------------------------------
// HELPERS
// --------------------------------------------------
function getMakeId(PDO $pdo, string $make): ?int {
    $make = trim($make);
    if ($make === '') return null;

    $stmt = $pdo->prepare("SELECT id FROM makes WHERE name = ?");
    $stmt->execute([$make]);
    $id = $stmt->fetchColumn();

    if ($id) return (int)$id;

    $stmt = $pdo->prepare("INSERT INTO makes (name) VALUES (?)");
    $stmt->execute([$make]);
    return (int)$pdo->lastInsertId();
}

function uploadImage(array $file, string $prefix): ?string {
    if ($file['error'] !== UPLOAD_ERR_OK) return null;

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg','jpeg','png','webp'])) return null;

    $dir = 'uploads/';
    if (!is_dir($dir)) mkdir($dir, 0777, true);

    $path = $dir . $prefix . '_' . uniqid() . '.' . $ext;
    return move_uploaded_file($file['tmp_name'], $path) ? $path : null;
}

// --------------------------------------------------
// MARK AUCTION AS SOLD  ✅ FIXED
// --------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_sold'])) {

    $auctionId = (int)($_POST['auction_id'] ?? 0);
    $winnerId  = (int)($_POST['winner_id'] ?? 0);

    if (!$auctionId) {
        die('❌ Auction ID missing');
    }

    if (!$winnerId) {
        die('❌ Winner not selected');
    }

    try {
        $pdo->beginTransaction();

        // Get highest bid for auction
        $stmt = $pdo->prepare("
            SELECT bid_amount
            FROM bids
            WHERE auction_id = ?
            ORDER BY bid_amount DESC
            LIMIT 1
        ");
        $stmt->execute([$auctionId]);
        $finalPrice = $stmt->fetchColumn();

        if (!$finalPrice) {
            throw new RuntimeException('No bids found for this auction.');
        }

        // Mark auction as sold
        $stmt = $pdo->prepare("
            UPDATE auctions SET
                is_sold = 1,
                status = 'closed',
                sold_to_user_id = ?,
                sold_price = ?,
                final_price = ?,
                sold_at = NOW(),
                sold_date = CURDATE()
            WHERE id = ?
        ");
        $stmt->execute([
            $winnerId,
            $finalPrice,
            $finalPrice,
            $auctionId
        ]);

        $pdo->commit();

        $_SESSION['message'] = '✅ Auction marked as SOLD successfully.';
        header("Location: edit_auction.php?id={$auctionId}");
        exit;

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();

        echo "<pre style='color:red'>";
        echo "❌ DATABASE ERROR\n\n";
        echo htmlspecialchars($e->getMessage());
        echo "</pre>";
        exit;
    }
}


// --------------------------------------------------
// DELETE AUCTION
// --------------------------------------------------
if ($action === 'delete') {
    header('Content-Type: application/json');
    $auction_id = (int)($_POST['auction_id'] ?? 0);

    if (!$auction_id) {
        echo json_encode(['success' => false, 'message' => 'Invalid Auction ID.']);
        exit;
    }

    try {
        $pdo->beginTransaction();

        // 1. Get and delete gallery images files
        $stmt = $pdo->prepare("SELECT image_url FROM auction_gallery WHERE auction_id = ?");
        $stmt->execute([$auction_id]);
        $gallery_images = $stmt->fetchAll(PDO::FETCH_COLUMN);

        foreach ($gallery_images as $image_path) {
            if ($image_path && file_exists($image_path)) {
                unlink($image_path);
            }
        }

        // 2. Delete from auction_gallery table
        $stmt = $pdo->prepare("DELETE FROM auction_gallery WHERE auction_id = ?");
        $stmt->execute([$auction_id]);
        
        // 3. Delete bids for the auction
        $stmt = $pdo->prepare("DELETE FROM bids WHERE auction_id = ?");
        $stmt->execute([$auction_id]);
        
        // 4. Delete win notifications for the auction
        $stmt = $pdo->prepare("DELETE FROM user_win_notifications WHERE auction_id = ?");
        $stmt->execute([$auction_id]);

        // 5. Get and delete main auction image file
        $stmt = $pdo->prepare("SELECT image_url FROM auctions WHERE id = ?");
        $stmt->execute([$auction_id]);
        $main_image = $stmt->fetchColumn();

        if ($main_image && file_exists($main_image)) {
            unlink($main_image);
        }

        // 6. Delete the auction itself
        $stmt = $pdo->prepare("DELETE FROM auctions WHERE id = ?");
        $stmt->execute([$auction_id]);

        $pdo->commit();

        echo json_encode(['success' => true, 'message' => 'Auction and all associated data deleted successfully.']);
        exit;

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Deletion Error: " . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'A database error occurred during deletion.']);
        exit;
    }
}

// --------------------------------------------------
// RESET BIDS FOR A SINGLE AUCTION (back to start price, no bidders)
// --------------------------------------------------
if ($action === 'reset_bids') {
    header('Content-Type: application/json');
    $auction_id = (int)($_POST['auction_id'] ?? 0);

    if (!$auction_id) {
        echo json_encode(['success' => false, 'message' => 'Invalid Auction ID.']);
        exit;
    }

    try {
        $stmt = $pdo->prepare("DELETE FROM bids WHERE auction_id = ?");
        $stmt->execute([$auction_id]);
        echo json_encode(['success' => true, 'message' => 'All bids removed - the vehicle is back to its starting price.']);
        exit;
    } catch (Throwable $e) {
        error_log('Reset bids error: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'A database error occurred while resetting bids.']);
        exit;
    }
}

// --------------------------------------------------
// RESET BIDS FOR EVERY (UNSOLD) AUCTION AT ONCE
// --------------------------------------------------
if ($action === 'reset_all_bids') {
    header('Content-Type: application/json');

    try {
        $stmt = $pdo->prepare("
            DELETE b FROM bids b
            JOIN auctions a ON a.id = b.auction_id
            WHERE a.is_sold = 0
        ");
        $stmt->execute();
        echo json_encode(['success' => true, 'message' => 'All bids removed from unsold vehicles - every one is back to its starting price.']);
        exit;
    } catch (Throwable $e) {
        error_log('Reset all bids error: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'A database error occurred while resetting bids.']);
        exit;
    }
}

// --------------------------------------------------
// USER MANAGEMENT (admin dashboard Users tab)
// --------------------------------------------------
if ($action === 'delete_user' || $action === 'update_user_status') {
    header('Content-Type: application/json');

    $userId = (int)($_POST['user_id'] ?? 0);
    if (!$userId) {
        echo json_encode(['success' => false, 'message' => 'Invalid user ID.']);
        exit;
    }

    // Never let an admin act on their own account
    if ($userId === (int)$_SESSION['user_id']) {
        echo json_encode(['success' => false, 'message' => 'You cannot modify your own account here.']);
        exit;
    }

    try {
        $stmt = $pdo->prepare("SELECT id, full_name, role FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $target = $stmt->fetch();

        if (!$target) {
            echo json_encode(['success' => false, 'message' => 'User not found.']);
            exit;
        }
        if ($target['role'] === 'admin') {
            echo json_encode(['success' => false, 'message' => 'Administrator accounts cannot be modified here.']);
            exit;
        }

        // ---------- ACTIVATE / MOVE TO INACTIVE / SUSPEND ----------
        if ($action === 'update_user_status') {
            $status = $_POST['status'] ?? '';
            if (!in_array($status, ['active', 'inactive', 'suspended'], true)) {
                echo json_encode(['success' => false, 'message' => 'Invalid status.']);
                exit;
            }

            $pdo->prepare("UPDATE users SET status = ? WHERE id = ?")->execute([$status, $userId]);
            $word = match ($status) {
                'active'    => 'moved to Active',
                'inactive'  => 'moved to the Inactive list',
                'suspended' => 'suspended',
            };
            echo json_encode(['success' => true, 'message' => "{$target['full_name']} has been {$word}."]);
            exit;
        }

        // ---------- DELETE ----------
        $pdo->beginTransaction();

        // Detach references that have no cascade rule
        $pdo->prepare("UPDATE auctions SET sold_to_user_id = NULL WHERE sold_to_user_id = ?")->execute([$userId]);

        // Clean up dependent rows (ignore tables that may not exist on older installs)
        foreach ([
            'user_win_notifications', 'bank_detail_requests',
            'user_meta', 'user_views', 'auction_views',
        ] as $table) {
            try {
                $pdo->prepare("DELETE FROM `$table` WHERE user_id = ?")->execute([$userId]);
            } catch (Throwable $inner) {
                error_log("delete_user: skipped $table — " . $inner->getMessage());
            }
        }

        // bids.user_id is ON DELETE CASCADE, so bids go with the user
        $del = $pdo->prepare("DELETE FROM users WHERE id = ?");
        $del->execute([$userId]);

        $pdo->commit();

        if ($del->rowCount() === 0) {
            echo json_encode(['success' => false, 'message' => 'User could not be deleted.']);
            exit;
        }

        echo json_encode(['success' => true, 'message' => "{$target['full_name']} has been deleted, along with their bid history."]);
        exit;

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('User management error: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'A database error occurred: ' . $e->getMessage()]);
        exit;
    }
}

// --------------------------------------------------
// BULK USER STATUS (move many users between segments)
// --------------------------------------------------
if ($action === 'bulk_user_status') {
    header('Content-Type: application/json');

    $status = $_POST['status'] ?? '';
    if (!in_array($status, ['active', 'inactive', 'suspended'], true)) {
        echo json_encode(['success' => false, 'message' => 'Invalid status.']);
        exit;
    }

    $rawIds = $_POST['ids'] ?? [];
    if (!is_array($rawIds)) $rawIds = explode(',', (string)$rawIds);
    $ids = array_values(array_unique(array_filter(array_map('intval', $rawIds))));

    // Never touch your own account or other admins
    $ids = array_diff($ids, [(int)$_SESSION['user_id']]);
    if (empty($ids)) {
        echo json_encode(['success' => false, 'message' => 'No users selected.']);
        exit;
    }

    try {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("UPDATE users SET status = ? WHERE id IN ($ph) AND role <> 'admin'");
        $stmt->execute(array_merge([$status], $ids));

        $label = match ($status) {
            'active'    => 'Active',
            'inactive'  => 'the Inactive list',
            'suspended' => 'Suspended',
        };
        echo json_encode(['success' => true, 'message' => $stmt->rowCount() . " user(s) moved to $label (admins skipped)."]);
    } catch (Throwable $e) {
        error_log('bulk_user_status: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'A database error occurred.']);
    }
    exit;
}

// --------------------------------------------------
// BULK ACTIONS (multi-select from admin dashboard)
// --------------------------------------------------
if (in_array($action, ['bulk_delete', 'bulk_mark_sold', 'bulk_set_times', 'bulk_set_status', 'bulk_reset_bids'], true)) {
    header('Content-Type: application/json');

    // Collect + sanitise the selected IDs (accepts ids[] array or CSV string)
    $rawIds = $_POST['ids'] ?? [];
    if (!is_array($rawIds)) {
        $rawIds = explode(',', (string)$rawIds);
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', $rawIds))));

    if (empty($ids)) {
        echo json_encode(['success' => false, 'message' => 'No vehicles selected.']);
        exit;
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));

    try {
        // ---------- BULK DELETE ----------
        if ($action === 'bulk_delete') {
            $pdo->beginTransaction();

            // Gather image file paths (main + gallery) to remove after commit
            $imgStmt = $pdo->prepare("SELECT image_url FROM auctions WHERE id IN ($placeholders)");
            $imgStmt->execute($ids);
            $files = array_filter($imgStmt->fetchAll(PDO::FETCH_COLUMN));

            $galStmt = $pdo->prepare("SELECT image_url FROM auction_gallery WHERE auction_id IN ($placeholders)");
            $galStmt->execute($ids);
            $files = array_merge($files, array_filter($galStmt->fetchAll(PDO::FETCH_COLUMN)));

            $pdo->prepare("DELETE FROM auction_gallery WHERE auction_id IN ($placeholders)")->execute($ids);
            $pdo->prepare("DELETE FROM bids WHERE auction_id IN ($placeholders)")->execute($ids);
            $pdo->prepare("DELETE FROM user_win_notifications WHERE auction_id IN ($placeholders)")->execute($ids);

            $delStmt = $pdo->prepare("DELETE FROM auctions WHERE id IN ($placeholders)");
            $delStmt->execute($ids);
            $count = $delStmt->rowCount();

            $pdo->commit();

            // Remove image files off-transaction (best effort)
            foreach ($files as $f) {
                if ($f && file_exists($f)) {
                    @unlink($f);
                }
            }

            echo json_encode(['success' => true, 'message' => "$count vehicle(s) deleted, along with their bids and images."]);
            exit;
        }

        // ---------- BULK MARK AS SOLD ----------
        if ($action === 'bulk_mark_sold') {
            $pdo->beginTransaction();
            $count = 0;

            foreach ($ids as $id) {
                // Highest bid + winning bidder for this auction
                $b = $pdo->prepare("
                    SELECT bid_amount, user_id
                    FROM bids
                    WHERE auction_id = ?
                    ORDER BY bid_amount DESC
                    LIMIT 1
                ");
                $b->execute([$id]);
                $top = $b->fetch();

                if ($top) {
                    $finalPrice = $top['bid_amount'];
                    $winnerId   = $top['user_id'];
                } else {
                    // No bids — fall back to the start price, no winner recorded
                    $sp = $pdo->prepare("SELECT start_price FROM auctions WHERE id = ?");
                    $sp->execute([$id]);
                    $finalPrice = $sp->fetchColumn() ?: 0;
                    $winnerId   = null;
                }

                $u = $pdo->prepare("
                    UPDATE auctions SET
                        is_sold = 1,
                        status = 'closed',
                        sold_to_user_id = ?,
                        sold_price = ?,
                        final_price = ?,
                        sold_at = NOW(),
                        sold_date = CURDATE()
                    WHERE id = ?
                ");
                $u->execute([$winnerId, $finalPrice, $finalPrice, $id]);
                $count += $u->rowCount();
            }

            $pdo->commit();
            echo json_encode(['success' => true, 'message' => "$count vehicle(s) added to Sold Vehicles."]);
            exit;
        }

        // ---------- BULK SET TIMES ----------
        if ($action === 'bulk_set_times') {
            $start = $_POST['start_time'] ?? '';
            $end   = $_POST['end_time'] ?? '';

            if ($start === '' || $end === '') {
                echo json_encode(['success' => false, 'message' => 'Both start and end time are required.']);
                exit;
            }

            $startSql = date('Y-m-d H:i:s', strtotime($start));
            $endSql   = date('Y-m-d H:i:s', strtotime($end));

            if (strtotime($endSql) <= strtotime($startSql)) {
                echo json_encode(['success' => false, 'message' => 'End time must be after start time.']);
                exit;
            }

            // Recompute status from "now" (unsold vehicles only)
            $now = time();
            if ($now < strtotime($startSql)) {
                $status = 'upcoming';
            } elseif ($now < strtotime($endSql)) {
                $status = 'active';
            } else {
                $status = 'closed';
            }

            $u = $pdo->prepare("
                UPDATE auctions
                SET start_time = ?, end_time = ?, status = ?
                WHERE id IN ($placeholders) AND is_sold = 0
            ");
            $u->execute(array_merge([$startSql, $endSql, $status], $ids));

            echo json_encode(['success' => true, 'message' => $u->rowCount() . " vehicle(s) updated (sold vehicles were skipped)."]);
            exit;
        }

        // ---------- BULK SET STATUS ----------
        if ($action === 'bulk_set_status') {
            $status = $_POST['status'] ?? '';
            if (!in_array($status, ['active', 'upcoming', 'closed'], true)) {
                echo json_encode(['success' => false, 'message' => 'Invalid status.']);
                exit;
            }

            $u = $pdo->prepare("UPDATE auctions SET status = ? WHERE id IN ($placeholders) AND is_sold = 0");
            $u->execute(array_merge([$status], $ids));

            echo json_encode(['success' => true, 'message' => $u->rowCount() . " vehicle(s) set to " . ucfirst($status) . " (sold vehicles were skipped)."]);
            exit;
        }

        // ---------- BULK RESET BIDS ----------
        if ($action === 'bulk_reset_bids') {
            $stmt = $pdo->prepare("DELETE FROM bids WHERE auction_id IN ($placeholders)");
            $stmt->execute($ids);

            echo json_encode(['success' => true, 'message' => $stmt->rowCount() . " bid(s) removed - the selected vehicle(s) are back to their starting price."]);
            exit;
        }

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Bulk action error: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'A database error occurred during the bulk action.']);
        exit;
    }
}

// --------------------------------------------------
// CREATE / UPDATE AUCTION
// --------------------------------------------------
if ($action === 'create' || $action === 'update') {

    $auction_id    = (int)($_POST['auction_id'] ?? 0);
    $make_id       = getMakeId($pdo, $_POST['make'] ?? '');
    $item_name     = trim($_POST['item_name'] ?? '');
    $description   = trim($_POST['description'] ?? '');
    $start_price   = (float)($_POST['start_price'] ?? 0);
    $min_increment = (float)($_POST['min_increment'] ?? 500);

    $year         = $_POST['year'] !== '' ? (int)$_POST['year'] : null;
    $mileage      = $_POST['mileage'] !== '' ? (int)$_POST['mileage'] : null;
    $fuel_type    = $_POST['fuel_type'] ?: null;
    $transmission = $_POST['transmission'] ?: null;
    $color        = trim($_POST['color'] ?? '');

    // Leave truly empty when the admin didn't set a date - "no time limit" /
    // "Upcoming with no date yet" both rely on this being a real NULL, not a
    // fabricated NOW()/+25-days value.
    $start_time = $_POST['start_time'] !== ''
        ? date('Y-m-d H:i:s', strtotime($_POST['start_time']))
        : null;

    $end_time = $_POST['end_time'] !== ''
        ? date('Y-m-d H:i:s', strtotime($_POST['end_time']))
        : null;

    $status_input = $_POST['status'] ?? '';

    if ($item_name === '' || $description === '' || $start_price <= 0) {
        $_SESSION['error'] = 'Required fields missing.';
        header("Location: manage_auction.php" . ($auction_id ? "?id=$auction_id" : ""));
        exit;
    }

    try {
        $pdo->beginTransaction();

        // 🔑 IMPORTANT: do NOT override sold auctions
        if ($auction_id) {
            $stmt = $pdo->prepare("SELECT is_sold FROM auctions WHERE id = ?");
            $stmt->execute([$auction_id]);
            $is_sold = (int)$stmt->fetchColumn();
        } else {
            $is_sold = 0;
        }

        if ($is_sold) {
            $status = 'closed';
        } elseif (in_array($status_input, ['active', 'upcoming', 'closed'], true)) {
            // Trust the admin's explicit choice - this is what makes
            // "Upcoming" stick even with no start/end date set.
            $status = $status_input;
        } else {
            // Legacy/automatic fallback for callers that don't send a status
            $now = new DateTime();
            if ($start_time && $now < new DateTime($start_time)) {
                $status = 'upcoming';
            } elseif ($end_time && $now >= new DateTime($end_time)) {
                $status = 'closed';
            } else {
                $status = 'active';
            }
        }

        $image_url = isset($_FILES['image'])
            ? uploadImage($_FILES['image'], 'auction')
            : null;

        if ($auction_id) {

            $sql = "
                UPDATE auctions SET
                    make_id = ?, item_name = ?, description = ?,
                    start_price = ?, min_increment = ?,
                    year = ?, mileage = ?, fuel_type = ?, transmission = ?, color = ?,
                    status = ?, start_time = ?, end_time = ?
            ";

            $params = [
                $make_id, $item_name, $description,
                $start_price, $min_increment,
                $year, $mileage, $fuel_type, $transmission, $color,
                $status, $start_time, $end_time
            ];

            if ($image_url) {
                $sql .= ", image_url = ?";
                $params[] = $image_url;
            }

            $sql .= " WHERE id = ?";
            $params[] = $auction_id;

            $pdo->prepare($sql)->execute($params);
            $current_id = $auction_id;

        } else {

            $pdo->prepare("
                INSERT INTO auctions (
                    make_id, item_name, description, start_price, min_increment,
                    year, mileage, fuel_type, transmission, color,
                    status, start_time, end_time, image_url, is_sold
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)
            ")->execute([
                $make_id, $item_name, $description, $start_price, $min_increment,
                $year, $mileage, $fuel_type, $transmission, $color,
                $status, $start_time, $end_time, $image_url
            ]);

            $current_id = (int)$pdo->lastInsertId();
        }

        $pdo->commit();

        // Handle gallery images
        if (isset($_FILES['gallery']) && is_array($_FILES['gallery']['name'])) {
            $gallery_files = $_FILES['gallery'];
            // Re-format the crazy $_FILES array for easier iteration
            $files_to_process = [];
            foreach ($gallery_files['name'] as $key => $name) {
                if ($gallery_files['error'][$key] === UPLOAD_ERR_OK) {
                    $files_to_process[] = [
                        'name' => $name,
                        'type' => $gallery_files['type'][$key],
                        'tmp_name' => $gallery_files['tmp_name'][$key],
                        'error' => $gallery_files['error'][$key],
                        'size' => $gallery_files['size'][$key],
                    ];
                }
            }

            foreach ($files_to_process as $file) {
                $gallery_image_url = uploadImage($file, 'gallery_' . $current_id);
                if ($gallery_image_url) {
                    try {
                        $stmt = $pdo->prepare("INSERT INTO auction_gallery (auction_id, image_url) VALUES (?, ?)");
                        $stmt->execute([$current_id, $gallery_image_url]);
                    } catch (PDOException $e) {
                        error_log("Gallery image insert failed for auction $current_id: " . $e->getMessage());
                    }
                }
            }
        }

        $_SESSION['message'] = 'Auction saved successfully.';
        header("Location: edit_auction.php?id=$current_id");
        exit;

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log($e->getMessage());
        $_SESSION['error'] = 'Failed to save auction.';
        header("Location: manage_auction.php");
        exit;
    }
}

// --------------------------------------------------
$_SESSION['error'] = 'Invalid action.';
header('Location: admin_dashboard.php');
exit;
