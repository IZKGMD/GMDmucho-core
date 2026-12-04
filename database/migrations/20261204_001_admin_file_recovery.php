<?php

declare(strict_types=1);

return [<<<'SQL'
CREATE TABLE IF NOT EXISTS admin_file_recovery (
    runtime VARCHAR(8) NOT NULL,
    admin_id BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (runtime, admin_id),
    UNIQUE KEY uq_admin_file_recovery_token (runtime, token_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL
];
