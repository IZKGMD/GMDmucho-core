<?php

declare(strict_types=1);

use MuchoCore\Database\Database;
use MuchoCore\Music\SongCatalogImporter;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (!in_array($argc, [3, 4], true) || $argv[1] !== '--authorized-jsonl'
    || ($argc === 4 && $argv[3] !== '--dry-run') || !is_file($argv[2]) || !is_readable($argv[2])) {
    fwrite(STDERR, "Usage: php bin/mucho-import-song-catalog.php --authorized-jsonl export.jsonl [--dry-run]\n");
    exit(2);
}
require dirname(__DIR__) . '/vendor/autoload.php';

$stream = fopen($argv[2], 'rb');
if ($stream === false) {
    fwrite(STDERR, "Could not open metadata export.\n");
    exit(1);
}
try {
    $result = (new SongCatalogImporter((new Database())->connection()))->importStream($stream, $argc === 4);
    echo json_encode($result, JSON_UNESCAPED_SLASHES) . PHP_EOL;
} catch (RuntimeException $error) {
    // Only the importer's own bounded diagnostic messages may be public.
    $message = $error instanceof PDOException ? 'Database import failed.' : 'Import failed. Check source format and migration.';
    if (preg_match('/^(Invalid metadata|Duplicate song ID|Import (?:size|record) limit exceeded) at line [0-9]+\.$/D', $error->getMessage()) === 1) {
        $message = $error->getMessage();
    }
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
} catch (Throwable $error) {
    fwrite(STDERR, "Catalog import failed.\n");
    exit(1);
} finally {
    fclose($stream);
}
