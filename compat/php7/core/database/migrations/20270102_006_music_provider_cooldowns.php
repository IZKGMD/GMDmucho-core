<?php

declare(strict_types=1);

return static function (PDO $db) {
    $column = $db->query("SHOW COLUMNS FROM song_metadata_cache LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
    if (!is_array($column) || !isset($column['Type'])) {
        throw new RuntimeException('Missing song_metadata_cache.status column.');
    }
    if ($column['Type'] !== "enum('metadata','denied','unavailable','not_found','blocked','rate_limited','error')") {
        \mucho7_domain_schema_exec($db, "ALTER TABLE song_metadata_cache MODIFY COLUMN status
            ENUM('metadata','denied','unavailable','not_found','blocked','rate_limited','error') NOT NULL");
    }
    if ($db->query("SHOW COLUMNS FROM song_metadata_cache LIKE 'http_code'")->fetch(PDO::FETCH_ASSOC) === false) {
        \mucho7_domain_schema_exec($db, 'ALTER TABLE song_metadata_cache ADD COLUMN http_code SMALLINT UNSIGNED NULL');
    }
    \mucho7_domain_schema_exec($db, "CREATE TABLE IF NOT EXISTS song_provider_cooldowns (
        provider VARCHAR(32) NOT NULL PRIMARY KEY,
        cooldown_until BIGINT UNSIGNED NOT NULL DEFAULT 0,
        lease_until BIGINT UNSIGNED NOT NULL DEFAULT 0,
        last_http_code SMALLINT UNSIGNED NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
