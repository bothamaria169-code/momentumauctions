<?php
/**
 * "Do I qualify?" — the 2-minute finance pre-check on the in-house finance page.
 * Built on the Auction Hub Group assessment: a score out of 100 on five things, the same
 * way every time, and a grade that decides the start-up deposit. Nothing is saved and
 * there is no credit enquiry: it only uses the figures the visitor types.
 *
 *   Affordability 30 · Credit profile 25 · Employment 20 · Deposit 15 · Stability 10
 *   Grade A (70+)   approved in principle at the normal minimum deposit
 *   Grade B (55–69) start-up deposit of 20% of the price
 *   Grade C (40–54) start-up deposit of 35%
 *   Grade D (< 40)  start-up deposit of 50%
 * Whatever the grade, the instalment must fit the budget (30% of take-home pay, and 90%
 * of what is left after expenses). Admin can change every cut-off in settings (fin_*).
 */
declare(strict_types=1);

/** TransUnion South Africa's bands: key => [label, points out of 25, lowest score]. */
const MOM_CREDIT_BANDS = [
    'excellent'     => ['Excellent (767 – 999)', 25, 767],
    'good'          => ['Good (681 – 766)', 22, 681],
    'favourable'    => ['Favourable (614 – 680)', 18, 614],
    'average'       => ['Average (583 – 613)', 13, 583],
    'below_average' => ['Below average (527 – 582)', 9, 527],
    'unfavourable'  => ['Unfavourable (487 – 526)', 5, 487],
    'poor'          => ['Poor (0 – 486)', 2, 0],
    'unknown'       => ["I don't know my score", 12, null],
];
const MOM_EMPLOYMENT = [
    'permanent' => 'Permanently employed',
    'contract'  => 'Contract / temporary',
    'self'      => 'Self-employed / own business',
    'pensioner' => 'Pensioner',
    'other'     => 'Other income (grant, maintenance, rental)',
];
const MOM_RESIDENCE = ['own' => 'I own my home', 'rent' => 'I rent', 'family' => 'I live with family', 'employer' => 'Employer-provided housing'];
const MOM_GRADE_LABELS = [
    'A' => 'Approved in principle',
    'B' => 'Qualifies with a start-up deposit',
    'C' => 'Qualifies with a start-up deposit',
    'D' => 'Qualifies with a larger start-up deposit',
    'R' => 'Referred to our finance team',
];
/** Where to check a credit score for free (one free report a year per bureau, by law). */
const MOM_SCORE_CHECKS = [
    ['TransUnion', 'https://www.transunion.co.za'],
    ['ClearScore', 'https://www.clearscore.com/za'],
    ['Experian', 'https://www.experian.co.za'],
    ['XDS', 'https://www.xds.co.za'],
];

function mom_fin_rules(): array
{
    $n = static fn(string $k, string $d): float => (float) (setting($k, '') !== '' ? setting($k, '') : $d);
    return [
        'score_a' => $n('fin_score_a', '70'), 'score_b' => $n('fin_score_b', '55'), 'score_c' => $n('fin_score_c', '40'),
        'startup_b' => $n('fin_startup_b', '20'), 'startup_c' => $n('fin_startup_c', '35'), 'startup_d' => $n('fin_startup_d', '50'),
        'afford_pct' => $n('fin_afford_pct', '30'), 'buffer_pct' => $n('fin_buffer_pct', '90'),
        'min_income' => $n('fin_min_income', '4000'), 'norm_base' => $n('fin_norm_base', '2500'), 'norm_dep' => $n('fin_norm_dependant', '900'),
        'min_credit' => $n('fin_min_credit_score', '614'),
    ];
}

/**
 * Scores the visitor's figures. $in: net_income, other_income, exp_housing, exp_living, exp_debt,
 * dependants, employment, months_employed, credit_band, debt_review, judgments, residence,
 * years_address, bank_years. $vehicle: a lot (for its finance class), or null for "any vehicle".
 */
function mom_fin_check(array $in, float $price, float $deposit, ?array $vehicle): array
{
    $r = mom_fin_rules();
    $num = static fn(string $k): float => max(0.0, (float) ($in[$k] ?? 0));
    $terms = finance_inhouse_terms($vehicle);
    $longest = (int) max($terms);
    $rate = finance_inhouse_rate();
    $minDep = finance_inhouse_min_deposit($vehicle);
    $monthlyFor = static function (float $financed) use ($rate, $longest): float {
        return $financed <= 0 ? 0.0 : (float) finance_inhouse_plans($financed, $rate, [$longest])[0]['monthly'];
    };

    // Budget
    $income = $num('net_income') + $num('other_income');
    $deps = (int) min(15, $num('dependants'));
    $norm = $r['norm_base'] + $r['norm_dep'] * $deps;
    $living = max($num('exp_living'), $norm);
    $expenses = $num('exp_housing') + $living + $num('exp_debt');
    $free = $income - $expenses;
    $maxInst = max(0.0, min($income * $r['afford_pct'] / 100, $free * $r['buffer_pct'] / 100));
    $perRand = $monthlyFor(100000.0) / 100000;                 // instalment per rand financed, on the longest term
    $maxLend = $perRand > 0 ? $maxInst / $perRand : 0.0;

    $pts = [];
    $need = $monthlyFor(max(0.0, $price - max($deposit, $minDep)));
    $ratio = $maxInst > 0 ? $need / $maxInst : 99;
    $pts['afford'] = ['Affordability', $ratio <= .6 ? 30 : ($ratio <= .8 ? 25 : ($ratio <= 1 ? 19 : ($ratio <= 1.3 ? 9 : 0))), 30,
        $maxInst > 0 ? 'Instalment from ' . format_rand($need) . ' against ' . format_rand($maxInst) . ' your budget allows' : 'No room in the monthly budget after expenses'];

    $band = isset(MOM_CREDIT_BANDS[$in['credit_band'] ?? '']) ? (string) $in['credit_band'] : 'unknown';
    $known = MOM_CREDIT_BANDS[$band][2];
    $belowMin = $known !== null && $known < $r['min_credit'];
    $p = MOM_CREDIT_BANDS[$band][1];
    $notes = [MOM_CREDIT_BANDS[$band][0]];
    if (!empty($in['debt_review'])) { $p -= 8; $notes[] = 'under debt review'; }
    if (!empty($in['judgments'])) { $p -= 6; $notes[] = 'judgments or adverse listings'; }
    $pts['credit'] = ['Credit profile', max(0, $p), 25, implode(', ', $notes)];

    $emp = isset(MOM_EMPLOYMENT[$in['employment'] ?? '']) ? (string) $in['employment'] : 'other';
    $mo = (int) $num('months_employed');
    $p = match ($emp) {
        'permanent' => 12 + ($mo >= 24 ? 8 : ($mo >= 12 ? 6 : ($mo >= 6 ? 3 : 0))),
        'self'      => 8 + ($mo >= 24 ? 6 : ($mo >= 12 ? 4 : 0)),
        'contract'  => 6 + ($mo >= 12 ? 4 : ($mo >= 6 ? 2 : 0)),
        'pensioner' => 16,
        default     => 4,
    };
    $pts['employment'] = ['Employment', $p, 20, MOM_EMPLOYMENT[$emp] . (in_array($emp, ['permanent', 'self', 'contract'], true) ? ' · ' . $mo . ' months' : '')];

    $pct = $price > 0 ? $deposit / $price * 100 : 0;
    $pts['deposit'] = ['Deposit', $pct >= 30 ? 15 : ($pct >= 20 ? 12 : ($pct >= 15 ? 9 : ($pct >= 10 ? 6 : 3))), 15, format_rand($deposit) . ' = ' . round($pct) . '% of the price'];

    $ya = $num('years_address');
    $yb = $num('bank_years');
    $p = ($ya >= 3 ? 5 : ($ya >= 1 ? 3 : 1)) + (['own' => 3, 'rent' => 2, 'employer' => 2, 'family' => 1][$in['residence'] ?? ''] ?? 1) + ($yb >= 2 ? 2 : ($yb >= 1 ? 1 : 0));
    $pts['stability'] = ['Stability', min(10, $p), 10, rtrim(rtrim(number_format($ya, 1), '0'), '.') . ' yrs at your address · ' . rtrim(rtrim(number_format($yb, 1), '0'), '.') . ' yrs with your bank'];

    $score = (int) array_sum(array_column($pts, 1));
    $grade = $score >= $r['score_a'] ? 'A' : ($score >= $r['score_b'] ? 'B' : ($score >= $r['score_c'] ? 'C' : 'D'));
    if ($grade === 'A' && $belowMin) {
        $grade = 'B';   // standard approval needs a favourable credit score
    }
    $gradePct = ['A' => 0, 'B' => $r['startup_b'], 'C' => $r['startup_c'], 'D' => $r['startup_d']][$grade];

    $reasons = [];
    if ($income < $r['min_income']) {
        $reasons[] = 'Monthly income is below ' . format_rand($r['min_income']) . '.';
    }
    if ($maxInst <= 0) {
        $reasons[] = 'After expenses there is no room in the budget for an instalment.';
    }
    $required = max($minDep, $price * $gradePct / 100, $price - $maxLend);
    $required = min($price, ceil($required / 500) * 500);
    if (!$reasons && $price > 0 && $required >= $price) {
        $reasons[] = 'The instalment on this vehicle does not fit the budget. A cheaper vehicle, or a Pre-Auction Cash Deal, may suit better.';
    }
    if ($reasons) {
        $grade = 'R';
    }

    return [
        'score' => $score, 'grade' => $grade, 'label' => MOM_GRADE_LABELS[$grade], 'points' => $pts, 'reasons' => $reasons,
        'max_instalment' => round($maxInst, 2), 'longest' => $longest, 'min_deposit' => $minDep,
        'required_deposit' => $grade === 'R' ? null : (float) $required, 'startup_pct' => $gradePct,
        'qualifies' => $grade !== 'R' && $deposit >= $required,
        'monthly' => $grade === 'R' ? null : $monthlyFor(max(0.0, $price - max($deposit, (float) $required))),
    ];
}
