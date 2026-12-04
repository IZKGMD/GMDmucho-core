<?php

declare(strict_types=1);

namespace MuchoCore\Admin;

use PDO;
use RuntimeException;
use Throwable;

/** Shared by the modern panel and the native PHP 7 panel. */
final class AdminFileRecovery
{
    private $db;
    private $shared;

    public function __construct(PDO $db, bool $shared)
    {
        $this->db = $db;
        $this->shared = $shared;
    }

    public static function validHash($value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    public function issue(int $id, string $password, string $hash): bool
    {
        if (!self::validHash($hash) || $this->db->inTransaction()) {
            return false;
        }
        try {
            $this->db->beginTransaction();
            $account = $this->lockAccount($id);
            if (!$account || !password_verify($password, $account['password_hash'])) {
                $this->db->rollBack();
                return false;
            }
            $remove = $this->db->prepare('DELETE FROM admin_file_recovery
                WHERE runtime=? AND admin_id=?');
            $remove->execute([$this->runtime(), $id]);
            $query = $this->db->prepare('INSERT INTO admin_file_recovery (runtime,admin_id,token_hash)
                VALUES (?,?,?)');
            $query->execute([$this->runtime(), $id, $hash]);
            $this->audit($id, 'admin.file_recovery.issued');
            return $this->db->commit();
        } catch (Throwable $error) {
            return $this->fail('issue');
        }
    }

    public function reset(string $secret, string $password, string $confirmation): bool
    {
        if (!self::validHash($secret) || strlen($password) < 12 || strlen($password) > 72
            || preg_match('/[\x00-\x1f\x7f]/', $password)
            || !hash_equals($password, $confirmation) || $this->db->inTransaction()) {
            return false;
        }

        $hash = hash('sha256', $secret);
        try {
            $lookup = $this->db->prepare('SELECT admin_id FROM admin_file_recovery
                WHERE runtime=? AND token_hash=?');
            $lookup->execute([$this->runtime(), $hash]);
            $id = (int)$lookup->fetchColumn();
            if ($id < 1) {
                return false;
            }

            $this->db->beginTransaction();
            $account = $this->lockAccount($id);
            if (!$account) {
                $this->db->rollBack();
                return false;
            }
            // Lock the account first, as in issue(). Recheck the hash after
            // locking so rotation and simultaneous uses cannot both succeed.
            $consume = $this->db->prepare('DELETE FROM admin_file_recovery
                WHERE runtime=? AND admin_id=? AND token_hash=?');
            $consume->execute([$this->runtime(), $id, $hash]);
            if ($consume->rowCount() !== 1) {
                $this->db->rollBack();
                return false;
            }

            $this->updatePassword($account, $password);
            $this->audit($id, 'admin.file_recovery.used');
            return $this->db->commit();
        } catch (Throwable $error) {
            return $this->fail('reset');
        }
    }

    private function runtime(): string
    {
        return $this->shared ? 'shared' : 'modern';
    }

    private function lockAccount(int $id): array
    {
        if ($this->shared) {
            $sql = 'SELECT u.id, u.account_id,
                CASE WHEN u.account_id IS NULL THEN u.password_hash ELSE a.password_hash END AS password_hash
                FROM php7_admin_users u
                JOIN php7_admin_roles r ON r.code=u.role
                LEFT JOIN accounts a ON a.account_id=u.account_id
                WHERE u.id=? AND u.is_active=1 AND u.password_must_set=0
                AND (u.account_id IS NULL OR (a.is_active=1 AND a.is_banned=0)) FOR UPDATE';
        } else {
            $sql = 'SELECT id,password_hash FROM admin_users
                WHERE id=? AND is_active=1 AND password_must_set=0 FOR UPDATE';
        }
        $query = $this->db->prepare($sql);
        $query->execute([$id]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    private function updatePassword(array $account, string $password)
    {
        $id = (int)$account['id'];
        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
        if (!is_string($hash)) {
            throw new RuntimeException('Password hashing failed.');
        }
        if ($this->shared && $account['account_id'] !== null) {
            $gjp2Hash = password_hash(sha1($password . 'mI29fmAnxgTs'), PASSWORD_BCRYPT, ['cost' => 12]);
            if (!is_string($gjp2Hash)) {
                throw new RuntimeException('Game password hashing failed.');
            }
            $query = $this->db->prepare('UPDATE accounts SET password_hash=?,gjp2_hash=? WHERE account_id=?');
            $query->execute([$hash, $gjp2Hash, (int)$account['account_id']]);
        } else {
            $table = $this->shared ? 'php7_admin_users' : 'admin_users';
            $query = $this->db->prepare("UPDATE $table SET password_hash=? WHERE id=?");
            $query->execute([$hash, $id]);
        }
        if ($query->rowCount() !== 1) {
            throw new RuntimeException('Password update failed.');
        }

        if ($this->shared) {
            $this->db->prepare('UPDATE php7_admin_mail_recovery SET reset_token_hash=NULL,
                reset_expires_at=NULL,reset_sent_at=NULL WHERE admin_id=?')->execute([$id]);
            $this->db->prepare('INSERT INTO php7_admin_security(account_id,auth_version) VALUES(?,1)
                ON DUPLICATE KEY UPDATE auth_version=auth_version+1')->execute([$id]);
        } else {
            // The admin login checks its stored password fingerprint on each request.
            $this->db->prepare('UPDATE admin_email_recovery SET reset_token_hash=NULL,
                reset_expires_at=NULL,reset_sent_at=NULL WHERE admin_user_id=?')->execute([$id]);
            $this->db->prepare('UPDATE mucho_admin_client_tokens SET revoked_at=UTC_TIMESTAMP()
                WHERE admin_user_id=? AND revoked_at IS NULL')->execute([$id]);
        }
    }

    private function audit(int $id, string $action)
    {
        if ($this->shared) {
            \mucho7_admin_audit($this->db, $id, $action, $id);
            return;
        }
        $query = $this->db->prepare('INSERT INTO admin_audit_logs
            (admin_user_id,username,action,target,metadata,ip)
            SELECT id,username,?,NULL,NULL,NULL FROM admin_users WHERE id=?');
        $query->execute([$action, $id]);
    }

    private function fail(string $operation): bool
    {
        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
        error_log('[MuchoCore Admin] Recovery file ' . $operation . ' failed.');
        return false;
    }
}
