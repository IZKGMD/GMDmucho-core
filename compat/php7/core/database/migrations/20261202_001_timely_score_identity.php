<?php
declare(strict_types=1);

/**
 * Preserve existing score IDs and integrity events while separating each
 * timely rotation. The old unique key is a strict subset of the new one.
 */
return static function (PDO $db) {
    $indexes = $db->query('SHOW INDEX FROM mucho_level_scores')->fetchAll(PDO::FETCH_ASSOC);
    $columns = [];
    foreach ($indexes as $index) {
        $columns[$index['Key_name']][(int)$index['Seq_in_index']] = $index['Column_name'];
    }
    $key = 'uq_mucho_level_score_account_level_daily';
    $lookup = 'idx_mucho_level_scores_level';
    $changes = [];
    if (($columns[$key][4] ?? null) !== 'daily_id') {
        if (isset($columns[$key])) {
            $changes[] = "DROP INDEX {$key}";
        }
        $changes[] = "ADD UNIQUE KEY {$key} (account_id,level_id,is_daily,daily_id)";
    }
    if (($columns[$lookup][3] ?? null) !== 'daily_id') {
        if (isset($columns[$lookup])) {
            $changes[] = "DROP INDEX {$lookup}";
        }
        $changes[] = "ADD INDEX {$lookup} (level_id,is_daily,daily_id,percent,updated_at,account_id)";
    }
    if ($changes !== []) {
        \mucho7_domain_schema_exec($db, 'ALTER TABLE mucho_level_scores ' . implode(', ', $changes));
    }
};
