<?php

declare(strict_types=1);

namespace MuchoCore\Account;

use PDO;
use RuntimeException;
use Throwable;

final class AccountActivationService
{
    private const TOKEN_LIFETIME_MINUTES = 30;
    private $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /** Only trusted administrative callers may issue an activation token. */
    public function issue(int $accountId): array
    {
        if ($accountId <= 0) {
            throw new RuntimeException('Invalid activation account.');
        }
        $token = bin2hex(random_bytes(32));
        $this->begin();
        try {
            $account = $this->lockedAccount($accountId);
            if (!$this->eligible($account)) {
                throw new RuntimeException('Account is not eligible for activation.');
            }
            $stmt = $this->db->prepare(
                'INSERT INTO mucho_account_activation
                    (account_id, token_hash, account_fingerprint, expires_at)
                 VALUES (:id, :token, :fingerprint, DATE_ADD(UTC_TIMESTAMP(), INTERVAL '
                    . self::TOKEN_LIFETIME_MINUTES . ' MINUTE))
                 ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash),
                    account_fingerprint=VALUES(account_fingerprint), expires_at=VALUES(expires_at)'
            );
            $this->execute($stmt, [
                'id' => $accountId,
                'token' => hash('sha256', $token),
                'fingerprint' => $this->fingerprint($account),
            ]);
            $this->commit();
            return ['token' => $token, 'email' => (string)$account['email']];
        } catch (Throwable $error) {
            $this->rollback();
            throw $error;
        }
    }

    public function consume(string $token): bool
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            return false;
        }
        $digest = hash('sha256', $token);
        $find = $this->db->prepare('SELECT account_id FROM mucho_account_activation WHERE token_hash=:token');
        $this->execute($find, ['token' => $digest]);
        $accountId = (int)$find->fetchColumn();
        $find->closeCursor();
        if ($accountId <= 0) {
            return false;
        }

        $this->begin();
        try {
            // Keep the account-before-token lock order identical to issue().
            $account = $this->lockedAccount($accountId);
            $stmt = $this->db->prepare(
                'SELECT account_fingerprint FROM mucho_account_activation
                 WHERE account_id=:id AND token_hash=:token AND expires_at>UTC_TIMESTAMP()
                 FOR UPDATE'
            );
            $this->execute($stmt, ['id' => $accountId, 'token' => $digest]);
            $fingerprint = $stmt->fetchColumn();
            $stmt->closeCursor();
            if (!$this->eligible($account) || !is_string($fingerprint) ||
                !hash_equals($fingerprint, $this->fingerprint($account))) {
                $this->rollback();
                return false;
            }

            $update = $this->db->prepare(
                'UPDATE accounts SET is_active=1 WHERE account_id=:id AND is_active=0 AND is_banned=0'
            );
            $this->execute($update, ['id' => $accountId]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('Activation state changed.');
            }
            $delete = $this->db->prepare('DELETE FROM mucho_account_activation WHERE account_id=:id');
            $this->execute($delete, ['id' => $accountId]);
            $this->commit();
            return true;
        } catch (Throwable $error) {
            $this->rollback();
            throw $error;
        }
    }

    private function lockedAccount(int $id): array
    {
        $stmt = $this->db->prepare(
            'SELECT account_id, email, password_hash, is_banned, is_active FROM accounts WHERE account_id=:id FOR UPDATE'
        );
        $this->execute($stmt, ['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return is_array($row) ? $row : [];
    }

    private function eligible(array $account): bool
    {
        return isset($account['account_id'], $account['email'], $account['password_hash']) &&
            (int)$account['is_active'] === 0 && (int)$account['is_banned'] === 0 &&
            filter_var($account['email'], FILTER_VALIDATE_EMAIL) !== false;
    }

    private function fingerprint(array $account): string
    {
        return hash('sha256', (string)$account['email'] . "\0" . (string)$account['password_hash']);
    }

    private function execute($stmt, array $params)
    {
        if ($stmt === false || !$stmt->execute($params)) {
            throw new RuntimeException('Activation database operation failed.');
        }
    }

    private function begin()
    {
        if ($this->db->inTransaction() || !$this->db->beginTransaction()) {
            throw new RuntimeException('Activation requires its own transaction.');
        }
    }

    private function commit()
    {
        if (!$this->db->commit()) {
            throw new RuntimeException('Activation commit failed.');
        }
    }

    private function rollback()
    {
        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
    }
}
