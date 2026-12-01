<?php
require_once __DIR__ . '/config.php';

if (is_post()) {
    require_csrf();
    logout_user();
    flash('success', 'You have been logged out. See you at the next auction!');
}
redirect(url('index.php'));
