<?php

declare(strict_types=1);

namespace MuchoCore\Account;

use MuchoCore\Job\JobQueue;
use PDO;
use PDOException;
use Throwable;

final readonly class AccountService
{
    public const GJP2_SALT = Gjp2Credential::CURRENT_SALT;
    public const LEGACY_GJP2_SALT = Gjp2Credential::LEGACY_SALT;
    private const DUMMY_PASSWORD_HASH = '$2y$12$1/MaE58zhdgQZQpBkgNBhuqdaaih/yUIuXVGBWgthDWALLCBtilDC';

    public function __construct(
        private PDO $pdo,
        private AccountRepository $accounts,
        private JobQueue $jobs,
    ) {}

    public function register(
        string $username,
        string $password,
        string $email,
        string $ip
    ): string {
        $username = trim($username);
        $email = trim($email);

        if ($username === '' || $password === '' || $email === '') {
            return '-1';
        }

        if (
            preg_match(
                '/^[A-Za-z0-9_-]{1,20}$/D',
                $username
            ) !== 1
        ) {
            return '-4';
        }

        if (
            !Gjp2Credential::canHashNewPassword($password) ||
            strlen($email) > 254
        ) {
            return '-1';
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return '-1';
        }

        if ($this->accounts->usernameExists($username)) {
            return '-2';
        }

        if ($this->accounts->emailExists($email)) {
            return '-3';
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);

        $gjp2 = Gjp2Credential::derive($password);
        $gjp2Hash = password_hash($gjp2, PASSWORD_DEFAULT);

        // Refuse a caller-owned transaction without touching it.
        if ($this->pdo->inTransaction()) {
            throw new \RuntimeException('Registration requires its own transaction.');
        }
        if (!$this->pdo->beginTransaction()) {
            throw new \RuntimeException('Unable to begin registration transaction.');
        }
        try {
            $accountId = $this->accounts->createAccount(
                $username,
                $email,
                $passwordHash,
                $gjp2Hash
            );

            $this->accounts->createProfile($accountId);
            $this->accounts->audit($accountId, 'account.register', $ip);

            if (!$this->pdo->commit()) {
                throw new \RuntimeException('Unable to commit registration transaction.');
            }
            try {
                $this->jobs->enqueue(
                    'webhook.dispatch',
                    [
                        'event' => 'account.registered',
                        'request_id' => (string)($_SERVER['MUCHO_REQUEST_ID'] ?? ''),
                        'data' => [
                            'account_id' => $accountId,
                            'username' => $username,
                        ],
                    ]
                );
            } catch (Throwable) {
            }

            return '1';
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            // Pre-checks are only advisory: two registrations can pass the
            // username/email lookups before either INSERT commits. Preserve
            // the GD client contract even when the unique index wins the race.
            if (
                $e instanceof PDOException &&
                (int)($e->errorInfo[1] ?? 0) === 1062
            ) {
                if ($this->accounts->usernameExists($username)) {
                    return '-2';
                }
                if ($this->accounts->emailExists($email)) {
                    return '-3';
                }

                // A different uniqueness constraint collided. Never leak
                // raw SQL errors to the game or mistake it for a success.
                return '-1';
            }

            throw $e;
        }
    }

    public function login(
        string $username,
        string $password,
        string $gjp2,
        string $ip,
        string $udid = ''
    ): string {
        $username = trim($username);

        if (
            $username === '' ||
            strlen($username) > 20 ||
            ($password === '' && $gjp2 === '') ||
            strlen($password) > 512 ||
            strlen($gjp2) > 512
        ) {
            return '-1';
        }

        $account = $this->accounts->findByUsername($username);

        if ($account === null) {
            $this->verifyDummyLoginCredential($password, $gjp2);
            return '-1';
        }

        if ((int)($account['is_banned'] ?? 0) === 1) {
            $this->verifyDummyLoginCredential($password, $gjp2);
            return '-12';
        }

        if ((int)($account['is_active'] ?? 0) !== 1) {
            $this->verifyDummyLoginCredential($password, $gjp2);
            return '-1';
        }

        $storedPass = (string)($account['password_hash'] ?? '');
        $storedGjp2 = (string)($account['gjp2_hash'] ?? '');

        $valid = false;
        $plainPasswordValid = false;

        if ($password !== '') {
            // Обычный пароль.
            $plainPasswordValid = VerifiedCredentialCache::verify($password, $storedPass);
            $valid = $plainPasswordValid;

            // Совместимость с хранимым GJP2.
            if (!$valid && $storedGjp2 !== '') {
                $valid = Gjp2Credential::matchesPassword($password, $storedGjp2);
            }

            // Некоторые клиенты/патчеры могут прислать готовый hash.
            if (
                !$valid &&
                preg_match('/^[a-f0-9]{40}$/i', $password) === 1 &&
                $storedGjp2 !== ''
            ) {
                $valid = VerifiedCredentialCache::verify($password, $storedGjp2);
            }
        }

        if (
            !$valid &&
            $gjp2 !== '' &&
            $storedGjp2 !== ''
        ) {
            $valid = VerifiedCredentialCache::verify($gjp2, $storedGjp2);
        }

        if (!$valid) {
            try {
                $this->accounts->audit(
                    (int)$account['account_id'],
                    'account.login_failed',
                    $ip
                );
            } catch (Throwable $e) {
                error_log(sprintf(
                    '[MuchoCore Login] failed-login audit unavailable: %s: %s',
                    $e::class,
                    $e->getMessage()
                ));
            }

            return '-1';
        }

        $accountId = (int)$account['account_id'];

        $userId = (int)($account['user_id'] ?? 0);
        if ($userId <= 0) {
            $userId = $this->accounts->ensureProfile($accountId);
        }

        /*
         * Everything below this point is post-login bookkeeping.
         *
         * IMPORTANT: the Geometry Dash login protocol must not turn a
         * successful credential check into "-1" just because an auxiliary
         * table, audit insert or compatibility session is unavailable.
         * Cvolton returns the "accountID,userID" result immediately after
         * resolving the user ID. Keep that same failure boundary here.
         */
        try {
            $this->accounts->markLogin($accountId);
        } catch (Throwable $e) {
            error_log(sprintf(
                '[MuchoCore Login] markLogin failed for account %d: %s: %s',
                $accountId,
                $e::class,
                $e->getMessage()
            ));
        }

        try {
            $this->accounts->audit($accountId, 'account.login', $ip);
        } catch (Throwable $e) {
            error_log(sprintf(
                '[MuchoCore Login] audit failed for account %d: %s: %s',
                $accountId,
                $e::class,
                $e->getMessage()
            ));
        }

        /*
         * A small number of legacy 1.9 clients authenticate successfully but
         * omit GJP from the later upload request. Bind a short-lived upload
         * session to the same account, device UDID and source IP.
         */
        $udid = trim($udid);

        if ($udid !== '' && strlen($udid) <= 255) {
            try {
                $this->rememberLegacy19UploadSession(
                    $account,
                    $udid,
                    $ip
                );
            } catch (Throwable $e) {
                error_log(sprintf(
                    '[MuchoCore Login] legacy upload session unavailable for account %d: %s: %s',
                    $accountId,
                    $e::class,
                    $e->getMessage()
                ));
            }
        }

        // Issue the legacy grant against the verified credential snapshot
        // before optional GJP2 backfill changes that snapshot.
        // Cvolton/MegaSa1nt backfill GJP2 on the first successful plain-password
        // login. Keep imported accounts usable by later GD requests that send
        // only GJP2, and never overwrite a credential that is already present.
        if ($plainPasswordValid && $storedGjp2 === '') {
            try {
                $derivedGjp2 = Gjp2Credential::derive($password);
                $this->accounts->assignGjp2HashIfMissing(
                    $accountId,
                    password_hash($derivedGjp2, PASSWORD_DEFAULT),
                    $storedPass
                );
            } catch (Throwable $e) {
                // Credential backfill is compatibility bookkeeping, not the
                // primary password check. Never turn a valid login into -1
                // solely because this optional write failed.
                error_log(sprintf(
                    '[MuchoCore Login] GJP2 backfill failed for account %d: %s: %s',
                    $accountId,
                    $e::class,
                    $e->getMessage()
                ));
            }
        }

        /*
         * Protocol-critical response. Keep this as the final operation and
         * never allow auxiliary post-login persistence to replace it.
         */
        return $accountId . ',' . $userId;
    }

    /**
     * Keep missing, banned and inactive account lookups from returning
     * immediately before a password hash verification would normally occur.
     */
    private function verifyDummyLoginCredential(
        string $password,
        string $gjp2
    ): void {
        $credential = $password !== '' ? $password : $gjp2;

        if ($credential !== '') {
            password_verify($credential, self::DUMMY_PASSWORD_HASH);
        }
    }

    private function rememberLegacy19UploadSession(
        array $account,
        string $udid,
        string $ip
    ): void {
        $accountId = (int)$account['account_id'];
        if ($accountId <= 0 || $udid === '' || $ip === '') {
            return;
        }

        // Hash outside the transaction; lock the account before changing its
        // sessions, in the same order as password changes and recovery.
        if ($this->pdo->inTransaction()) {
            throw new \RuntimeException('Legacy session requires its own transaction.');
        }
        $udidHash = password_hash($udid, PASSWORD_DEFAULT);
        if (!is_string($udidHash) || !$this->pdo->beginTransaction()) {
            throw new \RuntimeException('Unable to begin legacy session transaction.');
        }
        try {
            $lock = $this->pdo->prepare(
                'SELECT password_hash, gjp2_hash, is_active, is_banned
                 FROM accounts WHERE account_id = ? FOR UPDATE'
            );
            if ($lock === false || !$lock->execute([$accountId])) {
                throw new \RuntimeException('Unable to lock legacy session account.');
            }
            $latest = $lock->fetch(PDO::FETCH_ASSOC);
            $lock->closeCursor();
            if (!$latest || (int)$latest['is_active'] !== 1 || (int)$latest['is_banned'] !== 0
                || !hash_equals((string)$account['password_hash'], (string)$latest['password_hash'])
                || !hash_equals((string)($account['gjp2_hash'] ?? ''), (string)($latest['gjp2_hash'] ?? ''))) {
                $this->pdo->rollBack();
                return;
            }

            // Replacing a device grant is atomic; a failed INSERT preserves
            // the prior valid grant. Do not lock unrelated account sessions.
            $cleanup = $this->pdo->prepare(
                'DELETE FROM mucho_legacy_19_sessions
                 WHERE account_id = :account_id
                   AND (ip_address = :ip_address OR expires_at <= UTC_TIMESTAMP())'
            );
            if ($cleanup === false || !$cleanup->execute(['account_id' => $accountId, 'ip_address' => $ip])) {
                throw new \RuntimeException('Unable to replace legacy session.');
            }

            $stmt = $this->pdo->prepare(
                'INSERT INTO mucho_legacy_19_sessions
                    (account_id, udid_hash, ip_address, expires_at)
                 VALUES
                    (:account_id, :udid_hash, :ip_address,
                     DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR))'
            );
            if ($stmt === false || !$stmt->execute([
                'account_id' => $accountId,
                'udid_hash' => $udidHash,
                'ip_address' => $ip,
            ]) || !$this->pdo->commit()) {
                throw new \RuntimeException('Unable to persist legacy session.');
            }
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }

        // Global expiry housekeeping is bounded and outside the account lock.
        // Failure here cannot undo a successfully committed grant.
        try {
            $this->pdo->exec('DELETE FROM mucho_legacy_19_sessions WHERE expires_at <= UTC_TIMESTAMP() LIMIT 100');
        } catch (Throwable $error) {
            error_log('[MuchoCore Login] legacy session cleanup unavailable: ' . get_class($error));
        }
    }
}
