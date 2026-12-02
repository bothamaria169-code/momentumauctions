<?php
/**
 * This page used to be "Demo bidders". It is now Bidders we bid for, because that is
 * what those accounts are for: customers who phone their bids in rather than bidding
 * online. Old bookmarks land in the right place.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();
redirect(url('admin/assisted-bidders.php'));
