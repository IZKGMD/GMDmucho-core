<?php

declare(strict_types=1);

return static function (PDO $db) {
    \mucho7_domain_schema_exec($db, "CREATE TABLE IF NOT EXISTS newgrounds_song_grants (
        newgrounds_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        local_song_id BIGINT UNSIGNED NOT NULL,
        download_url VARCHAR(255) NOT NULL,
        audio_sha256 CHAR(64) NOT NULL,
        granted_at BIGINT UNSIGNED NOT NULL,
        revoked_at BIGINT UNSIGNED NULL,
        INDEX idx_ng_grant_local (local_song_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
