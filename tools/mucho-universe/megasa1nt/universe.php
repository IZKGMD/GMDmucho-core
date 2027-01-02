<?php
declare(strict_types=1);

use MuchoCore\Universe\Publisher;

require_once __DIR__ . '/incl/session.php';
require_once __DIR__ . '/universe-lib/Snapshot.php';
require_once __DIR__ . '/universe-lib/Publisher.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self' https:");
header('X-Content-Type-Options: nosniff');

try {
    require dirname(__DIR__) . '/config/connection.php';
    $db = new PDO("mysql:host=$servername;port=".($port ?? 3306).";dbname=$dbname;charset=utf8mb4",
        $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false]);
    $token = $_COOKIE['auth'] ?? '';
    if (!is_string($token) || $token === '' || $token === 'none' || strlen($token) > 1024) {
        http_response_code(403);
        exit('Sign in to the MegaSa1nt dashboard as a server administrator.');
    }
    $query = $db->prepare('SELECT auth FROM accounts WHERE auth = :token AND isAdmin = 1 AND isActive = 1 LIMIT 2');
    $query->execute(['token' => $token]);
    $matches = $query->fetchAll(PDO::FETCH_COLUMN);
    if (count($matches) !== 1 || !hash_equals((string)$matches[0], $token)) {
        http_response_code(403);
        exit('Server administrator access required.');
    }
    $directory = realpath(getenv('MUCHO_UNIVERSE_PUBLISHER_DIR') ?: '');
    $web = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    $gdps = realpath(dirname(__DIR__));
    if ($directory === false || $web === false || $gdps === false
        || $directory === $web || $directory === $gdps
        || str_starts_with($directory, $web . '/')
        || str_starts_with($directory, $gdps . '/')) {
        throw new RuntimeException('Private storage configuration required.');
    }
    $publisher = new Publisher($directory);
    $_SESSION['mucho_universe_csrf'] ??= bin2hex(random_bytes(32));
    $csrf = $_SESSION['mucho_universe_csrf'];
    $snapshot = '';
    $hub = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $submitted = $_POST['csrf'] ?? null;
        if (!is_string($submitted) || !hash_equals($csrf, $submitted)) {
            http_response_code(403);
            exit('CSRF rejected.');
        }
        $action = $_POST['action'] ?? '';
        if ($action === 'generate') {
            $publisher->generate();
        } elseif ($action === 'prepare') {
            $hub = $_POST['hub'] ?? '';
            if (!is_string($hub) || ($hub !== '' && !Publisher::validOrigin($hub))) {
                throw new RuntimeException('Invalid directory origin.');
            }
            $snapshot = $publisher->snapshot($db, true);
        } else {
            throw new RuntimeException('Invalid operation.');
        }
    }
    $key = '';
    try { $key = $publisher->publicKey(); } catch (Throwable) {}
} catch (Throwable $error) {
    error_log('[MuchoUniverse MegaSa1nt] '.get_class($error));
    http_response_code(503);
    exit('MuchoUniverse unavailable. Check the adapter installation and private storage.');
}
$h = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>MuchoUniverse</title><link rel="stylesheet" href="universe-lib/admin.css"></head>
<body><main>
<a href="./">Dashboard</a><h1>MuchoUniverse</h1>
<p>Publish public level metadata without sharing accounts or level files. Inform creators before publishing.</p>
<?php if ($key === ''): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=$h($csrf)?>">
<button name="action" value="generate">Generate signing key</button></form>
<?php else: ?>
<label>Public signing key<textarea readonly rows="2"><?=$h($key)?></textarea></label>
<p>Ask the directory owner to approve your key.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=$h($csrf)?>">
<label>Directory HTTPS origin (optional)<input name="hub" type="url" maxlength="253" placeholder="https://directory.example.org"></label>
<button name="action" value="prepare">Prepare signed catalog</button></form>
<?php endif; ?>
<?php if ($snapshot !== ''): ?>
<label>Signed catalog<textarea readonly rows="5"><?=$h($snapshot)?></textarea></label>
<?php if (Publisher::validOrigin($hub)): ?>
<form method="post" target="_blank" action="<?=$h($hub.'/api/v2/universe.php')?>">
<input type="hidden" name="snapshot" value="<?=$h($snapshot)?>">
<button>Publish to <?=$h($hub)?></button></form>
<?php endif; ?>
<?php endif; ?>
</main></body></html>
