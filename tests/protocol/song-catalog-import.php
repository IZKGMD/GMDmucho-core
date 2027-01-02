<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use MuchoCore\Music\SongCatalogApi;
use MuchoCore\Music\SongCatalogImporter;
use MuchoCore\Music\SongMetadataCatalog;

function catalogExpect($actual, $expected): void
{
    if ($actual !== $expected) {
        throw new RuntimeException('Unexpected catalog result.');
    }
}

$mysql = in_array('--mysql', $argv, true);
if ($mysql) {
    $host = getenv('TEST_DB_HOST');
    $port = getenv('TEST_DB_PORT') ?: '3306';
    $password = getenv('TEST_DB_ROOT_PASSWORD');
    if ($host !== '127.0.0.1' || !ctype_digit($port) || !is_string($password) || $password === '') {
        throw new RuntimeException('Requires isolated loopback test database.');
    }
    $dsn = 'mysql:host=127.0.0.1;port=' . $port . ';charset=utf8mb4';
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false];
    $admin = new PDO($dsn, 'root', $password, $options);
    $name = 'mc_bulk_metadata_' . bin2hex(random_bytes(6));
    $admin->exec('CREATE DATABASE ' . $name . ' CHARACTER SET utf8mb4');
    register_shutdown_function(static function () use ($admin, $name): void {
        $admin->exec('DROP DATABASE IF EXISTS ' . $name);
    });
    $db = new PDO($dsn . ';dbname=' . $name, 'root', $password, $options);
    foreach (['20270102_002_song_metadata_cache.php', '20270102_004_song_metadata_catalog.php'] as $file) {
        $migration = require dirname(__DIR__, 2) . '/database/migrations/' . $file;
        $migration($db);
    }
} else {
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('CREATE TABLE song_metadata_catalog (
        song_id INTEGER PRIMARY KEY, name TEXT NOT NULL, author_id INTEGER NOT NULL,
        author_name TEXT NOT NULL, size_mb REAL NULL, updated_at INTEGER NOT NULL
    )');
}
$importer = new SongCatalogImporter($db);
$catalog = new SongMetadataCatalog($db);
$api = new SongCatalogApi($db);
function importFixture(SongCatalogImporter $importer, string $lines, bool $dryRun = false): array
{
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, $lines);
    rewind($stream);
    try {
        return $importer->importStream($stream, $dryRun);
    } finally {
        fclose($stream);
    }
}
$record = static function (int $id, string $name): string {
    return json_encode(['song_id' => $id, 'name' => $name, 'author_name' => 'Fixture author'], JSON_THROW_ON_ERROR);
};
$sample = $record(30, 'Sample Alpha') . "\n" . $record(31, 'Sample Beta') . "\n";
catalogExpect(importFixture($importer, $sample, true)['records'], 2);
catalogExpect($catalog->find(30), null);
catalogExpect(importFixture($importer, $sample)['records'], 2);
catalogExpect(importFixture($importer, $sample)['records'], 2);
catalogExpect((int) $db->query('SELECT COUNT(*) FROM song_metadata_catalog')->fetchColumn(), 2);

foreach ([
    $record(30, 'Should roll back') . "\n" . '{"song_id":5000000,"name":"Bad","author_name":"Artist"}',
    $record(32, 'Should roll back') . "\n" . $record(32, 'Duplicate'),
    $record(32, 'Should roll back') . "\n" . '{"song_id":33,"name":"No audio","author_name":"Artist","audio_url":"https://example.invalid/x.mp3"}',
    $record(32, 'Should roll back') . "\n" . str_repeat('x', 8193),
    $record(32, 'Should roll back') . "\n" . '{invalid',
    "\n",
] as $invalid) {
    $rejected = false;
    try {
        importFixture($importer, $invalid);
    } catch (RuntimeException $error) {
        $rejected = true;
    }
    catalogExpect($rejected, true);
    catalogExpect($catalog->find(30)['name'], 'Sample Alpha');
    catalogExpect($catalog->find(32), null);
    catalogExpect($db->inTransaction(), false);
}
catalogExpect(importFixture($importer, $record(30, 'Sample Updated'))['records'], 1);
catalogExpect($api->handle(['id' => '30'])[1]['metadata']['name'], 'Sample Updated');
catalogExpect($api->handle(['id' => '30'])[1]['metadata']['playable'], false);
catalogExpect($api->handle(['id' => '999'])[0], 404);
catalogExpect($api->handle(['id' => '5000000'])[0], 400);
catalogExpect($api->handle(['id' => ['30']])[0], 400);
catalogExpect($api->handle(['id' => '30', 'q' => 'Sample'])[0], 400);
catalogExpect($api->handle(['q' => [], 'limit' => '1'])[0], 400);
catalogExpect($api->handle(['limit' => '51'])[0], 400);
[$status, $page] = $api->handle(['q' => 'Sample', 'limit' => '1']);
catalogExpect($status, 200);
catalogExpect(array_column($page['items'], 'song_id'), [30]);
catalogExpect($page['next_after'], 30);
catalogExpect(array_column($api->handle(['q' => 'Sample', 'after' => '30'])[1]['items'], 'song_id'), [31]);
// A larger batch exercises streaming and prepared statement reuse, not audio.
$stream = fopen('php://temp', 'w+b');
for ($id = 1000; $id < 2000; ++$id) {
    fwrite($stream, $record($id, 'Batch ' . $id) . "\n");
}
rewind($stream);
catalogExpect($importer->importStream($stream)['records'], 1000);
fclose($stream);
catalogExpect($catalog->find(1999)['name'], 'Batch 1999');
catalogExpect((int) $db->query('SELECT COUNT(*) FROM song_metadata_catalog')->fetchColumn(), 1002);
echo "Independent catalog API, atomic JSONL imports, rollback and pagination: PASS\n";
