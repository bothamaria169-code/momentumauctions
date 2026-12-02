<?php
/**
 * Brings an existing database in line with database/schema.sql.
 *
 * Run it after uploading a newer version of the site:   php scripts/migrate.php
 * It only adds what is missing, so running it twice does nothing the second time.
 *
 * No command line on your hosting? Admin → System check has a button that runs exactly
 * the same steps.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/config.php';
require_once APP_ROOT . '/includes/migrations.php';

$pdo = db();
echo 'Database: ', DB_NAME, PHP_EOL;

$result = run_migrations($pdo);
foreach ($result['lines'] as [$did, $label]) {
    echo $did ? '  + ' : '  . ', $label, $did ? '' : ' (already there)', PHP_EOL;
}

echo $result['changed'] === 0
    ? 'Everything was already up to date.' . PHP_EOL
    : $result['changed'] . ' change(s) applied.' . PHP_EOL;
