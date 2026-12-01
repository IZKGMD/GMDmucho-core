<?php

declare (strict_types=1);
return static function (PDO $db) {
    if ($db->query("SHOW INDEX FROM mucho_thread_messages WHERE Key_name = 'idx_thread_sender_created'")->fetchAll() === []) {
        \mucho7_domain_schema_exec($db, 'CREATE INDEX idx_thread_sender_created ON mucho_thread_messages (sender_account_id, created_at)');
    }
};
