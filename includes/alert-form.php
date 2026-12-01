<?php
/**
 * The vehicle-alert sign-up form. The same few fields appear on a make page, on the
 * stock search when it comes back with nothing, in the account area and on alerts.php,
 * so they live in one file.
 *
 * Anything may be set before including it, and all of it is optional:
 *   $alert_defaults  ['make' => 'Toyota', 'model' => 'Hilux', 'category' => 'bakkie', …]
 *   $alert_heading   the line on the panel head
 *   $alert_intro     one sentence above the fields
 *   $alert_button    the words on the button
 */
$alert_defaults = array_merge([
    'make' => '', 'model' => '', 'category' => '', 'max_price' => '', 'year_min' => '', 'year_max' => '',
], $alert_defaults ?? []);
$alert_user = current_user();
$alert_heading ??= 'Tell us what you are looking for';
$alert_intro ??= 'We will email you when one comes in — nothing else, and you can stop it from any of those emails.';
$alert_button ??= 'Email me when one comes in';
$alert_years = range((int) date('Y') + 1, 1990);
?>
<form class="panel alert-form" method="post" action="<?= url('alerts.php') ?>">
    <div class="panel-head"><i class="fa-solid fa-bell"></i> <?= e($alert_heading) ?></div>
    <div class="panel-body">
        <?= csrf_field() ?><?= honeypot_field() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="back" value="<?= e((string) ($_SERVER['REQUEST_URI'] ?? url('alerts.php'))) ?>">
        <p><?= e($alert_intro) ?></p>
        <div class="form-grid">
            <div class="field">
                <label for="alert-make">Make</label>
                <input class="input" id="alert-make" name="make" list="alert-makes" autocomplete="off"
                       placeholder="Any make" value="<?= e(make_label((string) $alert_defaults['make'])) ?>">
                <datalist id="alert-makes">
                    <?php foreach (alert_known_makes() as $alert_known): ?>
                        <option value="<?= e(make_label($alert_known)) ?>"></option>
                    <?php endforeach; ?>
                </datalist>
            </div>
            <div class="field">
                <label for="alert-model">Model</label>
                <input class="input" id="alert-model" name="model" maxlength="80" placeholder="Any model"
                       value="<?= e((string) $alert_defaults['model']) ?>">
                <span class="help">The name is enough — Hilux, Actros, Ranger.</span>
            </div>
            <div class="field">
                <label for="alert-category">Type of vehicle</label>
                <select class="select" id="alert-category" name="category">
                    <option value="">Any type</option>
                    <?php foreach (CATEGORIES as $alert_key => $alert_label): ?>
                        <option value="<?= e($alert_key) ?>"<?= $alert_defaults['category'] === $alert_key ? ' selected' : '' ?>><?= e($alert_label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="alert-price">Your ceiling</label>
                <select class="select" id="alert-price" name="max_price">
                    <option value="">Any price</option>
                    <?php foreach (ALERT_BUDGETS as $alert_amount): ?>
                        <option value="<?= $alert_amount ?>"<?= (int) $alert_defaults['max_price'] === $alert_amount ? ' selected' : '' ?>>Up to <?= e(format_rand($alert_amount)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="alert-year-min">Year from</label>
                <select class="select" id="alert-year-min" name="year_min">
                    <option value="">Any year</option>
                    <?php foreach ($alert_years as $alert_year): ?>
                        <option value="<?= $alert_year ?>"<?= (int) $alert_defaults['year_min'] === $alert_year ? ' selected' : '' ?>><?= $alert_year ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="alert-year-max">Year to</label>
                <select class="select" id="alert-year-max" name="year_max">
                    <option value="">Any year</option>
                    <?php foreach ($alert_years as $alert_year): ?>
                        <option value="<?= $alert_year ?>"<?= (int) $alert_defaults['year_max'] === $alert_year ? ' selected' : '' ?>><?= $alert_year ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field field-full">
                <label for="alert-email">Your email address</label>
                <input class="input" id="alert-email" name="email" type="email" required autocomplete="email"
                       placeholder="you@email.co.za" value="<?= e((string) ($alert_user['email'] ?? '')) ?>">
            </div>
            <div class="field field-full">
                <button class="btn btn-brand btn-block" type="submit"><i class="fa-solid fa-bell"></i> <?= e($alert_button) ?></button>
            </div>
        </div>
        <p class="help mb-0">We keep your address for this one thing and do not sell or share it.
           See our <a href="<?= url('terms.php') ?>">terms and privacy notice</a>.</p>
    </div>
</form>
