<?php

declare(strict_types=1);

return static function (PDO $db) {
    \mucho7_domain_schema_exec($db, "CREATE TABLE IF NOT EXISTS song_metadata_catalog (
        song_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        name VARCHAR(128) NOT NULL,
        author_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        author_name VARCHAR(128) NOT NULL,
        size_mb DECIMAL(10,2) NULL,
        updated_at BIGINT UNSIGNED NOT NULL,
        INDEX idx_song_catalog_name (name),
        INDEX idx_song_catalog_author (author_name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    \mucho7_domain_schema_exec($db, "INSERT IGNORE INTO song_metadata_catalog
        (song_id, name, author_id, author_name, size_mb, updated_at)
        SELECT song_id, name, author_id, author_name, size_mb, UNIX_TIMESTAMP()
        FROM song_metadata_cache
        WHERE source='authorized_import' AND status='metadata' AND expires_at > UNIX_TIMESTAMP()
        AND song_id BETWEEN 1 AND 4999999 AND name IS NOT NULL AND author_name IS NOT NULL");
};
