<?php

declare(strict_types=1);

return static function (PDO $db) {
    $db->exec('CREATE TABLE IF NOT EXISTS mucho_account_activation (
        account_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
        account_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        expires_at DATETIME NOT NULL,
        INDEX idx_account_activation_expiry (expires_at)
    ) ENGINE=InnoDB');
};
