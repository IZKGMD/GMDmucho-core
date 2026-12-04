<?php

declare(strict_types=1);

use MuchoCore\Admin\AdminFileRecovery;

require dirname(__DIR__, 2) . '/compat/php7/admin-file-recovery.php';
require dirname(__DIR__, 2) . '/compat/php7/admin.php';

$host = getenv('TEST_DB_HOST');
$password = getenv('TEST_DB_ROOT_PASSWORD');
if ($host !== '127.0.0.1' || !$password) {
    throw new RuntimeException('An isolated MariaDB instance is required.');
}
$server = new PDO(
    'mysql:host=127.0.0.1;port=' . (getenv('TEST_DB_PORT') ?: '3306') . ';charset=utf8mb4',
    'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
);
$schema = 'mc_file_recovery_' . bin2hex(random_bytes(6));
$server->exec('CREATE DATABASE ' . $schema);
try {
    $server->exec('USE ' . $schema);
    $migration = require dirname(__DIR__, 2) . '/database/migrations/20261204_001_admin_file_recovery.php';
    foreach ($migration as $sql) {
        $server->exec($sql);
    }
    foreach ([
        'CREATE TABLE admin_users (id INT PRIMARY KEY, username VARCHAR(32), password_hash VARCHAR(255), is_active INT, password_must_set INT, totp_secret VARCHAR(32))',
        'CREATE TABLE admin_audit_logs (admin_user_id INT, username VARCHAR(32), action VARCHAR(40), target INT, metadata TEXT, ip VARCHAR(64))',
        'CREATE TABLE admin_email_recovery (admin_user_id INT PRIMARY KEY, reset_token_hash VARCHAR(64), reset_expires_at DATETIME, reset_sent_at DATETIME)',
        'CREATE TABLE mucho_admin_client_tokens (admin_user_id INT PRIMARY KEY, revoked_at DATETIME)',
        'CREATE TABLE accounts (account_id INT PRIMARY KEY, password_hash VARCHAR(255), gjp2_hash VARCHAR(255), is_active INT, is_banned INT)',
        'CREATE TABLE php7_admin_users (id INT PRIMARY KEY, role VARCHAR(16), account_id INT, password_hash VARCHAR(255), is_active INT, password_must_set INT)',
        'CREATE TABLE php7_admin_audit (account_id INT, action VARCHAR(40), target_id INT, details TEXT)',
        'CREATE TABLE php7_admin_roles (code VARCHAR(16) PRIMARY KEY)',
        'CREATE TABLE php7_admin_security (account_id INT PRIMARY KEY, auth_version INT, totp_secret VARCHAR(32))',
        'CREATE TABLE php7_admin_mail_recovery (admin_id INT PRIMARY KEY, reset_token_hash VARCHAR(64), reset_expires_at DATETIME, reset_sent_at DATETIME)',
    ] as $sql) {
        $server->exec($sql . ' ENGINE=InnoDB');
    }

    $original = 'Local test password!';
    $replacement = 'Different test password!';
    $originalHash = password_hash($original, PASSWORD_BCRYPT);
    $server->prepare("INSERT INTO admin_users VALUES (1,'Owner',?,1,0,'TestTotpSeed')")->execute([$originalHash]);
    $server->exec("INSERT INTO php7_admin_roles VALUES ('owner')");
    $server->prepare("INSERT INTO accounts VALUES (10,?,NULL,1,0)")->execute([$originalHash]);
    $server->exec("INSERT INTO php7_admin_users VALUES (1,'owner',10,NULL,1,0)");
    $server->exec("INSERT INTO php7_admin_security VALUES (1,7,'SharedTotpSeed')");
    $server->exec("INSERT INTO php7_admin_mail_recovery VALUES (1,'fixture',NULL,NULL)");
    $server->exec("INSERT INTO admin_email_recovery VALUES (1,'fixture',NULL,NULL)");
    $server->exec('INSERT INTO mucho_admin_client_tokens VALUES (1,NULL)');

    $modern = new AdminFileRecovery($server, false);
    $shared = new AdminFileRecovery($server, true);
    $assert = static function (bool $ok, string $message) {
        if (!$ok) {
            throw new RuntimeException($message);
        }
    };
    $token = static function (): string {
        return bin2hex(random_bytes(32));
    };
    $hash = static function (string $secret): string {
        return hash('sha256', $secret);
    };
    $old = $token();
    $latest = $token();
    $otherRuntime = $token();
    $assert(!$modern->issue(1, 'wrong', $hash($old)), 'Bad password allowed key issuance');
    $assert($modern->issue(1, $original, $hash($old)), 'Initial file could not be issued');
    $assert($modern->issue(1, $original, $hash($latest)), 'Replacement file could not be issued');
    $assert($shared->issue(1, $original, $hash($otherRuntime)), 'Independent shared file could not be issued');
    $assert(!$modern->reset($old, $replacement, $replacement), 'Replaced file was accepted');
    $assert(!$modern->reset($otherRuntime, $replacement, $replacement), 'Cross-runtime file was accepted');
    $assert(!$modern->reset($latest, $replacement, 'mismatch'), 'Mismatched password reset succeeded');
    $server->exec('UPDATE admin_users SET is_active=0 WHERE id=1');
    $assert(!$modern->reset($latest, $replacement, $replacement), 'Inactive administrator was recovered');
    $server->exec('UPDATE admin_users SET is_active=1 WHERE id=1');

    $server->exec("CREATE TRIGGER refuse_recovery_audit BEFORE INSERT ON admin_audit_logs
        FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
    $assert(!$modern->reset($latest, $replacement, $replacement), 'Audit failure allowed a partial reset');
    $assert($server->query('SELECT password_hash FROM admin_users')->fetchColumn() === $originalHash,
        'Failed reset changed the password');
    $assert($server->query('SELECT revoked_at FROM mucho_admin_client_tokens')->fetchColumn() === null,
        'Failed reset revoked a session');
    $server->exec('DROP TRIGGER refuse_recovery_audit');

    $assert($modern->reset($latest, $replacement, $replacement), 'Modern reset failed');
    $assert(!$modern->reset($latest, $original, $original), 'File was reusable after reset');
    $row = $server->query('SELECT password_hash,totp_secret FROM admin_users')->fetch(PDO::FETCH_ASSOC);
    $assert(password_verify($replacement, $row['password_hash']) && $row['totp_secret'] === 'TestTotpSeed',
        'Modern reset damaged the password or 2FA');
    $assert($server->query('SELECT revoked_at FROM mucho_admin_client_tokens')->fetchColumn() !== null,
        'Modern API session survived reset');
    $assert($server->query('SELECT reset_token_hash FROM admin_email_recovery')->fetchColumn() === null,
        'Modern email reset remained live');

    $server->exec('UPDATE accounts SET is_banned=1 WHERE account_id=10');
    $assert(!$shared->reset($otherRuntime, $replacement, $replacement), 'Banned linked account was recovered');
    $server->exec('UPDATE accounts SET is_banned=0 WHERE account_id=10');
    $assert($shared->reset($otherRuntime, $replacement, $replacement), 'Shared linked reset failed');
    $assert(!$shared->reset($otherRuntime, $original, $original), 'Shared recovery file could be reused');
    $row = $server->query('SELECT password_hash,gjp2_hash FROM accounts')->fetch(PDO::FETCH_ASSOC);
    $assert(password_verify($replacement, $row['password_hash'])
        && password_verify(sha1($replacement . 'mI29fmAnxgTs'), $row['gjp2_hash']),
        'Linked game credentials were not synchronized');
    $row = $server->query('SELECT auth_version,totp_secret FROM php7_admin_security')->fetch(PDO::FETCH_ASSOC);
    $assert((int)$row['auth_version'] === 8 && $row['totp_secret'] === 'SharedTotpSeed',
        'Shared session version or 2FA did not survive correctly');
    $assert($server->query('SELECT reset_token_hash FROM php7_admin_mail_recovery')->fetchColumn() === null,
        'Shared email reset remained live');
    $server->prepare("INSERT INTO php7_admin_users VALUES (2,'owner',NULL,?,1,0)")->execute([$originalHash]);
    $localSecret = $token();
    $assert($shared->issue(2, $original, $hash($localSecret))
        && $shared->reset($localSecret, $replacement, $replacement), 'Shared administrator-only reset failed');
    $assert(password_verify($replacement, $server->query('SELECT password_hash FROM php7_admin_users WHERE id=2')->fetchColumn()),
        'Administrator-only password was not updated');
    echo "MUCHOCORE_ADMIN_FILE_RECOVERY_OK\n";
} finally {
    $server->exec('DROP DATABASE ' . $schema);
}
