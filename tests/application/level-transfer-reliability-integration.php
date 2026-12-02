<?php

declare(strict_types=1);

/**
 * Download/upload reliability, isolated PHP 8 + MariaDB test.
 * In particular, a failed counter/cache service must never make the game
 * treat a successfully encoded/persisted level as failed.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use MuchoCore\Account\AccountAuthenticator;
use MuchoCore\Cache\CacheInterface;
use MuchoCore\Compatibility\Legacy10IdentityService;
use MuchoCore\Job\JobQueue;
use MuchoCore\Level\LevelDownloadTracker;
use MuchoCore\Level\LevelRepository;
use MuchoCore\Level\LevelService;
use MuchoCore\Level\LevelRevisionService;
use MuchoCore\Level\LevelTransferRepository;
use MuchoCore\Level\LevelTransferService;
use MuchoCore\Level\LevelValidator;
use MuchoCore\Protocol\GdLevelDownloadEncoder;
use MuchoCore\Protocol\GdLevelListEncoder;
use MuchoCore\Search\LevelSearchIndexer;

/**
 * Intercept only the snapshot boundary in the real MariaDB integration.
 * The second connection uses a short lock timeout, not a timing race.
 */
final class LevelUploadRacePdo extends PDO
{
    public ?Closure $beforeSnapshot = null;
    public bool $abortRevisionTransaction = false;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->beforeSnapshot !== null && str_contains($query, 'SELECT l.*')
            && str_contains($query, 'FROM levels l')) {
            $probe = $this->beforeSnapshot;
            $this->beforeSnapshot = null;
            $probe();
        }
        if ($this->abortRevisionTransaction && str_contains($query, 'SELECT revision_no,payload_sha256')) {
            $this->abortRevisionTransaction = false;
            $this->rollBack();
            throw new PDOException('Simulated transaction abort during optional revision write.');
        }
        return parent::prepare($query, $options);
    }
}

$host = getenv('TEST_DB_HOST');
$password = getenv('TEST_DB_ROOT_PASSWORD');
$port = getenv('TEST_DB_PORT') ?: '3306';
if ($host !== '127.0.0.1' || !is_string($password) || $password === '') {
    throw new RuntimeException('Level reliability integration requires isolated CI MariaDB.');
}

$connect = static fn(?string $name): LevelUploadRacePdo => new LevelUploadRacePdo(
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

$check = static function (bool $ok, string $label): void {
    if (!$ok) {
        throw new RuntimeException('PHP 8 level reliability: ' . $label);
    }
    echo 'PASS ' . $label . PHP_EOL;
};

$name = 'mc_level_reliable_' . bin2hex(random_bytes(5));
$server = $connect(null);
$db = null;

try {
    $server->exec('CREATE DATABASE ' . $name . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $db = $connect($name);

    $db->exec('CREATE TABLE accounts (
        account_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        username VARCHAR(20) NOT NULL,
        password_hash VARCHAR(255) NOT NULL,
        gjp2_hash VARCHAR(255) NOT NULL,
        is_active TINYINT NOT NULL DEFAULT 1,
        is_banned TINYINT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB');
    $db->exec('CREATE TABLE profiles (
        user_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        account_id BIGINT UNSIGNED NOT NULL UNIQUE
    ) ENGINE=InnoDB');
    $db->exec(<<<'SQL'
CREATE TABLE levels (
    level_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    account_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(64) NOT NULL,
    description TEXT NOT NULL,
    level_data LONGTEXT NOT NULL,
    level_version INT NOT NULL DEFAULT 1,
    game_version INT NOT NULL DEFAULT 22,
    binary_version INT NOT NULL DEFAULT 51,
    length INT NOT NULL DEFAULT 0,
    difficulty INT NOT NULL DEFAULT 0,
    audio_track INT NOT NULL DEFAULT 0,
    song_id INT NOT NULL DEFAULT 0,
    auto_level TINYINT NOT NULL DEFAULT 0,
    copy_password VARCHAR(64) NOT NULL DEFAULT '0',
    original_level_id BIGINT NOT NULL DEFAULT 0,
    two_player TINYINT NOT NULL DEFAULT 0,
    object_count INT NOT NULL DEFAULT 0,
    coins INT NOT NULL DEFAULT 0,
    coins_verified TINYINT NOT NULL DEFAULT 0,
    requested_stars INT NOT NULL DEFAULT 0,
    is_unlisted TINYINT NOT NULL DEFAULT 0,
    unlisted2 TINYINT NOT NULL DEFAULT 0,
    wt BIGINT NOT NULL DEFAULT 0,
    wt2 BIGINT NOT NULL DEFAULT 0,
    extra_string TEXT NOT NULL,
    level_info TEXT NOT NULL,
    settings_string TEXT NOT NULL,
    song_ids TEXT NOT NULL,
    sfx_ids TEXT NOT NULL,
    ldm TINYINT NOT NULL DEFAULT 0,
    ts BIGINT NOT NULL DEFAULT 0,
    downloads INT NOT NULL DEFAULT 0,
    likes INT NOT NULL DEFAULT 0,
    demon INT NOT NULL DEFAULT 0,
    demon_difficulty INT NOT NULL DEFAULT 0,
    stars INT NOT NULL DEFAULT 0,
    featured INT NOT NULL DEFAULT 0,
    epic INT NOT NULL DEFAULT 0,
    is_deleted TINYINT NOT NULL DEFAULT 0,
    created_at VARCHAR(32) NOT NULL DEFAULT '2026-11-08 12:00:00',
    updated_at VARCHAR(32) NOT NULL DEFAULT '2026-11-08 12:00:00',
    KEY idx_levels_owner (account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL);

    // Search SQL always joins songs, even when the level uses a built-in song.
    $db->exec(<<<'SQL'
CREATE TABLE songs (
    id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    name VARCHAR(128) NOT NULL,
    author_id BIGINT NOT NULL DEFAULT 0,
    author_name VARCHAR(128) NOT NULL DEFAULT '',
    size DECIMAL(10,2) NOT NULL DEFAULT 0,
    download_url TEXT NOT NULL,
    youtube_video_id VARCHAR(64) NOT NULL DEFAULT '',
    youtube_channel_id VARCHAR(64) NOT NULL DEFAULT '',
    is_verified TINYINT NOT NULL DEFAULT 1
) ENGINE=InnoDB
SQL);

    foreach ([1 => 'Owner', 2 => 'Other'] as $id => $user) {
        $stmt = $db->prepare(
            'INSERT INTO accounts(account_id,username,password_hash,gjp2_hash)
             VALUES (?,?,?,?)'
        );
        $stmt->execute([
            $id, $user, password_hash('pass-' . $id, PASSWORD_DEFAULT),
            password_hash(sha1('pass-' . $id . 'mI29fmAnxgTs'), PASSWORD_DEFAULT),
        ]);
        $db->prepare('INSERT INTO profiles(account_id) VALUES (?)')->execute([$id]);
    }

    // Deliberately unavailable cache backend: DB writes must still succeed.
    $failingCache = new class implements CacheInterface {
        public function get(string $key): ?string {
            throw new RuntimeException('Simulated public list cache read outage.');
        }
        public function set(string $key, string $value, int $ttlSeconds): void {
            throw new RuntimeException('Simulated public list cache write outage.');
        }
        public function delete(string $key): void {}
        public function deletePrefix(string $prefix): void {
            throw new RuntimeException('Simulated optional cache outage.');
        }
    };

    $service = new LevelTransferService(
        $db,
        new AccountAuthenticator($db),
        new Legacy10IdentityService($db),
        new LevelTransferRepository($db),
        new LevelDownloadTracker($db),
        new GdLevelDownloadEncoder(),
        new LevelValidator(),
        new LevelRevisionService($db),
        new LevelSearchIndexer($db),
        $failingCache,
        new JobQueue($db),
    );

    $data = [
        'gameVersion' => '22',
        'binaryVersion' => '51',
        'levelName' => 'GD 2209 reliability',
        'levelString' => 'kS1,1,2;1,2,3;',
        'levelVersion' => '1',
        'levelDesc' => 'SGVsbG8=',
        'objects' => '2',
    ];
    $id = $service->upload(1, 'pass-1', $data);
    $check($id > 0, 'upload returns saved ID despite unavailable cache/index/job backends');
    $level = $db->query('SELECT level_data FROM levels WHERE level_id=' . $id)->fetchColumn();
    $check($level === $data['levelString'], 'upload persists unmodified level data');
    $check($service->checkUpdate($id, 1) === '1', 'new version check is available');

    $search = new LevelService(
        new LevelRepository($db),
        new GdLevelListEncoder(),
        $failingCache
    );
    $listInput = [
        'type' => '0',
        'page' => '0',
        'gameVersion' => '22',
        'binaryVersion' => '51',
    ];
    $listing = $search->getLevels($listInput);
    $check(str_contains($listing, '1:' . $id . ':'),
        'public search serves GD 2.209 levels despite cache read and write outages');
    $check(str_contains($listing, ':62:') && str_contains($listing, ':63:'),
        'search fallback preserves GD 2.209 timestamp fields');

    $db->exec('CREATE TABLE friends (account_id BIGINT, friend_account_id BIGINT) ENGINE=InnoDB');
    $levelRepository = new LevelRepository($db);
    foreach ([[1, 2], [2, 1]] as [$from, $to]) {
        $db->exec('DELETE FROM friends');
        $db->prepare('INSERT INTO friends VALUES (?,?)')->execute([$from, $to]);
        $friends = $levelRepository->search(13, '', 22, 0, 10, 0, ['accountID' => '2']);
        $check($friends['total'] === 1 && (int)$friends['levels'][0]['level_id'] === $id,
            'native PDO friends search resolves friendship direction ' . $from . ' to ' . $to);
    }
    $check($levelRepository->search(13, '', 22, 0, 10, 0, ['accountID' => '3'])['total'] === 0,
        'friends search excludes unrelated authors');

    $rejected = false;
    try {
        $service->upload(2, 'pass-2', $data + ['levelID' => $id]);
    } catch (RuntimeException $error) {
        $rejected = str_contains($error->getMessage(), 'ownership');
    }
    $check($rejected, 'another account cannot overwrite level by ID');
    $check($db->query('SELECT level_data FROM levels WHERE level_id=' . $id)->fetchColumn()
        === $data['levelString'], 'rejected owner change preserves level data');

    $updatedData = $data;
    $updatedData['levelID'] = (string)$id;
    $updatedData['levelString'] = 'kS1,1,2;1,3,4;';
    $updatedData['levelVersion'] = '2';
    $check($service->upload(1, 'pass-1', $updatedData) === $id,
        'owner update succeeds with broken cache');
    $check($service->checkUpdate($id, 1) === '2',
        'version check announces updated level');
    $check($db->query('SELECT level_data FROM levels WHERE level_id=' . $id)->fetchColumn()
        === $updatedData['levelString'], 'owner update persists new bytes');

    $downloads = static fn(): int =>
        (int)$db->query('SELECT downloads FROM levels WHERE level_id=' . $id)->fetchColumn();

    // The dedupe table does not exist yet. The GD wire must still be served.
    $wire = $service->download($id, 22, 51, false, true, 0, '', '192.0.2.10');
    $check(str_starts_with($wire, '1:' . $id . ':'),
        'download succeeds without counter infrastructure');
    $check(str_contains($wire, ':62:') && str_contains($wire, ':63:'),
        'GD 2.209 timestamp fields survive counter outage');
    $check($downloads() === 0, 'failed counter update does not affect level data');

    (require dirname(__DIR__, 2) .
        '/database/migrations/20261007_001_level_download_dedup.php')($db);

    // Malformed stored data should not count as a successful download.
    $db->exec("UPDATE levels SET created_at='not-a-valid-date' WHERE level_id=" . $id);
    $encodeRejected = false;
    try {
        $service->download($id, 22, 51, false, true, 0, '', '192.0.2.11');
    } catch (Throwable) {
        $encodeRejected = true;
    }
    $check($encodeRejected && $downloads() === 0,
        'encoding failure cannot inflate level downloads');
    $db->exec("UPDATE levels SET created_at='2026-11-08 12:00:00' WHERE level_id=" . $id);

    $check($service->download($id, 22, 51, false, false, 0, '', '192.0.2.12') !== '-1',
        'normal download with inc=0 succeeds');
    $check($downloads() === 0, 'inc=0 does not affect counter');

    foreach ([1 => 1, 2 => 2, 3 => 2] as $request => $expected) {
        $check($service->download($id, 22, 51, false, true, 0, '', '192.0.2.13') !== '-1',
            'download request ' . $request . ' succeeds');
        $check($downloads() === $expected,
            'paired download counter capped at ' . $expected);
    }
    $check($service->download($id, 22, 51, false, true, 0, '', '192.0.2.14') !== '-1',
        'separate IP downloads independently');
    $check($downloads() === 3, 'separate IP claims independent slot');

    $check($service->updateDescription($id, 1, 'pass-1', 'VXBkYXRlZA==', 22),
        'description edit returns success despite cache outage');
    $check((string)$db->query('SELECT description FROM levels WHERE level_id=' . $id)->fetchColumn() !== '',
        'description edit is persisted');
    // The owner check and the no-rated-delete rule must be part of the
    // mutation itself, not just a preflight read in the service.
    $transferRepository = new LevelTransferRepository($db);
    $db->exec('UPDATE levels SET stars=5 WHERE level_id=' . $id);
    $check(!$transferRepository->deleteLevel($id, 1),
        'repository cannot delete rated level even without service preflight');
    $check(!$service->delete($id, 1, 'pass-1'), 'rated level cannot be deleted by its owner');
    $check(!$service->delete($id, 2, 'pass-2'), 'another account cannot delete rated level');
    $check(!$service->updateDescription($id, 2, 'pass-2', 'Rm9yZWlnbg==', 22),
        'another account cannot change description');
    $check($service->updateDescription($id, 1, 'pass-1', 'VXBkYXRlZA==', 22),
        'owner may edit rated level description');
    $check($service->updateDescription($id, 1, 'pass-1', 'VXBkYXRlZA==', 22),
        'unchanged description update stays idempotent');
    $check($db->query('SELECT level_data FROM levels WHERE level_id=' . $id)->fetchColumn()
        === $updatedData['levelString'], 'description edits preserve exact level payload');
    $check((int)$db->query('SELECT is_deleted FROM levels WHERE level_id=' . $id)->fetchColumn() === 0,
        'rejected deletes preserve rated level');
    $db->exec('UPDATE levels SET stars=0 WHERE level_id=' . $id);
    $check(!$service->delete($id, 2, 'pass-2'), 'another account cannot delete unrated level');

    $check($service->delete($id, 1, 'pass-1'),
        'owner delete returns success despite cache outage');
    $check((int)$db->query('SELECT is_deleted FROM levels WHERE level_id=' . $id)->fetchColumn() === 1,
        'deleted level is marked in database');
    $check($service->download($id, 22, 51, false, true, 0, '', '192.0.2.15') === '-1',
        'deleted levels cannot be downloaded');
    $check($downloads() === 3, 'deleted level cannot inflate downloads');
    $check($search->getLevels($listInput) === '-2',
        'search fallback excludes deleted levels without stale cache data');

    $check(!$service->delete($id, 1, 'pass-1'), 'repeated delete cannot mutate a deleted level');
    $check(!$service->updateDescription($id, 1, 'pass-1', 'RGVsZXRlZA==', 22),
        'deleted level description cannot be edited');
    // Real migration, after the optional-backend outage scenarios.
    (require dirname(__DIR__, 2) . '/database/migrations/20260928_001_intelligence_scale.php')->up($db);
    $revisionService = new LevelRevisionService($db);
    $revisionData = $data;
    $revisionData['levelName'] = 'Revision original';
    $revisionId = $service->upload(1, 'pass-1', $revisionData);
    $check(count($revisionService->list($revisionId)) === 1, 'initial upload records restorable revision');
    $revisionData['levelID'] = (string)$revisionId;
    $check($service->upload(1, 'pass-1', $revisionData) === $revisionId
        && count($revisionService->list($revisionId)) === 1, 'identical upload deduplicates revision');
    $revisionData['levelName'] = 'Revision renamed';
    $revisionData['auto'] = '1';
    $check($service->upload(1, 'pass-1', $revisionData) === $revisionId
        && count($revisionService->list($revisionId)) === 2, 'metadata-only upload creates revision');
    $check($revisionService->restore($revisionId, 1), 'restore original revision');
    $restored = $transferRepository->findLevel($revisionId);
    $check($restored['name'] === 'Revision original' && (int)$restored['auto_level'] === 0
        && $restored['level_data'] === $data['levelString'], 'restore preserves payload and Auto metadata');
    $corrupt = $db->prepare('UPDATE mucho_level_revisions SET payload_gzip=? WHERE level_id=? AND revision_no=2');
    $corrupt->execute([gzencode('different level payload'), $revisionId]);
    $check(!$revisionService->restore($revisionId, 2), 'valid gzip with mismatching SHA-256 cannot be restored');
    $check($transferRepository->findLevel($revisionId)['name'] === 'Revision original',
        'corrupt backup does not mutate live level');
    $db->prepare('UPDATE mucho_level_revisions SET payload_gzip=NULL WHERE level_id=? AND revision_no=2')->execute([$revisionId]);
    $check($service->upload(1, 'pass-1', $revisionData) === $revisionId
        && count($revisionService->list($revisionId)) === 3, 'missing revision payload is replaced on next save');
    $check(!$db->inTransaction(), 'revision operations leave no open transaction');

    // A competing connection must not be able to change the just-written
    // level before the canonical snapshot and its revision are captured.
    $other = $connect($name);
    $other->exec('SET SESSION innodb_lock_wait_timeout=1');
    $locked = false;
    $db->beforeSnapshot = static function () use ($other, $revisionId, &$locked): void {
        try {
            $other->prepare('UPDATE levels SET name=? WHERE level_id=?')
                ->execute(['Unexpected competing write', $revisionId]);
        } catch (PDOException $error) {
            if ((int)($error->errorInfo[1] ?? 0) !== 1205) {
                throw $error;
            }
            $locked = true;
        }
    };
    $revisionData['levelName'] = 'Atomic update';
    $revisionData['levelString'] = 'kS1,1,2;1,5,6;';
    $check($service->upload(1, 'pass-1', $revisionData) === $revisionId && $locked,
        'competing connection cannot alter the level before its snapshot');
    $latest = $db->query('SELECT payload_sha256,snapshot_json FROM mucho_level_revisions WHERE level_id='
        . $revisionId . ' ORDER BY revision_no DESC LIMIT 1')->fetch();
    $check($latest['payload_sha256'] === hash('sha256', $revisionData['levelString'])
        && json_decode($latest['snapshot_json'], true)['name'] === 'Atomic update',
        'committed revision matches the upload, not a competing writer');

    $revisionData['levelName'] = 'Should roll back';
    $db->beforeSnapshot = static function (): void {
        throw new PDOException('Simulated snapshot read failure.');
    };
    $failed = false;
    try {
        $service->upload(1, 'pass-1', $revisionData);
    } catch (PDOException) {
        $failed = true;
    }
    $check($failed && !$db->inTransaction()
        && $transferRepository->findLevel($revisionId)['name'] === 'Atomic update',
        'snapshot failure rolls back the level update and reports failure');
    $check(count($revisionService->list($revisionId)) === 4,
        'failed snapshot does not create an extra revision');

    $db->abortRevisionTransaction = true;
    $aborted = false;
    try {
        $service->upload(1, 'pass-1', $revisionData);
    } catch (RuntimeException $error) {
        $aborted = $error->getMessage() === 'Level upload transaction was aborted.';
    }
    $check($aborted && !$db->inTransaction()
        && $transferRepository->findLevel($revisionId)['name'] === 'Atomic update',
        'optional revision handling cannot hide an aborted primary transaction');

    // A failed UPDATE in silent PDO mode is not an idempotent success.
    $db->exec("CREATE TRIGGER reject_level_update BEFORE UPDATE ON levels
        FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='simulated level write failure'");
    try {
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        $failed = false;
        try {
            $transferRepository->saveLevel(['level_id'=>$revisionId, 'account_id'=>1, 'name'=>'Not saved']);
        } catch (RuntimeException $error) {
            $failed = $error->getMessage() === 'Level update statement failed.';
        }
        $check($failed, 'silent UPDATE error must not be interpreted as unchanged level');
        $check(!$transferRepository->updateDescription($revisionId, 1, 'Not saved'),
            'silent description UPDATE error must return false');
        $check($transferRepository->findLevel($revisionId)['name'] === 'Atomic update',
            'failed write leaves the original payload metadata intact');
    } finally {
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('DROP TRIGGER reject_level_update');
    }

    $db->beginTransaction();
    try {
        $rejected = false;
        try {
            $service->upload(1, 'pass-1', $revisionData);
        } catch (RuntimeException $error) {
            $rejected = $error->getMessage() === 'Level upload requires its own transaction.';
        }
        $check($rejected && $db->inTransaction(), 'upload cannot commit or roll back caller transaction');
    } finally {
        if ($db->inTransaction()) { $db->rollBack(); }
    }

    // An ordinary statement failure is different from a transaction abort.
    // Preserve the established optional-backend availability contract.
    $db->exec("CREATE TRIGGER reject_level_revision BEFORE INSERT ON mucho_level_revisions
        FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='simulated optional revision failure'");
    try {
        $revisionData['levelName'] = 'Optional revision unavailable';
        $check($service->upload(1, 'pass-1', $revisionData) === $revisionId
            && $transferRepository->findLevel($revisionId)['name'] === 'Optional revision unavailable'
            && !$db->inTransaction(), 'ordinary revision insert failure still permits the level save');
        $check(count($revisionService->list($revisionId)) === 4,
            'failed optional revision is not recorded as successful');
    } finally {
        $db->exec('DROP TRIGGER reject_level_revision');
    }
    $other = null;

    echo "MUCHOCORE_PHP8_LEVEL_TRANSFER_RELIABILITY_OK\n";
} finally {
    $db = null;
    $server->exec('DROP DATABASE IF EXISTS ' . $name);
}
