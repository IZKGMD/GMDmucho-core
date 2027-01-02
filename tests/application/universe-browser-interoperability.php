<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
require $root . '/compat/php7/universe.php';
require $root . '/src/Universe/Snapshot.php';
require $root . '/src/Universe/Catalog.php';

use MuchoCore\Universe\Snapshot;
use MuchoCore\Universe\Catalog;

function requireResult(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function rejects(callable $run, string $reason): void
{
    try {
        $run();
    } catch (InvalidArgumentException $exception) {
        requireResult($exception->getMessage() === $reason, 'Unexpected rejection: '.$exception->getMessage());
        return;
    }
    throw new RuntimeException('Expected rejection: '.$reason);
}

$now = 1700000000;
$rows = [
    [1, 'Public 星', 22, 3, 5, 0, 0, 0],
    [2, 'Deleted', 22, 3, 5, 1, 0, 0],
    [3, 'Unlisted', 22, 3, 5, 0, 1, 0],
    [4, 'Friends', 22, 3, 5, 0, 0, 1],
    [5, "Invalid\nname", 22, 3, 5, 0, 0, 0],
    [6, 'Invalid length', 22, 6, 5, 0, 0, 0],
    [7, 'Invalid stars', 22, 3, -1, 0, 0, 0],
    [8, '', 22, 3, 5, 0, 0, 0],
    [9007199254740992, 'Unsafe integer', 22, 3, 5, 0, 0, 0],
    [9, str_repeat('x', 257), 22, 3, 5, 0, 0, 0],
];

function fixtureDb(array $rows, bool $mega): PDO
{
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec($mega
        ? 'CREATE TABLE levels (levelID INTEGER, levelName TEXT, gameVersion INTEGER, levelLength INTEGER, starStars INTEGER, isDeleted INTEGER, unlisted INTEGER, unlisted2 INTEGER)'
        : 'CREATE TABLE levels (level_id INTEGER, name TEXT, game_version INTEGER, length INTEGER, stars INTEGER, is_deleted INTEGER, is_unlisted INTEGER, unlisted2 INTEGER)');
    $insert = $db->prepare('INSERT INTO levels VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($rows as $row) {
        $insert->execute($row);
    }
    return $db;
}

$db = fixtureDb($rows, false);
$export = mucho7_universe_export($db, ['role' => 'owner'], $now);
if (($argv[1] ?? '') === 'export') {
    echo json_encode(['ok' => true] + $export, JSON_THROW_ON_ERROR);
    exit(0);
}
if (($argv[1] ?? '') !== 'verify') {
    throw new RuntimeException('Expected export or verify.');
}

$input = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
$directory = sys_get_temp_dir().'/mucho-universe-interop-'.bin2hex(random_bytes(8));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Cannot create temporary catalog.');
}
try {
    $vps = sodium_crypto_sign_keypair();
    $mega = sodium_crypto_sign_keypair();
    $peers = [
        ['name' => 'Shared', 'origin' => 'https://shared.example.org', 'public_key' => $input['public_key']],
        ['name' => 'VPS', 'origin' => 'https://vps.example.org', 'public_key' => base64_encode(sodium_crypto_sign_publickey($vps))],
        ['name' => 'MegaSa1nt', 'origin' => 'https://mega.example.org', 'public_key' => base64_encode(sodium_crypto_sign_publickey($mega))],
    ];
    file_put_contents($directory.'/peers.json', json_encode($peers, JSON_THROW_ON_ERROR));
    $catalog = new Catalog($directory);
    $browser = $input['envelope'];
    requireResult($catalog->publish($browser, $now)['accepted'] === 1, 'Browser signature rejected');
    rejects(fn() => $catalog->publish($browser, $now), 'stale_snapshot');
    $tampered = $browser;
    $payload = json_decode(base64_decode($browser['payload'], true), true, 16, JSON_THROW_ON_ERROR);
    $payload['levels'][0]['stars'] = 99;
    $tampered['payload'] = base64_encode(json_encode($payload, JSON_THROW_ON_ERROR));
    rejects(fn() => $catalog->publish($tampered, $now), 'invalid_signature');
    $catalog->publish(Snapshot::export($db, sodium_crypto_sign_secretkey($vps), $now), $now);
    $catalog->publish(Snapshot::exportMegaSa1nt(fixtureDb($rows, true), sodium_crypto_sign_secretkey($mega), $now), $now);

    $result = $catalog->search('', 0, $now);
    requireResult($result['total'] === 3 && count($result['servers']) === 3, 'All three publishers must index exactly one level each');
    requireResult(count(array_unique(array_column($result['levels'], 'global_id'))) === 3, 'Local ID collision across servers');
    foreach ($result['levels'] as $level) {
        foreach ($export['levels'][0] as $field => $value) {
            requireResult($level[$field] === $value, 'Publisher metadata differs: '.$field);
        }
    }
    requireResult($catalog->search('', 0, $now + Snapshot::TTL)['total'] === 0, 'Expired peers remained visible');
    echo "MUCHO_UNIVERSE_BROWSER_INTEROP_OK\n";
} finally {
    foreach (glob($directory.'/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($directory);
}
