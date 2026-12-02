<?php
/**
 * The invoice as a PDF, drawn to look like the invoice page (includes/invoice-styled.php):
 * brand and invoice number, Bill to and dates, the green vehicle banner (photos and perks on
 * Pre-Auction), the line, the totals with the gold "Balance due", What happens next, banking
 * details, terms and the green footer. Finance and Pre-Auction use the same data as the page
 * (invoice_styled_data()); registration and auction invoices use invoice_layout() in the same design.
 */

require_once __DIR__ . '/fpdf/fpdf.php';
require_once __DIR__ . '/invoice-styled-data.php';

/** The figures, steps and terms for the PDF, in the styled invoice's shape, for every kind of invoice. */
function invoice_pdf_data(array $invoice): array
{
    if (in_array($invoice['kind'], ['finance', 'pre_auction'], true)) {
        $d = invoice_styled_data($invoice);
        $d['finLineNote'] = $d['finIsBuyNow'] ? $d['finCfg']['note'] : (trim((string) $invoice['notes']) ?: $d['finCfg']['note']);
        $d['finBanner'] = $d['finIsBuyNow'] ? 'Pre-Auction · reserved at the opening bid' : 'Vehicle';
        return $d;
    }
    // Registration and auction purchase: the same design, from invoice_layout().
    $layout = invoice_layout($invoice);
    $issued = strtotime((string) $invoice['created_at']) ?: time();
    $due = !empty($invoice['expires_at']) ? (strtotime((string) $invoice['expires_at']) ?: null) : null;
    $isReg = $invoice['kind'] === 'deposit';
    $heads = $isReg ? ['Pay deposit', 'Proof of payment', 'Bidder number', 'Bid'] : ['Pay', 'Proof of payment', $invoice['balance'] > 0 ? 'Balance' : 'Collection code', 'Collect'];
    $steps = [];
    foreach ($layout['steps'] as $i => $text) {
        $steps[] = [$heads[$i] ?? ('Step ' . ($i + 1)), (string) $text];
    }
    $rows = [];
    foreach ($layout['lines'] as $line) {
        $rows[] = [(string) $line[0], (float) $line[1], !empty($line[2])];
    }
    $vehicle = !empty($invoice['vehicle_id']) ? find_vehicle(null, (int) $invoice['vehicle_id']) : null;
    $pills = [];
    if ($vehicle) {
        $pills = array_values(array_filter([(string) ($vehicle['year'] ?? ''), !empty($vehicle['mileage']) ? format_km($vehicle['mileage']) : '',
            nice_label((string) ($vehicle['transmission'] ?? '')), nice_label((string) ($vehicle['fuel_type'] ?? '')),
            !empty($vehicle['stock_code']) ? 'Stock ' . $vehicle['stock_code'] : ''], static fn($p) => $p !== '' && $p !== '—'));
    }
    $days = $due ? max(1, (int) round(($due - $issued) / 86400)) : null;
    return [
        'finVehicle' => $vehicle, 'finTitle' => trim((string) ($invoice['vehicle_summary'] ?? '')) ?: $layout['title'], 'finPills' => $pills,
        'finIssued' => $issued, 'finDue' => $due, 'finDays' => $days,
        'finDeposit' => (float) $layout['pay_now'], 'finPaid' => in_array($invoice['status'], ['deposit_paid', 'paid'], true),
        'finIsBuyNow' => false, 'finPhotos' => [], 'finSite' => (string) (parse_url(absolute_url(), PHP_URL_HOST) ?: 'momentumauctions.co.za'),
        'finBanner' => $isReg ? 'Bidder registration' : 'Auction purchase',
        'finLineNote' => trim((string) $invoice['notes']) ?: (string) $layout['note'],
        'finCfg' => [
            'title' => $layout['title'], 'line' => $isReg ? 'Bidder registration deposit' : 'Auction purchase — amount due now',
            'rows' => $rows, 'held' => $isReg ? 'your bidder number follows as soon as it reflects' : 'please pay by the due date',
            'steps' => $steps,
            'terms' => [(string) $layout['note'], 'Pay only into the account on this invoice, by EFT — we do not accept cash. All amounts in ZAR.',
                'We never change our banking details by email. If in doubt, phone ' . COMPANY_PHONE . ' before you pay.'],
        ],
    ];
}

class InvoicePdf extends FPDF
{
    // Momentum: navy, red and a soft lavender grey.
    private const DEEP = [5, 5, 58];
    private const GREEN = [13, 18, 112];
    private const GOLD = [200, 16, 46];
    private const SOFT = [244, 245, 251];
    private const INK = [20, 22, 48];
    private const MUTED = [74, 78, 110];
    private const GREY = [91, 95, 128];
    private const RULE = [227, 229, 241];
    private const RED = [179, 38, 30];
    private const WHITE = [255, 255, 255];
    private const M = 34.0;          // side margin
    private const W = 527.28;        // 595.28 - 2 × M
    private const BOTTOM = 805.0;    // keep clear of the page edge

    public function __construct()
    {
        parent::__construct('P', 'pt', 'A4');
        $this->SetAutoPageBreak(false);
        $this->SetMargins(self::M, 30, self::M);
        $this->SetAuthor('Momentum Auctions', true);
    }

    public function Header(): void
    {
        if ($this->PageNo() === 1) {
            return;   // page 1 draws its own navy band
        }
        $this->fill(self::DEEP);
        $this->Rect(0, 0, 595.28, 6, 'F');
        $this->fill(self::GOLD);
        $this->Rect(0, 6, 595.28, 2.2, 'F');
    }

    // ── helpers ──
    private static function t(string $s): string
    {
        $s = str_replace(["\u{00A0}", '’', '‘', '“', '”', '–', '—', '✓'], [' ', "'", "'", '"', '"', '-', '-', ''], $s);
        $out = @iconv('UTF-8', 'CP1252//TRANSLIT//IGNORE', $s);
        return $out === false ? $s : $out;
    }

    private static function money(float $n): string
    {
        return 'R' . number_format($n, 2, '.', ' ');
    }

    private function fill(array $c): void { $this->SetFillColor(...$c); }
    private function ink(array $c): void { $this->SetTextColor(...$c); }
    private function stroke(array $c): void { $this->SetDrawColor(...$c); }

    /** Word-wrapped lines of $text at $w wide in the current font. */
    private function wrap(string $text, float $w): array
    {
        $out = [];
        foreach (explode("\n", self::t($text)) as $para) {
            $line = '';
            foreach (preg_split('~\s+~', trim($para)) ?: [] as $word) {
                $try = $line === '' ? $word : $line . ' ' . $word;
                if ($line !== '' && $this->GetStringWidth($try) > $w) {
                    $out[] = $line;
                    $line = $word;
                } else {
                    $line = $try;
                }
            }
            $out[] = $line;
        }
        return $out;
    }

    /** Writes wrapped text from the top-left; returns the height used. $draw false only measures. */
    private function put(float $x, float $y, float $w, string $text, float $size, string $style, array $color,
                          float $lead = 0, string $align = 'L', bool $draw = true): float
    {
        $this->SetFont('Helvetica', $style, $size);
        $lead = $lead ?: $size * 1.3;
        $lines = $this->wrap($text, $w);
        if ($draw) {
            $this->ink($color);
            foreach ($lines as $i => $line) {
                $lx = $align === 'R' ? $x + $w - $this->GetStringWidth($line) : ($align === 'C' ? $x + ($w - $this->GetStringWidth($line)) / 2 : $x);
                $this->Text($lx, $y + $size * .85 + $i * $lead, $line);
            }
        }
        return count($lines) * $lead;
    }

    private function round(float $x, float $y, float $w, float $h, float $r, array $color): void
    {
        $this->fill($color);
        $k = $this->k;
        $hp = $this->h;
        $c = 0.5523 * $r;
        $op = sprintf('%.2F %.2F m ', ($x + $r) * $k, ($hp - $y) * $k);
        $op .= sprintf('%.2F %.2F l ', ($x + $w - $r) * $k, ($hp - $y) * $k);
        $op .= $this->arc($x + $w - $r + $c, $y, $x + $w, $y + $r - $c, $x + $w, $y + $r);
        $op .= sprintf('%.2F %.2F l ', ($x + $w) * $k, ($hp - ($y + $h - $r)) * $k);
        $op .= $this->arc($x + $w, $y + $h - $r + $c, $x + $w - $r + $c, $y + $h, $x + $w - $r, $y + $h);
        $op .= sprintf('%.2F %.2F l ', ($x + $r) * $k, ($hp - ($y + $h)) * $k);
        $op .= $this->arc($x + $r - $c, $y + $h, $x, $y + $h - $r + $c, $x, $y + $h - $r);
        $op .= sprintf('%.2F %.2F l ', $x * $k, ($hp - ($y + $r)) * $k);
        $op .= $this->arc($x, $y + $r - $c, $x + $r - $c, $y, $x + $r, $y);
        $this->_out($op . 'f');
    }

    private function arc(float $x1, float $y1, float $x2, float $y2, float $x3, float $y3): string
    {
        $k = $this->k;
        $h = $this->h;
        return sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c ', $x1 * $k, ($h - $y1) * $k, $x2 * $k, ($h - $y2) * $k, $x3 * $k, ($h - $y3) * $k);
    }

    /** A new page when $need points do not fit below $y. */
    private function room(float $y, float $need): float
    {
        if ($y + $need <= self::BOTTOM) {
            return $y;
        }
        $this->AddPage();
        return 30.0;
    }

    private function heading(float $y, string $text, ?float $x = null): float
    {
        $x ??= self::M;
        $this->SetFont('Helvetica', 'B', 9.5);
        $this->ink(self::DEEP);
        $label = strtoupper(self::t($text));
        $this->Text($x, $y + 9, $label);
        $this->fill(self::GOLD);
        $this->Rect($x, $y + 13, $this->GetStringWidth($label), 2.2, 'F');
        return $y + 24;
    }

    public function render(array $invoice, array $d, array $bank, bool $withBank): string
    {
        $cfg = $d['finCfg'];
        $M = self::M;
        $W = self::W;
        $this->SetTitle(self::t('Invoice ' . $invoice['invoice_number'] . ' - Momentum Auctions'), false);
        $this->AddPage();

        // ── Navy band: logo on a white tile, the invoice title and number in white ──
        $this->fill(self::DEEP);
        $this->Rect(0, 0, 595.28, 92, 'F');
        $this->fill(self::GOLD);
        $this->Rect(0, 92, 595.28, 4, 'F');
        $y = 18.0;
        $this->round($M, $y, 58, 58, 8, self::WHITE);
        $this->Image(APP_ROOT . '/assets/img/momentum-quote-logo.png', $M + 4, $y + 4, 50, 50);
        $this->put($M + 70, $y + 14, 260, COMPANY_LEGAL_NAME, 12, 'B', self::WHITE);
        $this->put($M + 70, $y + 32, 260, 'Vehicle, truck & equipment auctions', 8, '', [201, 203, 232]);
        $this->put($M + $W - 220, $y + 2, 220, strtoupper($cfg['title']), 7.8, 'B', [201, 203, 232], 0, 'R');
        $this->put($M + $W - 220, $y + 14, 220, (string) $invoice['invoice_number'], 17, 'B', self::WHITE, 0, 'R');
        $status = strtoupper((string) (INVOICE_STATUSES[$invoice['status']] ?? $invoice['status']));
        $this->SetFont('Helvetica', 'B', 6.8);
        $sw = $this->GetStringWidth(self::t($status)) + 14;
        $tag = match ($invoice['status']) { 'paid' => self::GREEN, 'deposit_paid' => [30, 58, 110], 'cancelled', 'expired' => self::RED, default => self::GOLD };
        $this->round($M + $W - $sw, $y + 37, $sw, 13, 6.5, $tag);
        $this->ink(self::WHITE);
        $this->Text($M + $W - $sw + 7, $y + 46.2, self::t($status));
        $y = 104.0;
        $this->put($M, $y, $W, COMPANY_REGISTRATION . '   ·   ' . COMPANY_ADDRESS . '   ·   ' . COMPANY_PHONE . ' · ' . company_email(), 7, '', self::GREY);
        $y += 18;

        // ── Bill to · dates ──
        $bw = ($W - 14) / 2;
        $ref = invoice_payment_reference($invoice);
        $contact = implode(' · ', array_filter([(string) $invoice['buyer_phone'], (string) $invoice['buyer_email']]));
        $h1 = 14 + 9 + 18 + $this->put(0, 0, $bw - 24, 'Payment reference: ' . $ref, 8, '', self::MUTED, 0, 'L', false)
            + $this->put(0, 0, $bw - 24, $contact, 8, '', self::MUTED, 0, 'L', false) + 10;
        $sub = $d['finDays'] ? 'Payable by EFT within ' . $d['finDays'] . ' day' . ($d['finDays'] === 1 ? '' : 's') . ' — ' . $cfg['held'] : 'Payable by EFT';
        $h2 = 14 + 9 + 18 + $this->put(0, 0, $bw - 24, $sub, 8, '', self::MUTED, 0, 'L', false) + 10;
        $bh = max($h1, $h2, 62);
        foreach ([[$M, self::GOLD], [$M + $bw + 14, self::GREEN]] as [$bx, $edge]) {
            $this->round($bx, $y, $bw, $bh, 5, self::SOFT);
            $this->fill($edge);
            $this->Rect($bx, $y, 4, $bh, 'F');
        }
        $this->put($M + 14, $y + 11, $bw, 'BILL TO', 6.8, 'B', self::GREY);
        $this->put($M + 14, $y + 22, $bw - 24, (string) $invoice['buyer_name'], 12, 'B', self::DEEP);
        $yy = $y + 40;
        $this->SetFont('Helvetica', '', 8);
        $this->ink(self::MUTED);
        $this->Text($M + 14, $yy + 7, self::t('Payment reference: '));
        $px = $M + 14 + $this->GetStringWidth(self::t('Payment reference: '));
        $this->SetFont('Helvetica', 'B', 8);
        $this->ink(self::INK);
        $this->Text($px, $yy + 7, self::t($ref));
        $this->put($M + 14, $yy + 11, $bw - 24, $contact, 8, '', self::MUTED);
        $x2 = $M + $bw + 28;
        $this->put($x2, $y + 11, 100, 'INVOICE DATE', 6.8, 'B', self::GREY);
        $this->put($x2, $y + 22, 100, date('Y/m/d', $d['finIssued']), 12, 'B', self::DEEP);
        if ($d['finDue']) {
            $this->put($x2 + 105, $y + 11, 100, 'DUE DATE', 6.8, 'B', self::GREY);
            $this->put($x2 + 105, $y + 22, 100, date('Y/m/d', $d['finDue']), 12, 'B', self::RED);
        }
        $this->put($x2, $y + 40, $bw - 24, $sub, 8, '', self::MUTED);
        $y += $bh + 14;

        // ── Vehicle banner ──
        $titleH = $this->put(0, 0, $W - 28, strtoupper((string) $d['finTitle']), 14, 'B', self::WHITE, 17, 'L', false);
        $vh = 14 + 10 + $titleH + ($d['finPills'] ? 26 : 4) + 8;
        $this->round($M, $y, $W, $vh, 6, self::DEEP);
        if ($d['finIsBuyNow']) {
            $this->fill(self::GOLD);
            $this->Rect($M, $y, 5, $vh, 'F');
        }
        $this->put($M + 16, $y + 12, $W, strtoupper((string) $d['finBanner']), 6.8, 'B', self::GOLD);
        $this->put($M + 16, $y + 24, $W - 28, strtoupper((string) $d['finTitle']), 14, 'B', self::WHITE, 17);
        if ($d['finPills']) {
            $px = $M + 16;
            $py = $y + 24 + $titleH + 6;
            $this->SetFont('Helvetica', 'B', 7.2);
            foreach ($d['finPills'] as $pill) {
                $pw = $this->GetStringWidth(self::t((string) $pill)) + 16;
                if ($px + $pw > $M + $W - 10) {
                    break;
                }
                $this->round($px, $py, $pw, 15, 7.5, [13, 18, 112]);
                $this->ink(self::WHITE);
                $this->Text($px + 8, $py + 10.3, self::t((string) $pill));
                $px += $pw + 5;
            }
        }
        $y += $vh + ($d['finIsBuyNow'] ? 8 : 12);

        // ── Pre-Auction: photos and the four perks ──
        $photos = $d['finIsBuyNow'] && $d['finVehicle'] && function_exists('letter_photos') ? letter_photos((int) $d['finVehicle']['id']) : [];
        if ($photos) {
            $gap = 6.0;
            $pw = ($W - $gap * 3) / 4;
            $ph = $pw * 2 / 3;
            foreach (array_slice($photos, 0, 4) as $i => $file) {
                try {
                    $this->Image($file, $M + $i * ($pw + $gap), $y, $pw, $ph, 'JPG');
                } catch (Throwable) {
                    $this->round($M + $i * ($pw + $gap), $y, $pw, $ph, 4, self::SOFT);
                }
            }
            $y += $ph + 8;
        }
        if (!empty($cfg['privileges'])) {
            $gap = 6.0;
            $cw = ($W - $gap * 3) / 4;
            foreach ($cfg['privileges'] as $i => [, $head, $text]) {
                $cx = $M + $i * ($cw + $gap);
                $this->round($cx, $y, $cw, 30, 4, [251, 231, 234]);
                $this->fill(self::GOLD);
                $this->Rect($cx, $y, 3, 30, 'F');
                $this->put($cx + 9, $y + 6, $cw - 12, $head, 7.6, 'B', self::DEEP);
                $this->put($cx + 9, $y + 17, $cw - 12, $text, 6.8, '', self::MUTED);
            }
            $y += 30 + 12;
        }

        // ── The line ──
        $y = $this->room($y, 80);
        $this->fill(self::GREEN);
        $this->Rect($M, $y, $W, 20, 'F');
        $this->SetFont('Helvetica', 'B', 7.6);
        $this->ink(self::WHITE);
        $this->Text($M + 10, $y + 13, 'DESCRIPTION');
        $this->Text($M + $W - 150, $y + 13, 'QTY');
        $this->Text($M + $W - 10 - $this->GetStringWidth('AMOUNT (ZAR)'), $y + 13, 'AMOUNT (ZAR)');
        $y += 20;
        $dw = $W - 180;
        $lh = 10 + $this->put($M + 10, $y + 10, $dw, (string) $cfg['line'], 10, 'B', self::INK);
        $lh += 3 + $this->put($M + 10, $y + $lh + 3, $dw, (string) $d['finLineNote'], 7.8, '', self::MUTED);
        $this->put($M + $W - 150, $y + 10, 30, '1', 9, '', self::INK);
        $this->put($M + $W - 140, $y + 10, 130, self::money((float) $d['finDeposit']), 9, '', self::INK, 0, 'R');
        $y += $lh + 10;
        $this->stroke(self::RULE);
        $this->SetLineWidth(.6);
        $this->Line($M, $y, $M + $W, $y);
        $y += 12;

        // ── Totals and Balance due ──
        $y = $this->room($y, 16 * count($cfg['rows']) + 20);
        $sw = ($W - 20) / 2;
        $sy = $y;
        foreach ($cfg['rows'] as $i => $row) {
            $bold = !empty($row[2]);
            if ($i === count($cfg['rows']) - 1) {
                $this->Line($M, $sy, $M + $sw, $sy);
                $sy += 3;
            }
            $amount = ((float) $row[1] < 0 ? '- ' : '') . self::money(abs((float) $row[1]));
            $rh = $this->put($M, $sy + 2, $sw - 90, (string) $row[0], 8.2, $bold ? 'B' : '', $bold ? self::INK : self::MUTED);
            $this->put($M + $sw - 90, $sy + 2, 90, $amount, 8.2, $bold ? 'B' : '', $bold ? self::INK : self::MUTED, 0, 'R');
            $sy += max($rh, 11) + 4;
        }
        $dh = 52.0;
        $dy = $y + max(0, ($sy - $y - $dh) / 2);
        $this->round($M + $sw + 20, $dy, $sw, $dh, 5, $d['finPaid'] ? self::GREEN : self::GOLD);
        $this->put($M + $sw + 34, $dy + 9, $sw, $d['finPaid'] ? 'PAYMENT RECEIVED' : 'BALANCE DUE', 7.6, 'B', $d['finPaid'] ? self::WHITE : self::WHITE);
        $this->put($M + $sw + 20, $dy + 24, $sw - 14, $d['finPaid'] ? self::money((float) $d['finDeposit']) : 'ZAR ' . number_format((float) $d['finDeposit'], 2, '.', ' '),
            17, 'B', self::WHITE, 0, 'R');
        $y = max($sy, $dy + $dh) + 12;
        if (($refund = invoice_refund_note($invoice)) !== '') {
            $rh = $this->put(0, 0, $W - 30, $refund, 8.2, 'B', self::DEEP, 10.5, 'L', false) + 14;
            $y = $this->room($y, $rh);
            $this->round($M, $y, $W, $rh, 5, [251, 231, 234]);
            $this->fill(self::GOLD);
            $this->Rect($M, $y, 4, $rh, 'F');
            $this->put($M + 14, $y + 7, $W - 30, $refund, 8.2, 'B', self::DEEP, 10.5);
            $y += $rh + 14;
        } else {
            $y += 4;
        }

        // ── What happens next ──
        $steps = $cfg['steps'];
        $n = max(1, count($steps));
        $gap = 7.0;
        $cw = ($W - $gap * ($n - 1)) / $n;
        $sh = 0.0;
        foreach ($steps as $step) {
            $sh = max($sh, 30 + $this->put(0, 0, $cw - 16, (string) $step[1], 7.2, '', self::MUTED, 9.4, 'L', false)
                + max(0, $this->put(0, 0, $cw - 40, (string) $step[0], 8.4, 'B', self::DEEP, 10, 'L', false) - 10));
        }
        $sh += 8;
        $y = $this->room($y, $sh + 30);
        $y = $this->heading($y, 'What happens next');
        foreach ($steps as $i => $step) {
            $cx = $M + $i * ($cw + $gap);
            $this->round($cx, $y, $cw, $sh, 5, self::SOFT);
            $this->fill(!empty($step[2]) ? self::GREEN : self::GOLD);
            $this->round($cx + 8, $y + 8, 17, 17, 8.5, !empty($step[2]) ? self::GREEN : self::GOLD);
            if (!empty($step[2])) {   // done: a white tick
                $this->stroke(self::WHITE);
                $this->SetLineWidth(1.6);
                $this->Line($cx + 12.5, $y + 16.8, $cx + 15.5, $y + 19.8);
                $this->Line($cx + 15.5, $y + 19.8, $cx + 21, $y + 13.5);
                $this->SetLineWidth(.6);
            } else {
                $this->put($cx + 8, $y + 12, 17, (string) ($i + 1), 8.4, 'B', self::INK, 0, 'C');
            }
            $hh = $this->put($cx + 30, $y + 12, $cw - 36, (string) $step[0], 8.4, 'B', self::DEEP, 10);
            $this->put($cx + 8, $y + 12 + max($hh, 14) + 6, $cw - 16, (string) $step[1], 7.2, '', self::MUTED, 9.4);
        }
        $y += $sh + 16;

        // ── Banking details · Terms ──
        $lw = $W * .44;
        $rx = $M + $lw + 22;
        $rw = $W - $lw - 22;
        $termsH = 0.0;
        foreach ($cfg['terms'] as $term) {
            $termsH += $this->put(0, 0, $rw - 14, (string) $term, 7.2, '', self::MUTED, 9.4, 'L', false) + 3;
        }
        $bankRows = $withBank ? $bank + ['Reference' => invoice_payment_reference($invoice)] : [];
        $leftH = $withBank ? 14 * count($bankRows) : 30;
        $y = $this->room($y, min(max($termsH, $leftH) + 30, 130));   // the terms carry on overleaf if they must
        $top = $y;
        $yl = $this->heading($y, 'Banking details');
        if ($withBank) {
            foreach ($bankRows as $label => $value) {
                $this->put($M, $yl, 90, (string) $label, 8.2, '', self::GREY);
                $yl += max(12, $this->put($M + 90, $yl, $lw - 90, (string) $value, 8.2, 'B', self::INK)) + 2;
            }
        } else {
            $yl += $this->put($M, $yl, $lw, 'On your invoice page (link in your message), or phone ' . COMPANY_PHONE . '. EFT only — we do not accept cash.', 8, '', self::MUTED);
        }
        // Terms on the right; if they run past the page, they carry on overleaf.
        $this->heading($top, 'Terms', $rx);
        $yr = $top + 24;
        foreach ($cfg['terms'] as $i => $term) {
            $th = $this->put(0, 0, $rw - 14, (string) $term, 7.2, '', self::MUTED, 9.4, 'L', false);
            if ($yr + $th > self::BOTTOM) {
                $this->AddPage();
                $yr = 30.0;
                $yl = 30.0;
            }
            $this->put($rx, $yr, 14, ($i + 1) . '.', 7.2, '', self::MUTED);
            $this->put($rx + 14, $yr, $rw - 14, (string) $term, 7.2, '', self::MUTED, 9.4);
            $yr += $th + 3;
        }
        $y = max($yl, $yr) + 14;

        // ── Footer ──
        $y = $this->room($y, 30);
        $this->fill(self::GOLD);
        $this->Rect($M, $y, $W, 3, 'F');
        $this->round($M, $y + 3, $W, 24, 4, self::DEEP);
        $this->fill(self::DEEP);
        $this->Rect($M, $y + 3, $W, 8, 'F');
        $this->put($M, $y + 11, $W, 'Thank you for choosing ' . SITE_NAME . '   |   ' . COMPANY_LEGAL_NAME . '   |   ' . $d['finSite'], 7.6, '', self::WHITE, 0, 'C');

        return $this->Output('S');
    }
}
