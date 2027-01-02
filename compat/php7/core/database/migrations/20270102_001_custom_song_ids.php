<?php

declare(strict_types=1);

return static function (PDO $db) {
    $next = $db->query("SELECT AUTO_INCREMENT FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'songs'")->fetchColumn();
    if ($next !== false && (int) $next < 5000000) {
        \mucho7_domain_schema_exec($db, 'ALTER TABLE songs AUTO_INCREMENT = 5000000');
    }
};
