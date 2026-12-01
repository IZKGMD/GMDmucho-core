<?php

declare(strict_types=1);

return [
    <<<'SQL'
CREATE TABLE IF NOT EXISTS mucho_profile_score_observations (
    account_id BIGINT UNSIGNED NOT NULL,
    slot TINYINT UNSIGNED NOT NULL,
    sequence_no BIGINT UNSIGNED NOT NULL,
    observed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    kind VARCHAR(16) NOT NULL,
    previous_stats TEXT NOT NULL,
    submitted_stats TEXT NOT NULL,
    deltas TEXT NOT NULL,
    PRIMARY KEY (account_id, slot),
    KEY idx_profile_observation_sequence (account_id, sequence_no),
    CONSTRAINT fk_profile_observation_account FOREIGN KEY (account_id)
        REFERENCES accounts(account_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL,
];
