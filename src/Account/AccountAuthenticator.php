<?php

declare(strict_types=1);

namespace MuchoCore\Account;

use PDO;
use RuntimeException;
use Throwable;

final readonly class AccountAuthenticator
{
    private const XOR_KEY = '37526';
    private const DUMMY_PASSWORD_HASH = '$2y$12$1/MaE58zhdgQZQpBkgNBhuqdaaih/yUIuXVGBWgthDWALLCBtilDC';

    public function __construct(
        private PDO $pdo
    ) {}

    public function authenticateGjp2(
        int $accountId,
        string $gjp2
    ): ?array {
        try {
            return $this->authenticate($accountId, $gjp2);
        } catch (Throwable) {
            return null;
        }
    }

    public function authenticate(
        int $accountId,
        string $credential,
        string $ip = ''
    ): array {
        // Passwords are opaque credentials: stripping boundary spaces
        // changes the secret and breaks GD endpoints after a valid login.
        if (
            $accountId <= 0 ||
            $credential === '' ||
            strlen($credential) > 1024
        ) {
            throw new RuntimeException('Unauthorized.');
        }

        $stmt = $this->pdo->prepare(
            'SELECT
                a.account_id,
                a.username,
                a.password_hash,
                a.gjp2_hash,
                a.is_active,
                a.is_banned,
                p.user_id
             FROM accounts a
             LEFT JOIN profiles p
               ON p.account_id = a.account_id
             WHERE a.account_id = :account_id
             LIMIT 1'
        );

        if ($stmt === false || !$stmt->execute([':account_id' => $accountId])) {
            throw new RuntimeException('Unauthorized.');
        }
        $account = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        if (!$account) {
            // Consume comparable password-hash work even when the account ID
            // does not exist, reducing the usefulness of timing probes.
            password_verify($credential, self::DUMMY_PASSWORD_HASH);
            throw new RuntimeException('Unauthorized.');
        }

        if (!$this->eligibleAccount($account, $accountId)) {
            password_verify($credential, self::DUMMY_PASSWORD_HASH);
            throw new RuntimeException('Unauthorized.');
        }

        $storedPass = (string)($account['password_hash'] ?? '');
        $storedGjp2 = (string)($account['gjp2_hash'] ?? '');
        $valid = false;

        /*
         * Standard Geometry Dash endpoints must always prove possession of a
         * valid account credential. The historical account+IP grant is not a
         * safe authentication proof on shared/NAT networks because account IDs
         * are public and IP addresses are shared identifiers.
         *
         * Keep the $ip argument for call-site compatibility, but deliberately
         * do not use it to bypass credential verification. Protocol versions
         * that genuinely omit a credential must use a dedicated, stronger
         * compatibility path such as authenticateLegacy19Upload(), which is
         * additionally bound to the client's UDID.
         */

        // Native GJP2 requests should need only one password hash verification.
        if (
            $storedGjp2 !== '' &&
            preg_match('/^[a-f0-9]{40}$/i', $credential) === 1
        ) {
            $valid = VerifiedCredentialCache::verify($credential, $storedGjp2);
        }

        // A password can also be 40 hexadecimal characters.
        if (!$valid && $storedPass !== '') {
            $valid = VerifiedCredentialCache::verify($credential, $storedPass);
        }

        // URL-safe Base64 + XOR credential supported by older MuchoCore.
        if (!$valid) {
            $decodedPassword = $this->decodeXorCredential($credential);

            if ($decodedPassword !== null) {
                if ($storedPass !== '') {
                    $valid = password_verify(
                        $decodedPassword,
                        $storedPass
                    );
                }

                if (!$valid && $storedGjp2 !== '') {
                    $valid = Gjp2Credential::matchesPassword($decodedPassword, $storedGjp2);
                }
            }
        }

        if (!$valid) {
            throw new RuntimeException('Unauthorized.');
        }

        if (empty($account['user_id'])) {
            $insert = $this->pdo->prepare(
                'INSERT IGNORE INTO profiles
                    (account_id, stars, created_at, updated_at)
                 VALUES
                    (:aid, 0, NOW(), NOW())'
            );

            if ($insert === false || !$insert->execute([':aid' => $accountId])) {
                throw new RuntimeException('Unable to resolve profile user ID.');
            }

            $profile = $this->pdo->prepare(
                'SELECT user_id
                 FROM profiles
                 WHERE account_id = :account_id
                 LIMIT 1'
            );
            if ($profile === false || !$profile->execute(['account_id' => $accountId])) {
                throw new RuntimeException('Unable to resolve profile user ID.');
            }
            $userId = (int)$profile->fetchColumn();
            $profile->closeCursor();

            if ($userId <= 0) {
                throw new RuntimeException('Unable to resolve profile user ID.');
            }

            $account['user_id'] = $userId;
        }

        return $account;
    }

    private function eligibleAccount(array $account, int $accountId): bool
    {
        return in_array($account['account_id'] ?? null, [$accountId, (string)$accountId], true)
            && in_array($account['is_active'] ?? null, [1, '1'], true)
            && in_array($account['is_banned'] ?? null, [0, '0'], true);
    }

    public function authenticateLegacy19Upload(int $accountId, string $udid, string $ip): array
    {
        $udid = trim($udid);
        $ip = trim($ip);
        if ($accountId <= 0 || $udid === '' || strlen($udid) > 255 || $ip === ''
            || $this->pdo->inTransaction()) {
            throw new RuntimeException('Unauthorized.');
        }
        $stmt = $this->pdo->prepare('SELECT
                a.account_id, a.username, a.password_hash, a.gjp2_hash,
                a.is_active, a.is_banned, p.user_id, s.id AS session_id, s.udid_hash
             FROM accounts a
             LEFT JOIN profiles p ON p.account_id = a.account_id
             INNER JOIN mucho_legacy_19_sessions s ON s.account_id = a.account_id
              AND s.ip_address = :ip_address AND s.expires_at > UTC_TIMESTAMP()
             WHERE a.account_id = :account_id
             ORDER BY s.created_at DESC, s.id DESC LIMIT 16');
        if ($stmt === false || !$stmt->execute(['account_id'=>$accountId,'ip_address'=>$ip])) {
            throw new RuntimeException('Unauthorized.');
        }
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        foreach ($rows as $row) {
            if (!$this->eligibleAccount($row, $accountId)
                || !is_string($row['udid_hash'] ?? null)
                || !password_verify($udid, $row['udid_hash'])) {
                continue;
            }
            // Verify the device outside the transaction, then lock the account
            // before the grant, matching password rotation and grant issuance.
            if (!$this->pdo->beginTransaction()) {
                throw new RuntimeException('Unauthorized.');
            }
            try {
                $lock = $this->pdo->prepare('SELECT account_id, username, password_hash, gjp2_hash,
                    is_active, is_banned FROM accounts WHERE account_id=? FOR UPDATE');
                if ($lock === false || !$lock->execute([$accountId])) {
                    throw new RuntimeException('Unauthorized.');
                }
                $latest = $lock->fetch(PDO::FETCH_ASSOC);
                $lock->closeCursor();
                if (!is_array($latest) || !$this->eligibleAccount($latest, $accountId)
                    || !hash_equals((string)$row['password_hash'], (string)$latest['password_hash'])
                    || !hash_equals((string)($row['gjp2_hash'] ?? ''), (string)($latest['gjp2_hash'] ?? ''))) {
                    throw new RuntimeException('Unauthorized.');
                }
                $grant = $this->pdo->prepare('SELECT udid_hash FROM mucho_legacy_19_sessions
                    WHERE id=? AND account_id=? AND ip_address=? AND expires_at > UTC_TIMESTAMP() FOR UPDATE');
                if ($grant === false || !$grant->execute([(int)$row['session_id'],$accountId,$ip])) {
                    throw new RuntimeException('Unauthorized.');
                }
                $currentHash = $grant->fetchColumn();
                $grant->closeCursor();
                if (!is_string($currentHash) || !hash_equals($row['udid_hash'], $currentHash)) {
                    throw new RuntimeException('Unauthorized.');
                }
                $touch = $this->pdo->prepare('UPDATE mucho_legacy_19_sessions
                    SET last_used_at = UTC_TIMESTAMP(),
                        expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR)
                    WHERE id = :id');
                if ($touch === false || !$touch->execute(['id'=>(int)$row['session_id']])
                    || !$this->pdo->commit()) {
                    throw new RuntimeException('Unauthorized.');
                }
                $latest['user_id'] = $row['user_id'];
                return $latest;
            } catch (Throwable $error) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $error;
            }
        }
        throw new RuntimeException('Unauthorized.');
    }

    private function decodeXorCredential(
        string $credential
    ): ?string {
        $normalized = strtr(
            $credential,
            '-_',
            '+/'
        );

        $padding = strlen($normalized) % 4;

        if ($padding !== 0) {
            $normalized .= str_repeat(
                '=',
                4 - $padding
            );
        }

        $decoded = base64_decode(
            $normalized,
            true
        );

        if ($decoded === false || $decoded === '') {
            return null;
        }

        $result = '';
        $keyLength = strlen(self::XOR_KEY);

        for ($i = 0, $length = strlen($decoded); $i < $length; $i++) {
            $result .=
                $decoded[$i] ^
                self::XOR_KEY[$i % $keyLength];
        }

        if (
            $result === '' ||
            strlen($result) > 256 ||
            preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $result)
        ) {
            return null;
        }

        return $result;
    }
}
