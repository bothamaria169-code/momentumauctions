<?php
/**
 * Admin → Finance &amp; pre-auction.
 *
 * The two conversations that happen off the auction floor, in one place: somebody who
 * wants us to finance a vehicle, and somebody who wants to take one out of the sale
 * before it closes. Both end in an email with figures in it, so both are worked here —
 * the figures are calculated, shown on screen, and sent only when a person presses send.
 *
 * Nothing on this page charges anybody or changes a lot's status. It works out what to
 * ask for and writes the email that asks for it.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

$pdo = db();
$me = current_user();
$quote = null;          // a finance quotation worked out but not yet sent
$charges = null;        // pre-auction figures worked out but not yet sent
$preview = null;        // the message as the customer would receive it

/** Money out of whatever the admin typed. */
$money = static fn(string $field, float $fallback = 0.0): float
    => (float) (preg_replace('/[^\d.]/', '', (string) input($field)) ?: $fallback);

buynow_expire_run();     // lapsed commitment invoices: buyer and office told once
popia_cleanup_run();     // once a day: old client documents deleted, refund account numbers masked

if (is_post()) {
    require_csrf();
    $action = input('action');
    if (in_array($action, ['app_done', 'app_reopen', 'app_delete', 'app_keep_only'], true)) {
        $appId = (int) input('app_id');
        $back = in_array(input('view'), ['finance', 'buynow'], true) ? input('view') : 'finance';
        if ($action === 'app_delete') {
            $done = enquiry_delete($appId, (int) $me['id']);
            flash($done['ok'] ? 'success' : 'error', $done['message']);
        } elseif ($action === 'app_keep_only') {
            flash('success', enquiry_keep_only($appId) . ' other application(s) from this client marked done.');
        } else {
            enquiry_set_done($appId, $action === 'app_done');
            flash('success', $action === 'app_done' ? 'Marked done. Find it under Done.' : 'Reopened.');
        }
        redirect(url('admin/finance.php', ['view' => $back, 'show' => input('show')]) . ($back === 'buynow' ? '#buynow' : '#applications'));
    }

    if ($action === 'popia') {
        set_setting('popia_keep_days', (string) max(7, min(730, (int) input('keep_days'))));
        $done = popia_cleanup_run(true);
        flash('success', 'Saved. Clean-up run now: ' . $done['documents'] . ' document(s) deleted, ' . $done['refunds'] . ' refund account number(s) masked.');
        redirect(url('admin/finance.php', ['view' => 'settings']) . '#popia');
    }
    if ($action === 'docs_delete') {
        $row = $pdo->prepare("SELECT id, created_at, details FROM enquiries WHERE id = ? AND type IN ('finance','offer')");
        $row->execute([(int) input('enquiry_id')]);
        if ($enq = $row->fetch()) {
            [$n] = documents_delete($enq, json_decode((string) $enq['details'], true) ?: []);
            flash('success', $n . ' document file(s) deleted for good.');
        }
        redirect(url('admin/finance.php', ['view' => input('back') === 'buynow' ? 'buynow' : 'finance']) . (input('back') === 'buynow' ? '#buynow' : '#applications'));
    }

    // ── The lending rules ──────────────────────────────────────
    if ($action === 'rules') {
        foreach (['finance_min_price', 'finance_max_price', 'finance_min_deposit',
                  'finance_deposit_percent', 'finance_rate', 'finance_quote_days',
                  'finance_admin_fee'] as $name) {
            $value = preg_replace('/[^\d.]/', '', (string) input($name));
            set_setting($name, $value === '' ? '' : (string) (float) $value);
        }
        $terms = array_values(array_filter(array_map(
            static fn($t) => (int) trim((string) $t),
            explode(',', (string) input('finance_terms'))
        ), static fn(int $t): bool => $t >= 3 && $t <= 96));
        set_setting('finance_terms', implode(',', $terms));
        flash('success', 'Lending rules saved. New quotations use them straight away.');
        redirect(url('admin/finance.php'));
    }

    // ── Resend an automatic quotation (same figures, PDF attached) ──
    if ($action === 'bn_letter_all') {
        $sent = $failed = 0;
        foreach (buynow_letter_missing() as $missing) {
            buynow_request_confirmation($missing) ? $sent++ : $failed++;
        }
        flash($failed && !$sent ? 'error' : 'success', $sent . ' commitment letter' . ($sent === 1 ? '' : 's') . ' sent, each asking the client to confirm they understood.'
            . ($failed ? ' ' . $failed . ' did not go out — ' . mail_why_not() . ' WhatsApp those clients the letter from their card.' : ''));
        redirect(url('admin/finance.php', ['view' => 'buynow']) . '#buynow');
    }
    if (in_array($action, ['fu_email', 'fu_wa', 'fu_time'], true)) {
        $fuId = (int) input('enquiry_id');
        $fuApp = buynow_get($fuId) ?: finance_inhouse_get($fuId);
        if (!$fuApp) {
            flash('error', 'That request could not be found.');
        } elseif ($action === 'fu_wa') {
            $state = &followup_state($fuApp);
            $state['reminded'][] = ['at' => date('Y-m-d H:i:s'), 'via' => 'whatsapp'];
            followup_save($fuApp);
            if (($wa = followup_whatsapp($fuApp)) !== '') {
                header('Location: ' . $wa);
                exit;
            }
            flash('error', 'No valid cellphone number — send the reminder by email instead.');
        } elseif ($action === 'fu_email') {
            $sent = mail_invoice_followup($fuApp);
            $state = &followup_state($fuApp);
            $state['reminded'][] = ['at' => date('Y-m-d H:i:s'), 'via' => 'email', 'ok' => $sent];
            followup_save($fuApp);
            flash($sent ? 'success' : 'error', $sent ? 'Reminder sent to ' . $fuApp['email'] . ' — with the benefits, and the options to ask for more time or cancel.'
                : 'The reminder did not go out — ' . mail_why_not() . ' Use WhatsApp instead.');
        } else {
            $until = followup_give_time($fuApp, (int) input('days', '2'));
            flash($until ? 'success' : 'error', $until ? 'More time given: ' . $fuApp['name'] . ' now has until ' . invoice_due_label($until)
                . (!empty($GLOBALS['followup_time_mailed']) ? ' — they have been emailed.' : ' — the email did not go out, so let them know on WhatsApp.')
                : 'The invoice could not be extended (already paid or cancelled).');
        }
        redirect(url('admin/finance.php', ['view' => isset($fuApp['details']['bn']) ? 'buynow' : 'finance']) . (isset($fuApp['details']['bn']) ? '#buynow' : '#applications'));
    }
    if (in_array($action, ['fin_section', 'fin_code_wa', 'bn_code_wa'], true)) {
        $cid = (int) input('enquiry_id');
        if ($action === 'bn_code_wa' && ($capp = buynow_get($cid))) {
            $wa = buynow_code_whatsapp($capp);
        } elseif (($capp = finance_inhouse_get($cid)) && $action === 'fin_code_wa') {
            $wa = finance_code_whatsapp($capp);
        } elseif ($capp && $action === 'fin_section') {
            $capp['details']['section'] = mb_substr(trim(input('section')), 0, 80);
            finance_inhouse_save($cid, $capp['details']);
            flash('success', 'Yard section saved — security sees it when they check ' . $capp['name'] . '\'s Buyer\'s Code.');
            redirect(url('admin/finance.php', ['view' => 'finance']) . '#applications');
        }
        if (!empty($wa)) {
            header('Location: ' . $wa);
            exit;
        }
        flash('error', 'No valid cellphone number for this client.');
        redirect(url('admin/finance.php'));
    }
    if (in_array($action, ['fin_counter', 'fin_decline'], true)) {
        $app = finance_inhouse_get((int) input('enquiry_id'));
        if (!$app) {
            flash('error', 'That finance application could not be found.');
        } elseif ($action === 'fin_counter') {
            $amount = (float) preg_replace('~[^\d.]~', '', input('deposit'));
            $error = finance_inhouse_counter($app, $amount, input('note'));
            flash($error === '' ? 'success' : 'error', $error === ''
                ? 'Suggested a deposit of ' . format_rand($amount) . ' — ' . $app['name'] . ' has the updated quotation and chooses their plan from it.' : $error);
        } else {
            $sent = finance_inhouse_decline($app, input('note'));
            flash('success', 'Declined. ' . ($sent ? $app['name'] . ' has been told politely.' : 'The email did not go out — let ' . $app['name'] . ' know by phone or WhatsApp.'));
        }
        redirect(url('admin/finance.php', ['view' => 'finance']) . '#applications');
    }
    if ($action === 'resend_fq') {
        $res = finance_quote_send((int) input('enquiry_id'));
        flash($res['ok'] ? 'success' : 'error', $res['message']);
        redirect(url('admin/finance.php', ['view' => 'finance']) . '#applications');
    }

    // ── Step 3: deposit received → approval letter; viewing requests ──
    // ── Pre-Auction requests (includes/buy-now.php) ────────────────
    if ($action === 'bn_offer_percent') {
        $error = buynow_offer_percent((int) input('enquiry_id'), (int) input('percent'));
        flash($error === '' ? 'success' : 'error', $error === '' ? 'Offered at ' . (int) input('percent') . '% — the commitment letter went out, asking them to confirm they understood before their invoice.' : $error);
        redirect(url('admin/finance.php', ['view' => 'buynow']) . '#buynow');
    }
    if ($action === 'bn_vehicle') {
        [$error, $newInvoice] = buynow_change_vehicle((int) input('enquiry_id'), (int) input('vehicle_id'));
        if ($error !== '') {
            flash('error', $error);
        } elseif ($newInvoice > 0) {
            flash('success', 'Vehicle changed. The old invoice is cancelled and a new commitment invoice is drafted — check it and send it (or WhatsApp the PDF).');
            redirect(url('admin/invoice-review.php', ['id' => $newInvoice, 'mode' => 'invoice_bank']));
        } else {
            flash('success', 'Vehicle changed on their enquiry — no need for them to apply again. Approve it (or offer a %) as usual and the invoice is made for the new vehicle.');
        }
        redirect(url('admin/finance.php', ['view' => 'buynow']) . '#app-' . (int) input('enquiry_id'));
    }
    if (str_starts_with($action, 'bn_')) {
        $app = buynow_get((int) input('enquiry_id'));
        if (!$app) {
            flash('error', 'That Pre-Auction request could not be found.');
        } elseif ($action === 'bn_approve') {
            buynow_decide($app, 'approve', 0, input('note'), input('fee') !== '' ? (float) input('fee') : null);
            $after = buynow_get((int) $app['id']);
            if (!empty($after['details']['bn']['invoice_id'])) {
                flash('success', 'Approved. ' . $app['name'] . ' had already confirmed, so the commitment invoice is drafted — check it and send it.');
                redirect(url('admin/invoice-review.php', ['id' => (int) $after['details']['bn']['invoice_id'], 'mode' => 'invoice_bank']));
            }
            flash('success', 'Approved. The commitment letter went to ' . $app['name'] . '. Next they confirm on their page that they are going ahead — then the invoice is drafted for you.');
        } elseif ($action === 'bn_counter') {
            buynow_decide($app, 'counter', (int) input('percent'), input('note'), input('fee') !== '' ? (float) input('fee') : null);
            flash('success', 'Suggested ' . (int) input('percent') . '% to ' . $app['name'] . ' with the commitment letter. They accept it on their Pre-Auction page.');
        } elseif ($action === 'bn_decline') {
            buynow_decide($app, 'decline', 0, input('note'));
            flash('success', 'Declined — ' . $app['name'] . ' has been told politely.');
        } elseif ($action === 'bn_paid' && !empty($app['details']['bn']['invoice_id'])) {
            set_invoice_status((int) $app['details']['bn']['invoice_id'], 'deposit_paid', (int) $me['id']);
            $held = buynow_get((int) $app['id'])['details']['bn']['held'] ?? false;
            flash($held ? 'success' : 'error', 'Marked paid. The Buyer\'s Code letter has gone to ' . $app['name'] . '.'
                . ($held ? ' The vehicle is off the auction, held in their name.' : ' NOTE: the vehicle could not be held — it has taken a bid or is no longer on sale. Check it before the test drive.'));
        } elseif ($action === 'bn_renew') {
            $invoiceId = buynow_renew($app);
            redirect(url('admin/invoice-review.php', ['id' => $invoiceId, 'mode' => 'invoice_bank']));
        } elseif ($action === 'bn_balance' && buynow_figures($app['details']['bn'])['balance'] <= 0) {
            flash('success', 'Nothing left to invoice — this buyer settled in full (commitment top-up). Mark it sold when they collect.');
        } elseif ($action === 'bn_balance') {
            $invoiceId = buynow_balance_invoice($app);
            redirect(url('admin/invoice-review.php', ['id' => $invoiceId, 'mode' => 'invoice_bank']));
        } elseif ($action === 'bn_sold') {
            vehicle_mark_sold((int) $app['details']['bn']['vehicle_id'], (float) $app['details']['bn']['price'], 'pre_auction');
            $app['details']['bn']['sold_at'] = date('Y-m-d H:i:s');
            buynow_save($app);
            flash('success', 'Marked sold (Pre-Auction). It shows under Sold.');
        } elseif ($action === 'bn_release') {
            vehicle_release((int) $app['details']['bn']['vehicle_id']);
            $app['details']['bn']['released_at'] = date('Y-m-d H:i:s');
            buynow_save($app);
            flash('success', 'Back on sale: it is on Pre-Auction again and the autopilot relists it in the next auction.');
        } elseif ($action === 'bn_wa_letter') {
            $app['details']['bn']['confirm_requested_at'] = date('Y-m-d H:i:s');
            $app['details']['bn']['letter_whatsapp_at'] = date('Y-m-d H:i:s');
            buynow_save($app);
            $wa = buynow_whatsapp_letter($app);
            if ($wa !== '') {
                header('Location: ' . $wa);
                exit;
            }
            flash('error', 'No valid cellphone number on this request — email the letter instead.');
        } elseif ($action === 'bn_letter') {
            $sent = buynow_request_confirmation($app);
            flash($sent ? 'success' : 'error', $sent
                ? 'Commitment letter sent to ' . $app['email'] . ' — they confirm on their Pre-Auction page that they understood before the invoice goes out.'
                : 'Nothing was sent — ' . mail_why_not() . ' WhatsApp them their Pre-Auction link instead.');
        } elseif ($action === 'bn_section') {
            $app['details']['bn']['section'] = mb_substr(trim(input('section')), 0, 80);
            buynow_save($app);
            flash('success', 'Yard section saved — security sees it when they check ' . $app['name'] . '\'s Buyer\'s Code.');
        } elseif ($action === 'bn_confirm_for') {
            [$errs, $gate] = buynow_gate_input(['id_number' => input('id_number'), 'people' => input('people', '1'), 'ack_mandatory' => 1, 'ack_pay' => 1, 'ack_code' => 1]);
            if ($errs) {
                flash('error', reset($errs));
            } else {
                $invoiceId = buynow_confirm($app, $gate);
                redirect(url('admin/invoice-review.php', ['id' => $invoiceId, 'mode' => 'invoice_bank']));
            }
        } elseif ($action === 'bn_view_ok' && !empty($app['details']['viewing']['date'])) {
            buynow_viewing_answer($app, 'confirmed', [], input('note'));
            flash('success', 'Viewing confirmed — ' . $app['name'] . ' has been emailed.');
        } elseif ($action === 'bn_view_offer') {
            $slots = [];
            foreach ((array) ($_POST['slot'] ?? []) as $raw) {
                if (($ts = strtotime((string) $raw)) && $ts > time()) {
                    $slots[] = [date('Y-m-d', $ts), date('H:i', $ts)];
                }
            }
            if ($slots) {
                buynow_viewing_answer($app, 'offered', array_slice($slots, 0, 4), input('note'));
                flash('success', count($slots) . ' open slot(s) sent to ' . $app['name'] . '.');
            } else {
                flash('error', 'Add at least one open slot.');
            }
        }
        redirect(url('admin/finance.php', ['view' => 'buynow']) . '#buynow');
    }

    if (in_array($action, ['doc_ok', 'doc_redo'], true)) {
        $app = finance_inhouse_get((int) input('enquiry_id'));
        $kind = input('doc');
        if ($app && finance_doc_decide($app, $kind, $action === 'doc_ok' ? 'ok' : 'redo', input('note'))) {
            flash('success', FINANCE_DOCS[$kind][0] . ($action === 'doc_ok' ? ' accepted.' : ' — ' . $app['name'] . ' has been asked to upload it again.'));
        } else {
            flash('error', 'That document could not be found.');
        }
        redirect(url('admin/finance.php', ['view' => 'finance']) . '#applications');
    }

    if ($action === 'fin_sold' && ($app = finance_inhouse_get((int) input('enquiry_id'))) && !empty($app['details']['quote'])) {
        vehicle_mark_sold((int) $app['details']['quote']['vehicle_id'], (float) $app['details']['quote']['price'], 'finance');
        $app['details']['sold_at'] = date('Y-m-d H:i:s');
        finance_inhouse_save((int) $app['id'], $app['details']);
        flash('success', 'Marked sold on in-house finance. It shows under Sold.');
        redirect(url('admin/finance.php', ['view' => 'finance']) . '#applications');
    }
    if (in_array($action, ['fin_approve', 'viewing_ok', 'viewing_offer'], true)) {
        $app = finance_inhouse_get((int) input('enquiry_id'));
        if (!$app || empty($app['details']['quote'])) {
            flash('error', 'That application has no quotation.');
        } elseif ($action === 'fin_approve') {
            $sent = finance_inhouse_approve((int) $app['id']);
            flash($sent ? 'success' : 'error', $sent ? 'Approved. The approval letter went to ' . $app['email'] . ' with the link to book a viewing.'
                : 'Marked approved, but the email was not sent — ' . mail_why_not());
        } elseif ($action === 'viewing_ok' && !empty($app['details']['viewing']['date'])) {
            finance_viewing_answer($app, 'confirmed', [], trim(input('note')));
            flash('success', 'Viewing confirmed for ' . finance_viewing_label($app['details']['viewing']['date'], $app['details']['viewing']['time']) . '. ' . $app['name'] . ' has been emailed.');
        } elseif ($action === 'viewing_offer') {
            $slots = [];
            foreach ((array) ($_POST['slot'] ?? []) as $raw) {
                $ts = strtotime((string) $raw);
                if ($ts && $ts > time()) {
                    $slots[] = [date('Y-m-d', $ts), date('H:i', $ts)];
                }
            }
            if (!$slots) {
                flash('error', 'Add at least one open slot (date and time).');
            } else {
                finance_viewing_answer($app, 'offered', array_slice($slots, 0, 4), trim(input('note')));
                flash('success', count($slots) . ' open slot' . (count($slots) === 1 ? '' : 's') . ' sent to ' . $app['name'] . '. They choose one on their quotation page.');
            }
        }
        redirect(url('admin/finance.php', ['view' => 'finance']) . '#applications');
    }

    // ── Work out a finance quotation ───────────────────────────
    if (in_array($action, ['quote', 'send_quote', 'preview_quote', 'send_deposit', 'preview_deposit'], true)) {
        $vehicle = input('vehicle') !== '' ? find_vehicle(trim(input('vehicle'))) : null;
        $price = $money('price', $vehicle ? (float) ($vehicle['current_bid'] ?? $vehicle['starting_bid']) : 0.0);
        $quote = finance_quote($price, [
            'deposit'   => $money('deposit') ?: null,
            'rate'      => input('rate') !== '' ? $money('rate') : null,
            'balloon'   => $money('balloon'),
            'reference' => (string) ($vehicle['stock_code'] ?? ''),
        ]);
        // An admin can overrule the rules — they can see the customer, the rules cannot.
        if (input('force') !== '' && !$quote['approved'] && $quote['financed'] > 0) {
            $quote['approved'] = true;
            $quote['headline'] = 'Approved in principle';
            $quote['reason'] = 'Approved by the office.';
            foreach ($quote['rules']['terms'] as $months) {
                $monthly = finance_instalment($quote['financed'], $quote['rate'], $months, $money('balloon'));
                $quote['terms'][] = ['months' => $months, 'monthly' => $monthly,
                    'total' => round($monthly * $months, 2),
                    'interest' => round($monthly * $months - $quote['financed'], 2)];
            }
        }
        $quote['vehicle'] = $vehicle;
        $quote['applicant'] = ['name' => trim(input('name')), 'email' => trim(input('email'))];

        if ($action === 'preview_quote') {
            $preview = mail_preview(static fn() => mail_finance_quote(
                $quote['applicant'] + ['name' => 'the applicant'], $quote, $vehicle, trim(input('note'))));
        } elseif ($action === 'preview_deposit') {
            $preview = mail_preview(static fn() => mail_finance_deposit(
                $quote['applicant'] + ['name' => 'the applicant'], $quote, $vehicle,
                ['note' => trim(input('note')), 'due_days' => (int) $quote['rules']['valid_days']]));
        } elseif ($action === 'send_deposit') {
            if (!$quote['approved']) {
                flash('error', 'Only an approved quotation gets an approval deposit. ' . $quote['reason']);
            } elseif (!filter_var($quote['applicant']['email'], FILTER_VALIDATE_EMAIL)) {
                flash('error', 'Add the applicant\'s email address before sending the deposit invoice.');
            } else {
                $sent = mail_finance_deposit($quote['applicant'], $quote, $vehicle,
                    ['note' => trim(input('note')), 'due_days' => (int) $quote['rules']['valid_days']]);
                flash($sent ? 'success' : 'error', $sent
                    ? 'Approval deposit of ' . format_rand($quote['deposit']) . ' sent to ' . $quote['applicant']['email'] . '.'
                    : 'Nothing was sent — ' . mail_why_not());
            }
        } elseif ($action === 'send_quote') {
            if (!filter_var($quote['applicant']['email'], FILTER_VALIDATE_EMAIL)) {
                flash('error', 'Add the applicant\'s email address before sending the quotation.');
            } else {
                $sent = mail_finance_quote($quote['applicant'], $quote, $vehicle, trim(input('note')));
                flash($sent ? 'success' : 'error', $sent
                    ? 'Quotation ' . $quote['number'] . ' sent to ' . $quote['applicant']['email'] . '.'
                    : 'Nothing was sent — ' . mail_why_not());
            }
        }
    }

    // ── Work out a pre-auction offer ───────────────────────────
    if ($action === 'offer' || $action === 'send_offer' || $action === 'preview_offer') {
        $vehicle = input('vehicle') !== '' ? find_vehicle(trim(input('vehicle'))) : null;
        if (!$vehicle) {
            flash('error', 'Choose the lot first — pick it from the list or paste its stock code.');
        } else {
            $offer = pre_auction_offer($vehicle);
            $band = commitment_band($vehicle);
            $charges = pre_auction_charges(
                $money('price', (float) ($offer['price'] ?: ($vehicle['current_bid'] ?? $vehicle['starting_bid']))),
                [
                    'deposit_paid' => $money('deposit_paid'),
                    'percent'      => $money('percent', $band['default']) ?: $band['default'],
                    'admin_fee'    => $money('admin_fee', admin_fee()),
                    'vat'          => input('no_vat') === '',
                ]
            );
            $charges['vehicle'] = $vehicle;
            $charges['buyer'] = ['name' => trim(input('name')), 'email' => trim(input('email'))];
            $charges['hold_until'] = input('hold_until');
            $charges['band'] = $band;
            // A truck or trailer outside the band is probably a slip, so say so rather
            // than quietly sending it.
            if ($band['banded'] && ($charges['percent'] < $band['min'] || $charges['percent'] > $band['max'])) {
                $charges['band_warning'] = 'A ' . strtolower(category_label($vehicle['category']))
                    . ' commitment is normally ' . commitment_rule($vehicle) . '. This one is '
                    . rtrim(rtrim(number_format($charges['percent'], 1, '.', ''), '0'), '.') . '%.';
            }

            if ($action === 'preview_offer') {
                $preview = mail_preview(static fn() => mail_pre_auction_offer(
                    $charges['buyer'] + ['name' => 'the buyer'], $vehicle, $charges, [
                        'hold_until' => input('hold_until'),
                        'reference'  => trim(input('reference')),
                        'note'       => trim(input('note')),
                    ]));
            } elseif ($action === 'send_offer') {
                if (!filter_var($charges['buyer']['email'], FILTER_VALIDATE_EMAIL)) {
                    flash('error', 'Add the buyer\'s email address before sending the offer.');
                } else {
                    $sent = mail_pre_auction_offer($charges['buyer'], $vehicle, $charges, [
                        'hold_until' => input('hold_until'),
                        'reference'  => trim(input('reference')),
                        'note'       => trim(input('note')),
                    ]);
                    flash($sent ? 'success' : 'error', $sent
                        ? 'Pre-auction offer sent to ' . $charges['buyer']['email'] . '.'
                        : 'Nothing was sent — ' . mail_why_not());
                }
            }
        }
    }

    // ── Send a Buyer's Code ────────────────────────────────────
    if ($action === 'buyer_code') {
        $vehicle = input('vehicle') !== '' ? find_vehicle(trim(input('vehicle'))) : null;
        $code = preg_replace('/[^0-9]/', '', (string) input('code'));
        if (strlen($code) !== 6) {
            flash('error', 'A Buyer\'s Code is six digits.');
        } elseif (!filter_var(trim(input('email')), FILTER_VALIDATE_EMAIL)) {
            flash('error', 'Add the buyer\'s email address.');
        } else {
            $sent = mail_buyer_code(['name' => trim(input('name')), 'email' => trim(input('email'))],
                $code, $vehicle, ['appointment' => trim(input('appointment')), 'department' => input('department')]);
            flash($sent ? 'success' : 'error', $sent
                ? 'Buyer\'s Code sent to ' . trim(input('email')) . '.'
                : 'Nothing was sent — ' . mail_why_not());
        }
        redirect(url('admin/finance.php'));
    }
}

$rules = finance_rules();
// One page, four tabs: finance applications, Pre-Auction requests, the quote tools, and the settings.
$view = in_array(input('view'), ['finance', 'buynow', 'tools', 'settings'], true) ? input('view') : ((int) input('use') > 0 ? 'tools' : 'finance');
$show = in_array(input('show'), ['open', 'done', 'all'], true) ? input('show') : 'open';
$showSql = ['open' => "AND e.status <> 'closed'", 'done' => "AND e.status = 'closed'", 'all' => ''][$show];
$applications = $pdo->query("SELECT e.*, v.slug, v.year, v.make, v.model, v.stock_code,
        v.current_bid, v.starting_bid, v.category
    FROM enquiries e LEFT JOIN vehicles v ON v.id = e.vehicle_id
    WHERE e.type = 'finance' $showSql ORDER BY e.status = 'closed', e.id DESC LIMIT 100")->fetchAll();
$reservations = $pdo->query("SELECT e.*, v.slug, v.year, v.make, v.model, v.stock_code,
        v.current_bid, v.starting_bid, v.bid_count
    FROM enquiries e LEFT JOIN vehicles v ON v.id = e.vehicle_id
    WHERE e.type IN ('offer','buy_now') $showSql ORDER BY e.status = 'closed', e.id DESC LIMIT 100")->fetchAll();
$appCounts = application_counts(array_merge($applications, $reservations));
$openCount = static fn(string $types) => (int) $pdo->query("SELECT COUNT(*) FROM enquiries WHERE type IN ($types) AND status <> 'closed'")->fetchColumn();
$lots = $pdo->query("SELECT slug, stock_code, year, make, model, current_bid, starting_bid, status
    FROM vehicles WHERE status IN ('active','coming_soon','ended') AND bid_count = 0
    ORDER BY auction_ends_at ASC LIMIT 200")->fetchAll();

/** Fills the forms from ?use= on a row, so a click sets the whole thing up. */
$using = null;
if ((int) input('use') > 0) {
    $find = $pdo->prepare("SELECT e.*, v.slug, v.stock_code, v.current_bid, v.starting_bid
        FROM enquiries e LEFT JOIN vehicles v ON v.id = e.vehicle_id WHERE e.id = ?");
    $find->execute([(int) input('use')]);
    $using = $find->fetch() ?: null;
}
$useDetails = $using ? (json_decode((string) $using['details'], true) ?: []) : [];

$admin_title = ['finance' => 'Finance applications', 'buynow' => 'Pre-Auction requests', 'tools' => 'Quotes & tools', 'settings' => 'Finance settings'][$view];
$admin_nav = $view === 'buynow' ? 'buynow' : 'finance';
require APP_ROOT . '/includes/admin-header.php';

$amount = static fn(float $value): string => rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
?>

<?php if (!mail_ready()): ?>
    <div class="admin-card" style="border-left:4px solid var(--accent)">
        <h2>Email is switched off</h2>
        <p class="mb-0">You can work out every figure on this page and press send — nothing will leave the building.
           Each message is written to the email log as <strong>skipped</strong>, so you can see exactly what would have
           gone and to whom. Switch it on under <a href="<?= url('admin/email.php') ?>">Email</a> when you are ready.</p>
    </div>
<?php endif; ?>

<?php if ($preview): ?>
    <div class="admin-card">
        <h2>This is what they would get</h2>
        <p>Subject: <strong><?= e($preview['subject']) ?></strong>. Nothing has been sent — press
           <strong>Send</strong> below when you are happy with it.</p>
        <iframe title="Email preview" style="width:100%;height:620px;border:1px solid var(--line);border-radius:10px;background:#f3f5f3"
                srcdoc="<?= e($preview['html']) ?>"></iframe>
    </div>
<?php endif; ?>

<nav class="fin-tabs">
    <?php foreach (['finance' => ['Finance applications', 'fa-handshake-angle', $openCount("'finance'")], 'buynow' => ['Pre-Auction requests', 'fa-tag', $openCount("'offer','buy_now'")],
                    'tools' => ['Quotes &amp; tools', 'fa-calculator', null], 'settings' => ['Settings', 'fa-sliders', null]] as $tab => [$label, $icon, $n]): ?>
        <a class="fin-tab<?= $view === $tab ? ' active' : '' ?>" href="<?= url('admin/finance.php', ['view' => $tab]) ?>"><i class="fa-solid <?= $icon ?>"></i> <?= $label ?><?= $n ? ' <span class="badge-count">' . $n . '</span>' : '' ?></a>
    <?php endforeach; ?>
</nav>
<?php if (in_array($view, ['finance', 'buynow'], true)): ?>
<div class="fin-show">
    <?php foreach (['open' => 'Open', 'done' => 'Done', 'all' => 'All'] as $k => $label): ?>
        <a class="chip<?= $show === $k ? ' active' : '' ?>" href="<?= url('admin/finance.php', ['view' => $view, 'show' => $k]) ?>"><?= $label ?></a>
    <?php endforeach; ?>
    <span class="help">Done applications are kept, just out of the way. Delete is for duplicates and tests: it is refused once a client has paid.</span>
</div>
<?php endif; ?>
<script>/* Links from emails end in #buynow: open the right tab. */ if (!/[?&]view=/.test(location.search) && location.hash === '#buynow') location.replace('?view=buynow#buynow');</script>

<?php if ($view === 'settings'): ?>
<div class="admin-card">
    <h2>Registration deposits</h2>
    <p class="mb-0">What issues a bidder number, and what comes off a pre-auction purchase.
       <strong><?= e(format_rand(BIDDER_DEPOSIT)) ?></strong> on cars and bakkies,
       <strong><?= e(format_rand(BIDDER_DEPOSIT_HEAVY)) ?></strong> on trucks, trailers and plant.
       The right one is quoted automatically on each lot page. Change them with
       <code>BIDDER_DEPOSIT</code> and <code>BIDDER_DEPOSIT_HEAVY</code> in your <code>.env</code> file.</p>
</div>

<?php endif; ?>

<?php if ($view === 'tools'): ?>
<!-- ── In-house finance ─────────────────────────────────────── -->
<form class="admin-card" method="post" id="finance">
    <?= csrf_field() ?>
    <h2>Work out a finance quotation</h2>
    <p style="padding:.7rem 1rem;background:#e6f4ea;border-radius:8px"><strong>Applications from the website quote themselves.</strong>
       The client picks the vehicle and their start-up deposit (minimum <?= e(format_rand(finance_inhouse_min_deposit('car'))) ?> cars &amp; bakkies,
       <?= e(format_rand(finance_inhouse_min_deposit('truck'))) ?> trucks, <?= e(format_rand(finance_inhouse_min_deposit('plant'))) ?> plant) and gets the
       3-page PDF quotation at <?= e(rtrim(rtrim(number_format(finance_inhouse_rate(), 2, '.', ''), '0'), '.')) ?>% straight away. When they choose
       their monthly plan you get an email, and <strong>Deposit invoice</strong> appears in the list below — check it, then send it.
       Use this form only for a quotation you work out yourself.</p>
    <p>In-house finance goes out in <strong>two emails</strong>. First the quotation — what the vehicle costs a month
       over each term. Then, once they say yes, the approval deposit, which is the invoice that holds the vehicle and
       finalises the application. Both are sent from this one form, and neither goes until you press its button.</p>
    <p class="help">A vehicle under <?= e(format_rand($rules['min_price'])) ?> is declined automatically, with the
       reason written out for the customer. The start-up deposit is <?= e(finance_deposit_rule($rules)) ?>.</p>

    <div class="form-grid">
        <div class="field">
            <label for="fq-name">Applicant</label>
            <input class="input" id="fq-name" name="name" value="<?= e($using && $using['type'] === 'finance' ? (string) $using['name'] : '') ?>">
        </div>
        <div class="field">
            <label for="fq-email">Their email</label>
            <input class="input" id="fq-email" name="email" type="email"
                   value="<?= e($using && $using['type'] === 'finance' ? (string) $using['email'] : '') ?>">
        </div>
        <div class="field">
            <label for="fq-vehicle">Lot <span class="help">(stock code or web address slug)</span></label>
            <input class="input" id="fq-vehicle" name="vehicle" list="lot-list" placeholder="AHG-521"
                   value="<?= e($using && $using['type'] === 'finance' ? (string) ($using['slug'] ?? '') : '') ?>">
        </div>
        <div class="field">
            <label for="fq-price">Purchase price (R) <span class="help">(blank = the lot's price)</span></label>
            <input class="input" id="fq-price" name="price" inputmode="decimal"
                   value="<?= e($using && $using['type'] === 'finance' && $using['current_bid'] !== null
                       ? $amount((float) $using['current_bid']) : '') ?>">
        </div>
        <div class="field">
            <label for="fq-deposit">Deposit (R) <span class="help">(blank = <?= e($amount($rules['deposit_percent'])) ?>%, minimum <?= e(format_rand($rules['min_deposit'])) ?>)</span></label>
            <input class="input" id="fq-deposit" name="deposit" inputmode="decimal"
                   value="<?= e((string) ($useDetails['deposit'] ?? '')) ?>">
        </div>
        <div class="field">
            <label for="fq-rate">Rate (% a year) <span class="help">(blank = <?= e($amount($rules['rate'])) ?>%)</span></label>
            <input class="input" id="fq-rate" name="rate" inputmode="decimal">
        </div>
        <div class="field">
            <label for="fq-balloon">Balloon at the end (%)</label>
            <input class="input" id="fq-balloon" name="balloon" type="number" min="0" max="45" step="5" value="0">
        </div>
        <div class="field">
            <label for="fq-note">A line of your own <span class="help">(optional)</span></label>
            <input class="input" id="fq-note" name="note" maxlength="400" placeholder="We can hold it until Friday.">
        </div>
    </div>
    <label class="check mt-1"><input type="checkbox" name="force" value="1"> Approve it anyway, even if it breaks a rule</label>

    <div class="row mt-2">
        <button class="btn btn-dark" type="submit" name="action" value="quote"><i class="fa-solid fa-calculator"></i> Work it out</button>
        <button class="btn btn-outline" type="submit" name="action" value="preview_quote"><i class="fa-solid fa-eye"></i> Read it first</button>
        <button class="btn btn-brand" type="submit" name="action" value="send_quote"
                data-confirm="Send this quotation to the applicant?"><i class="fa-solid fa-paper-plane"></i> 1. Send the quotation</button>
    </div>
    <div class="row mt-1">
        <button class="btn btn-outline" type="submit" name="action" value="preview_deposit"><i class="fa-solid fa-eye"></i> Read it first</button>
        <button class="btn btn-brand" type="submit" name="action" value="send_deposit"
                data-confirm="Send the approval deposit invoice? Send this once they have accepted the quotation."><i class="fa-solid fa-file-invoice-dollar"></i> 2. Send the approval deposit</button>
        <span class="help">Send this one only once they have said yes to the quotation.</span>
    </div>

    <?php if ($quote): ?>
        <hr class="divider">
        <h3><?= e($quote['headline']) ?> &middot; <?= e($quote['number']) ?></h3>
        <p><?= e($quote['reason']) ?></p>
        <?php if ($quote['approved']): ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Term</th><th class="right">Monthly</th><th class="right">Total repayable</th><th class="right">Interest</th></tr></thead>
                    <tbody>
                    <?php foreach ($quote['terms'] as $term): ?>
                        <tr>
                            <td><?= (int) $term['months'] ?> months</td>
                            <td class="right"><strong><?= e(format_rand($term['monthly'])) ?></strong></td>
                            <td class="right"><?= e(format_rand($term['total'])) ?></td>
                            <td class="right help"><?= e(format_rand($term['interest'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="help">Price <?= e(format_rand($quote['price'])) ?> &middot; deposit <?= e(format_rand($quote['deposit'])) ?>
               &middot; financed <?= e(format_rand($quote['financed'])) ?> &middot; holds until
               <?= e(format_datetime($quote['valid_until'], 'j F Y')) ?>.</p>
        <?php endif; ?>
    <?php endif; ?>
</form>

<!-- ── Pre-auction ──────────────────────────────────────────── -->
<form class="admin-card" method="post" id="pre-auction">
    <?= csrf_field() ?>
    <h2>Work out a pre-auction offer</h2>
    <p>What it costs to take a lot out of the sale now. A registration deposit the buyer has already paid comes off,
       and you can ask for a share of the balance up front rather than all of it. Only lots with no bids on them are
       listed, because those are the ones we can still pull.</p>

    <div class="form-grid">
        <div class="field">
            <label for="pa-name">Buyer</label>
            <input class="input" id="pa-name" name="name" value="<?= e($using && $using['type'] !== 'finance' ? (string) $using['name'] : '') ?>">
        </div>
        <div class="field">
            <label for="pa-email">Their email</label>
            <input class="input" id="pa-email" name="email" type="email"
                   value="<?= e($using && $using['type'] !== 'finance' ? (string) $using['email'] : '') ?>">
        </div>
        <div class="field">
            <label for="pa-vehicle">Lot</label>
            <input class="input" id="pa-vehicle" name="vehicle" list="lot-list" required placeholder="AHG-521"
                   value="<?= e($using && $using['type'] !== 'finance' ? (string) ($using['slug'] ?? '') : '') ?>">
        </div>
        <div class="field">
            <label for="pa-price">Purchase price (R) <span class="help">(blank = the buy-now price)</span></label>
            <input class="input" id="pa-price" name="price" inputmode="decimal">
        </div>
        <div class="field">
            <label for="pa-paid">Registration deposit already paid (R)</label>
            <input class="input" id="pa-paid" name="deposit_paid" inputmode="decimal"
                   placeholder="<?= e($amount((float) BIDDER_DEPOSIT)) ?> or <?= e($amount((float) BIDDER_DEPOSIT_HEAVY)) ?>">
        </div>
        <div class="field">
            <label for="pa-percent">Commitment payable now (%)</label>
            <input class="input" id="pa-percent" name="percent" type="number" min="1" max="100" step="5"
                   value="<?= e((string) ($charges['percent'] ?? (!empty($useDetails['bn']['percent']) ? buynow_figures($useDetails['bn'])['percent'] : 100))) ?>">
            <span class="help">100 = the whole balance. On a <strong>truck, trailer or plant machine</strong> we take a
                commitment of <strong><?= e(commitment_rule('truck')) ?></strong> and hold the lot on that; the box
                fills with the middle of the band once you work one of those out.</span>
        </div>
        <div class="field">
            <label for="pa-fee">Administration fee (R)</label>
            <input class="input" id="pa-fee" name="admin_fee" inputmode="decimal" value="<?= e($amount(admin_fee())) ?>">
        </div>
        <div class="field">
            <label for="pa-hold">Hold the lot until</label>
            <input class="input" id="pa-hold" name="hold_until" type="datetime-local">
        </div>
        <div class="field">
            <label for="pa-ref">Payment reference</label>
            <input class="input" id="pa-ref" name="reference" maxlength="60" placeholder="Their name and the stock code">
        </div>
        <div class="field">
            <label for="pa-note">A line of your own <span class="help">(optional)</span></label>
            <input class="input" id="pa-note" name="note" maxlength="400">
        </div>
    </div>
    <label class="check mt-1"><input type="checkbox" name="no_vat" value="1"> Leave VAT off this one</label>

    <div class="row mt-2">
        <button class="btn btn-dark" type="submit" name="action" value="offer"><i class="fa-solid fa-calculator"></i> Work it out</button>
        <button class="btn btn-outline" type="submit" name="action" value="preview_offer"><i class="fa-solid fa-eye"></i> Read the email first</button>
        <button class="btn btn-brand" type="submit" name="action" value="send_offer"
                data-confirm="Send this pre-auction offer to the buyer?"><i class="fa-solid fa-paper-plane"></i> Send the offer</button>
    </div>

    <?php if ($charges): ?>
        <hr class="divider">
        <h3><?= e(vehicle_title($charges['vehicle'])) ?></h3>
        <?php if (!empty($charges['band_warning'])): ?>
            <p><span class="status-tag yellow">check this</span> <?= e($charges['band_warning']) ?></p>
        <?php elseif (!empty($charges['band']['banded'])): ?>
            <p class="help">Commitment on a <?= e(strtolower(category_label($charges['vehicle']['category']))) ?>
               is <?= e(commitment_rule($charges['vehicle'])) ?> — this one is within the band.</p>
        <?php endif; ?>
        <div class="table-wrap">
            <table class="table">
                <tbody>
                <?php foreach ($charges['lines'] as [$label, $value]): ?>
                    <tr>
                        <td><?= e($label) ?></td>
                        <td class="right"<?= $value < 0 ? ' style="color:#8f1022"' : '' ?>>
                            <?= $value < 0 ? '&minus; ' : '' ?><?= e(format_rand(abs((float) $value))) ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <tr><td><strong>Total due</strong></td>
                    <td class="right"><strong><?= e(format_rand($charges['total'])) ?></strong></td></tr>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</form>

<!-- ── Buyer's Code ─────────────────────────────────────────── -->
<form class="admin-card" method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="buyer_code">
    <h2>Send a Buyer&rsquo;s Code</h2>
    <p>Once the money reflects. The email carries the code on its own, with the warning to keep it private and never
       to give it out over the phone.</p>
    <div class="form-grid">
        <div class="field"><label for="bc-name">Buyer</label><input class="input" id="bc-name" name="name"></div>
        <div class="field"><label for="bc-email">Their email</label><input class="input" id="bc-email" name="email" type="email" required></div>
        <div class="field"><label for="bc-vehicle">Lot</label><input class="input" id="bc-vehicle" name="vehicle" list="lot-list" placeholder="AHG-521"></div>
        <div class="field">
            <label for="bc-code">The code</label>
            <input class="input" id="bc-code" name="code" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" required
                   placeholder="<?= random_int(100000, 999999) ?>">
            <span class="help">Six digits. The box shows a fresh suggestion each time this page loads.</span>
        </div>
        <div class="field">
            <label for="bc-department">Sent by</label>
            <select class="select" id="bc-department" name="department">
                <?php foreach (MAIL_DEPARTMENTS as $key => $department): ?>
                    <option value="<?= e($key) ?>"<?= $key === 'pre_auction' ? ' selected' : '' ?>><?= e($department['label']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="bc-when">Appointment <span class="help">(optional)</span></label>
            <input class="input" id="bc-when" name="appointment" maxlength="120" placeholder="Thursday 14 May, 10:00, at the warehouse">
        </div>
    </div>
    <button class="btn btn-brand mt-2" type="submit" data-confirm="Send the Buyer's Code to this buyer?">
        <i class="fa-solid fa-key"></i> Send the code
    </button>
</form>

<datalist id="lot-list">
    <?php foreach ($lots as $lot): ?>
        <option value="<?= e($lot['slug']) ?>">
            <?= e(trim($lot['year'] . ' ' . $lot['make'] . ' ' . $lot['model'])) ?>
            — <?= e((string) $lot['stock_code']) ?>
            — <?= e(format_rand($lot['current_bid'] ?? $lot['starting_bid'])) ?>
        </option>
    <?php endforeach; ?>
</datalist>

<?php endif; ?>

<!-- ── The waiting list ─────────────────────────────────────── -->
<div class="form-grid" style="align-items:start">
<?php if ($view === 'finance'): ?>
    <div class="admin-card table-wrap" id="applications" style="grid-column:1 / -1">
        <h2>Finance applications (<?= count($applications) ?>)</h2>
        <p class="help">Three steps: <strong>1</strong> quotation → client chooses a plan · <strong>2</strong> you check and send the deposit invoice; marking it
           paid (or <em>Deposit paid → approve</em>) · <strong>3</strong> sends the approval letter, the client books a viewing, you approve it or suggest open slots.</p>
        <?php if (!$applications): ?>
            <p class="text-muted mb-0">Nothing yet. They arrive from the in-house finance page.</p>
        <?php else: ?>
            <table class="table">
                <thead><tr><th>Who</th><th>Lot</th><th>Quotation &amp; plan</th><th>Asked</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($applications as $row): $d = json_decode((string) $row['details'], true) ?: []; ?>
                    <tr id="app-<?= (int) $row['id'] ?>"<?= $row['status'] === 'closed' ? ' class="is-done"' : '' ?>>
                        <td><strong><a href="<?= e(client_file_url((string) $row['email'], (string) $row['phone'])) ?>" title="Open the client file"><?= e((string) $row['name']) ?></a></strong><br>
                            <span class="help"><?= e((string) $row['email']) ?><?= $row['phone'] ? ' · ' . e((string) $row['phone']) : '' ?></span>
                            <?php if (!empty($d['bank'])): ?><br><span class="help"><i class="fa-solid fa-building-columns"></i> <?= e((string) $d['bank']) ?></span><?php endif; ?><?= application_tools($row, $view, $appCounts[(int) $row['id']] ?? 1) ?></td>
                        <td><?= $row['slug']
                            ? '<a href="' . e(vehicle_url($row)) . '" target="_blank" rel="noopener">' . e(vehicle_title($row)) . '</a>'
                            : '<span class="help">No lot named</span>' ?>
                            <?php if (!empty($d['deposit'])): ?><br><span class="help">deposit <?= e(format_rand((float) $d['deposit'])) ?></span><?php endif; ?>
                        </td>
                        <td><?php if (!empty($d['quote']['token'])): ?>
                                <a href="<?= e(finance_inhouse_link($d['quote'], true)) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-file-pdf"></i> <?= e($d['quote']['number']) ?></a>
                                <?php $mailed = finance_quote_email_state($d, (string) $row['email']); ?>
                                <br><?php if ($mailed['state'] === 'sent'): ?><span class="badge" style="background:#e6f4ea;color:#12125e"><i class="fa-solid fa-check"></i> Quotation emailed <?= e(format_datetime($mailed['at'], 'j M H:i')) ?></span>
                                <?php elseif ($mailed['state'] === 'failed'): ?><span class="badge" style="background:#fdecee;color:#8f1022"><i class="fa-solid fa-triangle-exclamation"></i> Quotation email did not go out</span>
                                <?php else: ?><span class="badge" style="background:#fff3cd;color:#7a5a00"><i class="fa-solid fa-circle-question"></i> No record the quotation was emailed</span><?php endif; ?>
                                <?php if (!empty($d['quote']['counter'])): ?><br><span class="badge" style="background:#fff3cd;color:#7a5a00">Deposit raised from <?= e(format_rand((float) $d['quote']['counter']['from'])) ?> to <?= e(format_rand((float) $d['quote']['deposit'])) ?></span><?php if (!empty($d['quote']['token'])): ?> <a class="small" href="<?= e(url('finance-quote.php', ['t' => $d['quote']['token'], 'letter' => 'deposit'])) ?>" target="_blank" rel="noopener">Deposit letter (PDF)</a><?php endif; ?><?php endif; ?>
                                <?php if (!empty($d['declined_at'])): ?><br><span class="badge" style="background:#fdecee;color:#8f1022">Declined <?= e(format_datetime($d['declined_at'], 'j M')) ?></span><?php endif; ?>
                                <?php if (!empty($d['choice'])): ?><br><span class="badge" style="background:#e6f4ea;color:#12125e"><?= (int) $d['choice']['months'] ?> months · R<?= e(number_format((float) $d['choice']['monthly'], 2, '.', ' ')) ?></span><?php endif; ?>
                                <?php $stage = finance_inhouse_stage($d); ?>
                                <br><span class="help"><strong>Step <?= $stage['step'] ?>/3</strong> · <?= e($stage['label']) ?></span>
                                <?php $wait = finance_inhouse_waiting($d); if ($wait): ?><br><span class="badge" style="background:<?= $wait['late'] ? '#fdecee;color:#8f1022' : '#fff3cd;color:#7a5a00' ?>">
                                    <?= $wait['late'] ? 'Late — ' : '' ?>client waiting since <?= e(format_datetime($wait['since'], 'D j M H:i')) ?></span><?php endif; ?>
                                <?php if (!empty($d['viewing']['date'])): ?><br><span class="help"><i class="fa-regular fa-calendar"></i> <?= e(finance_viewing_label($d['viewing']['date'], $d['viewing']['time'])) ?></span><?php endif; ?>
                                <?php if (!empty($d['docs'])): $sum = finance_doc_summary($d); ?>
                                    <details style="margin-top:.35rem;text-align:left"<?= $sum['pending'] > 0 ? ' open' : '' ?>>
                                        <summary class="help" style="cursor:pointer"><strong>Documents <?= $sum['received'] ?>/<?= $sum['total'] ?></strong>
                                            <?php $carriedN = count(array_filter($d['docs'], static fn($x) => !empty($x['carried_from']))); ?><?= $carriedN ? ' · <span style="color:#12125e">' . $carriedN . ' from an earlier application</span>' : '' ?>
                                            <?= $sum['payment'] ? ' · <span style="color:#12125e">proof of payment in</span>' : '' ?><?= $sum['pending'] ? ' · <span style="color:#7a5a00">' . $sum['pending'] . ' to check</span>' : '' ?></summary>
                                        <ul style="list-style:none;padding:0;margin:.4rem 0 0;display:grid;gap:.45rem">
                                            <?php foreach (FINANCE_DOCS as $key => [$label]): $doc = $d['docs'][$key] ?? null; if (!$doc) { continue; } ?>
                                                <li style="border-top:1px solid var(--line);padding-top:.35rem"><strong><?= e($label) ?></strong>
                                                    <span class="help"><?= e(['pending' => '· to check', 'ok' => '· accepted', 'redo' => '· asked again'][$doc['status']] ?? '') ?></span><br>
                                                    <?php foreach ($doc['files'] as $i => $f): ?><a href="<?= e(finance_doc_url($d['quote'], $key, $i)) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-paperclip"></i> file <?= $i + 1 ?></a> <?php endforeach; ?>
                                                    <?php if ($doc['status'] !== 'ok'): ?>
                                                        <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="enquiry_id" value="<?= (int) $row['id'] ?>"><input type="hidden" name="doc" value="<?= e($key) ?>">
                                                            <button class="btn btn-outline btn-sm" name="action" value="doc_ok" type="submit">Accept</button></form>
                                                    <?php endif; ?>
                                                    <?php if ($doc['status'] !== 'redo'): ?>
                                                        <form method="post" style="display:flex;gap:.3rem;margin-top:.25rem"><?= csrf_field() ?><input type="hidden" name="enquiry_id" value="<?= (int) $row['id'] ?>"><input type="hidden" name="doc" value="<?= e($key) ?>">
                                                            <input class="input" name="note" maxlength="300" placeholder="Why? e.g. too blurry" style="padding:.25rem .5rem;font-size:.85rem">
                                                            <button class="btn btn-outline btn-sm" name="action" value="doc_redo" type="submit">Ask again</button></form>
                                                    <?php endif; ?>
                                                </li>
                                            <?php endforeach; ?>
                                        </ul>
                                        <form method="post" class="mt-1"><?= csrf_field() ?><input type="hidden" name="enquiry_id" value="<?= (int) $row['id'] ?>">
                                            <button class="btn btn-outline btn-sm" name="action" value="docs_delete" data-confirm="Delete this client's uploaded documents for good?">Delete documents now</button></form>
                                    </details>
                                <?php endif; ?>
                            <?php elseif ($row['slug']): ?><span class="badge" style="background:#fdecee;color:#8f1022"><i class="fa-solid fa-triangle-exclamation"></i> No quotation sent yet</span>
                            <?php else: ?><span class="help">—</span><?php endif; ?></td>
                        <td class="help"><?= e(format_datetime($row['created_at'], 'j M')) ?></td>
                        <td style="white-space:nowrap">
                            <?php if (!empty($d['quote']['token']) && ($wa = finance_admin_whatsapp(['details' => $d] + $row)) !== ''): ?>
                                <a class="btn btn-sm" style="background:#25d366;color:#fff;border-color:#25d366" href="<?= e($wa) ?>" target="_blank" rel="noopener" title="WhatsApp the client: next step and their progress link"><i class="fa-brands fa-whatsapp"></i> WhatsApp</a>
                            <?php endif; ?>
                            <?php if (!empty($d['invoice_id'])): ?><?= invoice_share_button((int) $d['invoice_id']) ?><?php endif; ?>
                            <?php $stageKey = finance_inhouse_stage($d)['key']; $hidden = csrf_field() . '<input type="hidden" name="enquiry_id" value="' . (int) $row['id'] . '">'; ?>
                            <?php $quoteMailed = !empty($d['quote']['token']) && finance_quote_email_state($d, (string) $row['email'])['state'] === 'sent'; ?>
                            <?php if (in_array($stageKey, ['quoted', 'chosen'], true) && empty($d['invoice_id']) && empty($d['approved_at'])): ?>
                                <details class="fin-deposit-decide" style="margin:.2rem 0 .35rem"><summary class="btn btn-outline btn-sm">Deposit <?= e(format_rand((float) $d['quote']['deposit'])) ?>: suggest or decline</summary>
                                    <form method="post" class="bn-admin-form" style="min-width:230px"><?= $hidden ?>
                                        <label class="help">Deposit we can approve (R)
                                            <input class="input" name="deposit" inputmode="decimal" value="<?= e((string) (int) (ceil(((float) $d['quote']['deposit'] * 1.5) / 500) * 500)) ?>"></label>
                                        <input class="input" name="note" maxlength="400" placeholder="A line of your own (optional)">
                                        <button class="btn btn-brand btn-sm" name="action" value="fin_counter" data-confirm="Send <?= e((string) $row['name']) ?> an updated quotation at this deposit?">Suggest this deposit</button>
                                        <button class="btn btn-outline btn-sm" name="action" value="fin_decline" data-confirm="Decline <?= e((string) $row['name']) ?>'s finance application? They are told politely.">Decline application</button>
                                    </form></details>
                            <?php endif; ?>
                            <?php if ($stageKey === 'chosen' && !$quoteMailed && empty($d['invoice_id'])): ?>
                                <form method="post" style="display:inline"><?= $hidden ?><input type="hidden" name="action" value="resend_fq">
                                    <button class="btn btn-brand btn-sm" type="submit" title="The client has no quotation by email yet — send it before the invoice"><i class="fa-solid fa-paper-plane"></i> Send quotation first</button></form>
                            <?php elseif ($stageKey === 'chosen'): ?><a class="btn btn-brand btn-sm" href="<?= !empty($d['invoice_id'])
                                ? url('admin/invoice-review.php', ['id' => $d['invoice_id'], 'mode' => 'invoice_bank'])
                                : url('admin/enquiries.php', ['id' => $row['id']]) . '#draft-invoice' ?>" title="Check and send the deposit invoice"><?= !empty($d['invoice_id']) ? 'Review &amp; send invoice' : 'Approve deposit → invoice' ?></a><?php endif; ?>
                            <?php if (in_array($stageKey, ['chosen', 'invoiced'], true)): ?>
                                <form method="post" style="display:inline"><?= $hidden ?><input type="hidden" name="action" value="fin_approve">
                                    <button class="btn btn-<?= $stageKey === 'invoiced' ? 'brand' : 'outline' ?> btn-sm" type="submit" data-confirm="Has the <?= e(format_rand((float) $d['quote']['deposit'])) ?> deposit reflected in our account? This sends <?= e((string) $row['name']) ?> the approval letter.">Deposit paid → approve</button></form>
                            <?php endif; ?>
                            <?php if ($stageKey === 'invoiced'): ?><?= followup_admin_html(['details' => $d] + $row, $hidden) ?><?php endif; ?>
                            <?php if (!empty($d['approved_at'])): $finCode = finance_buyer_code(['details' => $d] + $row); ?>
                                <div class="fu-admin"><span class="badge" style="background:#05053a;color:#fff;letter-spacing:.15em">CODE <?= e($finCode) ?></span>
                                    <?= !empty($d['whatsapp_ok']) ? '<span class="badge" style="background:#e6f4ea;color:#12125e"><i class="fa-brands fa-whatsapp"></i> Wants WhatsApp</span>' : '' ?>
                                    <?= !empty($d['arrived_at']) ? '<span class="badge" style="background:#e6f4ea;color:#12125e">Arrived ' . e(format_datetime($d['arrived_at'], 'j M H:i')) . '</span>' : '' ?>
                                    <form method="post" target="_blank" style="display:inline"><?= $hidden ?><button class="btn btn-sm" style="background:#25d366;color:#fff;border-color:#25d366" name="action" value="fin_code_wa"><i class="fa-brands fa-whatsapp"></i> WhatsApp the Buyer's Code</button></form>
                                    <form method="post" class="row" style="gap:.3rem;margin-top:.3rem"><?= $hidden ?><input class="input" name="section" maxlength="80" value="<?= e((string) ($d['section'] ?? '')) ?>" placeholder="Yard section / bay (for security)" style="max-width:14rem">
                                        <button class="btn btn-outline btn-sm" name="action" value="fin_section">Save</button></form></div>
                            <?php endif; ?>
                            <?php if (in_array($stageKey, ['approved', 'viewing_requested', 'viewing_offered', 'viewing_confirmed'], true) && empty($d['sold_at'])): ?>
                                <form method="post" style="display:inline"><?= $hidden ?><input type="hidden" name="action" value="fin_sold">
                                    <button class="btn btn-outline btn-sm" type="submit" data-confirm="Agreement signed and the vehicle collected? Mark it sold on finance.">Mark sold</button></form>
                            <?php endif; ?>
                            <?php if ($stageKey === 'viewing_requested'): ?>
                                <form method="post" style="display:inline"><?= $hidden ?><input type="hidden" name="action" value="viewing_ok">
                                    <button class="btn btn-brand btn-sm" type="submit">Approve viewing</button></form>
                            <?php endif; ?>
                            <?php if (in_array($stageKey, ['viewing_requested', 'viewing_offered', 'viewing_confirmed', 'approved'], true)): ?>
                                <details style="margin-top:.35rem"><summary class="btn btn-outline btn-sm">Suggest slots</summary>
                                    <form method="post" class="mt-1" style="display:grid;gap:.35rem;min-width:220px"><?= $hidden ?><input type="hidden" name="action" value="viewing_offer">
                                        <?php for ($i = 0; $i < 3; $i++): ?><input class="input" type="datetime-local" name="slot[]" step="1800"<?= $i === 0 ? ' required' : '' ?>><?php endfor; ?>
                                        <input class="input" name="note" maxlength="300" placeholder="A line of your own (optional)">
                                        <button class="btn btn-brand btn-sm" type="submit">Send these slots</button>
                                    </form></details>
                            <?php endif; ?>
                            <?php if (!empty($d['quote']['token'])): ?>
                                <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="resend_fq"><input type="hidden" name="enquiry_id" value="<?= (int) $row['id'] ?>">
                                    <?php if ($stageKey !== 'chosen' || $quoteMailed || !empty($d['invoice_id'])): ?>
                                    <button class="btn btn-<?= $quoteMailed ? 'outline' : 'brand' ?> btn-sm" type="submit"<?= $quoteMailed ? ' data-confirm="Email this quotation (with the PDF) to ' . e((string) $row['email']) . ' again?"' : '' ?>><?= $quoteMailed ? 'Resend quotation' : '<i class="fa-solid fa-paper-plane"></i> Send quotation' ?></button>
                                    <?php endif; ?></form>
                            <?php elseif ($row['slug'] && !empty($row['vehicle_id']) && ($fv = find_vehicle(null, (int) $row['vehicle_id'])) && finance_inhouse_price($fv) <= 0): ?>
                                <span class="help" style="display:block;max-width:220px;white-space:normal">This vehicle is no longer on finance (it has bids) — offer another one.</span>
                                <a class="btn btn-brand btn-sm" href="<?= url('admin/finance.php', ['use' => $row['id'], 'view' => 'tools']) ?>#finance">Quote by hand</a>
                            <?php elseif ($row['slug']): ?>
                                <form method="post" style="display:inline"><?= $hidden ?><input type="hidden" name="action" value="resend_fq">
                                    <button class="btn btn-brand btn-sm" type="submit" data-confirm="Create the quotation for <?= e((string) $row['name']) ?> (deposit <?= e(format_rand(max((float) ($d['deposit'] ?? 0), finance_inhouse_min_deposit($row)))) ?>) and email it with the PDF?"><i class="fa-solid fa-paper-plane"></i> Send quotation</button></form>
                                <a class="btn btn-outline btn-sm" href="<?= url('admin/finance.php', ['use' => $row['id'], 'view' => 'tools']) ?>#finance">Quote by hand</a>
                            <?php else: ?>
                                <a class="btn btn-outline btn-sm" href="<?= url('admin/finance.php', ['use' => $row['id'], 'view' => 'tools']) ?>#finance">Quote</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

<?php endif; if ($view === 'buynow'): ?>
    <div class="admin-card table-wrap" id="buynow" style="grid-column:1 / -1">
        <h2>Pre-Auction requests (<?= count($reservations) ?>)</h2>
        <?php $letterMissing = buynow_letter_missing(); if ($letterMissing): ?>
            <div class="bn-gate-admin" style="border-left-color:#0d1270">
                <div><strong><i class="fa-solid fa-envelope-open-text"></i> <?= count($letterMissing) ?> client<?= count($letterMissing) === 1 ? ' has' : 's have' ?> not had the commitment letter</strong>
                    <span class="help">Older requests from before the letter went out automatically, or where the email failed: <?= e(implode(', ', array_map(static fn($a) => $a['name'], array_slice($letterMissing, 0, 6)))) ?><?= count($letterMissing) > 6 ? ' and ' . (count($letterMissing) - 6) . ' more' : '' ?>.</span></div>
                <form method="post"><?= csrf_field() ?><button class="btn btn-brand btn-sm" name="action" value="bn_letter_all" data-confirm="Email the commitment letter to <?= count($letterMissing) ?> client<?= count($letterMissing) === 1 ? '' : 's' ?>, asking each to confirm they understood?"><i class="fa-solid fa-paper-plane"></i> Send the letter to <?= count($letterMissing) === 1 ? 'them' : 'all ' . count($letterMissing) ?></button></form>
            </div>
        <?php endif; ?>
        <?php $gateUrl = gate_link(); $todayVisitors = buynow_expected(date('Y-m-d')); ?>
        <div class="bn-gate-admin">
            <div><strong><i class="fa-solid fa-shield-halved"></i> Security gate check</strong>
                <span class="help">Give this link to the guard at head office: they type the Buyer's Code and see who it is, which vehicle, the yard section and the appointment.
                    <?= $todayVisitors ? '<strong>' . count($todayVisitors) . ' Pre-Auction visitor' . (count($todayVisitors) === 1 ? '' : 's') . ' expected today.</strong>' : 'No Pre-Auction visitors booked for today.' ?></span></div>
            <div class="row" style="gap:.4rem;flex-wrap:wrap">
                <a class="btn btn-outline btn-sm" href="<?= e($gateUrl) ?>" target="_blank" rel="noopener">Open gate check</a>
                <a class="btn btn-sm" style="background:#25d366;color:#fff;border-color:#25d366" href="<?= e('https://wa.me/?text=' . rawurlencode('Momentum gate check — open this on the gate phone and enter the visitor\'s Buyer\'s Code: ' . $gateUrl)) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> Send to the guard</a>
            </div>
        </div>
        <p class="help">Five steps: <strong>1</strong> request (their commitment % and viewing time) · <strong>2</strong> you approve it, suggest a % or decline — the commitment
           letter goes by itself · <strong>3</strong> they confirm they are going ahead (with gate-pass details), then you review and send the commitment invoice; they upload proof of payment · <strong>4</strong> <em>Paid → send Buyer's Code</em>
           sends the code letter · <strong>5</strong> after the test drive they choose: balance invoice, or refund.</p>
        <?php if (!$reservations): ?>
            <p class="text-muted mb-0">Nothing yet. They arrive from the Pre-Auction page and the lot pages.</p>
        <?php else: ?>
            <table class="table">
                <thead><tr><th>Who</th><th>Vehicle &amp; commitment</th><th>Stage</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($reservations as $row): $d = json_decode((string) $row['details'], true) ?: []; $bnRow = $d['bn'] ?? null; ?>
                    <tr id="app-<?= (int) $row['id'] ?>"<?= $row['status'] === 'closed' ? ' class="is-done"' : '' ?>>
                        <td><strong><a href="<?= e(client_file_url((string) $row['email'], (string) $row['phone'])) ?>" title="Open the client file"><?= e((string) $row['name']) ?></a></strong><br>
                            <span class="help"><?= e((string) $row['email']) ?><?= $row['phone'] ? ' · ' . e((string) $row['phone']) : '' ?></span><br>
                            <span class="help"><?= e(format_datetime($row['created_at'], 'j M H:i')) ?></span>
                            <?php if (!empty($d['bank'])): ?><br><span class="help"><i class="fa-solid fa-building-columns"></i> <?= e((string) $d['bank']) ?></span><?php endif; ?><?= application_tools($row, $view, $appCounts[(int) $row['id']] ?? 1) ?></td>
                        <td><?= $row['slug'] ? '<a href="' . e(vehicle_url($row)) . '" target="_blank" rel="noopener">' . e(vehicle_title($row)) . '</a>' : '<span class="help">No lot named</span>' ?>
                            <?php if (!$bnRow || (empty($bnRow['paid_at']) && empty($bnRow['buying_at']) && empty($bnRow['refund_at']) && empty($bnRow['moved_at']))): ?>
                                <br><button class="btn btn-outline btn-sm mt-1" type="button" data-pick-vehicle="<?= (int) $row['id'] ?>" data-pick-name="<?= e((string) $row['name']) ?>"><i class="fa-solid fa-car-side"></i> Change vehicle</button>
                            <?php endif; ?>
                            <?php foreach (array_slice($d['vehicle_changes'] ?? [], -1) as $vc): ?><br><span class="help"><i class="fa-solid fa-right-left"></i> Changed from <?= e((string) $vc['from']) ?> · <?= e(format_datetime($vc['at'], 'j M')) ?></span><?php endforeach; ?>
                            <?php if ($bnRow): $fg = buynow_figures($bnRow); ?>
                                <br><span class="help">Price <?= e(format_rand($fg['price'])) ?> · asked <?= (int) $bnRow['percent'] ?>%<?= isset($bnRow['approved_percent']) ? ' · approved ' . (int) $bnRow['approved_percent'] . '%' : (isset($bnRow['office_percent']) ? ' · suggested ' . (int) $bnRow['office_percent'] . '%' : '') ?></span>
                                <br><strong><?= e(format_rand($fg['commitment'])) ?></strong> <span class="help">commitment · balance <?= e(format_rand($fg['balance'])) ?></span>
                                <?php if (!empty($d['viewing']['date'])): ?><br><span class="help"><i class="fa-regular fa-calendar"></i> <?= e(finance_viewing_label($d['viewing']['date'], $d['viewing']['time'])) ?> · <?= e(['requested' => 'preferred time — confirm or reschedule once the Buyer\'s Code is out', 'offered' => 'new times offered', 'confirmed' => 'confirmed'][$d['viewing']['status'] ?? ''] ?? '') ?><?= (int) ($d['viewing']['mechanic'] ?? 0) ? ' · with mechanic' : '' ?></span><?php endif; ?>
                                <?php if (!empty($bnRow['gate'])): $g = $bnRow['gate']; ?><br><span class="help"><i class="fa-solid fa-id-badge"></i> Gate pass: ID ••••<?= e((string) $g['id_last4']) ?> · <?= (int) $g['people'] ?> <?= (int) $g['people'] === 1 ? 'person' : 'people' ?><?= $g['mechanic'] !== '' ? ' · mechanic ' . e($g['mechanic']) : '' ?><?= $g['car_reg'] !== '' ? ' · car ' . e($g['car_reg']) : '' ?></span><?php endif; ?>
                                <?php if (!empty($bnRow['arrived_at'])): ?><br><span class="badge" style="background:#e6f4ea;color:#12125e"><i class="fa-solid fa-door-open"></i> Arrived <?= e(format_datetime($bnRow['arrived_at'], 'j M H:i')) ?></span><?php endif; ?>
                                <?php foreach ($d['docs']['payment']['files'] ?? [] as $i => $file): ?><br><a href="<?= e(finance_doc_url($bnRow, 'payment', $i)) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-paperclip"></i> proof of payment <?= $i + 1 ?></a><?php endforeach; ?>
                                <?php if (!empty($bnRow['refund_id']) && ($rf = find_refund((int) $bnRow['refund_id']))): ?><br><span class="help">Refund <?= e(format_rand((float) $rf['amount'])) ?> · <strong><?= e(REFUND_STATUSES[$rf['status']] ?? $rf['status']) ?></strong> — <a href="<?= url('admin/refunds.php') ?>">Admin → Refunds</a></span><?php endif; ?>
                            <?php endif; ?></td>
                        <td><?php if ($bnRow): $st = buynow_stage($d); ?><strong>Step <?= $st['step'] ?>/5</strong><br><span class="help"><?= e($st['label']) ?></span>
                                <?php if (in_array($st['key'], ['requested', 'countered', 'approved', 'invoiced'], true) && ($others = vehicle_open_requests((int) $bnRow['vehicle_id'], (int) $row['id'])) > 0): ?>
                                    <br><span class="badge" style="background:#fff3cd;color:#7a5a00"><?= $others ?> other request<?= $others === 1 ? '' : 's' ?> on this vehicle — first to pay gets it</span><?php endif; ?>
                                <?php if ((int) ($row['bid_count'] ?? 0) > 0 && in_array($st['key'], ['requested', 'countered', 'approved', 'invoiced'], true)): ?><br><span class="badge" style="background:#fdecee;color:#8f1022">Has taken a bid — no longer Pre-Auction</span><?php endif; ?>
                            <?php else: ?><span class="help">Older request</span><?php endif; ?></td>
                        <td style="min-width:200px">
                            <?php if (!$bnRow): ?>
                                <?php if ($row['slug'] && (int) ($row['bid_count'] ?? 0) === 0): [$mn, $mx] = buynow_range(); ?>
                                    <form method="post" class="bn-admin-form"><?= csrf_field() ?><input type="hidden" name="enquiry_id" value="<?= (int) $row['id'] ?>">
                                        <span class="help">No percentage chosen — offer one:</span>
                                        <div class="row" style="gap:.3rem"><select class="select" name="percent" style="max-width:6rem"><?php for ($p = $mn; $p <= $mx; $p += 5): ?><option value="<?= $p ?>"><?= $p ?>%</option><?php endfor; ?></select>
                                            <button class="btn btn-brand btn-sm" name="action" value="bn_offer_percent" data-confirm="Send <?= e((string) $row['name']) ?> the Pre-Auction commitment letter at this percentage, asking them to confirm they understood?">Send letter</button></div>
                                    </form>
                                <?php endif; ?>
                                <a class="btn btn-outline btn-sm" href="<?= url('admin/finance.php', ['use' => $row['id'], 'view' => 'tools']) ?>#pre-auction">Offer</a>
                            <?php else: $key = buynow_stage($d)['key']; $app = ['details' => $d] + $row; $hid = csrf_field() . '<input type="hidden" name="enquiry_id" value="' . (int) $row['id'] . '">'; ?>
                                <?php if (($wa = buynow_whatsapp($app)) !== ''): ?><a class="btn btn-sm" style="background:#25d366;color:#fff;border-color:#25d366" href="<?= e($wa) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> WhatsApp</a><?php endif; ?>
                                <a class="btn btn-outline btn-sm" href="<?= e(buynow_link($app)) ?>" target="_blank" rel="noopener">Their page</a>
                                <?php if (empty($bnRow['confirmed_at']) && in_array($key, ['requested', 'confirm', 'countered', 'approved'], true) && trim((string) $row['phone']) !== ''): ?>
                                    <form method="post" target="_blank" style="display:inline"><?= $hid ?><button class="btn btn-sm" style="background:#25d366;color:#fff;border-color:#25d366" name="action" value="bn_wa_letter"
                                        title="WhatsApp the commitment letter (PDF link) and ask them to confirm"><i class="fa-brands fa-whatsapp"></i> WhatsApp the letter</button></form>
                                <?php endif; ?>
                                <?php if (in_array($key, ['requested', 'countered'], true)): ?>
                                    <form method="post" class="bn-admin-form"><?= $hid ?>
                                        <input class="input" name="note" maxlength="300" placeholder="A line of your own (optional)">
                                        <label class="help">Admin charge if they withdraw (R) <input class="input" name="fee" inputmode="decimal" value="<?= e((string) (int) buynow_withdrawal_fee()) ?>"></label>
                                        <?php if ($key === 'requested'): ?><button class="btn btn-brand btn-sm" name="action" value="bn_approve">Approve <?= (int) $bnRow['percent'] ?>%</button><?php endif; ?>
                                        <div class="row" style="gap:.3rem"><select class="select" name="percent" style="max-width:6rem"><?php [$mn, $mx] = buynow_range(); for ($p = $mn; $p <= $mx; $p += 5): ?><option<?= $p === max($mn, (int) $bnRow['percent'] + 10) ? ' selected' : '' ?>><?= $p ?></option><?php endfor; ?></select>
                                            <button class="btn btn-outline btn-sm" name="action" value="bn_counter">Suggest this %</button></div>
                                        <button class="btn btn-outline btn-sm" name="action" value="bn_decline" data-confirm="Decline this Pre-Auction request?">Decline</button>
                                    </form>
                                <?php endif; ?>
                                <?php if (in_array($key, ['requested', 'confirm', 'approved', 'countered'], true) && empty($bnRow['confirmed_at'])): ?>
                                    <form method="post" style="display:inline"><?= $hid ?><button class="btn btn-<?= $key === 'approved' ? 'brand' : 'outline' ?> btn-sm" name="action" value="bn_letter"
                                        title="Email the commitment letter and ask them to confirm they understood before going further"><i class="fa-solid fa-envelope-open-text"></i> <?= !empty($bnRow['letter_sent_at']) ? 'Resend letter' : 'Send letter to confirm' ?></button></form>
                                    <?php if (!empty($bnRow['letter_failed_at']) && empty($bnRow['letter_sent_at'])): ?><span class="badge" style="background:#fdecee;color:#8f1022;display:inline-block;margin-top:.2rem">Letter email did not go out</span><?php elseif (empty($bnRow['letter_sent_at']) && empty($bnRow['letter_whatsapp_at'])): ?><span class="badge" style="background:#fff3cd;color:#7a5a00;display:inline-block;margin-top:.2rem">No letter yet</span><?php endif; ?>
                                    <?php if (!empty($bnRow['letter_sent_at'])): ?><span class="help" style="display:block">Letter emailed <?= e(format_datetime($bnRow['letter_sent_at'], 'j M H:i')) ?></span><?php endif; ?>
                                    <?php if (!empty($bnRow['letter_whatsapp_at'])): ?><span class="help" style="display:block">Letter on WhatsApp <?= e(format_datetime($bnRow['letter_whatsapp_at'], 'j M H:i')) ?></span><?php endif; ?>
                                <?php endif; ?>
                                <?php if ($key === 'confirm'): ?>
                                    <span class="help" style="display:block;white-space:normal">Waiting for <?= e((string) $row['name']) ?> to confirm on their page that they are going ahead. WhatsApp them a nudge.</span>
                                    <details style="margin-top:.3rem"><summary class="btn btn-outline btn-sm">They confirmed by phone</summary>
                                        <form method="post" class="bn-admin-form"><?= $hid ?>
                                            <input class="input" name="id_number" placeholder="Their ID or passport number" autocomplete="off" required>
                                            <select class="select" name="people"><?php for ($n = 1; $n <= 4; $n++): ?><option value="<?= $n ?>"><?= $n ?> <?= $n === 1 ? 'person' : 'people' ?></option><?php endfor; ?></select>
                                            <button class="btn btn-brand btn-sm" name="action" value="bn_confirm_for">Confirmed — draft the invoice</button></form></details>
                                <?php endif; ?>
                                <?php if (in_array($key, ['confirm', 'approved', 'invoiced', 'paid'], true)): ?>
                                    <form method="post" class="bn-admin-form bn-section-form"><?= $hid ?>
                                        <label class="help">Yard section / bay (for security)
                                            <span class="row" style="gap:.3rem"><input class="input" name="section" maxlength="80" value="<?= e((string) ($bnRow['section'] ?? '')) ?>" placeholder="e.g. Section B, bay 12">
                                            <button class="btn btn-outline btn-sm" name="action" value="bn_section">Save</button></span></label></form>
                                <?php endif; ?>
                                <?php if (in_array($key, ['approved', 'invoiced'], true) && !empty($bnRow['invoice_id'])): ?>
                                    <?php if ($key === 'approved'): ?><a class="btn btn-brand btn-sm" href="<?= url('admin/invoice-review.php', ['id' => $bnRow['invoice_id'], 'mode' => 'invoice_bank']) ?>">Review &amp; send invoice</a><?php endif; ?>
                                    <form method="post" style="display:inline"><?= $hid ?><button class="btn btn-<?= $key === 'invoiced' ? 'brand' : 'outline' ?> btn-sm" name="action" value="bn_paid" data-confirm="Has the <?= e(format_rand(buynow_figures($bnRow)['commitment'])) ?> commitment reflected in our bank account? This sends the Buyer's Code letter.">Paid → send Buyer's Code</button></form>
                                <?php endif; ?>
                                <?php if (!empty($bnRow['invoice_id']) && !in_array($key, ['requested', 'declined'], true)): ?><?= invoice_share_button((int) $bnRow['invoice_id']) ?><?php endif; ?>
                                <?php if (!empty($bnRow['balance_invoice_id'])): ?><?= invoice_share_button((int) $bnRow['balance_invoice_id'], 'WhatsApp balance invoice PDF') ?><?php endif; ?>
                                <?php if ($key === 'invoiced'): ?><?= followup_admin_html($app, $hid) ?><?php endif; ?>
                                <?php if (in_array($key, ['paid', 'buying'], true)): ?><form method="post" target="_blank" style="display:inline"><?= $hid ?><button class="btn btn-sm" style="background:#25d366;color:#fff;border-color:#25d366" name="action" value="bn_code_wa"><i class="fa-brands fa-whatsapp"></i> WhatsApp the Buyer's Code</button></form><?= !empty($d['whatsapp_ok']) ? ' <span class="badge" style="background:#e6f4ea;color:#12125e">Wants WhatsApp</span>' : '' ?><?php endif; ?>
                                <?php if ($key === 'buying'): ?><form method="post" style="display:inline"><?= $hid ?><button class="btn btn-brand btn-sm" name="action" value="bn_balance"><?= empty($bnRow['balance_invoice_id']) ? 'Balance invoice' : 'Balance invoice (open)' ?></button></form>
                                    <?php if (empty($bnRow['sold_at'])): ?><form method="post" style="display:inline"><?= $hid ?><button class="btn btn-outline btn-sm" name="action" value="bn_sold" data-confirm="Balance paid and the vehicle collected? Mark it sold.">Mark sold</button></form><?php else: ?><span class="help">Sold</span><?php endif; ?>
                                <?php endif; ?>
                                <?php if ($key === 'refund' && empty($bnRow['released_at'])): ?><form method="post" style="display:inline"><?= $hid ?><button class="btn btn-outline btn-sm" name="action" value="bn_release" data-confirm="Put the vehicle back on sale?">Put back on sale</button></form><?php endif; ?>
                                <?php if ($key === 'refund'): ?><a class="btn btn-outline btn-sm" href="<?= url('admin/refunds.php') ?>">Pay it in Refunds</a><?php endif; ?>
                                <?php if ($key === 'expired'): ?><form method="post" style="display:inline"><?= $hid ?><button class="btn btn-brand btn-sm" name="action" value="bn_renew">Renew invoice</button></form><?php endif; ?>
                                <?php if (!empty($d['docs']['payment']['files'])): ?><form method="post" style="display:inline"><?= $hid ?><input type="hidden" name="back" value="buynow"><button class="btn btn-outline btn-sm" name="action" value="docs_delete" data-confirm="Delete this buyer's uploaded documents for good?">Delete documents now</button></form><?php endif; ?>
                                <?php if (!in_array($key, ['declined', 'buying', 'refund'], true) && !empty($d['viewing'])): ?>
                                    <?php if (($d['viewing']['status'] ?? '') === 'requested'): ?><form method="post" style="display:inline"><?= $hid ?><button class="btn btn-outline btn-sm" name="action" value="bn_view_ok">Approve viewing</button></form><?php endif; ?>
                                    <details style="margin-top:.3rem"><summary class="btn btn-outline btn-sm">Suggest viewing slots</summary>
                                        <form method="post" class="bn-admin-form"><?= $hid ?>
                                            <?php for ($i = 0; $i < 3; $i++): ?><input class="input" type="datetime-local" name="slot[]" step="1800"><?php endfor; ?>
                                            <input class="input" name="note" maxlength="300" placeholder="A line of your own (optional)">
                                            <button class="btn btn-brand btn-sm" name="action" value="bn_view_offer">Send these slots</button></form></details>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
    <?php $pickLots = buynow_picker_lots(); ?>
    <dialog id="vehiclePicker" class="vp-dialog">
        <form method="post" class="vp-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="bn_vehicle">
            <input type="hidden" name="enquiry_id" value="">
            <div class="vp-head">
                <strong>Change the vehicle for <span data-vp-name></span></strong>
                <button class="btn btn-outline btn-sm" type="button" data-vp-close>Close</button>
            </div>
            <input class="input" type="search" placeholder="Search make, model, year or stock no." data-vp-search>
            <p class="help mb-0">Only vehicles on Pre-Auction (no bids) are shown. Check the photo so the right one is picked. Any unpaid invoice for the old vehicle is cancelled and a new one is drafted for you to check and send.</p>
            <div class="vp-grid">
                <?php foreach ($pickLots as $pl): ?>
                    <label class="vp-item" data-vp-text="<?= e(strtolower($pl['title'] . ' ' . $pl['stock'])) ?>">
                        <input type="radio" name="vehicle_id" value="<?= $pl['id'] ?>" required>
                        <?php if ($pl['photo'] !== ''): ?><img src="<?= e($pl['photo']) ?>" alt="" loading="lazy"><?php else: ?><span class="vp-nophoto"><i class="fa-solid fa-car"></i> No photo</span><?php endif; ?>
                        <span class="vp-title"><?= e($pl['title']) ?></span>
                        <span class="help"><?= e(trim(($pl['stock'] !== '' ? 'Stock ' . $pl['stock'] : '') . ($pl['km'] !== '' ? ' · ' . $pl['km'] : ''), ' ·')) ?></span>
                        <strong><?= e(format_rand($pl['price'])) ?></strong>
                    </label>
                <?php endforeach; ?>
                <?php if (!$pickLots): ?><p class="help">No vehicles are on Pre-Auction right now.</p><?php endif; ?>
            </div>
            <div class="vp-foot"><button class="btn btn-brand" type="submit"><i class="fa-solid fa-check"></i> Put this vehicle on their enquiry</button></div>
        </form>
    </dialog>
    <style>
        .vp-dialog{width:min(960px,96vw);max-height:92vh;border:0;border-radius:14px;padding:0}
        .vp-dialog::backdrop{background:rgba(0,0,0,.55)}
        .vp-form{display:flex;flex-direction:column;gap:.6rem;padding:1rem;max-height:92vh}
        .vp-head{display:flex;justify-content:space-between;align-items:center;gap:.5rem}
        .vp-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:.6rem;overflow:auto;flex:1;min-height:200px}
        .vp-item{display:flex;flex-direction:column;gap:.15rem;border:2px solid #e3e8e5;border-radius:10px;padding:.4rem;cursor:pointer;font-size:.85rem}
        .vp-item input{position:absolute;opacity:0}
        .vp-item img,.vp-nophoto{width:100%;aspect-ratio:4/3;object-fit:cover;border-radius:6px;background:#f2f4f3;display:flex;align-items:center;justify-content:center;color:#888}
        .vp-item:has(input:checked){border-color:#1d1d6d;box-shadow:0 0 0 3px rgba(31,107,58,.2)}
        .vp-title{font-weight:600;line-height:1.2}
        .vp-foot{display:flex;justify-content:flex-end}
    </style>
    <script>
    (function () {
        var dlg = document.getElementById('vehiclePicker');
        if (!dlg) return;
        document.addEventListener('click', function (ev) {
            var b = ev.target.closest('[data-pick-vehicle]');
            if (!b) return;
            dlg.querySelector('[name=enquiry_id]').value = b.getAttribute('data-pick-vehicle');
            dlg.querySelector('[data-vp-name]').textContent = b.getAttribute('data-pick-name');
            dlg.showModal();
        });
        dlg.querySelector('[data-vp-close]').addEventListener('click', function () { dlg.close(); });
        dlg.querySelector('[data-vp-search]').addEventListener('input', function () {
            var q = this.value.toLowerCase().trim();
            dlg.querySelectorAll('.vp-item').forEach(function (it) {
                it.style.display = !q || q.split(/\s+/).every(function (w) { return it.getAttribute('data-vp-text').indexOf(w) > -1; }) ? '' : 'none';
            });
        });
        dlg.querySelector('form').addEventListener('submit', function (ev) {
            var pick = dlg.querySelector('[name=vehicle_id]:checked');
            if (pick && !confirm('Put ' + pick.closest('.vp-item').querySelector('.vp-title').textContent + ' on this enquiry?')) ev.preventDefault();
        });
    })();
    </script>
<?php endif; ?>
</div>

<?php if ($view === 'settings'): ?>
<form class="admin-card" method="post" id="popia">
    <?= csrf_field() ?><input type="hidden" name="action" value="popia">
    <h2>Client documents and POPIA</h2>
    <p>IDs, bank statements, payslips and proofs of payment that clients upload are deleted automatically once a deal has been finished
       (sold, refunded, declined or expired) for the number of days below. Refund account numbers are masked to the last four digits after the same time.
       Applications nobody finished are cleaned up after a year. Every row also has <em>Delete documents now</em>.</p>
    <div class="row" style="gap:.6rem;align-items:flex-end;flex-wrap:wrap">
        <div class="field mb-0"><label for="keep_days">Keep documents for (days after the deal is finished)</label>
            <input class="input" id="keep_days" name="keep_days" type="number" min="7" max="730" value="<?= popia_keep_days() ?>"></div>
        <button class="btn btn-brand" type="submit"><i class="fa-solid fa-shield-halved"></i> Save and clean up now</button>
    </div>
</form>

<!-- ── The rules ────────────────────────────────────────────── -->
<form class="admin-card" method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="rules">
    <h2>The lending rules</h2>
    <p>What the quotation above applies. Change them here rather than in the code, and every quotation from now on
       uses the new figures.</p>
    <div class="form-grid">
        <div class="field">
            <label for="r-min">We finance from (R)</label>
            <input class="input" id="r-min" name="finance_min_price" inputmode="decimal" value="<?= e($amount($rules['min_price'])) ?>">
            <span class="help">Anything cheaper is declined, with the reason explained to the customer.</span>
        </div>
        <div class="field">
            <label for="r-max">…up to (R)</label>
            <input class="input" id="r-max" name="finance_max_price" inputmode="decimal"
                   value="<?= $rules['max_price'] > 0 ? e($amount($rules['max_price'])) : '' ?>">
            <span class="help">Leave blank for no ceiling.</span>
        </div>
        <div class="field">
            <label for="r-pct">Start-up deposit (% of the price)</label>
            <input class="input" id="r-pct" name="finance_deposit_percent" inputmode="decimal" value="<?= e($amount($rules['deposit_percent'])) ?>">
            <span class="help">The minimum to start an agreement. At <?= e($amount($rules['deposit_percent'])) ?>%
                a <?= e(format_rand($rules['min_price'])) ?> vehicle needs
                <?= e(format_rand(finance_deposit_for($rules['min_price'], $rules))) ?>.</span>
        </div>
        <div class="field">
            <label for="r-dep">…and never less than (R)</label>
            <input class="input" id="r-dep" name="finance_min_deposit" inputmode="decimal"
                   value="<?= $rules['min_deposit'] > 0 ? e($amount($rules['min_deposit'])) : '' ?>">
            <span class="help">A floor underneath the percentage. Leave it blank and the percentage governs on its own.</span>
        </div>
        <div class="field">
            <label for="r-rate">Interest rate (% a year)</label>
            <input class="input" id="r-rate" name="finance_rate" inputmode="decimal" value="<?= e($amount($rules['rate'])) ?>">
        </div>
        <div class="field">
            <label for="r-terms">Terms we offer (months)</label>
            <input class="input" id="r-terms" name="finance_terms" value="<?= e(implode(', ', $rules['terms'])) ?>">
            <span class="help">Separated by commas.</span>
        </div>
        <div class="field">
            <label for="r-days">A quotation holds for (days)</label>
            <input class="input" id="r-days" name="finance_quote_days" type="number" min="1" max="90" value="<?= (int) $rules['valid_days'] ?>">
        </div>
        <div class="field">
            <label for="r-fee">Finance administration fee (R)</label>
            <input class="input" id="r-fee" name="finance_admin_fee" inputmode="decimal" value="<?= e($amount($rules['admin_fee'])) ?>">
        </div>
    </div>
    <button class="btn btn-brand mt-2" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save the rules</button>
</form>

<?php endif; ?>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
