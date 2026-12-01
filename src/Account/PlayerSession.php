<?php
declare(strict_types=1);

namespace MuchoCore\Account;

use PDO;
use RuntimeException;

/** Bind browser logins to current credentials and account eligibility. */
final class PlayerSession
{
    public static function create(array $account): array
    {
        return [
            'id' => (int)$account['account_id'],
            'username' => (string)$account['username'],
            'credential_version' => self::version($account),
        ];
    }

    public static function resolve(PDO $db, mixed $session): ?array
    {
        if (!is_array($session) || !is_int($session['id'] ?? null) || $session['id'] <= 0
            || !is_string($session['credential_version'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $session['credential_version']) !== 1) {
            return null;
        }

        $query = $db->prepare('SELECT account_id,username,password_hash,gjp2_hash,is_active,is_banned
            FROM accounts WHERE account_id=:id LIMIT 1');
        // Storage errors must not be interpreted as a revoked account. Let
        // the caller fail the request without clearing a valid browser session.
        if ($query === false || !$query->execute(['id' => $session['id']])) {
            throw new RuntimeException('Unable to verify player session.');
        }
        $account = $query->fetch(PDO::FETCH_ASSOC);
        if ($account === false && $query->errorCode() !== '00000') {
            throw new RuntimeException('Unable to read player session.');
        }
        $query->closeCursor();
        if (!is_array($account)
            || !in_array($account['account_id'] ?? null, [$session['id'], (string)$session['id']], true)
            || !in_array($account['is_active'] ?? null, [1, '1'], true)
            || !in_array($account['is_banned'] ?? null, [0, '0'], true)
            || !is_string($account['username'] ?? null)
            || !is_string($account['password_hash'] ?? null) || $account['password_hash'] === ''
            || (isset($account['gjp2_hash']) && !is_string($account['gjp2_hash']))
            || !hash_equals(self::version($account), $session['credential_version'])) {
            return null;
        }

        return self::create($account);
    }

    private static function version(array $account): string
    {
        // Store a one-way fingerprint rather than reusable game credentials.
        return hash('sha256', (string)$account['password_hash'] . "\0" . (string)($account['gjp2_hash'] ?? ''));
    }
}
