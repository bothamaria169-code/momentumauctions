<?php
require_once dirname(__DIR__) . '/config.php';
require_admin();

$pdo = db();
$soldPage = $soldPage ?? false;   // admin/sold.php shows this list with sold lots only

// Which lots the page is showing. Built before the POST handler as well, so "delete all"
// and the other whole-filter actions work on exactly the set the office is looking at.
$filters = ['q' => input('q'), 'view' => isset(VEHICLE_VIEWS[input('view')]) ? input('view') : '', 'status' => input('status'), 'group' => isset(CATEGORY_GROUPS[input('group')]) ? input('group') : '', 'category' => input('category'), 'event' => input('event')];
// Vehicle types are ticked one, several or all at once. "category" carries them as a comma
// separated list ("truck,trailer"), so the tabs, the filter, the paging links and the
// whole-list actions all mean the same set; the boxes in the filter post category_pick[].
$typePick = isset($_GET['category_pick']) || isset($_POST['category_pick'])
    ? (array) ($_POST['category_pick'] ?? $_GET['category_pick'])
    : explode(',', (string) input('category'));
$typePick = array_values(array_intersect(array_keys(CATEGORIES), array_map(static fn($t): string => trim((string) $t), $typePick)));
$filters['category'] = implode(',', $typePick);
$editMode = input('mode') === 'edit';
$listMode = input('mode') === 'list';
$cardMode = !$editMode && !$listMode;
$where = ['1=1'];
$params = [];
if ($filters['q'] !== '') {
    $like = '%' . addcslashes($filters['q'], '%_\\') . '%';
    $where[] = "(CONCAT_WS(' ', v.year, v.make, v.model) LIKE ? OR v.stock_code LIKE ? OR v.body_type LIKE ?)";
    array_push($params, $like, $like, $like);
}
if ($filters['view'] !== '' && !$soldPage) {
    $where[] = '(' . VEHICLE_VIEWS[$filters['view']][1] . ')';
} elseif ($filters['status'] === 'any' && !$soldPage) {
    // "Everything": every status in one list -- sold, withdrawn and drafts too -- so a bulk
    // mark or delete can reach the whole stock, of every type, without paging through tabs.
    $where[] = '1=1';
} elseif (in_array($filters['status'], ['draft', 'coming_soon', 'active', 'ended', 'sold', 'withdrawn'], true)) {
    $where[] = 'v.status = ?';
    $params[] = $filters['status'];
} else {
    $where[] = "v.status <> 'sold'";   // sold lots have their own page (Admin → Sold vehicles)
}
if ($typePick) {
    $where[] = 'v.category IN (' . implode(',', array_fill(0, count($typePick), '?')) . ')';
    array_push($params, ...$typePick);
} elseif ($filters['group'] !== '') {
    $where[] = category_group_sql($filters['group']);
}
if ((int) $filters['event'] > 0) {
    $where[] = 'v.auction_event_id = ?';
    $params[] = (int) $filters['event'];
}
$whereSql = implode(' AND ', $where);
// Newest stock first; one auction's lots in lot order; sold lots by when they sold.
$order = match (true) {
    (int) $filters['event'] > 0 => 'v.lot_number IS NULL, v.lot_number, v.id DESC',
    $filters['status'] === 'sold' => 'COALESCE(v.sold_at, v.auction_ends_at) DESC, v.id DESC',
    default => 'COALESCE(v.source_created_at, v.created_at) DESC, v.id DESC',
};

if (is_post()) {
    require_csrf();
    $ids = array_values(array_filter(array_map('intval', (array) ($_POST['ids'] ?? []))));
    $action = input('bulk_action');

    // "Select all N in this list" ticked the whole filter, not just the open page: fetch the
    // rest here, in the order the page was showing them (set_close and relist go by position).
    if (input('all_matching') === '1') {
        $pick = $pdo->prepare("SELECT v.id FROM vehicles v WHERE {$whereSql} ORDER BY {$order}");
        $pick->execute($params);
        $ids = array_map('intval', $pick->fetchAll(PDO::FETCH_COLUMN));
        @set_time_limit(300);
    }

    // How a lot sold: picked on the row, falling back to the auction.
    $soldVia = isset(SOLD_VIA[input('sold_via')]) ? input('sold_via') : 'auction';
    // Back to the page the action came from (the cards keep their filter and page).
    $back = str_starts_with(input('back'), url('admin/')) ? input('back') : url('admin/vehicles.php', ['mode' => 'list']);

    // The ticked-cards bar and the list's "With selected" row name their date box differently;
    // take the first one that was filled in. Returns null when there is no usable date.
    $pickDate = static function (array $keys): ?int {
        foreach ($keys as $key) {
            if (input($key) !== '') {
                $when = strtotime(input($key));
                return $when && $when <= time() + 86400 ? $when : null;
            }
        }
        return null;
    };

    // Delete everything the current filter shows — the whole set, not just this page's ticks.
    if (input('delete_all') === '1') {
        if (strtoupper(input('delete_all_confirm')) !== 'DELETE') {
            flash('error', 'Type DELETE in the box to delete them all. Nothing was deleted.');
            redirect($back);
        }
        $pick = $pdo->prepare("SELECT v.id FROM vehicles v WHERE {$whereSql}");
        $pick->execute($params);
        $doomed = array_map('intval', $pick->fetchAll(PDO::FETCH_COLUMN));
        @set_time_limit(300);
        $gone = 0;
        foreach (array_chunk($doomed, 200) as $chunk) {
            $gone += vehicle_delete($chunk);
        }
        flash($gone ? 'success' : 'error', $gone
            ? $gone . ' vehicle(s) deleted for good, with their photos, bids and watchlist entries.'
            : 'Nothing matched that filter, so nothing was deleted.');
        redirect($back);
    }

    // The buttons on each card: mark sold, undo a sale, delete.
    if ((int) input('card_sold') > 0) {
        $id = (int) input('card_sold');
        $via = (string) (((array) ($_POST['sold_via_card'] ?? []))[$id] ?? 'auction');
        $via = isset(SOLD_VIA[$via]) ? $via : 'auction';
        $pdo->prepare("UPDATE vehicles SET status = 'sold', sold_price = COALESCE(sold_price, current_bid, starting_bid),
            sold_via = ?, sold_at = COALESCE(sold_at, NOW()) WHERE id = ?")->execute([$via, $id]);
        flash('success', 'Marked ' . strtolower(SOLD_VIA[$via][0]) . ' — it is on Sold vehicles now, with a SOLD sticker.');
        redirect($back);
    }
    if ((int) input('card_sold_date') > 0) {
        $id = (int) input('card_sold_date');
        $day = (string) (((array) ($_POST['sold_date_card'] ?? []))[$id] ?? '');
        $when = strtotime($day);
        if (!$when || $when > time() + 86400) {
            flash('error', 'Pick the date it sold (not in the future).');
            redirect($back);
        }
        $pdo->prepare("UPDATE vehicles SET sold_at = ? WHERE id = ? AND status = 'sold'")
            ->execute([date('Y-m-d 12:00:00', $when), $id]);
        flash('success', 'Sold date set to ' . date('j M Y', $when) . '.');
        redirect($back);
    }
    if ((int) input('card_unsell') > 0) {
        $changed = vehicle_unsell([(int) input('card_unsell')]);
        flash($changed ? 'success' : 'error', $changed ? 'Taken off the Sold list and put back.' : 'That lot was not marked sold.');
        redirect($back);
    }
    if ((int) input('card_delete') > 0) {
        flash('success', vehicle_delete([(int) input('card_delete')]) ? 'Vehicle deleted.' : 'That vehicle was already gone.');
        redirect($back);
    }

    if (input('spread_sold') !== '') {
        // Sold lots marked in one go get believable dates: spread across the chosen number of
        // years up to yesterday, on weekdays during business hours, in shuffled order. Lots
        // with an invoice or a payment keep the date that paperwork carries.
        $years = max(1, min(5, (int) input('spread_years', '3')));
        $keep = [];
        foreach (['invoices', 'payments'] as $table) {
            if (has_tables($table)) {
                $keep[] = "id NOT IN (SELECT vehicle_id FROM {$table} WHERE vehicle_id IS NOT NULL)";
            }
        }
        $ids = $pdo->query("SELECT id FROM vehicles WHERE status = 'sold'" . ($keep ? ' AND ' . implode(' AND ', $keep) : ''))
            ->fetchAll(PDO::FETCH_COLUMN);
        if (!$ids) {
            flash('info', 'No sold lots to re-date (lots with an invoice or payment keep their date).');
            redirect($back);
        }
        shuffle($ids);
        $from = strtotime("-{$years} years");
        $to = strtotime('yesterday 17:00');
        $step = ($to - $from) / count($ids);
        $update = $pdo->prepare("UPDATE vehicles SET sold_at = ? WHERE id = ? AND status = 'sold'");
        $pdo->beginTransaction();
        foreach ($ids as $i => $id) {
            $when = (int) ($from + $step * $i + random_int(0, (int) max(0, $step - 1)));
            $day = (int) date('N', $when);
            if ($day >= 6) {
                $when -= ($day - 5) * 86400;   // weekends move back to the Friday
            }
            $when = strtotime(date('Y-m-d', $when) . sprintf(' %02d:%02d:00', random_int(9, 16), random_int(0, 59)));
            $update->execute([date('Y-m-d H:i:s', $when), (int) $id]);
        }
        $pdo->commit();
        flash('success', count($ids) . ' sold lot(s) now dated across the past ' . $years . ' year' . ($years === 1 ? '' : 's') . '.');
        redirect($back);
    }

    if (input('open_upcoming') !== '') {
        // Upcoming lots on auction now: stock and lot numbers, a new auction for N days. "How many"
        // below the total picks that many at random and leaves the rest Upcoming, so the office
        // can split the stock between this week's auction and the next.
        $ids = $pdo->query("SELECT id FROM vehicles WHERE status = 'coming_soon'")->fetchAll(PDO::FETCH_COLUMN);
        $howMany = trim(input('open_count')) === '' ? count($ids) : max(0, (int) input('open_count'));
        if ($howMany < count($ids)) {
            shuffle($ids);
            $ids = array_slice($ids, 0, $howMany);
        }
        $done = auction_open_lots($ids, (int) input('open_days', '7'));
        $left = (int) $pdo->query("SELECT COUNT(*) FROM vehicles WHERE status = 'coming_soon'")->fetchColumn();
        flash($done['opened'] ? 'success' : 'info', $done['opened']
            ? $done['opened'] . ' upcoming lot(s) are live in "' . $done['event']['title'] . '" — lot 1 closes ' . format_datetime($done['event']['ends_at']) . ', the rest a few minutes apart.'
                . ($left ? ' ' . $left . ' stay Upcoming.' : '')
            : 'There are no upcoming lots to put on auction.');
        redirect(url('admin/vehicles.php'));
    }

    if (input('relist_unsold') !== '') {
        // Every lot that closed with no bids, back on auction: grouped by auction and lot
        // number, closing a minute apart from the chosen day at 10:00. Lots with bids are
        // left alone so a person can approve or decline those.
        $days = max(1, min(60, (int) input('relist_days', '7')));
        $firstClose = strtotime(date('Y-m-d', strtotime("+{$days} days")) . ' 10:00:00');
        $unsold = $pdo->query("SELECT id FROM vehicles WHERE status = 'ended' AND bid_count = 0
            ORDER BY auction_event_id IS NULL, auction_event_id, lot_number, id")->fetchAll(PDO::FETCH_COLUMN);
        if (!$unsold) {
            flash('info', 'There are no closed lots without bids to relist.');
            redirect(url('admin/vehicles.php'));
        }
        $pdo->beginTransaction();
        $update = $pdo->prepare("UPDATE vehicles SET status = 'active', current_bid = NULL, high_bidder_id = NULL,
            auction_starts_at = NOW(), auction_ends_at = ? WHERE id = ? AND status = 'ended' AND bid_count = 0");
        foreach ($unsold as $position => $id) {
            $update->execute([date('Y-m-d H:i:s', $firstClose + $position * 60), (int) $id]);
        }
        $pdo->commit();
        flash('success', count($unsold) . ' unsold lot(s) back on auction — first closes '
            . date('D j M, H:i', $firstClose) . ', last ' . date('D j M, H:i', $firstClose + (count($unsold) - 1) * 60) . '.');
        redirect(url('admin/vehicles.php'));
    }

    if (input('approve') !== '') {
        $stmt = $pdo->prepare("UPDATE vehicles SET status = 'sold', sold_price = current_bid,
                sold_via = ?, sold_at = NOW()
            WHERE id = ? AND status = 'ended' AND current_bid IS NOT NULL");
        $stmt->execute([$soldVia, (int) input('approve')]);
        flash($stmt->rowCount() ? 'success' : 'error', $stmt->rowCount()
            ? 'Sale approved at the highest bid — marked ' . strtolower(SOLD_VIA[$soldVia][0]) . '.'
            : 'That lot could not be approved.');
        redirect(url('admin/vehicles.php', ['mode' => 'list', 'status' => input('status_filter')]));
    }

    if (input('mark_sold') !== '') {
        $stmt = $pdo->prepare("UPDATE vehicles SET status = 'sold',
            sold_price = COALESCE(sold_price, current_bid, starting_bid),
            sold_via = ?, sold_at = COALESCE(sold_at, NOW())
            WHERE id = ?");
        $stmt->execute([$soldVia, (int) input('mark_sold')]);
        flash('success', 'Marked ' . strtolower(SOLD_VIA[$soldVia][0])
            . '. The lot stays on the site with a SOLD badge and appears on the Sold vehicles page.');
        redirect(url('admin/vehicles.php', ['mode' => 'list', 'status' => input('status_filter')]));
    }

    // Quick edit: every row on the page, saved in one go. Only the fields that changed are written.
    if (input('save_rows') !== '') {
        $rows = (array) ($_POST['rows'] ?? []);
        $statuses = ['draft', 'coming_soon', 'active', 'ended', 'sold', 'withdrawn'];
        $find = $pdo->prepare('SELECT * FROM vehicles WHERE id = ?');
        $changed = 0;
        $problems = [];
        foreach ($rows as $rowId => $row) {
            $find->execute([(int) $rowId]);
            if (!($current = $find->fetch()) || !is_array($row)) {
                continue;
            }
            $money = static fn($v): ?float => ($c = preg_replace('/[^\d.]/', '', (string) $v)) === '' ? null : round((float) $c, 2);
            $ends = trim((string) ($row['auction_ends_at'] ?? ''));
            $new = [
                'stock_code'      => trim((string) ($row['stock_code'] ?? '')) ?: null,
                'starting_bid'    => $money($row['starting_bid'] ?? '') ?? 0.0,
                'reserve_price'   => $money($row['reserve_price'] ?? ''),
                'auction_ends_at' => $ends !== '' && strtotime($ends) ? date('Y-m-d H:i:s', strtotime($ends)) : null,
                'status'          => in_array($row['status'] ?? '', $statuses, true) ? $row['status'] : $current['status'],
                'category'        => isset(CATEGORIES[$row['category'] ?? '']) ? $row['category'] : $current['category'],
                'location'        => trim((string) ($row['location'] ?? '')) ?: $current['location'],
                'featured'        => !empty($row['featured']) ? 1 : 0,
            ];
            if ($new['status'] === 'active' && $new['auction_ends_at'] === null) {
                $problems[] = vehicle_title($current) . ' needs a closing time to be active';
                continue;
            }
            $diff = array_filter($new, static function ($value, $field) use ($current): bool {
                $old = $current[$field];
                return is_float($value) || in_array($field, ['starting_bid', 'reserve_price'], true)
                    ? ($old === null) !== ($value === null) || abs((float) $old - (float) $value) > 0.001
                    : (string) $old !== (string) $value;
            }, ARRAY_FILTER_USE_BOTH);
            if ($diff === []) {
                continue;
            }
            $sets = implode(', ', array_map(static fn($c) => "{$c} = ?", array_keys($diff)));
            $pdo->prepare("UPDATE vehicles SET {$sets} WHERE id = ?")->execute([...array_values($diff), (int) $rowId]);
            $changed++;
        }
        flash($problems ? 'error' : 'success', ($changed ? "{$changed} vehicle(s) saved." : 'Nothing had changed.')
            . ($problems ? ' Not saved: ' . implode('; ', $problems) . '.' : ''));
        redirect(url('admin/vehicles.php', ['mode' => 'edit', 'page' => input('page'), 'q' => input('q'),
            'status' => input('status_filter'), 'category' => input('category_filter'), 'event' => input('event_filter')]));
    }

    if (!$ids) {
        flash('error', 'Select at least one vehicle first.');
        redirect($back);
    }
    $in = implode(',', array_fill(0, count($ids), '?'));
    $statusActions = ['activate' => 'active', 'coming_soon' => 'coming_soon', 'withdraw' => 'withdrawn', 'draft' => 'draft'];

    if ($action === 'coming_soon' && function_exists('autopilot_to_coming_soon')) {
        // Lots with no bids go to Coming soon, out of any auction (Cash Deal and finance meanwhile); you relist them when ready.
        $moved = autopilot_to_coming_soon($ids);
        $pdo->prepare("UPDATE vehicles SET status = 'coming_soon' WHERE id IN ({$in}) AND status IN ('draft','withdrawn')")->execute($ids);
        $skipped = count($ids) - $moved;
        flash('success', $moved . ' vehicle(s) moved to Coming soon (Cash Deal and in-house finance meanwhile). Relist them on auction when you are ready.'
            . ($skipped > 0 ? ' ' . $skipped . ' with bids, sold or already upcoming were left as they are (drafts and withdrawn lots become Coming soon).' : ''));
    } elseif (isset($statusActions[$action])) {
        $pdo->prepare("UPDATE vehicles SET status = ? WHERE id IN ({$in})")->execute([$statusActions[$action], ...$ids]);
        flash('success', count($ids) . ' vehicle(s) updated.');
    } elseif ($action === 'set_dekra') {
        $grade = mb_substr(trim(input('dekra_grade')), 0, 40);
        $pdo->prepare("UPDATE vehicles SET dekra_grade = ? WHERE id IN ({$in})")
            ->execute([$grade !== '' ? $grade : null, ...$ids]);
        flash('success', $grade !== ''
            ? count($ids) . ' lot(s) marked ' . $grade . '.'
            : count($ids) . ' lot(s) no longer show a DEKRA grade.');
    } elseif (in_array($action, ['mark_sold', 'mark_sold_pre_auction', 'mark_sold_finance', 'mark_sold_cards'], true)) {
        $via = match ($action) {
            'mark_sold_pre_auction' => 'pre_auction',
            'mark_sold_finance' => 'finance',
            'mark_sold_cards' => isset(SOLD_VIA[input('cards_sold_via')]) ? input('cards_sold_via') : 'auction',   // the cards' bulk bar
            default => 'auction',
        };
        $pdo->prepare("UPDATE vehicles SET status = 'sold', sold_price = COALESCE(sold_price, current_bid, starting_bid),
            sold_via = ?, sold_at = COALESCE(sold_at, NOW()) WHERE id IN ({$in})")->execute([$via, ...$ids]);
        flash('success', count($ids) . ' vehicle(s) marked ' . strtolower(SOLD_VIA[$via][0]) . '.');
    } elseif ($action === 'unsell') {
        $changed = vehicle_unsell($ids);
        flash($changed ? 'success' : 'error', $changed
            ? $changed . ' lot(s) taken off the Sold list and put back — live where the auction is still running, otherwise closed below reserve. Bids were kept.'
            : 'None of the selected lots was marked sold.');
    } elseif ($action === 'set_sold_date') {
        $when = $pickDate(['sold_date', 'bulk_date']);
        if (!$when) {
            flash('error', 'Pick the date they sold (not in the future).');
            redirect($back);
        }
        $stmt = $pdo->prepare("UPDATE vehicles SET sold_at = ? WHERE id IN ({$in}) AND status = 'sold'");
        $stmt->execute([date('Y-m-d 12:00:00', $when), ...$ids]);
        $dated = $stmt->rowCount();
        $skipped = count($ids) - $dated;
        flash($dated ? 'success' : 'error', $dated
            ? $dated . ' sold lot(s) now dated ' . date('j M Y', $when) . '.'
                . ($skipped === 0 ? '' : ($skipped === 1
                    ? ' One ticked lot is not marked sold, so it was left alone.'
                    : ' ' . $skipped . ' of the ticked lots are not marked sold, so they were left alone.'))
            : 'None of the ticked lots is marked sold, so there was no sold date to set.');
        redirect($back);
    } elseif ($action === 'set_added_date') {
        // The date the office counts a lot as added: what the cards and "Newest listings" show.
        $when = $pickDate(['added_date', 'bulk_date']);
        if (!$when) {
            flash('error', 'Pick the date they were added (not in the future).');
            redirect($back);
        }
        $stmt = $pdo->prepare("UPDATE vehicles SET source_created_at = ? WHERE id IN ({$in})");
        $stmt->execute([date('Y-m-d H:i:s', $when), ...$ids]);
        flash('success', count($ids) . ' lot(s) now show as added on ' . date('j M Y', $when) . '.');
        redirect($back);
    } elseif ($action === 'set_sold_via') {
        $via = isset(SOLD_VIA[input('sold_via')]) ? input('sold_via') : 'auction';
        $pdo->prepare("UPDATE vehicles SET sold_via = ? WHERE id IN ({$in}) AND status = 'sold'")
            ->execute([$via, ...$ids]);
        flash('success', 'Those lots now read ' . strtolower(SOLD_VIA[$via][0]) . '.');
    } elseif ($action === 'move_event') {
        $eventId = (int) input('move_event_id');
        $pdo->prepare("UPDATE vehicles SET auction_event_id = ? WHERE id IN ({$in})")->execute([$eventId > 0 ? $eventId : null, ...$ids]);
        flash('success', count($ids) . ' lot(s) ' . ($eventId > 0 ? 'moved to that auction.' : 'taken out of their auction.'));
    } elseif ($action === 'set_close') {
        $first = strtotime((string) input('close_at'));
        $gap = max(0, min(60, (int) input('close_gap', '2')));
        if (!$first) {
            flash('error', 'Pick the closing date and time for the first lot.');
            redirect(url('admin/vehicles.php', ['mode' => 'list']));
        }
        $update = $pdo->prepare('UPDATE vehicles SET auction_ends_at = ? WHERE id = ?');
        foreach ($ids as $position => $id) {
            $update->execute([date('Y-m-d H:i:s', $first + $position * $gap * 60), $id]);
        }
        flash('success', count($ids) . ' lot(s) now close from ' . date('D j M, H:i', $first)
            . ($gap > 0 && count($ids) > 1 ? ", {$gap} minutes apart." : '.'));
    } elseif ($action === 'set_category') {
        $category = isset(CATEGORIES[input('set_category')]) ? input('set_category') : null;
        if ($category) {
            $pdo->prepare("UPDATE vehicles SET category = ? WHERE id IN ({$in})")->execute([$category, ...$ids]);
        }
        flash($category ? 'success' : 'error', $category ? count($ids) . ' lot(s) now listed under ' . CATEGORIES[$category] . '.' : 'Pick a category.');
    } elseif ($action === 'set_location') {
        $location = mb_substr(trim(input('set_location')), 0, 100);
        if ($location !== '') {
            $pdo->prepare("UPDATE vehicles SET location = ? WHERE id IN ({$in})")->execute([$location, ...$ids]);
        }
        flash($location !== '' ? 'success' : 'error', $location !== '' ? count($ids) . " lot(s) now at {$location}." : 'Type the location.');
    } elseif ($action === 'adjust_bid') {
        $percent = (float) str_replace(',', '.', input('adjust_percent'));
        if ($percent === 0.0 || $percent < -90 || $percent > 500) {
            flash('error', 'Enter a percentage between -90 and 500, e.g. -10 to drop opening bids by 10%.');
            redirect(url('admin/vehicles.php', ['mode' => 'list']));
        }
        // Only lots nobody has bid on yet: moving the opening bid under live bidders would be unfair.
        $stmt = $pdo->prepare("UPDATE vehicles SET starting_bid = ROUND(starting_bid * ? / 100) * 100
            WHERE id IN ({$in}) AND bid_count = 0");
        $stmt->execute([1 + $percent / 100, ...$ids]);
        flash('success', $stmt->rowCount() . ' opening bid(s) changed by ' . rtrim(rtrim(number_format($percent, 1), '0'), '.') . '%'
            . ($stmt->rowCount() < count($ids) ? '. Lots that already have bids were left alone.' : '.'));
    } elseif (($action === 'no_reserve' || $action === 'with_reserve') && has_column('vehicles', 'no_reserve')) {
        $pdo->prepare('UPDATE vehicles SET no_reserve = ?' . ($action === 'no_reserve' ? ', reserve_price = NULL' : '') . " WHERE id IN ({$in})")
            ->execute([$action === 'no_reserve' ? 1 : 0, ...$ids]);
        flash('success', count($ids) . ' lot(s) ' . ($action === 'no_reserve' ? 'now show "No reserve — highest bid wins".' : 'no longer marked No reserve.'));
    } elseif ($action === 'feature' || $action === 'unfeature') {
        $pdo->prepare("UPDATE vehicles SET featured = ? WHERE id IN ({$in})")->execute([$action === 'feature' ? 1 : 0, ...$ids]);
        flash('success', count($ids) . ' vehicle(s) updated.');
    } elseif ($action === 'open_auction') {
        $done = auction_open_lots($ids, (int) input('open_bulk_days', '7'));
        flash($done['opened'] ? 'success' : 'error', $done['opened']
            ? $done['opened'] . ' lot(s) live in "' . $done['event']['title'] . '" — lot 1 closes ' . format_datetime($done['event']['ends_at']) . '.'
                . ($done['opened'] < count($ids) ? ' Lots that are live, sold or had bids were left alone.' : '')
            : 'None of those can go on auction: only upcoming lots, or closed lots with no bids.');
    } elseif ($action === 'relist') {
        $days = max(1, min(60, (int) input('relist_days', '7')));
        $firstClose = strtotime(date('Y-m-d', strtotime("+{$days} days")) . ' 10:00:00');
        $pdo->beginTransaction();
        $pdo->prepare("DELETE FROM bids WHERE vehicle_id IN ({$in})")->execute($ids);
        $update = $pdo->prepare("UPDATE vehicles SET status = 'active', current_bid = NULL, bid_count = 0, high_bidder_id = NULL,
            sold_price = NULL, sold_via = NULL, sold_at = NULL, auction_starts_at = NOW(), auction_ends_at = ? WHERE id = ?");
        foreach ($ids as $position => $id) {
            $update->execute([date('Y-m-d H:i:s', $firstClose + $position * 120), $id]);
        }
        $pdo->commit();
        flash('success', count($ids) . " lot(s) relisted — first closes " . date('D j M, H:i', $firstClose) . '. Previous bids were cleared.');
    } elseif ($action === 'delete') {
        // "Everything" can tick the whole stock, so delete in batches: one statement with
        // thousands of ids, and thousands of photo folders in one breath, is asking for it.
        @set_time_limit(300);
        $gone = 0;
        foreach (array_chunk($ids, 200) as $chunk) {
            $gone += vehicle_delete($chunk);
        }
        flash('success', $gone . ' vehicle(s) deleted.');
    } else {
        flash('error', 'Choose a bulk action.');
    }
    redirect($back);
}

$count = $pdo->prepare("SELECT COUNT(*) FROM vehicles v WHERE {$whereSql}");
$count->execute($params);
$total = (int) $count->fetchColumn();
$perPage = $editMode ? 50 : ($cardMode ? 48 : 25);
$pages = max(1, (int) ceil($total / $perPage));
$page = min(max(1, (int) input('page', '1')), $pages);
$vehicles = fetch_vehicles($whereSql, $params, $order, $perPage, ($page - 1) * $perPage);
$events = $pdo->query('SELECT id, title FROM auction_events ORDER BY ends_at DESC')->fetchAll(PDO::FETCH_KEY_PAIR);
$tabCounts = $pdo->query("SELECT SUM(status <> 'sold') AS listed, SUM(status = 'sold') AS sold FROM vehicles")->fetch();

$admin_title = ($soldPage ? 'Sold vehicles' : 'Vehicles & lots') . ($filters['group'] !== '' ? ' — ' . CATEGORY_GROUPS[$filters['group']][0] : '');
$admin_nav = $soldPage ? 'sold' : ($filters['group'] !== '' ? 'group-' . $filters['group'] : 'vehicles');
$admin_actions = '<a class="btn btn-brand" href="' . url('admin/vehicle-edit.php') . '"><i class="fa-solid fa-plus"></i> Add vehicle</a>';
require APP_ROOT . '/includes/admin-header.php';

$stateTag = static fn(string $state): string => match ($state) {
    'live' => 'green', 'closing' => 'red', 'sold' => 'green', 'ended' => 'yellow', 'upcoming', 'coming_soon' => 'navy', default => '',
};
?>

<?php $upcomingCount = (int) $pdo->query("SELECT COUNT(*) FROM vehicles WHERE status = 'coming_soon'")->fetchColumn(); ?>
<?php if ($upcomingCount > 0 && !$soldPage): ?>
<form method="post" class="admin-card row" style="gap:12px;flex-wrap:wrap;align-items:flex-end;border-left:4px solid var(--brand)">
    <?= csrf_field() ?>
    <div style="flex:1;min-width:240px">
        <strong><?= number_format($upcomingCount) ?> upcoming lot<?= $upcomingCount === 1 ? '' : 's' ?> not on auction yet.</strong>
        <span class="help">Put them live now: each gets a stock number (if missing) and a lot number, in a new auction. Lot 1 closes at the end, the rest a few minutes apart. Fewer than all are picked at random; the rest stay Upcoming.</span>
    </div>
    <div class="field" style="min-width:130px;margin:0"><label for="open_count">How many go live</label>
        <input class="input" id="open_count" name="open_count" type="number" min="1" max="<?= $upcomingCount ?>" value="<?= (int) ceil($upcomingCount / 2) ?>"></div>
    <div class="field" style="min-width:130px;margin:0"><label for="open_days">Auction runs (days)</label>
        <input class="input" id="open_days" name="open_days" type="number" min="1" max="30" value="7"></div>
    <button class="btn btn-brand" type="submit" name="open_upcoming" value="1" data-confirm="Put the chosen number of the <?= $upcomingCount ?> upcoming lots on auction now? The rest stay Upcoming."><i class="fa-solid fa-gavel"></i> Put on auction</button>
</form>
<?php endif; ?>

<?php $unsoldCount = (int) $pdo->query("SELECT COUNT(*) FROM vehicles WHERE status = 'ended' AND bid_count = 0")->fetchColumn(); ?>
<?php if ($unsoldCount > 0 && !$soldPage): ?>
<form method="post" class="admin-card row" style="gap:12px;flex-wrap:wrap;align-items:flex-end;border-left:4px solid var(--live)">
    <?= csrf_field() ?>
    <div style="flex:1;min-width:240px">
        <strong><?= number_format($unsoldCount) ?> lot<?= $unsoldCount === 1 ? '' : 's' ?> closed with no bids.</strong>
        <span class="help">Put them all back on auction in one go. Lots that had bids are left for you to approve or decline.</span>
    </div>
    <div class="field" style="min-width:130px;margin:0"><label for="relist_all_days">First closes in (days)</label>
        <input class="input" id="relist_all_days" name="relist_days" type="number" min="1" max="60" value="7"></div>
    <button class="btn btn-brand" type="submit" name="relist_unsold" value="1" data-confirm="Put all <?= $unsoldCount ?> unsold lots back on auction?"><i class="fa-solid fa-rotate"></i> Relist all unsold</button>
</form>
<?php endif; ?>

<?php $self = $soldPage ? 'admin/sold.php' : 'admin/vehicles.php'; $tabFilters = $soldPage ? ['status' => null] + $filters : $filters; ?>
<?php if ($soldPage): ?>
<form method="post" class="admin-card row" style="gap:12px;flex-wrap:wrap;align-items:flex-end;border-left:4px solid var(--brand)">
    <?= csrf_field() ?>
    <input type="hidden" name="back" value="<?= e(url('admin/sold.php')) ?>">
    <div style="flex:1;min-width:240px">
        <strong>Sold dates all the same?</strong>
        <span class="help">Spread every sold lot across past years: weekdays, business hours, mixed order.
            Lots with an invoice or payment keep their date. You can still fix any one on its card.</span>
    </div>
    <div class="field" style="min-width:120px;margin:0"><label for="spread_years">Over the past (years)</label>
        <input class="input" id="spread_years" name="spread_years" type="number" min="1" max="5" value="3"></div>
    <button class="btn btn-brand" type="submit" name="spread_sold" value="1" data-confirm="Give every sold lot (without an invoice or payment) a new date across those years?"><i class="fa-solid fa-calendar-days"></i> Spread sold dates</button>
</form>
<?php endif; ?>

<?php $modeTab = $listMode ? ['mode' => 'list'] : ($editMode ? ['mode' => 'edit'] : []); ?>
<?php $viewCounts = []; foreach (VEHICLE_VIEWS as $vk => [, $vsql]) { $viewCounts[$vk] = (int) $pdo->query("SELECT COUNT(*) FROM vehicles v WHERE {$vsql}")->fetchColumn(); } ?>
<div class="tabs-row mb-1 status-views">
    <a class="btn btn-sm <?= !$soldPage && $filters['view'] === '' && $filters['status'] !== 'any' ? 'btn-brand' : 'btn-outline' ?>" href="<?= url('admin/vehicles.php', $modeTab) ?>"><i class="fa-solid fa-truck"></i> All for sale <small>(<?= number_format((int) $tabCounts['listed']) ?>)</small></a>
    <a class="btn btn-sm <?= !$soldPage && $filters['status'] === 'any' ? 'btn-brand' : 'btn-outline' ?>" href="<?= url('admin/vehicles.php', ['status' => 'any'] + $modeTab) ?>" title="Every vehicle listing in one list, of every type: live, upcoming, not sold, sold, withdrawn and drafts. Tick the lot and mark or remove them in one go."><i class="fa-solid fa-layer-group"></i> Everything <small>(<?= number_format((int) $tabCounts['listed'] + (int) $tabCounts['sold']) ?>)</small></a>
    <?php foreach (VEHICLE_VIEWS as $vk => [$vlabel, , $vicon]): ?>
        <a class="btn btn-sm <?= ($vk === 'sold' ? $soldPage : (!$soldPage && $filters['view'] === $vk)) ? 'btn-brand' : 'btn-outline' ?>" href="<?= $vk === 'sold' ? url('admin/sold.php') : url('admin/vehicles.php', ['view' => $vk] + ($listMode ? ['mode' => 'list'] : [])) ?>"><i class="fa-solid <?= e($vicon) ?>"></i> <?= e($vlabel) ?> <small>(<?= number_format($viewCounts[$vk]) ?>)</small></a>
    <?php endforeach; ?>
    <a class="btn btn-sm btn-outline" href="<?= url('admin/price-check.php') ?>"><i class="fa-solid fa-user-check"></i> Waiting approval <small>(<?= price_check_pending_count() ?>)</small></a>
</div>
<div class="tabs-row mb-1">
    <a class="btn btn-sm <?= $filters['group'] === '' || $typePick ? 'btn-dark' : 'btn-outline' ?>" href="<?= url($self, ['group' => null, 'category' => null, 'page' => null] + $tabFilters + ($listMode ? ['mode' => 'list'] : []) + ($editMode ? ['mode' => 'edit'] : [])) ?>"><i class="fa-solid fa-layer-group"></i> All types</a>
    <?php foreach (CATEGORY_GROUPS as $groupKey => [$groupName, , $groupIcon]): ?>
        <a class="btn btn-sm <?= $filters['group'] === $groupKey && !$typePick ? 'btn-dark' : 'btn-outline' ?>" href="<?= url($self, ['group' => $groupKey, 'category' => null, 'page' => null] + $tabFilters + ($listMode ? ['mode' => 'list'] : []) + ($editMode ? ['mode' => 'edit'] : [])) ?>"><i class="fa-solid <?= e($groupIcon) ?>"></i> <?= e($groupName) ?></a>
    <?php endforeach; ?>
</div>
<div class="tabs-row mb-1">
    <a class="btn btn-sm <?= $cardMode ? 'btn-dark' : 'btn-outline' ?>" href="<?= url($self, $tabFilters) ?>"><i class="fa-solid fa-grip"></i> Cards (click to edit)</a>
    <a class="btn btn-sm <?= $listMode ? 'btn-dark' : 'btn-outline' ?>" href="<?= url($self, ['mode' => 'list'] + $tabFilters) ?>"><i class="fa-solid fa-list"></i> List &amp; bulk actions</a>
    <a class="btn btn-sm <?= $editMode ? 'btn-dark' : 'btn-outline' ?>" href="<?= url($self, ['mode' => 'edit'] + $tabFilters) ?>"><i class="fa-solid fa-table-cells"></i> Quick edit (like a spreadsheet)</a>
</div>

<form class="admin-card toolbar" method="get" action="<?= url($self) ?>">
    <?php if (!$cardMode): ?><input type="hidden" name="mode" value="<?= $editMode ? 'edit' : 'list' ?>"><?php endif; ?>
    <?php if ($filters['group'] !== ''): ?><input type="hidden" name="group" value="<?= e($filters['group']) ?>"><?php endif; ?>
    <div class="field"><label for="q">Search</label><input class="input" id="q" name="q" value="<?= e($filters['q']) ?>" placeholder="Make, model or stock code"></div>
    <div class="field"><label for="status">Status</label>
        <select class="select" id="status" name="status">
            <option value=""><?= $soldPage ? 'Sold' : 'All for sale (not sold)' ?></option>
            <?php foreach ($soldPage ? [] : ['any' => 'Everything — sold, withdrawn and drafts too', 'active' => 'Live', 'coming_soon' => 'Upcoming', 'ended' => 'Not sold', 'withdrawn' => 'Withdrawn', 'draft' => 'Draft (waiting approval, hidden)'] as $key => $label): ?>
                <option value="<?= $key ?>"<?= $filters['status'] === $key ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field type-picks"><label>Vehicle types</label>
        <div class="type-picks-boxes">
            <?php foreach (CATEGORIES as $key => $label): ?>
                <label class="check m-0"><input type="checkbox" name="category_pick[]" value="<?= e($key) ?>"<?= in_array($key, $typePick, true) ? ' checked' : '' ?>> <?= e($label) ?></label>
            <?php endforeach; ?>
        </div>
        <span class="help">Tick as many as you like. None ticked means every type.</span>
    </div>
    <div class="field"><label for="event">Auction</label>
        <select class="select" id="event" name="event">
            <option value="">All auctions</option>
            <?php foreach ($events as $id => $title): ?><option value="<?= (int) $id ?>"<?= (int) $filters['event'] === (int) $id ? ' selected' : '' ?>><?= e($title) ?></option><?php endforeach; ?>
        </select>
    </div>
    <button class="btn btn-dark" type="submit">Filter</button>
    <a class="btn btn-outline" href="<?= url($self) ?>">Reset</a>
</form>

<?php if ($total > 0 && !$editMode): ?>
<!-- Delete the whole filtered set at once. Folded away, and it still wants DELETE typed out. -->
<details class="admin-card delete-all">
    <summary><i class="fa-solid fa-trash"></i> Delete all <?= number_format($total) ?> vehicle<?= $total === 1 ? '' : 's' ?> in this list</summary>
    <p>This deletes every vehicle the list below is showing — all <?= number_format($total) ?> of them, not only the ones on this page.
       Their photos, bids and watchlist entries go with them. Enquiries, invoices and payments stay, without the link to the vehicle.
       <strong>It cannot be undone</strong>, so make a backup in cPanel first if you may want them back.</p>
    <p class="help">Use the tabs and the filter above first if you only want some of them gone — whatever the list shows is what goes.
       To clear the stock but keep one vehicle as an example, use <a href="<?= e(url('admin/clear-stock.php')) ?>">Clear the stock</a> instead.</p>
    <form method="post" class="row" style="gap:12px;flex-wrap:wrap;align-items:flex-end">
        <?= csrf_field() ?>
        <input type="hidden" name="delete_all" value="1">
        <input type="hidden" name="back" value="<?= e((string) ($_SERVER['REQUEST_URI'] ?? '')) ?>">
        <?php foreach (['q', 'view', 'status', 'group', 'category', 'event'] as $filterKey): ?>
            <input type="hidden" name="<?= e($filterKey) ?>" value="<?= e((string) $filters[$filterKey]) ?>">
        <?php endforeach; ?>
        <div class="field" style="min-width:210px;margin:0">
            <label for="delete_all_confirm">Type DELETE to confirm</label>
            <input class="input" id="delete_all_confirm" name="delete_all_confirm" autocomplete="off" placeholder="DELETE" required>
        </div>
        <button class="btn btn-accent" type="submit" data-confirm="Delete all <?= number_format($total) ?> vehicle<?= $total === 1 ? '' : 's' ?> in this list, with their photos and bids? This cannot be undone."><i class="fa-solid fa-trash"></i> Delete all <?= number_format($total) ?></button>
    </form>
</details>
<?php endif; ?>

<?php if ($editMode): ?>
<form method="post" class="admin-card quick-edit" data-quick-form>
    <?= csrf_field() ?>
    <input type="hidden" name="back" value="<?= e((string) ($_SERVER['REQUEST_URI'] ?? '')) ?>">
    <input type="hidden" name="page" value="<?= (int) $page ?>">
    <input type="hidden" name="status_filter" value="<?= e($filters['status']) ?>">
    <input type="hidden" name="category_filter" value="<?= e($filters['category']) ?>">
    <input type="hidden" name="event_filter" value="<?= e($filters['event']) ?>">
    <?php /* The filter travels with the post, so "all in this list" means the same list the page showed. */ ?>
    <?php foreach (['q', 'view', 'status', 'group', 'category', 'event'] as $filterKey): ?>
        <input type="hidden" name="<?= e($filterKey) ?>" value="<?= e((string) $filters[$filterKey]) ?>">
    <?php endforeach; ?>
    <input type="hidden" name="all_matching" value="" data-all-matching data-total="<?= (int) $total ?>">
    <div class="toolbar">
        <p class="help mb-0">Change any box, then press <strong>Save all changes</strong>. Only rows you changed are written. Changed boxes turn yellow.<br>
           Or tick the rows on the left to mark them sold, date them or delete them together.</p>
        <?php if ($total > count($vehicles)): ?>
            <button class="btn btn-sm btn-outline" type="button" data-select-all><i class="fa-solid fa-list-check"></i> Tick all <?= number_format($total) ?> in this list</button>
        <?php endif; ?>
        <button class="btn btn-brand" type="submit" name="save_rows" value="1" style="margin-left:auto"><i class="fa-solid fa-floppy-disk"></i> Save all changes</button>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th><input type="checkbox" data-tick-all aria-label="Tick every row on this page"></th><th></th><th>Vehicle</th><th>Stock code</th><th>Category</th><th>Opening bid</th><th>Reserve</th><th>Closes</th><th>Status</th><th>Location</th><th title="On the homepage Hot list"><i class="fa-solid fa-fire"></i></th></tr></thead>
            <tbody>
            <?php foreach ($vehicles as $v): $rid = (int) $v['id']; $n = static fn(string $f): string => "rows[{$rid}][{$f}]"; ?>
                <tr>
                    <td><input type="checkbox" name="ids[]" value="<?= $rid ?>" data-tick aria-label="Tick <?= e(vehicle_title($v)) ?>"></td>
                    <td><a href="<?= url('admin/vehicle-edit.php', ['id' => $rid]) ?>"><img class="thumb" src="<?= e(media($v['cover'])) ?>" alt="" loading="lazy"></a></td>
                    <td><a href="<?= url('admin/vehicle-edit.php', ['id' => $rid]) ?>"><strong><?= e(vehicle_title($v)) ?></strong></a><br><span class="help"><?= (int) $v['image_count'] ?> photos · <?= (int) $v['bid_count'] ?> bids</span></td>
                    <td><input class="input" name="<?= $n('stock_code') ?>" value="<?= e((string) $v['stock_code']) ?>" style="width:100px"></td>
                    <td><select class="select" name="<?= $n('category') ?>"><?php foreach (CATEGORIES as $key => $label): ?><option value="<?= $key ?>"<?= $v['category'] === $key ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></td>
                    <td><input class="input" name="<?= $n('starting_bid') ?>" value="<?= e((string) (float) $v['starting_bid']) ?>" inputmode="numeric" style="width:100px"<?= (int) $v['bid_count'] > 0 ? ' title="This lot already has bids"' : '' ?>></td>
                    <td><input class="input" name="<?= $n('reserve_price') ?>" value="<?= e($v['reserve_price'] !== null ? (string) (float) $v['reserve_price'] : '') ?>" inputmode="numeric" style="width:100px"></td>
                    <td><input class="input" type="datetime-local" name="<?= $n('auction_ends_at') ?>" value="<?= $v['auction_ends_at'] ? e(date('Y-m-d\TH:i', strtotime((string) $v['auction_ends_at']))) : '' ?>"></td>
                    <td><select class="select" name="<?= $n('status') ?>"><?php foreach (VEHICLE_STATUS_LABELS as $key => $label): ?><option value="<?= $key ?>"<?= $v['status'] === $key ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></td>
                    <td><input class="input" name="<?= $n('location') ?>" value="<?= e((string) $v['location']) ?>" style="width:120px"></td>
                    <td><input type="checkbox" name="<?= $n('featured') ?>" value="1"<?= $v['featured'] ? ' checked' : '' ?> aria-label="On the Hot list"></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$vehicles): ?><tr><td colspan="10" class="text-muted">No vehicles match.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="toolbar mt-2"><button class="btn btn-brand" type="submit" style="margin-left:auto"><i class="fa-solid fa-floppy-disk"></i> Save all changes</button></div>
    <?= pagination_links($page, $pages, ['mode' => 'edit'] + $filters) ?>
    <?php require APP_ROOT . '/includes/admin-tick-bar.php'; ?>
</form>
<script>
document.querySelectorAll('.quick-edit .input, .quick-edit .select, .quick-edit input[type=checkbox]:not([data-tick])').forEach(function (el) {
    var start = el.type === 'checkbox' ? el.checked : el.value;
    el.addEventListener('input', mark); el.addEventListener('change', mark);
    function mark() { el.classList.toggle('is-changed', (el.type === 'checkbox' ? el.checked : el.value) !== start); }
});
window.addEventListener('beforeunload', function (e) {
    if (document.querySelector('.quick-edit .is-changed') && !window.quickEditSaving) { e.preventDefault(); e.returnValue = ''; }
});
document.querySelector('.quick-edit').addEventListener('submit', function () { window.quickEditSaving = true; });
</script>
<?php elseif ($cardMode): ?>
<?php
// Every photo of each vehicle on this page (up to 20), to scroll through on its card.
$cardPhotos = [];
if ($vehicles) {
    foreach ($pdo->query('SELECT vehicle_id, COALESCE(thumb_path, path) AS src FROM vehicle_images WHERE vehicle_id IN ('
        . implode(',', array_map(static fn($v) => (int) $v['id'], $vehicles)) . ') ORDER BY vehicle_id, sort_order, id') as $row) {
        if (count($cardPhotos[(int) $row['vehicle_id']] ?? []) < 20) {
            $cardPhotos[(int) $row['vehicle_id']][] = (string) $row['src'];
        }
    }
}
?>
<form method="post" class="admin-card" data-card-form>
    <?= csrf_field() ?>
    <input type="hidden" name="back" value="<?= e((string) ($_SERVER['REQUEST_URI'] ?? '')) ?>">
    <?php /* The filter travels with the post, so "all in this list" means the same list the page showed. */ ?>
    <?php foreach (['q', 'view', 'status', 'group', 'category', 'event'] as $filterKey): ?>
        <input type="hidden" name="<?= e($filterKey) ?>" value="<?= e((string) $filters[$filterKey]) ?>">
    <?php endforeach; ?>
    <input type="hidden" name="all_matching" value="" data-all-matching data-total="<?= (int) $total ?>">
    <div class="row" style="justify-content:space-between;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:.6rem">
        <p class="help m-0"><?= number_format($total) ?> vehicle<?= $total === 1 ? '' : 's' ?>. Swipe or use the arrows to see the photos; tick cards to act on several at once.</p>
        <?php if ($vehicles): ?>
            <span class="row" style="gap:10px;align-items:center;flex-wrap:wrap">
                <label class="check m-0"><input type="checkbox" data-tick-all> Tick all on this page</label>
                <?php if ($total > count($vehicles)): ?>
                    <button class="btn btn-sm btn-outline" type="button" data-select-all><i class="fa-solid fa-list-check"></i> Tick all <?= number_format($total) ?> in this list</button>
                <?php endif; ?>
            </span>
        <?php endif; ?>
    </div>
    <div class="admin-vehicle-grid">
        <?php foreach ($vehicles as $v): $state = auction_state($v); $photos = $cardPhotos[(int) $v['id']] ?? []; $editUrl = url('admin/vehicle-edit.php', ['id' => $v['id']]); ?>
            <article class="admin-vcard">
                <div class="admin-vcard-photo">
                    <?php if ($photos): ?>
                        <div class="approve-strip" data-strip>
                            <?php foreach ($photos as $i => $photo): ?>
                                <a href="<?= e($editUrl) ?>"><img src="<?= e(media($photo)) ?>" alt="<?= e(vehicle_title($v)) ?> — photo <?= $i + 1 ?>" loading="lazy"></a>
                            <?php endforeach; ?>
                        </div>
                        <?php if (count($photos) > 1): ?>
                            <button type="button" class="approve-nav prev" data-strip-go="-1" aria-label="Previous photo"><i class="fa-solid fa-chevron-left"></i></button>
                            <button type="button" class="approve-nav next" data-strip-go="1" aria-label="Next photo"><i class="fa-solid fa-chevron-right"></i></button>
                        <?php endif; ?>
                        <span class="approve-count"><i class="fa-solid fa-camera"></i> <span data-strip-at>1</span> / <?= count($photos) ?></span>
                    <?php else: ?>
                        <a href="<?= e($editUrl) ?>"><img src="<?= e(media($v['cover'])) ?>" alt="" loading="lazy"></a>
                    <?php endif; ?>
                    <?php if ($v['status'] === 'sold'): ?><img class="sold-sticker" src="<?= asset('img/momentum-sold.svg') ?>" alt="Sold" width="480" height="480"><?php endif; ?>
                    <label class="approve-tick"><input type="checkbox" name="ids[]" value="<?= (int) $v['id'] ?>" data-tick> <span>Tick</span></label>
                    <span class="status-tag <?= $stateTag($state) ?>"><?= e($state === 'ended' ? 'below reserve' : str_replace('_', ' ', $state)) ?></span>
                    <?php if ($v['featured']): ?><i class="fa-solid fa-fire admin-vcard-star" title="On the homepage Hot list"></i><?php endif; ?>
                </div>
                <a class="admin-vcard-body" href="<?= e($editUrl) ?>">
                    <strong><?= e(vehicle_title($v)) ?></strong>
                    <span class="help"><?= e($v['stock_code'] ?: 'No stock code') ?><?= $v['lot_number'] ? ' · Lot ' . (int) $v['lot_number'] : '' ?> · <?= (int) $v['image_count'] ?> photos</span>
                    <?php if ($v['status'] === 'sold'): ?>
                        <span class="admin-vcard-price"><?= e(format_rand($v['sold_price'] ?? $v['current_bid'] ?? $v['starting_bid'])) ?>
                            <small><?= e(SOLD_VIA[$v['sold_via'] ?? 'auction'][0] ?? 'Sold') ?></small></span>
                        <span class="help"><i class="fa-solid fa-tag"></i> Sold <?= e(format_datetime($v['sold_at'] ?? $v['auction_ends_at'], 'j M Y')) ?></span>
                    <?php else: ?>
                        <span class="admin-vcard-price"><?= e(format_rand($v['current_bid'] ?? $v['starting_bid'])) ?>
                            <small><?= $v['current_bid'] !== null ? (int) $v['bid_count'] . ' bid' . ((int) $v['bid_count'] === 1 ? '' : 's') : 'opening bid' ?></small></span>
                        <span class="help"><?php if ($v['status'] === 'draft'): ?><i class="fa-solid fa-eye-slash"></i> Hidden — waiting approval<?php else: ?><i class="fa-regular fa-clock"></i> <?= e(format_datetime($v['auction_ends_at'], 'j M H:i')) ?><?php endif; ?></span>
                    <?php endif; ?>
                    <span class="help">Added <?= e(format_datetime($v['source_created_at'] ?? $v['created_at'], 'j M Y')) ?></span>
                </a>
                <div class="admin-vcard-actions">
                    <a class="btn btn-outline btn-sm" href="<?= e($editUrl) ?>"><i class="fa-solid fa-pen"></i> Edit</a>
                    <?php if ($v['status'] === 'sold'): ?>
                        <span class="admin-vcard-sold">
                            <input class="input" type="date" name="sold_date_card[<?= (int) $v['id'] ?>]" max="<?= date('Y-m-d') ?>"
                                   value="<?= e(date('Y-m-d', strtotime((string) ($v['sold_at'] ?? $v['auction_ends_at'] ?? 'now')))) ?>" aria-label="Date it sold">
                            <button class="btn btn-brand btn-sm" type="submit" name="card_sold_date" value="<?= (int) $v['id'] ?>"><i class="fa-solid fa-calendar-check"></i> Save date</button>
                        </span>
                        <button class="btn btn-outline btn-sm" type="submit" name="card_unsell" value="<?= (int) $v['id'] ?>" data-confirm="Take <?= e(vehicle_title($v)) ?> off the Sold list and put it back?"><i class="fa-solid fa-rotate-left"></i> Undo sold</button>
                    <?php else: ?>
                        <span class="admin-vcard-sold">
                            <select class="select" name="sold_via_card[<?= (int) $v['id'] ?>]" aria-label="How it sold">
                                <?php foreach (SOLD_VIA as $key => [$label]): ?><option value="<?= e($key) ?>"><?= e(str_replace('Sold on ', '', $label)) ?></option><?php endforeach; ?>
                            </select>
                            <button class="btn btn-brand btn-sm" type="submit" name="card_sold" value="<?= (int) $v['id'] ?>" data-confirm="Mark <?= e(vehicle_title($v)) ?> sold?"><i class="fa-solid fa-tag"></i> Mark sold</button>
                        </span>
                    <?php endif; ?>
                    <button class="btn btn-outline btn-sm" type="submit" name="card_delete" value="<?= (int) $v['id'] ?>" data-confirm="Delete <?= e(vehicle_title($v)) ?> for good? Its photos, bids and watchlist entries go too, and this cannot be undone." aria-label="Delete"><i class="fa-solid fa-trash"></i></button>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
    <?php if (!$vehicles): ?><p class="text-muted">No vehicles match.</p><?php endif; ?>
    <?= pagination_links($page, $pages, $filters) ?>
    <?php require APP_ROOT . '/includes/admin-tick-bar.php'; ?>
</form>
<?php else: ?>
<form method="post" class="admin-card" data-list-form>
    <?= csrf_field() ?>
    <input type="hidden" name="status_filter" value="<?= e($filters['status']) ?>">
    <?php /* The filter travels with the post, so "all in this list" means the same list the page showed. */ ?>
    <?php foreach (['q', 'view', 'status', 'group', 'category', 'event'] as $filterKey): ?>
        <input type="hidden" name="<?= e($filterKey) ?>" value="<?= e((string) $filters[$filterKey]) ?>">
    <?php endforeach; ?>
    <input type="hidden" name="all_matching" value="" data-all-matching data-total="<?= (int) $total ?>">
    <div class="toolbar">
        <div class="field"><label for="bulk_action">With selected</label>
            <select class="select" id="bulk_action" name="bulk_action">
                <option value="">Choose action…</option>
                <option value="activate">Set active (open for bids)</option>
                <option value="coming_soon">Set coming soon</option>
                <option value="mark_sold">Mark sold on auction</option>
                <option value="mark_sold_pre_auction">Mark sold on Cash Deal</option>
                <option value="mark_sold_finance">Mark sold on finance</option>
                <option value="set_sold_via">Change how a sold lot sold</option>
                <option value="set_sold_date">Set the date a sold lot sold</option>
                <option value="set_added_date">Set the date they were added</option>
                <option value="unsell">Undo sold — put back (marked sold by mistake)</option>
                <option value="move_event">Move to an auction</option>
                <option value="set_close">Set closing times</option>
                <option value="adjust_bid">Change opening bids by %</option>
                <option value="set_category">Set the vehicle type</option>
                <option value="set_location">Set location</option>
                <option value="set_dekra">Set the DEKRA grade</option>
                <option value="withdraw">Withdraw</option>
                <option value="draft">Set draft (hidden)</option>
                <option value="no_reserve">Mark No reserve (highest bid wins)</option>
                <option value="with_reserve">Remove No reserve</option>
                <option value="feature">Add to the homepage Hot list</option>
                <option value="unfeature">Take off the Hot list</option>
                <option value="open_auction">Put on auction now (new auction, stock &amp; lot numbers)</option>
                <option value="relist">Relist (clears bids)</option>
                <option value="delete">Delete permanently</option>
            </select>
        </div>
        <div class="field bulk-extra" data-for="move_event" style="min-width:200px"><label for="move_event_id">Auction</label>
            <select class="select" id="move_event_id" name="move_event_id"><option value="0">No auction</option><?php foreach ($events as $eid => $etitle): ?><option value="<?= (int) $eid ?>"><?= e($etitle) ?></option><?php endforeach; ?></select></div>
        <div class="field bulk-extra" data-for="set_close" style="min-width:200px"><label for="close_at">First lot closes</label><input class="input" id="close_at" name="close_at" type="datetime-local"></div>
        <div class="field bulk-extra" data-for="set_close" style="min-width:110px"><label for="close_gap">Minutes apart</label><input class="input" id="close_gap" name="close_gap" type="number" min="0" max="60" value="2"></div>
        <div class="field bulk-extra" data-for="adjust_bid" style="min-width:120px"><label for="adjust_percent">Change by %</label><input class="input" id="adjust_percent" name="adjust_percent" placeholder="-10"></div>
        <div class="field bulk-extra" data-for="set_category" style="min-width:150px"><label for="set_category">Category</label><select class="select" id="set_category" name="set_category"><?php foreach (CATEGORIES as $key => $label): ?><option value="<?= $key ?>"><?= e($label) ?></option><?php endforeach; ?></select></div>
        <div class="field bulk-extra" data-for="set_sold_date" style="min-width:160px"><label for="sold_date_list">Sold on</label><input class="input" id="sold_date_list" name="sold_date" type="date" max="<?= date('Y-m-d') ?>"></div>
        <div class="field bulk-extra" data-for="set_added_date" style="min-width:160px"><label for="added_date_list">Added on</label><input class="input" id="added_date_list" name="added_date" type="date" max="<?= date('Y-m-d') ?>"></div>
        <div class="field bulk-extra" data-for="set_location" style="min-width:150px"><label for="set_location">Location</label><input class="input" id="set_location" name="set_location" placeholder="Randfontein"></div>
        <div class="field bulk-extra" data-for="open_auction" style="min-width:120px"><label for="open_bulk_days">Auction runs (days)</label><input class="input" id="open_bulk_days" name="open_bulk_days" type="number" min="1" max="30" value="7"></div>
        <div class="field bulk-extra" data-for="relist" style="min-width:120px"><label for="relist_days">Relist closes in (days)</label><input class="input" id="relist_days" name="relist_days" type="number" min="1" max="60" value="7"></div>
        <div class="field bulk-extra" data-for="set_dekra" style="min-width:150px"><label for="dekra_grade">DEKRA grade to set</label><input class="input" id="dekra_grade" name="dekra_grade" placeholder="DEKRA Grade A"></div>
        <div class="field" style="min-width:170px"><label for="sold_via">How it sold</label>
            <select class="select" id="sold_via" name="sold_via">
                <?php foreach (SOLD_VIA as $key => [$label]): ?>
                    <option value="<?= e($key) ?>"><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <span class="help">Used by the Sold and Approve buttons.</span>
        </div>
        <button class="btn btn-brand" type="submit" data-confirm="Apply this to the {n} ticked vehicle{s}? Relisting clears bids, and deleting cannot be undone.">Apply</button>
        <?php if ($total > count($vehicles)): ?>
            <button class="btn btn-sm btn-outline" type="button" data-select-all><i class="fa-solid fa-list-check"></i> Tick all <?= number_format($total) ?> in this list</button>
        <?php endif; ?>
        <span class="help" data-select-note style="margin-left:auto"><?= $total ?> vehicle<?= $total === 1 ? '' : 's' ?></span>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th><input type="checkbox" data-tick-all aria-label="Select every row on this page"></th><th></th><th>Vehicle</th><th>Auction</th><th>Status</th><th>Current / reserve</th><th>Bids</th><th>Closes</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($vehicles as $v): $state = auction_state($v); ?>
                <tr>
                    <td><input type="checkbox" name="ids[]" value="<?= (int) $v['id'] ?>" aria-label="Select <?= e(vehicle_title($v)) ?>"></td>
                    <td><img class="thumb" src="<?= e(media($v['cover'])) ?>" alt="" loading="lazy"></td>
                    <td><a href="<?= url('admin/vehicle-edit.php', ['id' => $v['id']]) ?>"><strong><?= e(vehicle_title($v)) ?></strong></a><?= $v['featured'] ? ' <i class="fa-solid fa-fire" style="color:var(--accent)" title="On the homepage Hot list"></i>' : '' ?><br><span class="help"><?= e($v['stock_code'] ?? 'No stock code') ?> · <?= e(nice_label($v['body_type'])) ?> · <?= (int) $v['image_count'] ?> photos</span></td>
                    <td><?= $v['event_title'] ? e($v['event_title']) . '<br><span class="help">Lot ' . (int) $v['lot_number'] . '</span>' : '<span class="help">—</span>' ?></td>
                    <td><span class="status-tag <?= $stateTag($state) ?>"><?= e($state === 'ended' ? 'below reserve' : str_replace('_', ' ', $state)) ?></span>
                        <?php if ($v['status'] === 'sold'): ?>
                            <br><span class="help"><?= e(sold_via($v)['label']) ?></span>
                        <?php endif; ?>
                    </td>
                    <td><?= e(format_rand($v['current_bid'])) ?><br><span class="help"><?= e(format_rand($v['reserve_price'])) ?></span></td>
                    <td><?= (int) $v['bid_count'] ?></td>
                    <td><?= e(format_datetime($v['auction_ends_at'], 'j M H:i')) ?></td>
                    <td class="row" style="flex-wrap:nowrap">
                        <?php if ($v['status'] === 'ended' && $v['current_bid'] !== null): ?>
                            <button class="btn btn-accent btn-sm" type="submit" name="approve" value="<?= (int) $v['id'] ?>" data-confirm="Approve the sale at <?= e(format_rand($v['current_bid'])) ?>?">Approve</button>
                        <?php endif; ?>
                        <?php if ($v['status'] !== 'sold'): ?>
                            <button class="btn btn-outline btn-sm" type="submit" name="mark_sold" value="<?= (int) $v['id'] ?>" data-confirm="Mark this lot SOLD at <?= e(format_rand($v['current_bid'] ?? $v['starting_bid'])) ?>? It stays on the site, marked sold.">Sold</button>
                        <?php endif; ?>
                        <a class="btn btn-outline btn-sm" href="<?= url('admin/vehicle-edit.php', ['id' => $v['id']]) ?>">Edit</a>
                        <a class="btn btn-outline btn-sm" href="<?= e(vehicle_url($v)) ?>" target="_blank" aria-label="View on site"><i class="fa-solid fa-arrow-up-right-from-square"></i></a>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$vehicles): ?><tr><td colspan="9" class="text-muted">No vehicles match.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <?= pagination_links($page, $pages, ['mode' => 'list'] + $filters) ?>
</form>
<script>
// Show only the boxes the chosen bulk action needs.
(function () {
    var select = document.getElementById('bulk_action');
    var sync = function () {
        document.querySelectorAll('.bulk-extra').forEach(function (el) { el.hidden = el.dataset.for !== select.value; });
    };
    select.addEventListener('change', sync); sync();
})();
</script>
<?php endif; ?>

<script>
// Ticking, the same in all three views: the boxes on this page, or — with "Tick all N in
// this list" — every lot the filter shows, which posts a flag the page expands server-side.
(function () {
    var form = document.querySelector('[data-card-form], [data-list-form], [data-quick-form]');
    if (!form) { return; }
    var pageAll = form.querySelector('[data-tick-all]');
    var flag = form.querySelector('[data-all-matching]');
    var listTotal = flag ? parseInt(flag.getAttribute('data-total'), 10) || 0 : 0;
    var bar = form.querySelector('[data-approve-float]');
    var count = form.querySelector('[data-tick-count-float]');
    var wholeNote = form.querySelector('[data-whole-note]');
    var note = form.querySelector('[data-select-note]');
    var noteWas = note ? note.textContent : '';
    var wholeBtn = form.querySelector('[data-select-all]');
    var boxes = function () { return Array.prototype.slice.call(form.querySelectorAll('input[name="ids[]"]')); };
    var whole = function () { return !!flag && flag.value === '1'; };

    var update = function () {
        var onPage = boxes().filter(function (b) { return b.checked; }).length;
        var n = whole() ? listTotal : onPage;
        if (bar) { bar.hidden = n === 0; }
        if (count) { count.textContent = n; }
        if (wholeNote) { wholeNote.hidden = !whole(); }
        if (pageAll) { pageAll.checked = onPage > 0 && onPage === boxes().length; }
        boxes().forEach(function (b) {
            var card = b.closest('.admin-vcard');
            if (card) { card.classList.toggle('is-ticked', b.checked); }
        });
        if (wholeBtn) {
            wholeBtn.classList.toggle('btn-dark', whole());
            wholeBtn.classList.toggle('btn-outline', !whole());
        }
        if (note) { note.textContent = whole() ? 'All ' + listTotal + ' in this list are ticked' : noteWas; }
    };
    var setWhole = function (on) { if (flag) { flag.value = on ? '1' : ''; } };

    if (pageAll) {
        pageAll.addEventListener('change', function () {
            setWhole(false);
            boxes().forEach(function (b) { b.checked = pageAll.checked; });
            update();
        });
    }
    if (wholeBtn) {
        wholeBtn.addEventListener('click', function () {
            var on = !whole();
            setWhole(on);
            boxes().forEach(function (b) { b.checked = on; });
            update();
        });
    }
    // Touching one box drops back to "just what is ticked here".
    form.addEventListener('change', function (e) {
        if (e.target.matches('input[name="ids[]"]')) { setWhole(false); update(); }
    });
    update();
})();
</script>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
