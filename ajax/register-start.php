<?php
/**
 * The registration form calls this once the name and phone number are filled in, so a
 * registration that is never finished can still be followed up (Admin → Today).
 * The form says so under the phone field.
 */
require_once dirname(__DIR__) . '/config.php';

if (!is_post() || !csrf_valid() || current_user()) {
    json_response(['ok' => false], 400);
}
if (!empty($_SESSION['register_started']) && $_SESSION['register_started'] > time() - 120) {
    json_response(['ok' => true]);   // once is enough
}
$_SESSION['register_started'] = time();
$name = trim(mb_substr(input('first_name') . ' ' . input('last_name'), 0, 150));
$saved = register_started_save($name, input('phone'), filter_var(input('email'), FILTER_VALIDATE_EMAIL) ? input('email') : '');
json_response(['ok' => $saved > 0]);
