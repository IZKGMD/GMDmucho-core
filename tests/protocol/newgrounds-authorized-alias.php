<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use MuchoCore\Music\AuthorizedSongAlias;
use MuchoCore\Music\NewgroundsMetadata;
use MuchoCore\Music\SongRepository;
use MuchoCore\Music\SongService;
use MuchoCore\Protocol\GdSongEncoder;

function aliasExpect($actual, $expected): void
{
    if ($actual !== $expected) {
        throw new RuntimeException('Unexpected authorized alias result.');
    }
}

$mysql = in_array('--mysql', $argv, true);
if ($mysql) {
    $host = getenv('TEST_DB_HOST');
    $port = getenv('TEST_DB_PORT') ?: '3306';
    $password = getenv('TEST_DB_ROOT_PASSWORD');
    if ($host !== '127.0.0.1' || !ctype_digit($port) || !is_string($password) || $password === '') {
        throw new RuntimeException('Requires isolated loopback CI database.');
    }
    $dsn = 'mysql:host=127.0.0.1;port=' . $port . ';charset=utf8mb4';
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false];
    $admin = new PDO($dsn, 'root', $password, $options);
    $name = 'mc_song_grants_' . bin2hex(random_bytes(6));
    $admin->exec('CREATE DATABASE ' . $name . ' CHARACTER SET utf8mb4');
    register_shutdown_function(static function () use ($admin, $name): void {
        $admin->exec('DROP DATABASE IF EXISTS ' . $name);
    });
    $db = new PDO($dsn . ';dbname=' . $name, 'root', $password, $options);
    $migration = require dirname(__DIR__, 2) . '/database/migrations/20270102_005_newgrounds_song_grants.php';
    $migration($db);
    $migration($db);
} else {
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('CREATE TABLE newgrounds_song_grants (
        newgrounds_id INTEGER PRIMARY KEY, local_song_id INTEGER NOT NULL,
        download_url TEXT NOT NULL, audio_sha256 TEXT NOT NULL, granted_at INTEGER NOT NULL, revoked_at INTEGER NULL
    )');
}
$db->exec('CREATE TABLE songs (
    id INTEGER PRIMARY KEY, name TEXT, author_name TEXT, author_id INTEGER,
    size REAL, download_url TEXT, is_verified INTEGER, newgrounds_id INTEGER, is_disabled INTEGER
)');
$dir = sys_get_temp_dir() . '/mucho-grants-' . bin2hex(random_bytes(6));
mkdir($dir, 0700);
$file = $dir . '/fixture.mp3';
register_shutdown_function(static function () use ($dir, $file): void {
    if (is_file($file)) unlink($file);
    rmdir($dir);
});
// Deliberately non-audio data: this test is about file identity and wire metadata, not media playback.
file_put_contents($file, 'authorized file identity fixture');
$base = 'https://example.invalid';
$url = $base . '/music/fixture.mp3';
$insert = $db->prepare('INSERT INTO songs VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
$insert->execute([5000000, 'Fixture', 'Artist', 7, 1, $url, 1, 120, 0]);
$insert->execute([5000001, 'External', 'Artist', 7, 1, 'https://other.invalid/music/fixture.mp3', 1, 121, 0]);
$insert->execute([5000002, 'Pending', 'Artist', 7, 1, $url, 0, 122, 0]);
$aliases = new AuthorizedSongAlias($db, $base, $dir);
aliasExpect($aliases->find(120), null);
foreach ([[121,5000001], [122,5000002], [123,5000000], [5000000,5000000]] as [$ng,$local]) {
    try {
        $aliases->grant($ng, $local);
        throw new RuntimeException('Invalid alias accepted.');
    } catch (InvalidArgumentException $expected) {
    }
}
$aliases->grant(120, 5000000);
aliasExpect($aliases->find(120)['id'], 120);
aliasExpect($aliases->find(120)['download_url'], $url);
aliasExpect(array_keys($aliases->findMany([120,120,121,5000000])), [120]);
aliasExpect((new AuthorizedSongAlias($db, 'https://other.invalid', $dir))->find(120), null);
$previousBase = getenv('MUCHO_PUBLIC_URL');
$previousDir = getenv('MUCHO_LEGACY_SONGS_DIR');
putenv('MUCHO_PUBLIC_URL=' . $base);
putenv('MUCHO_LEGACY_SONGS_DIR=' . $dir);
try {
    $service = new SongService(new SongRepository($db), new GdSongEncoder(),
        new NewgroundsMetadata(static function () { throw new RuntimeException('Unexpected network request.'); }));
    aliasExpect(strpos($service->getSongInfo(120), '1~|~120~|~2~|~Fixture') === 0, true);
    aliasExpect(strpos($service->getSongInfo(5000000), '1~|~5000000~|~2~|~Fixture') === 0, true);
    // A real legacy row always wins over an alias, including unverified rows.
    $insert->execute([120, 'Existing', 'Artist', 1, 1, $url, 0, null, 0]);
    aliasExpect($aliases->find(120), null);
    aliasExpect($service->getSongInfo(120), '-1');
    $db->exec('DELETE FROM songs WHERE id=120');
} finally {
    putenv($previousBase === false ? 'MUCHO_PUBLIC_URL' : 'MUCHO_PUBLIC_URL=' . $previousBase);
    putenv($previousDir === false ? 'MUCHO_LEGACY_SONGS_DIR' : 'MUCHO_LEGACY_SONGS_DIR=' . $previousDir);
}
file_put_contents($file, 'changed file identity fixture');
aliasExpect($aliases->find(120), null);
$aliases->grant(120, 5000000);
aliasExpect($aliases->find(120)['id'], 120);
$db->exec('UPDATE songs SET is_verified=0 WHERE id=5000000');
aliasExpect($aliases->find(120), null);
$db->exec('UPDATE songs SET is_verified=1 WHERE id=5000000');
$aliases->revoke(120);
aliasExpect($aliases->find(120), null);
aliasExpect((int) $db->query('SELECT COUNT(*) FROM songs WHERE id=5000000')->fetchColumn(), 1);
echo "Authorized local alias, content identity, collisions and revocation: PASS\n";
