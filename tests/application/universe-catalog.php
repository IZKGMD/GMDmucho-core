<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/Universe/Snapshot.php';
require dirname(__DIR__, 2) . '/src/Universe/Catalog.php';
require dirname(__DIR__, 2) . '/src/Universe/Publisher.php';
require dirname(__DIR__, 2) . '/src/Universe/Registry.php';
require dirname(__DIR__, 2) . '/src/Core/Environment.php';

use MuchoCore\Universe\Catalog;
use MuchoCore\Universe\Snapshot;
use MuchoCore\Universe\Registry;
use MuchoCore\Universe\Publisher;

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}
function rejects(callable $action, string $reason): void
{
    try {
        $action();
    } catch (InvalidArgumentException $error) {
        check($error->getMessage() === $reason, 'Unexpected rejection: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('Expected rejection: ' . $reason);
}

$directory = sys_get_temp_dir() . '/mucho-universe-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
try {
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('CREATE TABLE levels (level_id INTEGER, name TEXT, game_version INTEGER,
        length INTEGER, stars INTEGER, is_deleted INTEGER, is_unlisted INTEGER, unlisted2 INTEGER)');
    $db->exec("INSERT INTO levels VALUES
        (1,'Public Alpha',22,3,5,0,0,0),
        (2,'Deleted',22,3,5,1,0,0),
        (3,'Unlisted',22,3,5,0,1,0),
        (4,'Friends',22,3,5,0,0,1)");
    $pair = sodium_crypto_sign_keypair();
    $secret = sodium_crypto_sign_secretkey($pair);
    $public = sodium_crypto_sign_publickey($pair);
    $second = sodium_crypto_sign_keypair();
    $secondSecret = sodium_crypto_sign_secretkey($second);
    $secondPublic = sodium_crypto_sign_publickey($second);
    $peers = [
        ['name'=>'One','origin'=>'https://one.example.org','public_key'=>base64_encode($public)],
        ['name'=>'Two','origin'=>'https://two.example.org','public_key'=>base64_encode($secondPublic)],
    ];
    file_put_contents($directory . '/peers.json', json_encode($peers, JSON_THROW_ON_ERROR));
    $catalog = new Catalog($directory);
    $now = 1700000000;
    $envelope = Snapshot::export($db, $secret, $now);
    check($catalog->publish($envelope, $now)['accepted'] === 1, 'Only public levels exported');
    rejects(fn() => $catalog->publish($envelope, $now), 'stale_snapshot');
    $tampered = $envelope;
    $decoded = json_decode(base64_decode($tampered['payload']), true, 16, JSON_THROW_ON_ERROR);
    $decoded['levels'][0]['stars'] = 999;
    $tampered['payload'] = base64_encode(json_encode($decoded, JSON_THROW_ON_ERROR));
    rejects(fn() => $catalog->publish($tampered, $now), 'invalid_signature');
    rejects(fn() => $catalog->publish(Snapshot::export($db, $secret, $now+61), $now), 'invalid_snapshot');

    $catalog->publish(Snapshot::export($db, $secondSecret, $now), $now);
    $result = $catalog->search('alpha', 0, $now);
    check($result['total'] === 2 && count(array_unique(array_column($result['levels'], 'global_id'))) === 2,
        'Same local ID on two servers must remain distinct');
    check($catalog->search('unlisted', 0, $now)['total'] === 0, 'Private content must not appear');
    check($catalog->search('', 0, $now + Snapshot::TTL)['total'] === 0, 'Expired peers must disappear');
    $db->exec('UPDATE levels SET is_deleted=1 WHERE level_id=1');
    $catalog->publish(Snapshot::export($db, $secret, $now+1), $now+1);
    check($catalog->search('', 0, $now+1)['total'] === 1, 'Replacement snapshot withdraws deleted levels');

    file_put_contents($directory . '/peers.json', json_encode([$peers[0]], JSON_THROW_ON_ERROR));
    $catalog = new Catalog($directory);
    check($catalog->search('', 0, $now+1)['total'] === 0, 'Removed peer must disappear immediately');
    rejects(fn() => $catalog->publish(Snapshot::export($db, $secondSecret, $now+2), $now+2), 'unknown_peer');
    $mega = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $mega->exec('CREATE TABLE levels (levelID INTEGER, levelName TEXT, gameVersion INTEGER,
        levelLength INTEGER, starStars INTEGER, isDeleted INTEGER, unlisted INTEGER, unlisted2 INTEGER)');
    $mega->exec("INSERT INTO levels VALUES
        (1,'Mega Public',22,3,7,0,0,0),
        (2,'Deleted',22,3,5,1,0,0),
        (3,'Unlisted',22,3,5,0,1,0),
        (4,'Friends',22,3,5,0,0,1)");
    putenv('MUCHO_UNIVERSE_DIR='.$directory);
    Registry::initialize();
    $publisher = new Publisher($directory);
    $publisher->generate();
    $key = $publisher->publicKey();
    Registry::add('Mega GDPS', 'https://mega.example.org', $key);
    $catalog = new Catalog($directory);
    $snapshot = json_decode($publisher->snapshot($mega, true), true, 16, JSON_THROW_ON_ERROR);
    $accepted = $catalog->publish($snapshot, time());
    check($accepted['accepted'] === 1, 'Mega schema must exclude all private and deleted levels');
    check($catalog->search('Mega Public', 0, time())['total'] === 1, 'Mega level indexed');
    Registry::remove($key);
    check((new Catalog($directory))->search('Mega Public', 0, time())['total'] === 0, 'Admin revocation');
    check(!Publisher::validOrigin('https://example.org@internal.test'), 'Reject userinfo');
    check(!Publisher::validOrigin('https://example.org/path'), 'Reject arbitrary HTTP path');
    check(!Publisher::validOrigin('http://example.org'), 'Reject unencrypted origin');
    echo "MUCHO_UNIVERSE_CATALOG_OK\n";
} finally {
    foreach (glob($directory . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($directory);
}
