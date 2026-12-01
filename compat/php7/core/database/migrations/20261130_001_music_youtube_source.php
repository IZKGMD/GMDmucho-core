<?php

declare (strict_types=1);
return static function (PDO $db) {
    if ($db->query("SHOW COLUMNS FROM songs LIKE 'youtube_id'")->fetchAll() === []) {
        \mucho7_domain_schema_exec($db, 'ALTER TABLE songs ADD COLUMN youtube_id CHAR(11) CHARACTER SET ascii COLLATE ascii_bin NULL');
    }
    if ($db->query("SHOW INDEX FROM songs WHERE Key_name = 'songs_youtube_id'")->fetchAll() === []) {
        \mucho7_domain_schema_exec($db, 'CREATE INDEX songs_youtube_id ON songs (youtube_id, is_verified, id)');
    }
};
