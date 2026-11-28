<?php
// TEMPORARY diagnostics. Delete this file when finished.
if (!hash_equals('momdiag-4821', (string)($_GET['k'] ?? ''))) { http_response_code(404); exit; }
header('Content-Type: text/plain; charset=utf-8');
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);
chdir(__DIR__);

echo "PHP " . PHP_VERSION . " (" . PHP_SAPI . ")\n\n--- extensions ---\n";
foreach (['pdo_mysql','mbstring','curl','openssl','json','gd','intl','xml'] as $e) {
    echo str_pad($e, 14) . (extension_loaded($e) ? 'OK' : 'MISSING') . "\n";
}
echo "\n--- files ---\n";
foreach (['config.php','auth0_config.php','vendor/autoload.php','classes/Database.php','index.php','uploads'] as $f) {
    echo str_pad($f, 26) . (file_exists($f) ? 'found' : 'MISSING') . "\n";
}

function lastValue($src, $var) {
    if (!preg_match_all('/\$' . $var . '\s*=\s*([^;]+);/', $src, $m)) return '';
    $vals = [];
    foreach ($m[1] as $expr) {
        if (preg_match_all("/'([^']*)'/", $expr, $q) && $q[1]) $vals[] = end($q[1]);
    }
    $vals = array_values(array_filter($vals, function ($v) { return $v !== '' && $v !== 'root'; }));
    return $vals ? end($vals) : '';
}
function testLogin($label, $file, $dbVar, $userVar, $passVar) {
    if (!is_readable($file)) { echo "$label: file missing\n"; return; }
    $src  = file_get_contents($file);
    $host = lastValue($src, 'host') ?: 'localhost';
    $db   = lastValue($src, $dbVar);
    $user = lastValue($src, $userVar);
    $pass = lastValue($src, $passVar);
    echo "$label -> host=$host db=$db user=$user password_length=" . strlen($pass) . "\n";
    try {
        $x = new PDO("mysql:host=$host;dbname=$db;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $n = $x->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        echo "   LOGIN OK. Tables in database: " . count($n) . "\n";
    } catch (Throwable $e) {
        echo "   LOGIN FAILED: " . $e->getMessage() . "\n";
    }
}
echo "\n--- database logins ---\n";
testLogin('config.php', 'config.php', 'db', 'user', 'pass');
testLogin('classes/Database.php', 'classes/Database.php', 'dbname', 'username', 'password');
testLogin('classes/Auction.php', 'classes/Auction.php', 'dbname', 'username', 'password');

foreach (['error_log', 'classes/error_log', 'api/error_log'] as $lf) {
    if (is_readable($lf)) {
        echo "\n--- $lf (last 15 lines) ---\n";
        echo implode('', array_slice(file($lf), -15));
    }
}

if (isset($_GET['run'])) {
    echo "\n--- running index.php ---\n";
    register_shutdown_function(function () {
        $e = error_get_last();
        while (ob_get_level()) ob_end_clean();
        if ($e) echo "\nLAST ERROR: {$e['message']} in {$e['file']}:{$e['line']}\n";
    });
    ob_start();
    try {
        include __DIR__ . '/index.php';
        $html = ob_get_clean();
        echo "index.php ran OK, " . strlen($html) . " bytes of output\n";
    } catch (Throwable $e) {
        while (ob_get_level()) ob_end_clean();
        echo "EXCEPTION: " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine() . "\n";
    }
}