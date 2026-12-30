<?php
declare(strict_types=1);

return [
    "CREATE TABLE IF NOT EXISTS mucho_demonlist_metadata (
        level_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        verifier_account_id BIGINT UNSIGNED NULL,
        verification_video_id CHAR(11) CHARACTER SET ascii COLLATE ascii_bin NULL,
        minimum_percent TINYINT UNSIGNED NOT NULL DEFAULT 100,
        description TEXT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS mucho_demonlist_creators (
        level_id BIGINT UNSIGNED NOT NULL,
        account_id BIGINT UNSIGNED NOT NULL,
        PRIMARY KEY (level_id, account_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS mucho_demonlist_history (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        level_id BIGINT UNSIGNED NOT NULL,
        previous_position SMALLINT UNSIGNED NULL,
        new_position SMALLINT UNSIGNED NULL,
        admin_id BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_demonlist_history_level (level_id, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
];
