<?php
/**
 * The invoice as a PDF, drawn to look like the invoice page (includes/invoice-styled.php):
 * brand and invoice number, Bill to and dates, the green vehicle banner (photos and perks on
 * Cash Deal), the line, the totals with the gold "Balance due", What happens next, banking
 * details, terms and the green footer. Finance and Cash Deal use the same data as the page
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
        $d['finBanner'] = $d['finIsBuyNow'] ? 'Cash Deal · reserved at the opening bid' : 'Vehicle';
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
    private const BOTTOM = 798.0;    // keep clear of the footer line

    public function __construct()
    {
        parent::__construct('P', 'pt', 'A4');
        $this->SetAutoPageBreak(false);
        $this->SetMargins(self::M, 30, self::M);
        $this->SetAuthor('Momentum Auctions', true);
    }

    public function Header(): void
    {
        // Momentum letterhead: a navy strip down the left edge with a red line beside it, on every page.
        $this->fill(self::DEEP);
        $this->Rect(0, 0, 12, 841.89, 'F');
        $this->fill(self::GOLD);
        $this->Rect(12, 0, 2.5, 841.89, 'F');
    }

    public function Footer(): void
    {
        $this->stroke(self::RULE);
        $this->SetLineWidth(.6);
        $this->Line(self::M, 812, self::M + self::W, 812);
        $this->put(self::M, 818, self::W - 60, COMPANY_LEGAL_NAME . '   |   ' . COMPANY_PHONE . '   |   ' . company_email() . '   |   ' . COMPANY_REGISTRATION, 6.6, '', self::GREY);
        $this->put(self::M + self::W - 60, 818, 60, 'Page ' . $this->PageNo(), 6.6, 'B', self::DEEP, 0, 'R');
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

    /** Dashed lines from here on; SetDash() with no arguments goes back to solid. */
    private function SetDash(float $black = 0, float $white = 0): void
    {
        $this->_out($black > 0 ? sprintf('[%.3F %.3F] 0 d', $black * $this->k, $white * $this->k) : '[] 0 d');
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

        // ── Letterhead: logo and company on the left, a large INVOICE and its details on the right ──
        $y = 30.0;
        $this->Image(APP_ROOT . '/assets/img/momentum-quote-logo.png', $M, $y, 54, 54);
        $this->put($M + 64, $y + 6, 230, COMPANY_LEGAL_NAME, 11.5, 'B', self::DEEP);
        $this->put($M + 64, $y + 22, 230, COMPANY_ADDRESS, 7.4, '', self::MUTED, 9.4);
        $this->put($M + 64, $y + 32, 230, COMPANY_PHONE . '  ·  ' . company_email(), 7.4, '', self::MUTED, 9.4);
        $this->put($M + 64, $y + 42, 230, COMPANY_REGISTRATION, 6.8, '', self::GREY, 9);
        $this->put($M + $W - 220, $y - 2, 220, 'INVOICE', 30, 'B', self::DEEP, 0, 'R');
        $this->put($M + $W - 220, $y + 32, 220, strtoupper($cfg['title']), 7, 'B', self::GOLD, 0, 'R');
        $y = 102.0;
        $this->fill(self::DEEP);
        $this->Rect($M, $y, $W, 1.4, 'F');
        $y += 10;

        // Number · date · due · status as one row of labelled cells.
        $status = (string) (INVOICE_STATUSES[$invoice['status']] ?? $invoice['status']);
        $cells = [['Invoice no.', (string) $invoice['invoice_number'], self::DEEP], ['Invoice date', date('j M Y', $d['finIssued']), self::DEEP]];
        if ($d['finDue']) {
            $cells[] = ['Pay by', date('j M Y', $d['finDue']), self::RED];
        }
        $cells[] = ['Status', $status, match ($invoice['status']) { 'paid' => [18, 112, 74], 'cancelled', 'expired' => self::RED, default => self::GOLD }];
        $cw = $W / count($cells);
        foreach ($cells as $i => [$label, $value, $color]) {
            $cx = $M + $i * $cw;
            if ($i > 0) {
                $this->stroke(self::RULE);
                $this->Line($cx, $y, $cx, $y + 30);
            }
            $this->put($cx + ($i ? 12 : 0), $y + 2, $cw - 14, strtoupper($label), 6.6, 'B', self::GREY);
            $this->put($cx + ($i ? 12 : 0), $y + 13, $cw - 14, $value, 11, 'B', $color);
        }
        $y += 40;
        $this->stroke(self::RULE);
        $this->Line($M, $y, $M + $W, $y);
        $y += 14;

        // ── Billed to (left) · the vehicle (right), divided by a thin rule ──
        $half = ($W - 24) / 2;
        $ref = invoice_payment_reference($invoice);
        $contact = implode("\n", array_filter([(string) $invoice['buyer_phone'], (string) $invoice['buyer_email'], (string) ($invoice['buyer_address'] ?? '')]));
        $this->put($M, $y, $half, 'BILLED TO', 6.8, 'B', self::GOLD);
        $ly = $y + 12 + $this->put($M, $y + 12, $half, (string) $invoice['buyer_name'], 12.5, 'B', self::DEEP);
        $ly += 2 + $this->put($M, $ly + 2, $half, $contact, 7.8, '', self::MUTED, 10);
        $this->round($M, $ly + 6, $half, 20, 3, self::SOFT);
        $this->put($M + 8, $ly + 12, $half - 16, 'Payment reference:  ' . $ref, 7.8, 'B', self::DEEP);
        $ly += 30;
        $rx = $M + $half + 24;
        $this->stroke(self::RULE);
        $this->Line($rx - 12, $y, $rx - 12, max($ly, $y + 70));
        $this->put($rx, $y, $half, strtoupper((string) $d['finBanner']), 6.8, 'B', self::GOLD);
        $ry = $y + 12 + $this->put($rx, $y + 12, $half, strtoupper((string) $d['finTitle']), 11.5, 'B', self::DEEP, 14);
        if ($d['finPills']) {
            $ry += 2 + $this->put($rx, $ry + 2, $half, implode('   ·   ', array_map('strval', $d['finPills'])), 7.8, '', self::MUTED, 10);
        }
        $sub = $d['finDays'] ? 'Payable by EFT within ' . $d['finDays'] . ' day' . ($d['finDays'] === 1 ? '' : 's') . ' - ' . $cfg['held'] : 'Payable by EFT';
        $ry += 4 + $this->put($rx, $ry + 4, $half, $sub, 7.4, '', self::GREY, 9.4);
        $y = max($ly, $ry) + 14;

        // ── Cash Deal: photos and the four perks ──
        $photos = $d['finIsBuyNow'] && $d['finVehicle'] && function_exists('letter_photos') ? letter_photos((int) $d['finVehicle']['id']) : [];
        if ($photos) {
            $gap = 6.0;
            $pw = ($W - $gap * 3) / 4;
            $ph = $pw * 2 / 3;
            foreach (array_slice($photos, 0, 4) as $i => $file) {
                try {
                    $this->Image($file, $M + $i * ($pw + $gap), $y, $pw, $ph, 'JPG');
                } catch (Throwable) {
                    $this->round($M + $i * ($pw + $gap), $y, $pw, $ph, 2, self::SOFT);
                }
            }
            $y += $ph + 8;
        }
        if (!empty($cfg['privileges'])) {
            $gap = 6.0;
            $pcw = ($W - $gap * 3) / 4;
            foreach ($cfg['privileges'] as $i => [, $head, $text]) {
                $cx = $M + $i * ($pcw + $gap);
                $this->stroke(self::RULE);
                $this->Rect($cx, $y, $pcw, 32, 'D');
                $this->fill(self::DEEP);
                $this->Rect($cx, $y, $pcw, 2.5, 'F');
                $this->put($cx + 8, $y + 7, $pcw - 12, $head, 7.6, 'B', self::DEEP);
                $this->put($cx + 8, $y + 18, $pcw - 12, $text, 6.8, '', self::MUTED);
            }
            $y += 32 + 14;
        }

        // ── The line: an open table with a navy rule over it ──
        $y = $this->room($y, 80);
        $this->fill(self::DEEP);
        $this->Rect($M, $y, $W, 2.2, 'F');
        $this->SetFont('Helvetica', 'B', 7);
        $this->ink(self::DEEP);
        $this->Text($M, $y + 14, 'ITEM');
        $this->Text($M + $W - 150, $y + 14, 'QTY');
        $this->Text($M + $W - $this->GetStringWidth('AMOUNT (ZAR)'), $y + 14, 'AMOUNT (ZAR)');
        $y += 20;
        $this->stroke(self::RULE);
        $this->Line($M, $y, $M + $W, $y);
        $dw = $W - 180;
        $lh = 9 + $this->put($M, $y + 9, $dw, (string) $cfg['line'], 10, 'B', self::INK);
        $lh += 3 + $this->put($M, $y + $lh + 3, $dw, (string) $d['finLineNote'], 7.6, '', self::MUTED);
        $this->put($M + $W - 150, $y + 9, 30, '1', 9, '', self::INK);
        $this->put($M + $W - 140, $y + 9, 140, self::money((float) $d['finDeposit']), 10, 'B', self::INK, 0, 'R');
        $y += $lh + 10;
        $this->Line($M, $y, $M + $W, $y);
        $y += 12;

        // ── Totals on the right, ending in the navy balance bar ──
        $y = $this->room($y, 16 * count($cfg['rows']) + 60);
        $tw = $W * .5;
        $tx = $M + $W - $tw;
        foreach ($cfg['rows'] as $row) {
            $bold = !empty($row[2]);
            $amount = ((float) $row[1] < 0 ? '- ' : '') . self::money(abs((float) $row[1]));
            $rh = $this->put($tx, $y, $tw - 100, (string) $row[0], 8, $bold ? 'B' : '', $bold ? self::INK : self::MUTED);
            $this->put($tx + $tw - 100, $y, 100, $amount, 8, $bold ? 'B' : '', $bold ? self::INK : self::MUTED, 0, 'R');
            $y += max($rh, 11) + 3;
            $this->stroke(self::RULE);
            $this->Line($tx, $y - 1.5, $M + $W, $y - 1.5);
        }
        $y += 4;
        $this->fill($d['finPaid'] ? [18, 112, 74] : self::DEEP);
        $this->Rect($tx, $y, $tw, 34, 'F');
        $this->fill(self::GOLD);
        $this->Rect($tx, $y, 5, 34, 'F');
        $this->put($tx + 14, $y + 12, 120, $d['finPaid'] ? 'PAYMENT RECEIVED' : 'BALANCE DUE', 7.6, 'B', self::WHITE);
        $this->put($tx, $y + 9, $tw - 12, ($d['finPaid'] ? '' : 'ZAR ') . number_format((float) $d['finDeposit'], 2, '.', ' '), 15, 'B', self::WHITE, 0, 'R');
        $y += 34 + 16;
        if (($refund = invoice_refund_note($invoice)) !== '') {
            $rh = $this->put(0, 0, $W - 30, $refund, 8.2, 'B', self::DEEP, 10.5, 'L', false) + 14;
            $y = $this->room($y, $rh);
            $this->round($M, $y, $W, $rh, 2, [251, 231, 234]);
            $this->fill(self::GOLD);
            $this->Rect($M, $y, 4, $rh, 'F');
            $this->put($M + 14, $y + 7, $W - 30, $refund, 8.2, 'B', self::DEEP, 10.5);
            $y += $rh + 14;
        }

        // ── Next steps as a numbered timeline (left) · banking details box (right) ──
        $lw = $W * .54;
        $bx = $M + $lw + 20;
        $bw = $W - $lw - 20;
        $stepsH = 24.0;
        foreach ($cfg['steps'] as $step) {
            $stepsH += max(24, 13 + $this->put(0, 0, $lw - 34, (string) $step[1], 7.2, '', self::MUTED, 9.4, 'L', false)) + 8;
        }
        $bankRows = $withBank ? $bank + ['Reference' => invoice_payment_reference($invoice)] : [];
        $y = $this->room($y, min(max($stepsH, 40 + 14 * count($bankRows)), 300));
        $top = $y;
        $yy = $this->heading($y, 'What happens next');
        $count = count($cfg['steps']);
        foreach ($cfg['steps'] as $i => $step) {
            $done = !empty($step[2]);
            $th = 13 + $this->put(0, 0, $lw - 34, (string) $step[1], 7.2, '', self::MUTED, 9.4, 'L', false);
            if ($i < $count - 1) {
                $this->fill(self::RULE);
                $this->Rect($M + 9, $yy + 18, 1.6, max(24, $th) + 8 - 18 + 2, 'F');
            }
            $this->fill($done ? [18, 112, 74] : ($i === 0 ? self::GOLD : self::DEEP));
            $this->Rect($M, $yy, 19, 19, 'F');
            if ($done) {
                $this->stroke(self::WHITE);
                $this->SetLineWidth(1.6);
                $this->Line($M + 5, $yy + 10, $M + 8, $yy + 13);
                $this->Line($M + 8, $yy + 13, $M + 14, $yy + 6.5);
                $this->SetLineWidth(.6);
            } else {
                $this->put($M, $yy + 5, 19, (string) ($i + 1), 8.4, 'B', self::WHITE, 0, 'C');
            }
            $this->put($M + 30, $yy + 1, $lw - 34, (string) $step[0], 8.6, 'B', self::DEEP);
            $this->put($M + 30, $yy + 13, $lw - 34, (string) $step[1], 7.2, '', self::MUTED, 9.4);
            $yy += max(24, $th) + 8;
        }
        // Banking box: dashed navy border.
        $bankH = 34 + ($withBank ? 0 : 30);
        foreach ($bankRows as $label => $value) {
            $bankH += 9 + max(11, $this->put(0, 0, $bw - 24, (string) $value, 8.2, 'B', self::INK, 0, 'L', false)) + 4;
        }
        $this->fill(self::SOFT);
        $this->Rect($bx, $top, $bw, $bankH, 'F');
        $this->stroke(self::DEEP);
        $this->SetLineWidth(.8);
        $this->SetDash(3, 2);
        $this->Rect($bx, $top, $bw, $bankH, 'D');
        $this->SetDash();
        $this->SetLineWidth(.6);
        $this->put($bx + 12, $top + 10, $bw - 24, 'PAY BY EFT INTO', 7.6, 'B', self::GOLD);
        $by = $top + 26;
        if ($withBank) {
            foreach ($bankRows as $label => $value) {
                $this->put($bx + 12, $by, $bw - 24, strtoupper((string) $label), 6.4, 'B', self::GREY);
                $by += 9 + max(11, $this->put($bx + 12, $by + 9, $bw - 24, (string) $value, 8.2, 'B', self::INK)) + 4;
            }
        } else {
            $this->put($bx + 12, $by, $bw - 24, 'On your invoice page (link in your message), or phone ' . COMPANY_PHONE . '. EFT only - we do not accept cash.', 7.8, '', self::MUTED);
        }
        $y = max($yy, $top + $bankH) + 16;

        // ── Terms: two columns of small print across the page ──
        $y = $this->room($y, 60);
        $y = $this->heading($y, 'Terms');
        $colW = ($W - 20) / 2;
        $terms = array_values($cfg['terms']);
        $half = (int) ceil(count($terms) / 2);
        $colY = [$y, $y];
        foreach ($terms as $i => $term) {
            $c = $i < $half ? 0 : 1;
            $tx = $M + $c * ($colW + 20);
            $th = $this->put(0, 0, $colW - 14, (string) $term, 7, '', self::MUTED, 9, 'L', false);
            if ($colY[$c] + $th > self::BOTTOM) {
                $this->AddPage();
                $colY = [30.0, 30.0];
            }
            $this->put($tx, $colY[$c], 14, ($i + 1) . '.', 7, 'B', self::DEEP);
            $this->put($tx + 14, $colY[$c], $colW - 14, (string) $term, 7, '', self::MUTED, 9);
            $colY[$c] += $th + 3;
        }
        $y = max($colY) + 12;
        // ── Authorised signature (loaded under Company & banking details) ──
        $sig = function_exists('invoice_signature') ? invoice_signature() : '';
        if ($sig !== '' && !str_ends_with($sig, '.webp')) {   // FPDF reads PNG and JPG
            try {
                $y = $this->room($y, 66);
                $this->Image(APP_ROOT . '/' . $sig, $M, $y, 0, 40);
                $this->put($M, $y + 44, 220, 'Authorised signature · ' . COMPANY_LEGAL_NAME, 7, '', self::MUTED);
                $y += 62;
            } catch (Throwable $e) {
                error_log('Invoice signature could not be drawn: ' . $e->getMessage());
            }
        }
        $y = $this->room($y, 20);
        $this->put($M, $y, $W, 'Thank you for choosing ' . SITE_NAME . '. Excellence, honesty and integrity since ' . COMPANY_FOUNDED . '.', 8, 'B', self::DEEP, 0, 'C');

        return $this->Output('S');
    }
}
