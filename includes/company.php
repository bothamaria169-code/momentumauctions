<?php
/**
 * Company verification details: who we are, in the words a buyer can check before paying
 * (CIPC registration, SARS tax number, addresses, the office landline). Edited in
 * Admin → Company & banking; shown in a "Check it's really us" box in every email that
 * asks for money or confirms a purchase, and next to our banking details.
 *
 * The banking details themselves are the bank_* settings (bank_details() in functions.php).
 * Every change to them is logged (setting bank_history) and the office is emailed, so a
 * change nobody made is noticed the same day.
 */
declare(strict_types=1);

/** @return array<string, array{0: string, 1: string}> setting => [label, default] */
function company_verify_fields(): array
{
    return [
        'verify_legal_name'  => ['Registered company name', COMPANY_LEGAL_NAME],
        'verify_reg_no'      => ['CIPC registration number', '2008/020310/07'],
        'verify_tax_no'      => ['SARS tax number', COMPANY_TAX_NO],
        'verify_vat_no'      => ['VAT number', ''],
        'verify_head_office' => ['Head office', defined('COMPANY_HEAD_OFFICE') ? COMPANY_HEAD_OFFICE : ''],
        'verify_yard'        => ['Auction yard', COMPANY_ADDRESS],
        'verify_phone'       => ['Office landline', COMPANY_PHONE_LINES],
        'verify_email'       => ['Official email', company_email()],
        'verify_website'     => ['Website', preg_replace('~^https?://~', '', rtrim(absolute_url(), '/'))],
    ];
}

/** @return array<string, string> label => value, the filled-in ones */
function company_verify_details(): array
{
    $out = [];
    foreach (company_verify_fields() as $key => [$label, $default]) {
        $value = trim(has_tables('settings') ? setting($key, $default) : $default);
        if ($value !== '') {
            $out[$label] = $value;
        }
    }
    return $out;
}

/**
 * The "Check it's really us" box for emails. With $aboutBank the line about our account
 * name is included (when banking details are in the same email or will follow).
 */
function mail_verify_block(bool $aboutBank = true): string
{
    $details = company_verify_details();
    $rows = '';
    foreach ($details as $label => $value) {
        $rows .= '<tr><td style="padding:3px 12px 3px 0;color:#5f6b64;vertical-align:top;white-space:nowrap">' . e($label) . '</td>'
            . '<td style="padding:3px 0"><strong>' . e($value) . '</strong></td></tr>';
    }
    $bank = bank_details();
    $holder = $bank['Account name'] ?? ($details['Registered company name'] ?? COMPANY_LEGAL_NAME);
    $phone = $details['Office landline'] ?? COMPANY_PHONE_LINES;
    $reg = $details['CIPC registration number'] ?? '';
    return '<div style="margin-top:18px;padding:14px 16px;background:#f3f3f8;border:1px solid #cfcfe0;border-radius:8px;font-size:13px;line-height:1.5">'
        . '<strong style="display:block;margin-bottom:6px;font-size:14px;color:#0d1270">&#10003; Check it&rsquo;s really us</strong>'
        . '<table style="border-collapse:collapse;font-size:13px">' . $rows . '</table>'
        . '<p style="margin:10px 0 0">'
        . ($aboutBank ? 'We only ever ask you to pay into an account in the name of <strong>' . e($holder) . '</strong>'
            . (isset($bank['Bank']) ? ' at <strong>' . e($bank['Bank']) . '</strong>' : '') . '. ' : '')
        . 'We never change our banking details by email, SMS or WhatsApp. If anyone sends you different details, '
        . '<strong>do not pay</strong> &mdash; call our office on <strong>' . e($phone) . '</strong> first.'
        . ($reg !== '' ? ' You can look us up on the CIPC company register (bizportal.gov.za) with registration number ' . e($reg) . '.' : '')
        . '</p></div>';
}

/** Saves the banking details; logs and reports a change. Returns what changed (label => [old, new]). */
function bank_details_save(array $post, ?array $by = null): array
{
    $changed = [];
    foreach (BANK_FIELDS as $key => $label) {
        if (!array_key_exists($key, $post)) {
            continue;
        }
        $old = setting($key, defined(strtoupper($key)) ? (string) constant(strtoupper($key)) : '');
        $new = mb_substr(trim((string) $post[$key]), 0, 120);
        if ($new !== $old) {
            set_setting($key, $new);
            $changed[$label] = [$old, $new];
        }
    }
    if ($changed) {
        $history = json_decode(setting('bank_history', '[]'), true) ?: [];
        array_unshift($history, ['at' => date('Y-m-d H:i:s'), 'by' => $by ? trim($by['first_name'] . ' ' . $by['last_name']) : 'system',
            'changes' => array_map(static fn(array $c): array => [bank_mask($c[0]), bank_mask($c[1])], $changed)]);
        set_setting('bank_history', json_encode(array_slice($history, 0, 30), JSON_UNESCAPED_UNICODE));
        if (function_exists('mail_after_response') && function_exists('mail_custom')) {
            $who = $by ? trim($by['first_name'] . ' ' . $by['last_name']) : 'someone';
            $lines = [];
            foreach ($changed as $label => [$old, $new]) {
                $lines[] = $label . ': ' . bank_mask($old) . ' → ' . bank_mask($new);
            }
            $to = array_unique(array_filter([(string) (mail_config()['admin'] ?? ''), (string) (mail_config()['finance'] ?? '')]));
            mail_after_response(static function () use ($to, $who, $lines): void {
                foreach ($to as $address) {
                    mail_custom($address, SITE_NAME . ' office', 'Banking details changed on the website',
                        "The banking details on the website were changed by {$who} on " . date('j M Y \a\t H:i') . ":\n\n"
                        . implode("\n", $lines) . "\n\nIf nobody in the office did this, change them back in Admin → Company & banking and change that person's password.");
                }
            });
        }
    }
    return $changed;
}

/** Account numbers shown as ••••1234 in the log and alert email. */
function bank_mask(string $value): string
{
    $digits = preg_replace('/\s+/', '', $value);
    return preg_match('/^\d{6,}$/', $digits) ? '••••' . substr($digits, -4) : ($value === '' ? '(empty)' : $value);
}

/** "Reg. no. … · SARS tax no. …" for footers, from the editable company details. */
function company_registration_line(): string
{
    $d = company_verify_details();
    $parts = array_filter([
        isset($d['CIPC registration number']) ? 'Reg. no. ' . $d['CIPC registration number'] : '',
        isset($d['SARS tax number']) ? 'SARS tax no. ' . $d['SARS tax number'] : '',
        isset($d['VAT number']) ? 'VAT no. ' . $d['VAT number'] : '',
    ]);
    return $parts ? implode(' · ', $parts) : COMPANY_REGISTRATION;
}
