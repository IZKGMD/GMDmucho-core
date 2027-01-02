<?php

declare(strict_types=1);

use MuchoCore\Database\Database;
use MuchoCore\Music\SongMetadataCache;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if ($argc !== 3 || $argv[1] !== '--authorized' || !is_file($argv[2])
    || filesize($argv[2]) > 8192) {
    fwrite(STDERR, "Usage: php bin/mucho-import-song-metadata.php --authorized authorized-metadata.json\n");
    exit(2);
}
require dirname(__DIR__) . '/vendor/autoload.php';

try {
    $raw = file_get_contents($argv[2], false, null, 0, 8193);
    if ($raw === false || strlen($raw) > 8192) {
        throw new RuntimeException('Invalid metadata file.');
    }
    $entry = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($entry)) {
        throw new InvalidArgumentException('Expected one authorized metadata object.');
    }
    (new SongMetadataCache((new Database())->connection()))->importAuthorized($entry);
    echo "Metadata imported; playback permission remains pending.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Metadata import failed. Check the file format and database migration.\n");
    exit(1);
}
