<?php

declare(strict_types=1);

return static function (PDO $db) {
    \mucho7_domain_schema_exec($db, "CREATE TABLE IF NOT EXISTS song_metadata_cache (
        song_id BIGINT UNSIGNED NOT NULL,
        source ENUM('boomlings','authorized_import') NOT NULL,
        status ENUM('metadata','denied','unavailable') NOT NULL,
        name VARCHAR(128) NULL,
        author_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        author_name VARCHAR(128) NULL,
        size_mb DECIMAL(10,2) NULL,
        expires_at BIGINT UNSIGNED NOT NULL,
        PRIMARY KEY (song_id, source),
        INDEX idx_song_metadata_expires (expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
