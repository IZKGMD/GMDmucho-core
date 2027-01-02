<?php

declare(strict_types=1);

return static function (PDO $db) {
    $column = $db->query("SHOW COLUMNS FROM song_metadata_cache LIKE 'source'")->fetch(PDO::FETCH_ASSOC);
    if (!is_array($column) || !isset($column['Type'])) {
        throw new RuntimeException('Missing song_metadata_cache.source column.');
    }
    if ($column['Type'] !== "enum('boomlings','authorized_import','gdps19')") {
        \mucho7_domain_schema_exec($db, "ALTER TABLE song_metadata_cache
            MODIFY COLUMN source ENUM('boomlings','authorized_import','gdps19') NOT NULL");
    }
};
