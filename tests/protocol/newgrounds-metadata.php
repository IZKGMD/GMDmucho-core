<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/Music/NewgroundsMetadata.php';

use MuchoCore\Music\NewgroundsMetadata;

function expectMetadata($actual, $expected): void
{
    if ($actual !== $expected) {
        throw new RuntimeException('Unexpected song metadata response');
    }
}

$wire = '1~|~42~|~2~|~Test Track~|~3~|~7~|~4~|~Test Artist~|~5~|~1.25~|~10~|~https%3A%2F%2Fexample.invalid%2Ftrack.mp3~|~8~|~0';
$fields = NewgroundsMetadata::requestFields(42);
expectMetadata($fields['gameVersion'], 22);
expectMetadata($fields['binaryVersion'], 51);
expectMetadata($fields['songID'], 42);
expectMetadata(array_intersect(['accountID', 'gjp2', 'udid', 'uuid'], array_keys($fields)), []);
$calls = 0;
$metadata = new NewgroundsMetadata(static function ($id) use (&$calls, $wire) {
    $calls++;
    return $wire;
});
expectMetadata($metadata->lookup(42), $wire);
expectMetadata($metadata->lookup(43), '-1');
expectMetadata($metadata->lookup(5000000), '-1');
expectMetadata($metadata->lookup(5000001), '-1');
expectMetadata($metadata->lookup(0), '-1');
expectMetadata($calls, 2);

foreach (['-1', '<html>error</html>', str_repeat('a', 8193), $wire . '~|~1~|~42',
    str_replace('https%3A%2F%2F', 'file%3A%2F%2F', $wire)] as $bad) {
    $client = new NewgroundsMetadata(static function ($id) use ($bad) { return $bad; });
    expectMetadata($client->lookup(42), '-1');
}
$denied = new NewgroundsMetadata(static function ($id) { return '-2'; });
expectMetadata($denied->lookup(42), '-2');
echo "Newgrounds metadata and custom ID boundary: PASS\n";

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once dirname(__DIR__, 2) . '/patchers/android/legacy-custom-songs/server/legacy-songs/library.php';

$mysql = in_array('--mysql', $argv, true);
if ($mysql) {
    $host = getenv('TEST_DB_HOST');
    $port = getenv('TEST_DB_PORT') ?: '3306';
    $password = getenv('TEST_DB_ROOT_PASSWORD');
    if ($host !== '127.0.0.1' || !ctype_digit($port) || !is_string($password) || $password === '') {
        throw new RuntimeException('Requires an isolated loopback CI database.');
    }
    $dsn = 'mysql:host=127.0.0.1;port=' . $port . ';charset=utf8mb4';
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false];
    $admin = new PDO($dsn, 'root', $password, $options);
    $name = 'mc_song_metadata_' . bin2hex(random_bytes(6));
    $admin->exec('CREATE DATABASE ' . $name . ' CHARACTER SET utf8mb4');
    register_shutdown_function(static function () use ($admin, $name): void {
        $admin->exec('DROP DATABASE IF EXISTS ' . $name);
    });
    $db = new PDO($dsn . ';dbname=' . $name, 'root', $password, $options);
    $migration = require dirname(__DIR__, 2) . '/database/migrations/20270102_002_song_metadata_cache.php';
    $migration($db);
    $migration($db);
    $db->exec("INSERT INTO song_metadata_cache VALUES (41, 'authorized_import', 'metadata', 'Imported before upgrade', 0, 'Artist', NULL, " . (time() + 600) . ")");
    $migration = require dirname(__DIR__, 2) . '/database/migrations/20270102_004_song_metadata_catalog.php';
    $migration($db);
    $migration($db);
    expectMetadata((int) $db->query('SELECT COUNT(*) FROM song_metadata_catalog WHERE song_id=41')->fetchColumn(), 1);
    $migration = require dirname(__DIR__, 2) . '/database/migrations/20270102_006_music_provider_cooldowns.php';
    $migration($db);
    $migration($db);
} else {
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('CREATE TABLE song_metadata_cache (
        song_id INTEGER NOT NULL, source TEXT NOT NULL, status TEXT NOT NULL,
        name TEXT NULL, author_id INTEGER NOT NULL DEFAULT 0, author_name TEXT NULL,
        size_mb REAL NULL, expires_at INTEGER NOT NULL, http_code INTEGER NULL, PRIMARY KEY (song_id, source)
    )');
    $db->exec('CREATE TABLE song_metadata_catalog (
        song_id INTEGER PRIMARY KEY, name TEXT NOT NULL, author_id INTEGER NOT NULL,
        author_name TEXT NOT NULL, size_mb REAL NULL, updated_at INTEGER NOT NULL
    )');
    $db->exec('CREATE TABLE song_provider_cooldowns (
        provider TEXT PRIMARY KEY, cooldown_until INTEGER NOT NULL DEFAULT 0,
        lease_until INTEGER NOT NULL DEFAULT 0, last_http_code INTEGER NULL
    )');
}
$db->exec('CREATE TABLE songs (
    id INTEGER PRIMARY KEY, name TEXT, author_name TEXT, author_id INTEGER,
    size REAL, download_url TEXT, is_verified INTEGER
)');
$db->exec("INSERT INTO songs VALUES (5000000, 'Local Track', 'Local Artist', 1, 1.5, 'https://example.invalid/local.mp3', 1)");
$db->exec("INSERT INTO songs VALUES (44, 'Pending Track', 'Artist', 0, 0, '', 0)");

$requests = 0;
$upstream = new NewgroundsMetadata(static function (int $id) use (&$requests, $wire): string {
    $requests++;
    if ($id === 45) return '-2';
    if ($id === 46) return '-1';
    return str_replace('1~|~42~|~', '1~|~' . $id . '~|~', $wire);
});
$cache = new \MuchoCore\Music\SongMetadataCache($db, $upstream);
$service = new \MuchoCore\Music\SongService(
    new \MuchoCore\Music\SongRepository($db), new \MuchoCore\Protocol\GdSongEncoder(), $upstream
);
expectMetadata($service->getSongInfo(42), '-2');
$data = $cache->cachedMetadata(42);
expectMetadata($data['name'], 'Test Track');
expectMetadata($data['permission_status'], 'pending');
expectMetadata($data['playable'], false);
expectMetadata(array_key_exists('download_url', $data), false);
expectMetadata(array_key_exists('audio_url', $data), false);
expectMetadata($service->getSongInfo(42), '-2');
expectMetadata($requests, 1);
expectMetadata($service->getSongInfo(5000001), '-1');
expectMetadata($service->getSongInfo(44), '-1');
expectMetadata(str_contains($service->getSongInfo(5000000), 'Local Track'), true);
expectMetadata($requests, 1);
expectMetadata($service->getSongInfo(45), '-2');
expectMetadata($service->getSongInfo(45), '-2');
expectMetadata($cache->cachedMetadata(45), null);
expectMetadata($service->getSongInfo(46), '-1');
expectMetadata($service->getSongInfo(46), '-1');
expectMetadata($requests, 3);

$db->exec('UPDATE song_metadata_cache SET expires_at=0 WHERE song_id=42');
expectMetadata($cache->cachedMetadata(42), null);
expectMetadata($service->getSongInfo(42), '-2');
expectMetadata($requests, 4);

$import = ['song_id' => 42, 'name' => 'Authorized metadata', 'author_name' => 'Artist'];
$cache->importAuthorized($import);
expectMetadata($cache->cachedMetadata(42)['source'], 'authorized_import');
expectMetadata($cache->cachedMetadata(42)['name'], 'Authorized metadata');
expectMetadata($cache->cachedMetadata(42)['playable'], false);
expectMetadata($service->getSongInfo(42), '-2');
expectMetadata($requests, 4);
foreach ([$import + ['audio_url' => 'https://example.invalid/track.mp3'],
    $import + ['permission_status' => 'allowed'],
    array_replace($import, ['song_id' => 5000000]),
    array_replace($import, ['author_name' => "bad\nname"])] as $invalid) {
    try {
        $cache->importAuthorized($invalid);
        throw new RuntimeException('Invalid metadata import accepted');
    } catch (InvalidArgumentException $expected) {
    }
}
$library = new \MuchoCore\Music\MusicLibrary($db, new \MuchoCoreLegacySongs\NetworkCatalog($db, []));
[$code, $body] = $library->handle('newgrounds_metadata', ['id' => '42']);
expectMetadata($code, 200);
expectMetadata($body['metadata']['playable'], false);
expectMetadata($library->handle('newgrounds_metadata', ['id' => '47'])[0], 404);
expectMetadata($library->handle('newgrounds_metadata', ['id' => '5000000'])[0], 400);
expectMetadata($requests, 4);
$db->exec('UPDATE song_metadata_cache SET expires_at=0 WHERE song_id=42');
expectMetadata($cache->cachedMetadata(42)['name'], 'Authorized metadata');
$cache->importAuthorized(['song_id' => 80, 'name' => 'Sample Alpha', 'author_name' => 'Demo Artist']);
$cache->importAuthorized(['song_id' => 81, 'name' => 'Sample Beta', 'author_name' => 'Demo Artist']);
$cache->importAuthorized(['song_id' => 82, 'name' => 'Sample% Literal', 'author_name' => 'Demo Artist']);
[$status, $result] = $library->handle('newgrounds_search', ['q' => 'Sample', 'limit' => '2']);
expectMetadata($status, 200);
expectMetadata(array_column($result['items'], 'song_id'), [80, 81]);
expectMetadata($result['next_after'], 81);
expectMetadata($result['items'][0]['playable'], false);
expectMetadata(array_key_exists('download_url', $result['items'][0]), false);
expectMetadata(array_key_exists('audio_url', $result['items'][0]), false);
[$status, $result] = $library->handle('newgrounds_search', ['q' => 'Sample', 'limit' => '2', 'after' => '81']);
expectMetadata(array_column($result['items'], 'song_id'), [82]);
expectMetadata($result['next_after'], null);
expectMetadata(array_column($library->handle('newgrounds_search', ['q' => '82'])[1]['items'], 'song_id'), [82]);
expectMetadata(array_column($library->handle('newgrounds_search', ['q' => 'Sample%'])[1]['items'], 'song_id'), [82]);
expectMetadata(count($library->handle('newgrounds_search', ['q' => 'Demo Artist'])[1]['items']), 3);
foreach ([['q' => []], ['limit' => '51'], ['after' => '-1'], ['q' => '5000000']] as $invalidQuery) {
    expectMetadata($library->handle('newgrounds_search', $invalidQuery)[0], 400);
}
expectMetadata($requests, 4);
echo "Independent metadata catalog, offline search, cursor and durable import: PASS\n";
// Distinguish upstream failures and suppress calls across different song IDs.
$cooldownCalls = 0;
$limitedProvider = new NewgroundsMetadata(static function (int $id) use (&$cooldownCalls): array {
    $cooldownCalls++;
    if ($id === 90) return ['http_code' => 403, 'body' => 'blocked'];
    if ($id === 92) return ['http_code' => 429, 'body' => '', 'retry_after' => 3600];
    if ($id === 94) return ['http_code' => 404, 'body' => ''];
    return ['http_code' => 503, 'body' => ''];
});
$limitedCache = new \MuchoCore\Music\SongMetadataCache($db, $limitedProvider);
expectMetadata($limitedCache->lookupForClient(90), '-1');
expectMetadata($limitedCache->lookupForClient(91), '-1');
expectMetadata($limitedCache->lookupForClient(42), '-2');
expectMetadata($limitedCache->lookupForClient(5000000), '-1');
expectMetadata($cooldownCalls, 1);
$row = $db->query("SELECT status,http_code,expires_at FROM song_metadata_cache WHERE song_id=90")->fetch(PDO::FETCH_ASSOC);
expectMetadata($row['status'], 'blocked');
expectMetadata((int) $row['http_code'], 403);
expectMetadata((int) $row['expires_at'] >= time() + 21590, true);
expectMetadata((int) $db->query("SELECT cooldown_until FROM song_provider_cooldowns WHERE provider='boomlings'")->fetchColumn() >= time() + 2690, true);
$db->exec("UPDATE song_provider_cooldowns SET cooldown_until=0 WHERE provider='boomlings'");
expectMetadata($limitedCache->lookupForClient(90), '-1');
expectMetadata($cooldownCalls, 1);
expectMetadata($limitedCache->lookupForClient(92), '-1');
expectMetadata($limitedCache->lookupForClient(93), '-1');
expectMetadata($cooldownCalls, 2);
expectMetadata((int) $db->query("SELECT cooldown_until FROM song_provider_cooldowns WHERE provider='boomlings'")->fetchColumn() >= time() + 3590, true);
expectMetadata($db->query("SELECT status FROM song_metadata_cache WHERE song_id=92")->fetchColumn(), 'rate_limited');
$db->exec("UPDATE song_provider_cooldowns SET cooldown_until=0,lease_until=" . (time() + 20) . " WHERE provider='boomlings'");
expectMetadata($limitedCache->lookupForClient(94), '-1');
expectMetadata($cooldownCalls, 2);
$db->exec("UPDATE song_provider_cooldowns SET lease_until=0 WHERE provider='boomlings'");
expectMetadata($limitedCache->lookupForClient(94), '-1');
expectMetadata($limitedCache->lookupForClient(94), '-1');
expectMetadata($cooldownCalls, 3);
expectMetadata($db->query("SELECT status FROM song_metadata_cache WHERE song_id=94")->fetchColumn(), 'not_found');
expectMetadata($limitedCache->lookupForClient(95), '-1');
expectMetadata($limitedCache->lookupForClient(95), '-1');
expectMetadata($cooldownCalls, 4);
expectMetadata($db->query("SELECT status FROM song_metadata_cache WHERE song_id=95")->fetchColumn(), 'error');
echo "Provider-wide cooldown, Retry-After, negative cache and shared request lease: PASS\n";
$columns = $mysql
    ? array_column($db->query('SHOW COLUMNS FROM song_metadata_cache')->fetchAll(PDO::FETCH_ASSOC), 'Field')
    : array_column($db->query('PRAGMA table_info(song_metadata_cache)')->fetchAll(PDO::FETCH_ASSOC), 'name');
expectMetadata(array_intersect(['audio_url', 'download_url', 'raw_wire'], $columns), []);
echo "Music metadata cache, expiry, reserved IDs and permission separation: PASS\n";
