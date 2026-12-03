<?php

declare(strict_types=1);

/**
 * PHP 8 Cloud Save integrity checks against disposable CI MariaDB.
 * No existing databases, accounts or encryption keys are read or modified.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use MuchoCore\CloudSave\CloudSaveRepository;
use MuchoCore\CloudSave\CloudSaveService;
use MuchoCore\Account\AccountAuthenticator;

$host = getenv('TEST_DB_HOST');
$password = getenv('TEST_DB_ROOT_PASSWORD');
$port = getenv('TEST_DB_PORT') ?: '3306';
if ($host !== '127.0.0.1' || !is_string($password) || $password === '') {
    throw new RuntimeException('Cloud save integration requires isolated CI MariaDB.');
}

$connect = static fn(?string $name): PDO => new PDO(
    'mysql:host=' . $host . ';port=' . $port .
    ($name === null ? '' : ';dbname=' . $name) . ';charset=utf8mb4',
    'root',
    $password,
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]
);
$check = static function (bool $ok, string $name): void {
    if (!$ok) {
        throw new RuntimeException('Cloud save: ' . $name);
    }
    echo 'PASS ' . $name . PHP_EOL;
};

$name = 'mc_cloud_it_' . bin2hex(random_bytes(5));
$directory = sys_get_temp_dir() . '/mc-cloud-it-' . bin2hex(random_bytes(5));
if (!mkdir($directory, 0700, true)) {
    throw new RuntimeException('Cannot create test key directory.');
}
$keyFile = $directory . '/cloudsave.key';
file_put_contents($keyFile, base64_encode(random_bytes(32)) . PHP_EOL);
chmod($keyFile, 0600);

$originalEnvironment = getenv('MUCHO_CLOUDSAVE_KEY_FILE');
$originalEnvArray = $_ENV['MUCHO_CLOUDSAVE_KEY_FILE'] ?? null;
putenv('MUCHO_CLOUDSAVE_KEY_FILE=' . $keyFile);
$_ENV['MUCHO_CLOUDSAVE_KEY_FILE'] = $keyFile;

$server = null;
$db = null;
try {
    $server = $connect(null);
    $server->exec('CREATE DATABASE ' . $name . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $db = $connect($name);
    $db->exec('CREATE TABLE accounts (
        account_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        username VARCHAR(64) NOT NULL,
        password_hash VARCHAR(255) NOT NULL,
        gjp2_hash VARCHAR(255) NOT NULL DEFAULT \'\',
        is_active TINYINT NOT NULL DEFAULT 1,
        is_banned TINYINT NOT NULL DEFAULT 0,
        UNIQUE KEY uq_username (username)
    ) ENGINE=InnoDB');
    $firstPassword = ' cloud test 1 ';
    $secondPassword = 'cloud test 2';
    $gjp2 = str_repeat('a', 40);
    $insertAccount = $db->prepare('INSERT INTO accounts
        (account_id,username,password_hash,gjp2_hash)
        VALUES (?,?,?,?)');
    $insertAccount->execute([1, 'alpha', password_hash($firstPassword, PASSWORD_BCRYPT), password_hash($gjp2, PASSWORD_BCRYPT)]);
    $insertAccount->execute([2, 'beta', password_hash($secondPassword, PASSWORD_BCRYPT), '']);
    $db->exec('CREATE TABLE profiles (
        user_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        account_id BIGINT UNSIGNED NOT NULL UNIQUE
    ) ENGINE=InnoDB');
    $db->exec('INSERT INTO profiles(account_id) VALUES (1),(2)');
    foreach (require dirname(__DIR__, 2) . '/database/migrations/20260923_001_cloud_save.php' as $sql) {
        $db->exec($sql);
    }

    $repository = new CloudSaveRepository($db);
    $revision = static function (int $accountId) use ($db): int {
        $q = $db->prepare('SELECT revision FROM mucho_cloud_saves WHERE account_id=?');
        $q->execute([$accountId]);
        return (int)$q->fetchColumn();
    };
    $history = static function (int $accountId) use ($db): array {
        $q = $db->prepare('SELECT revision FROM mucho_cloud_save_revisions
            WHERE account_id=? ORDER BY revision DESC');
        $q->execute([$accountId]);
        return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    };

    $first = "test-save\0a\r\n \xFF";
    $second = "test-save\0b\nПривет GD 2.209";
    $third = 'test-save-c';

    $check($repository->load(1) === null, 'missing save is reported as empty');
    $check($repository->save(1, $first) === 1, 'first save creates revision 1');
    $check($revision(1) === 1 && $repository->load(1) === $first,
        'first backup round-trips binary data byte-for-byte');
    $check($repository->save(1, $first) === 1 && $history(1) === [],
        'duplicate backup does not create history');

    // A matching SHA-256 is not sufficient when a stored GCM envelope has
    // become unreadable. The server must never acknowledge that backup as
    // successful without validating the existing ciphertext.
    $stored = $db->query('SELECT auth_tag,size_bytes,ciphertext,sha256
        FROM mucho_cloud_saves WHERE account_id=1')->fetch(PDO::FETCH_ASSOC);
    $check(is_array($stored) && strlen((string)$stored['auth_tag']) === 16,
        'duplicate regression fixture retains real encrypted metadata');
    $duplicateRejected = static function (string $reason)
        use ($repository, $first, $revision, $history, $check): void {
        $failed = false;
        try {
            $repository->save(1, $first);
        } catch (RuntimeException) {
            $failed = true;
        }
        $check($failed && $revision(1) === 1 && $history(1) === [],
            $reason);
    };
    $wrongTag = (string)$stored['auth_tag'];
    $wrongTag[0] = chr(ord($wrongTag[0]) ^ 1);
    $db->prepare('UPDATE mucho_cloud_saves SET auth_tag=? WHERE account_id=1')
        ->execute([$wrongTag]);
    $duplicateRejected('damaged GCM tag cannot receive a false duplicate success');
    $db->prepare('UPDATE mucho_cloud_saves SET auth_tag=? WHERE account_id=1')
        ->execute([$stored['auth_tag']]);

    $db->exec('UPDATE mucho_cloud_saves SET size_bytes=size_bytes+1 WHERE account_id=1');
    $duplicateRejected('incorrect stored size cannot receive a false duplicate success');
    $db->prepare('UPDATE mucho_cloud_saves SET size_bytes=? WHERE account_id=1')
        ->execute([$stored['size_bytes']]);

    $originalKey = (string)file_get_contents($keyFile);
    try {
        file_put_contents($keyFile, base64_encode(random_bytes(32)) . PHP_EOL);
        $duplicateRejected('accidental key rotation rejects an identical backup');
    } finally {
        file_put_contents($keyFile, $originalKey);
    }
    $check($repository->load(1) === $first &&
        $repository->save(1, $first) === 1 && $history(1) === [],
        'restored key and metadata preserve the original duplicate revision');

    $check($repository->save(1, $second) === 2 && $history(1) === [1],
        'replacement backup creates exactly one historical revision');
    $check($repository->load(1) === $second,
        'latest backup decrypts without losing Unicode');

    // Read previous encrypted revision with the same key; never overwrite it.
    $q = $db->query('SELECT ciphertext,nonce,auth_tag,sha256,size_bytes
        FROM mucho_cloud_save_revisions WHERE account_id=1 AND revision=1');
    $old = $q->fetch(PDO::FETCH_ASSOC);
    $decrypt = new ReflectionMethod($repository, 'decrypt');
    $oldPlain = $decrypt->invoke(
        $repository, (string)$old['ciphertext'], (string)$old['nonce'], (string)$old['auth_tag']
    );
    $check($oldPlain === $first &&
        (int)$old['size_bytes'] === strlen($first) &&
        hash_equals((string)$old['sha256'], hash('sha256', $first)),
        'history preserves decryptable bytes and integrity metadata');

    // A legacy import might have far more than 100 history rows. Prune all
    // obsolete revisions in one backup instead of only a fixed 100-row page.
    $db->exec('UPDATE mucho_cloud_saves SET revision=130 WHERE account_id=1');
    $insert = $db->prepare('INSERT INTO mucho_cloud_save_revisions
        (account_id,revision,ciphertext,nonce,auth_tag,sha256,size_bytes)
        VALUES (1,?,?,?,?,?,?)');
    for ($n = 10; $n <= 129; $n++) {
        $insert->execute([
            $n,
            random_bytes(8),
            random_bytes(12),
            random_bytes(16),
            hash('sha256', 'historical-' . $n),
            8,
        ]);
    }
    $check(count($history(1)) > 100, 'legacy fixture exceeds 100 historical revisions');
    $check($repository->save(1, $third) === 131,
        'first backup after import keeps revision monotonic');
    $check($history(1) === [130,129,128,127,126],
        'one backup removes all stale history beyond five revisions');
    $check($repository->load(1) === $third,
        'history cleanup does not corrupt latest save');
    $check($repository->save(1, $third) === 131 &&
        $history(1) === [130,129,128,127,126],
        'duplicate backup keeps history unchanged after cleanup');

    $check($repository->save(2, 'other account') === 1 &&
        $repository->load(2) === 'other account',
        'another account has independent encrypted save history');
    $check($revision(1) === 131 && $revision(2) === 1,
        'saving to a different account does not change first account');

    $missingRejected = false;
    try {
        $repository->save(999, 'not an account');
    } catch (RuntimeException) {
        $missingRejected = true;
    }
    $check($missingRejected && $repository->load(999) === null,
        'missing account cannot create orphan save');

    // HTTP/controller business logic uses the same authenticated service.
    // This covers both data integrity and malformed account identifiers that
    // would previously be silently truncated by PHP's integer cast.
    $service = new CloudSaveService(
        $db,
        new AccountAuthenticator($db),
        $repository
    );
    $wireSave = 'authenticated-save;21;30;a;a';
    $valid = [
        'accountID' => '0001',
        'password' => $firstPassword,
        'saveData' => $wireSave,
    ];
    $check($service->backup($valid) === '1', 'cloud save accepts leading-zero decimal ID and valid password');
    $check($repository->load(1) === $wireSave &&
        $service->sync(['accountID' => '1', 'password' => $firstPassword]) === $wireSave,
        'authenticated backup and sync round-trip exactly');

    $rejected = static function (array $payload, string $reason) use ($service, $repository, $check): void {
        $before = $repository->load(1);
        $blocked = false;
        try {
            $service->backup($payload);
        } catch (RuntimeException) {
            $blocked = true;
        }
        $check($blocked && $repository->load(1) === $before, $reason);
    };

    foreach (['1junk', '1.0', '1e0', '-1', ' 1', '9223372036854775808'] as $malformed) {
        $rejected(array_replace($valid, ['accountID' => $malformed, 'saveData' => 'corruption']),
            'malformed account ID fails closed: ' . $malformed);
    }
    $rejected(array_replace($valid, ['accountID' => ['1']]),
        'array account ID fails closed');
    $rejected(array_replace($valid, ['userName' => ['alpha']]),
        'array username fails closed');
    $rejected(array_replace($valid, ['binaryVersion' => ['51']]),
        'malformed binary version cannot create a save revision');
    $rejected(array_replace($valid, ['password' => $secondPassword]),
        'another user password cannot overwrite cloud save');
    $rejected(array_replace($valid, ['password' => '']),
        'missing credential cannot overwrite cloud save');

    $syncRejected = false;
    try {
        $service->sync(['accountID' => 1, 'password' => $secondPassword]);
    } catch (RuntimeException) {
        $syncRejected = true;
    }
    $check($syncRejected, 'another user password cannot read cloud save');
    $check($service->sync(['accountID' => '1', 'gjp2' => $gjp2]) === $wireSave,
        'GD 2.209 GJP2 credential can read cloud save');
    $check($service->sync(['userName' => 'alpha', 'password' => $firstPassword]) === $wireSave,
        'legacy username-only authentication remains available');
    $check($service->sync(['accountID' => '0', 'userName' => 'alpha', 'password' => $firstPassword]) === $wireSave,
        'explicit zero account ID still falls back to authenticated username');

    $db->exec('UPDATE accounts SET is_banned=1 WHERE account_id=1');
    $rejected($valid, 'banned account cannot overwrite save');
    $db->exec('UPDATE accounts SET is_banned=0, is_active=0 WHERE account_id=1');
    $rejected($valid, 'inactive account cannot overwrite save');
    $db->exec('UPDATE accounts SET is_active=1 WHERE account_id=1');
    $check($repository->load(1) === $wireSave, 'blocked attempts preserve encrypted cloud save');

    // All failures are injected in an isolated fixture, with real InnoDB writes.
    $baseline = $repository->load(1);
    $baselineRevision = $revision(1);
    $baselineHistory = $history(1);
    foreach (array(
        array('BEFORE INSERT ON mucho_cloud_save_revisions', 'new-data', 'archive write'),
        array('BEFORE UPDATE ON mucho_cloud_saves', 'new-data', 'current write'),
        array('BEFORE DELETE ON mucho_cloud_save_revisions', 'new-data', 'history pruning'),
        array('BEFORE UPDATE ON mucho_cloud_saves', $baseline, 'duplicate touch')
    ) as $fixture) {
        $db->exec("CREATE TRIGGER fail_cloud_write ".$fixture[0]."
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture cloud failure'");
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        $failed = false;
        try {
            $repository->save(1, $fixture[1]);
        } catch (RuntimeException $e) {
            $failed = true;
        } finally {
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $db->exec('DROP TRIGGER fail_cloud_write');
        }
        $check($failed && !$db->inTransaction() && $repository->load(1) === $baseline
            && $revision(1) === $baselineRevision && $history(1) === $baselineHistory,
            'silent failure preserves current save and history: '.$fixture[2]);
    }
    $db->beginTransaction();
    $failed = false;
    try {
        $repository->save(1, 'caller transaction');
    } catch (RuntimeException $e) {
        $failed = true;
    }
    $check($failed && $db->inTransaction(), 'cloud save does not consume caller transaction');
    $db->rollBack();
    $check($repository->load(1) === $baseline && $history(1) === $baselineHistory,
        'caller transaction refusal leaves previous save intact');

    $check($service->backup(array_replace($valid, [
        'saveData' => 'manager;levels',
        'gameVersion' => '22',
        'binaryVersion' => '51',
    ])) === '1' && $service->sync($valid) === 'manager;levels;22;51;a;a',
        'GD 2.209 save retains its upload versions and both save sections');
    $check($service->backup(array_replace($valid, [
        'saveData' => 'manager;levels;22;51;a;a',
    ])) === '1' && $service->sync($valid) === 'manager;levels;22;51;a;a',
        'a complete modern envelope round-trips without a duplicate suffix');
    $check($service->backup(array_replace($valid, [
        'saveData' => 'older;21;30;a;a;levels',
    ])) === '1' && $service->sync($valid) === 'older;21;30;a;a;levels;21;30;a;a',
        'an embedded legacy marker does not replace the response suffix');

    // Restore as a new revision; retain the current copy and reject stale UI state.
    $repository->save(2, 'restore-source');
    $sourceRevision = $revision(2);
    $repository->save(2, 'restore-current');
    $currentRevision = $revision(2);
    $version = hash('sha256', (string)$db->query('SELECT password_hash FROM accounts WHERE account_id=2')->fetchColumn()."\0");
    $listed = $repository->revisions(2);
    $check(count($listed) >= 2 && (int)$listed[0]['revision']===$currentRevision
        && (int)$listed[0]['is_current']===1 && !isset($listed[0]['ciphertext']), 'history listing returns metadata only');
    $rejected = false;
    try { $repository->restore(2,$sourceRevision,$currentRevision-1,$version); }
    catch (RuntimeException $error) { $rejected=true; }
    $check($rejected && $repository->load(2)==='restore-current','stale restore does not overwrite current save');
    $rejected = false;
    try { $repository->restore(2,$sourceRevision,$currentRevision,str_repeat('0',64)); }
    catch (RuntimeException $error) { $rejected=true; }
    $check($rejected && $repository->load(2)==='restore-current','revoked session cannot restore');
    $db->exec('UPDATE mucho_cloud_save_revisions SET size_bytes=size_bytes+1 WHERE account_id=2 AND revision='.$sourceRevision);
    $rejected = false;
    try { $repository->restore(2,$sourceRevision,$currentRevision,$version); }
    catch (RuntimeException $error) { $rejected=true; }
    $check($rejected && $repository->load(2)==='restore-current','damaged historical payload cannot restore');
    $db->exec('UPDATE mucho_cloud_save_revisions SET size_bytes=size_bytes-1 WHERE account_id=2 AND revision='.$sourceRevision);
    $check($repository->restore(2,$sourceRevision,$currentRevision,$version)===$currentRevision+1
        && $repository->load(2)==='restore-source' && in_array($currentRevision,$history(2),true),
        'restoration creates a new revision and archives previous current save');
    $check($repository->restore(2,$currentRevision,$currentRevision+1,$version)===$currentRevision+2
        && $repository->load(2)==='restore-current','restoration can be undone through history');
    echo "MUCHOCORE_CLOUDSAVE_CONSISTENCY_OK\n";
} finally {
    $db = null;
    if ($server instanceof PDO) {
        $server->exec('DROP DATABASE IF EXISTS ' . $name);
    }
    if ($originalEnvironment === false) {
        putenv('MUCHO_CLOUDSAVE_KEY_FILE');
    } else {
        putenv('MUCHO_CLOUDSAVE_KEY_FILE=' . $originalEnvironment);
    }
    if ($originalEnvArray === null) {
        unset($_ENV['MUCHO_CLOUDSAVE_KEY_FILE']);
    } else {
        $_ENV['MUCHO_CLOUDSAVE_KEY_FILE'] = $originalEnvArray;
    }
    if (is_file($keyFile)) {
        unlink($keyFile);
    }
    rmdir($directory);
}
