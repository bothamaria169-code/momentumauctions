<?php
/** Ask Momentum — the website assistant. POST message, history (JSON), vehicle (slug). See includes/sales-assistant.php. */
require_once dirname(__DIR__) . '/config.php';
require_once APP_ROOT . '/includes/social-ai.php';
require_once APP_ROOT . '/includes/mail.php';
require_once APP_ROOT . '/includes/sales-assistant.php';

if (!is_post()) {
    json_response(['ok' => false, 'error' => 'Method not allowed.'], 405);
}
if (!csrf_valid()) {
    json_response(['ok' => false, 'error' => 'Please refresh the page and ask again.'], 403);
}
if (!assistant_ready()) {
    json_response(['ok' => false, 'error' => 'The assistant is resting. Call us on ' . COMPANY_PHONE . ' or WhatsApp us — we are happy to help.'], 503);
}
$message = trim((string) input('message'));
if ($message === '' || mb_strlen($message) > 1200) {
    json_response(['ok' => false, 'error' => 'Please type a shorter question.'], 422);
}
// Fair use: 40 questions an hour per visitor.
$recent = array_values(array_filter($_SESSION['assistant_times'] ?? [], static fn($t) => (int) $t > time() - 3600));
if (count($recent) >= 40) {
    json_response(['ok' => false, 'error' => 'That is a lot of questions! Please call us on ' . COMPANY_PHONE . ' and we will help you directly.'], 429);
}
$recent[] = time();
$_SESSION['assistant_times'] = $recent;
$history = json_decode((string) input('history'), true);
$slug = preg_replace('~[^a-z0-9\-]~', '', strtolower((string) input('vehicle')));
$result = assistant_reply($message, is_array($history) ? $history : [], $slug);
session_write_close();
if (!$result['ok']) {
    json_response(['ok' => false, 'error' => 'Sorry, I could not answer just now. Please call ' . COMPANY_PHONE . ' or WhatsApp us.'], 502);
}
json_response(['ok' => true, 'reply' => $result['reply'], 'lead' => $result['lead']]);
