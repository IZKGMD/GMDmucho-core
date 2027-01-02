<?php
declare(strict_types=1);

return static function (PDO $db): void {
    $q = $db->query("SHOW COLUMNS FROM mucho_daily_rotation LIKE 'event_rewards'");
    if (!$q->fetch()) {
        $db->exec("ALTER TABLE mucho_daily_rotation ADD COLUMN event_rewards VARCHAR(32) NOT NULL DEFAULT '7,100,8,10'");
    }
};
