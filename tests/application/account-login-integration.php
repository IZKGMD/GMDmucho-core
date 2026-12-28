<?php

declare(strict_types=1);

if (in_array('--compiled', $argv, true)) {
    require dirname(__DIR__, 2) . '/compat/php7/domain.php';
} else {
    require dirname(__DIR__, 2) . '/vendor/autoload.php';
}

use MuchoCore\Account\AccountAuthenticator;
use MuchoCore\Account\AccountController;
use MuchoCore\Account\AccountRepository;
use MuchoCore\Account\AccountService;
use MuchoCore\Http\Request;
use MuchoCore\Job\JobQueue;

$host = getenv('TEST_DB_HOST');
$password = getenv('TEST_DB_ROOT_PASSWORD');
$port = getenv('TEST_DB_PORT') ?: '3306';
if ($host !== '127.0.0.1' || !is_string($password) || $password === '') {
    throw new RuntimeException('Account login integration requires isolated CI MariaDB.');
}

$connect = static fn(?string $database): PDO => new PDO(
    'mysql:host=' . $host . ';port=' . $port .
    ($database === null ? '' : ';dbname=' . $database) . ';charset=utf8mb4',
    'root',
    $password,
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]
);

$check = static function (bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException('Account login integration: ' . $label);
    }
    echo 'PASS ' . $label . PHP_EOL;
};

$name = 'mc_account_login_it_' . bin2hex(random_bytes(5));
$server = $connect(null);
$db = null;

try {
    $server->exec('CREATE DATABASE ' . $name . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $db = $connect($name);

    $db->exec('CREATE TABLE accounts (
        account_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        username VARCHAR(20) NOT NULL UNIQUE,
        email VARCHAR(254) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL,
        gjp2_hash VARCHAR(255) NOT NULL DEFAULT \'\',
        is_active TINYINT NOT NULL DEFAULT 1,
        is_banned TINYINT NOT NULL DEFAULT 0,
        last_login_at DATETIME NULL
    ) ENGINE=InnoDB');

    $db->exec('CREATE TABLE profiles (
        user_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        account_id BIGINT UNSIGNED NOT NULL UNIQUE
    ) ENGINE=InnoDB');

    $db->exec('CREATE TABLE audit_logs (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        account_id BIGINT UNSIGNED NULL,
        action VARCHAR(96) NOT NULL,
        ip_address VARCHAR(45) NOT NULL,
        metadata LONGTEXT NOT NULL
    ) ENGINE=InnoDB');

    (require dirname(__DIR__, 2) . '/database/migrations/20260924_001_legacy_19_upload_sessions.php')($db);

    $insert = $db->prepare('INSERT INTO accounts
        (account_id,username,email,password_hash,gjp2_hash,is_active,is_banned)
        VALUES (:id,:username,:email,:password,:gjp2,:active,:banned)');

    $add = static function (
        int $id,
        string $username,
        string $plain,
        string $gjp2 = '',
        int $active = 1,
        int $banned = 0
    ) use ($insert): void {
        $insert->execute([
            'id' => $id,
            'username' => $username,
            'email' => 'login-' . $id . '@example.test',
            'password' => password_hash($plain, PASSWORD_DEFAULT),
            'gjp2' => $gjp2,
            'active' => $active,
            'banned' => $banned,
        ]);
    };

    $spacedPassword = '  exact GD password  ';
    $add(1, 'SpaceUser', $spacedPassword);

    $legacyPassword = 'legacy-password';
    // Fixed protocol vector: keep this independent from AccountService constants.
    $legacyGjp2 = '8083523cd70c670176dc042b189128b424822278';
    $add(2, 'LegacyUser', 'not-the-login-password', password_hash($legacyGjp2, PASSWORD_DEFAULT));

    $modernPassword = 'modern-gjp2-password';
    // Cvolton and MegaSa1nt use SHA1(password + "mI29fmAnxgTs").
    $modernGjp2 = '1a1f6a7cbec30838efba53807ddbaa098b41018d';
    $add(3, 'Gjp2User', 'not-the-login-password', password_hash($modernGjp2, PASSWORD_DEFAULT));

    $precomputedPassword = 'precomputed-password';
    $precomputedGjp2 = '05ac8cbc6cb3e11b69432adca3a8268b1c70753c';
    $add(4, 'PrecomputedUser', 'not-the-login-password', password_hash($precomputedGjp2, PASSWORD_DEFAULT));

    $add(5, 'BannedUser', 'banned-password', '', 1, 1);
    $add(6, 'InactiveUser', 'inactive-password', '', 0, 0);
    $add(7, 'BackfillFailureUser', 'backfill-failure-password');
    $add(8, 'LegacySessionUser', 'legacy-session-password');
    $add(9, 'BackfillRaceUser', 'original-password');

    $db->exec(<<<'SQL'
CREATE TRIGGER fail_gjp2_backfill
BEFORE UPDATE ON accounts
FOR EACH ROW
BEGIN
    IF NEW.account_id = 7 AND NEW.gjp2_hash <> OLD.gjp2_hash THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'simulated GJP2 backfill failure';
    END IF;
END
SQL);

    $repository = new AccountRepository($db);
    $service = new AccountService($db, $repository, new JobQueue($db));
    $controller = new AccountController($service);

    $login = static function (
        string $username,
        string $plain = '',
        string $gjp2 = '',
        string $udid = ''
    ) use ($controller) {
        return $controller->login(new Request(
            'POST',
            '/loginGJAccount22.php',
            [],
            [
                'userName' => $username,
                'password' => $plain,
                'gjp2' => $gjp2,
                'gameVersion' => '22',
                'binaryVersion' => '51',
                'udid' => $udid,
            ],
            ['REMOTE_ADDR' => '192.0.2.10']
        ));
    };

    $plain = $login(' SpaceUser ', $spacedPassword);
    $check($plain->status === 200 && $plain->contentType === 'text/plain; charset=utf-8',
        'login returns a plain-text Geometry Dash response');
    $check(preg_match('/^1,[1-9][0-9]*$/D', $plain->body) === 1,
        'plain-password login returns accountID,userID');
    $profileId = (int)substr($plain->body, 2);
    $check((int)$db->query('SELECT COUNT(*) FROM profiles WHERE account_id=1')->fetchColumn() === 1,
        'login creates exactly one missing profile');

    // Fixed GJP2 vector for the exact password above, including its boundary spaces.
    $expectedSpaceGjp2 = '68b2b4dc0e64b4ad799c619044a1668fcffb54f4';
    $storedSpaceGjp2 = (string)$db->query(
        'SELECT gjp2_hash FROM accounts WHERE account_id=1'
    )->fetchColumn();
    $check($storedSpaceGjp2 !== '' && password_verify($expectedSpaceGjp2, $storedSpaceGjp2),
        'plain-password login backfills the native GJP2 credential');
    $authenticated = (new AccountAuthenticator($db))->authenticate(1, $expectedSpaceGjp2);
    $check((int)$authenticated['account_id'] === 1,
        'backfilled GJP2 authenticates subsequent GD requests');
    $check((int)$db->query('SELECT COUNT(*) FROM audit_logs WHERE account_id=1 AND action=\'account.login\'')->fetchColumn() === 1,
        'successful login audit is recorded');

    $legacy = $login('LegacyUser', $legacyPassword);
    $check(preg_match('/^2,[1-9][0-9]*$/D', $legacy->body) === 1,
        'legacy GJP2 salt remains accepted');

    $modern = $login('Gjp2User', '', $modernGjp2);
    $check(preg_match('/^3,[1-9][0-9]*$/D', $modern->body) === 1,
        'GJP2-only login is accepted when the legacy password field is empty');

    $precomputed = $login('PrecomputedUser', $precomputedGjp2);
    $check(preg_match('/^4,[1-9][0-9]*$/D', $precomputed->body) === 1,
        'precomputed 40-character GJP2 credential remains accepted');

    $check($login('SpaceUser', trim($spacedPassword))->body === '-1',
        'password boundary spaces are significant');
    $check($login('SpaceUser', 'wrong-password')->body === '-1',
        'wrong password is rejected with the protocol failure sentinel');
    $check($login('MissingUser', 'some-password')->body === '-1',
        'unknown username uses the same protocol failure sentinel');
    $check($login('BannedUser', 'banned-password')->body === '-12',
        'banned account uses the upstream Geometry Dash ban sentinel');
    $check($login('InactiveUser', 'inactive-password')->body === '-1',
        'inactive account is rejected');
    $check($login('SpaceUser')->body === '-1',
        'empty credentials are rejected');

    $backfillFailure = $login('BackfillFailureUser', 'backfill-failure-password');
    $check(preg_match('/^7,[1-9][0-9]*$/D', $backfillFailure->body) === 1,
        'valid password login survives an unavailable GJP2 backfill write');
    $check((string)$db->query(
        'SELECT gjp2_hash FROM accounts WHERE account_id=7'
    )->fetchColumn() === '',
        'failed GJP2 backfill leaves the existing empty credential unchanged');

    // Simulate a password update between credential verification and backfill.
    $stale = $repository->findByUsername('BackfillRaceUser');
    $newPasswordHash = password_hash('replacement-password', PASSWORD_DEFAULT);
    $db->prepare('UPDATE accounts SET password_hash=? WHERE account_id=9')->execute([$newPasswordHash]);
    $candidate = password_hash('candidate-gjp2', PASSWORD_DEFAULT);
    $repository->assignGjp2HashIfMissing(9, $candidate, $stale['password_hash']);
    $check((string)$db->query('SELECT gjp2_hash FROM accounts WHERE account_id=9')->fetchColumn() === '',
        'stale credential snapshot cannot backfill a rotated account');
    $repository->assignGjp2HashIfMissing(9, $candidate, $newPasswordHash);
    $check(hash_equals($candidate, (string)$db->query('SELECT gjp2_hash FROM accounts WHERE account_id=9')->fetchColumn()),
        'current credential snapshot can backfill the missing GJP2');

    $device = 'legacy-test-device';
    $check(preg_match('/^8,[1-9][0-9]*$/D', $login('LegacySessionUser', 'legacy-session-password', '', $device)->body) === 1,
        'legacy login with missing GJP2 succeeds');
    $grant = $db->query('SELECT id,udid_hash FROM mucho_legacy_19_sessions WHERE account_id=8')->fetch();
    $check(is_array($grant) && password_verify($device, $grant['udid_hash']),
        'legacy grant is issued before optional GJP2 backfill');
    $check((int)(new AccountAuthenticator($db))->authenticateLegacy19Upload(8, $device, '192.0.2.10')['account_id'] === 8,
        'existing legacy upload credential remains accepted');

    // Renewal must respect account revocation and the account-first lock order.
    $auth = new AccountAuthenticator($db);
    $renew = static fn(): array => $auth->authenticateLegacy19Upload(8, $device, '192.0.2.10');
    $rejected = static function () use ($renew): bool {
        try {
            $renew();
        } catch (RuntimeException $error) {
            return $error->getMessage() === 'Unauthorized.';
        }
        return false;
    };
    $db->exec("UPDATE mucho_legacy_19_sessions SET last_used_at='2026-01-01 00:00:00' WHERE account_id=8");
    $db->exec('UPDATE accounts SET is_banned=1 WHERE account_id=8');
    $check($rejected() && $db->query('SELECT last_used_at FROM mucho_legacy_19_sessions WHERE account_id=8')->fetchColumn() === '2026-01-01 00:00:00',
        'banned account cannot renew its legacy grant');
    $db->exec('UPDATE accounts SET is_banned=0 WHERE account_id=8');
    $other = $connect($name);
    $db->exec('SET SESSION innodb_lock_wait_timeout=1');
    $other->beginTransaction();
    try {
        $other->query('SELECT account_id FROM accounts WHERE account_id=8 FOR UPDATE')->fetchColumn();
        $timedOut = false;
        try {
            $renew();
        } catch (PDOException $error) {
            if ((int)($error->errorInfo[1] ?? 0) !== 1205) {
                throw $error;
            }
            $timedOut = true;
        }
        $check($timedOut && !$db->inTransaction(), 'renewal waits for account lock and rolls back on timeout');
    } finally {
        $other->rollBack();
        $other = null;
    }
    $db->exec("CREATE TRIGGER fail_legacy_renewal BEFORE UPDATE ON mucho_legacy_19_sessions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='simulated renewal failure'");
    try {
        $failed = false;
        try {
            $renew();
        } catch (PDOException $error) {
            $failed = $error->getCode() === '45000';
        }
        $check($failed && !$db->inTransaction() && $db->query('SELECT last_used_at FROM mucho_legacy_19_sessions WHERE account_id=8')->fetchColumn() === '2026-01-01 00:00:00',
            'failed renewal preserves the previous grant');
    } finally {
        $db->exec('DROP TRIGGER fail_legacy_renewal');
    }
    $check((int)$renew()['account_id'] === 8 && (int)$renew()['account_id'] === 8,
        'repeated valid renewals succeed including unchanged timestamp');
    $db->exec('UPDATE mucho_legacy_19_sessions SET expires_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE account_id=8');
    $check($rejected() && !$db->inTransaction(), 'expired grant cannot be renewed');
    $db->exec('UPDATE mucho_legacy_19_sessions SET expires_at=DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE account_id=8');

    $db->exec("CREATE TRIGGER fail_legacy_grant BEFORE INSERT ON mucho_legacy_19_sessions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='simulated legacy grant insert failure'");
    try {
        $check(preg_match('/^8,[1-9][0-9]*$/D', $login('LegacySessionUser', 'legacy-session-password', '', 'replacement-device')->body) === 1,
            'optional legacy grant failure does not break login');
        $kept = $db->query('SELECT id,udid_hash FROM mucho_legacy_19_sessions WHERE account_id=8')->fetch();
        $check($kept === $grant, 'failed grant replacement rolls back the deletion of the previous grant');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        try {
            $check(preg_match('/^8,[1-9][0-9]*$/D', $login('LegacySessionUser', 'legacy-session-password', '', 'silent-failure-device')->body) === 1,
                'silent optional grant failure does not break login');
            $check($db->query('SELECT id,udid_hash FROM mucho_legacy_19_sessions WHERE account_id=8')->fetch() === $grant
                && !$db->inTransaction(), 'silent insert failure preserves the previous grant and rolls back');
        } finally {
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        }
    } finally {
        $db->exec('DROP TRIGGER fail_legacy_grant');
    }

    $verified = $repository->findByUsername('LegacySessionUser');
    $db->beginTransaction();
    $db->prepare('UPDATE accounts SET password_hash=?,gjp2_hash=? WHERE account_id=8')->execute([
        password_hash('rotated-password', PASSWORD_DEFAULT),
        password_hash(sha1('rotated-password' . AccountService::GJP2_SALT), PASSWORD_DEFAULT),
    ]);
    $db->exec('DELETE FROM mucho_legacy_19_sessions WHERE account_id=8');
    $db->commit();
    $issue = new ReflectionMethod($service, 'rememberLegacy19UploadSession');
    $db->beginTransaction();
    try {
        $callerRejected = false;
        try {
            $issue->invoke($service, $verified, $device, '192.0.2.10');
        } catch (RuntimeException $error) {
            $callerRejected = true;
        }
        $check($callerRejected && $db->inTransaction(), 'grant issuance never rolls back caller transaction');
    } finally {
        $db->rollBack();
    }
    $issue->invoke($service, $verified, $device, '192.0.2.10');
    $check((int)$db->query('SELECT COUNT(*) FROM mucho_legacy_19_sessions WHERE account_id=8')->fetchColumn() === 0,
        'an already verified but stale login cannot recreate a revoked grant');
    $check(!$db->inTransaction(), 'legacy grant operations leave no open transaction');
    $check(preg_match('/^8,[1-9][0-9]*$/D', $login('LegacySessionUser', 'rotated-password', '', $device)->body) === 1
        && (int)$db->query('SELECT COUNT(*) FROM mucho_legacy_19_sessions WHERE account_id=8')->fetchColumn() === 1,
        'fresh login after rotation issues a new grant');

    $db->exec("CREATE TRIGGER reject_existing_profile_insert BEFORE INSERT ON profiles FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='unexpected profile insert during login'");
    try {
        $check($login('SpaceUser', $spacedPassword)->body === $plain->body,
            'existing profile login does not attempt a profile insert');
    } finally {
        $db->exec('DROP TRIGGER reject_existing_profile_insert');
    }

    // Post-authentication bookkeeping is best-effort. Removing these optional
    // stores must not turn a valid credential into a client-visible login error.
    $db->exec('ALTER TABLE accounts DROP COLUMN last_login_at');
    $db->exec('DROP TABLE audit_logs');
    $afterBookkeepingFailure = $login('SpaceUser', $spacedPassword);
    $check($afterBookkeepingFailure->body === $plain->body,
        'login remains successful when optional post-login bookkeeping fails');
    $failedAfterAuditFailure = $login('SpaceUser', 'wrong-password');
    $check($failedAfterAuditFailure->body === '-1',
        'wrong credentials keep the protocol failure sentinel when audit storage is unavailable');
    $gjp2AfterRepeat = (string)$db->query(
        'SELECT gjp2_hash FROM accounts WHERE account_id=1'
    )->fetchColumn();
    $check(hash_equals($storedSpaceGjp2, $gjp2AfterRepeat),
        'subsequent password login preserves the existing GJP2 hash');

    $check((int)$db->query('SELECT COUNT(*) FROM profiles WHERE account_id=1')->fetchColumn() === 1,
        'repeated login does not duplicate the account profile');
    $check($profileId > 0, 'profile identifier is positive and stable');

    echo "MUCHOCORE_ACCOUNT_LOGIN_INTEGRATION_OK\n";
} finally {
    $db = null;
    $server->exec('DROP DATABASE IF EXISTS ' . $name);
}
