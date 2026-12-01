<?php

declare(strict_types=1);

// The repository-only parity mode exercises the exact compiled PHP 7 class
// with the same database fixture, while leaving HTTP service checks canonical.
if (in_array('--php7-repository', $argv, true)) {
    require dirname(__DIR__, 2) . '/compat/php7/core/src/Interaction/LikeRepository.php';
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use MuchoCore\Account\AccountAuthenticator;
use MuchoCore\Http\Request;
use MuchoCore\Interaction\LikeController;
use MuchoCore\Interaction\LikeRepository;
use MuchoCore\Interaction\LikeService;
use MuchoCore\Interaction\VoteIntegrityAuditor;

$host = getenv('TEST_DB_HOST');
$password = getenv('TEST_DB_ROOT_PASSWORD');
$port = getenv('TEST_DB_PORT') ?: '3306';
if ($host !== '127.0.0.1' || !is_string($password) || $password === '') {
    throw new RuntimeException('Refusing vote integration outside isolated CI MariaDB.');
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

$check = static function (bool $ok, string $name): void {
    if (!$ok) {
        throw new RuntimeException('Like integrity: ' . $name);
    }
};
$database = 'mc_likes_it_' . bin2hex(random_bytes(5));
$admin = $connect(null);
$db = null;

try {
    $admin->exec('CREATE DATABASE ' . $database . ' CHARACTER SET utf8mb4');
    $db = $connect($database);
    foreach ([
        'CREATE TABLE accounts (
            account_id INT UNSIGNED PRIMARY KEY,
            username VARCHAR(20) NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            gjp2_hash VARCHAR(255) NOT NULL,
            is_active TINYINT NOT NULL DEFAULT 1,
            is_banned TINYINT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB',
        'CREATE TABLE profiles (
            user_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            account_id INT UNSIGNED NOT NULL UNIQUE
        ) ENGINE=InnoDB',
        'CREATE TABLE levels (
            level_id INT UNSIGNED PRIMARY KEY,
            account_id INT UNSIGNED NOT NULL,
            is_deleted TINYINT NOT NULL DEFAULT 0,
            likes INT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB',
        'CREATE TABLE comments (
            id INT UNSIGNED PRIMARY KEY,
            account_id INT UNSIGNED NOT NULL,
            likes INT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB',
        'CREATE TABLE account_comments (
            id INT UNSIGNED PRIMARY KEY,
            account_id INT UNSIGNED NOT NULL,
            likes INT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB',
        'CREATE TABLE mucho_level_lists (
            list_id INT UNSIGNED PRIMARY KEY,
            account_id INT UNSIGNED NOT NULL,
            likes INT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB',
        'CREATE TABLE likes (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            item_id INT UNSIGNED NOT NULL,
            type TINYINT UNSIGNED NOT NULL,
            account_id INT UNSIGNED NOT NULL DEFAULT 0,
            ip VARCHAR(45) NOT NULL DEFAULT \'\',
            is_like TINYINT(1) NOT NULL DEFAULT 1,
            UNIQUE KEY uq_like_item_actor (item_id, type, account_id, ip)
        ) ENGINE=InnoDB',
    ] as $sql) {
        $db->exec($sql);
    }
    $account = $db->prepare(
        'INSERT INTO accounts (account_id,username,password_hash,gjp2_hash)
         VALUES (?,?,?,?)'
    );
    foreach ([1 => 'Author', 2 => 'Voter'] as $id => $name) {
        $account->execute([$id, $name, password_hash('pass-' . $id, PASSWORD_DEFAULT), '']);
        $db->prepare('INSERT INTO profiles (account_id) VALUES (?)')->execute([$id]);
    }
    $db->exec('INSERT INTO levels(level_id,account_id) VALUES (20,1)');
    $db->exec('INSERT INTO comments(id,account_id) VALUES (1,1)');
    $db->exec('INSERT INTO account_comments(id,account_id) VALUES (3,1)');
    $db->exec('INSERT INTO mucho_level_lists(list_id,account_id) VALUES (4,1)');

    $repo = new LikeRepository($db);
    $score = static fn(string $table, string $column, int $itemId): int =>
        (int)$db->query('SELECT likes FROM ' . $table . ' WHERE ' . $column .
            '=' . $itemId)->fetchColumn();

    foreach ([
        [1, 20, 'levels', 'level_id'],
        [2, 1, 'comments', 'id'],
        [3, 3, 'account_comments', 'id'],
        [4, 4, 'mucho_level_lists', 'list_id'],
    ] as [$type, $itemId, $table, $pk]) {
        $check(!$repo->addLike($itemId, $type, 1, true),
            'author cannot vote on own content type ' . $type);
        $check($score($table, $pk, $itemId) === 0,
            'rejected self-vote preserves score type ' . $type);
    }
    $check(!$repo->addLike(999, 2, 2, true), 'cannot vote on deleted/missing comment');
    $check($repo->addLike(1, 2, 2, false), 'first dislike succeeds');
    $check($score('comments', 'id', 1) === -1, 'first dislike is -1');
    $check($repo->addLike(1, 2, 2, false), 'repeated dislike is idempotent success');
    $check($score('comments', 'id', 1) === -1, 'repeated dislike leaves score');
    $check($repo->addLike(1, 2, 2, true), 'switch to like succeeds');
    $check($score('comments', 'id', 1) === 1, '-1 to +1 changes score by +2');
    $check($repo->addLike(1, 2, 2, true), 'repeated like is idempotent success');
    $check($score('comments', 'id', 1) === 1, 'repeated like leaves score');
    $check($repo->addLike(1, 2, 2, false), 'switch back to dislike succeeds');
    $check($score('comments', 'id', 1) === -1, '+1 to -1 changes score by -2');
    $check((int)$db->query('SELECT COUNT(*) FROM likes WHERE item_id=1 AND type=2')->fetchColumn() === 1,
        'only one vote row per authenticated actor');

    // Account 0 votes use distinct IPs in the migrated uniqueness index.
    $check($repo->addLike(1, 2, 0, false, '127.0.0.2'), 'first anonymous actor');
    $check($repo->addLike(1, 2, 0, true, '127.0.0.3'), 'second anonymous actor');
    $check($score('comments', 'id', 1) === -1, 'anonymous +1 and -1 cancel');
    $check((int)$db->query('SELECT COUNT(*) FROM likes WHERE item_id=1 AND type=2')->fetchColumn() === 3,
        'anonymous actors do not overwrite other voters');

    $controller = new LikeController(new LikeService(
        $repo,
        new AccountAuthenticator($db)
    ));
    $request = static fn(array $post): Request => new Request(
        'POST', '/likeGJItem211', [], array_merge([
            'gameVersion' => '22',
            'binaryVersion' => '51',
        ], $post),
        ['REMOTE_ADDR' => '127.0.0.4']
    );

    $check($controller->like($request([
        'accountID' => '2',
        'gjp2' => 'pass-2',
        'itemID' => '1',
        'levelID' => '20',
        'type' => '2',
        'like' => '1',
    ]))->body === '1', 'explicit comment type wins over contextual levelID');
    $check($score('comments', 'id', 1) === 1, 'comment counter changed');
    $check($score('levels', 'level_id', 20) === 0, 'level counter unchanged');
    $check($controller->like($request([
        'accountID' => '2',
        'itemID' => '1',
        'type' => '2',
        'like' => '0',
    ]))->body === '-1', 'missing credential cannot fall back to anonymous');

    // GD 2.209 malformed actor, item and vote fields must fail closed.
    // Previously malformed accountID could silently cast to anonymous 0
    // and bypass per-account vote verification.
    foreach ([
        ['accountID' => '2junk', 'gjp2' => 'pass-2',
            'itemID' => '1', 'type' => '2', 'like' => '1'],
        ['accountID' => '99999999999999999999999999', 'gjp2' => 'pass-2',
            'itemID' => '1', 'type' => '2'],
        ['accountID' => '2', 'gjp2' => 'pass-2',
            'itemID' => 'broken', 'levelID' => '20', 'type' => '2'],
        ['accountID' => '2', 'gjp2' => 'pass-2',
            'itemID' => '1', 'type' => 'broken'],
        ['accountID' => '2', 'gjp2' => 'pass-2',
            'itemID' => '1', 'type' => '2', 'like' => 'broken'],
        ['accountID' => '0', 'gjp2' => 'pass-2',
            'itemID' => '1', 'type' => '2'],
    ] as $invalid) {
        $check($controller->like($request($invalid))->body === '-1',
            'malformed GD 2.209 vote is not downgraded or silently accepted');
    }
    $check($score('comments', 'id', 1) === 1,
        'malformed requests did not mutate comment counter');
    $check($score('levels', 'level_id', 20) === 0,
        'malformed comment context did not turn into a level vote');
    $check((int)$db->query('SELECT COUNT(*) FROM likes WHERE item_id=1 AND type=2')->fetchColumn() === 3,
        'malformed authenticated vote created no anonymous row');

    // Audit pre-existing counters without silently rewriting history.
    $auditor = new VoteIntegrityAuditor($db);
    $clean = $auditor->scan(100, 100, 20);
    $check($clean['targets'][2]['mismatches'] === 0, 'normal votes match stored net score');
    $check($clean['votes']['complete'], 'complete vote scan in the fixture');
    $check($clean['votes']['orphaned'] === 0, 'normal votes have existing targets');

    // Seed historical corruption; the diagnostic must report it, not fix it.
    $db->exec('UPDATE comments SET likes=likes+2 WHERE id=1');
    $db->exec("INSERT INTO likes(item_id,type,account_id,ip,is_like)
               VALUES (999,2,2,'',1), (3,3,1,'',1), (4,4,0,'127.0.0.8',7)");
    $bad = $auditor->scan(100, 100, 20);
    $check($bad['targets'][2]['mismatches'] === 1, 'miscounted comment is detected');
    $check($bad['targets'][3]['mismatches'] === 1, 'self-vote score drift is detected');
    $check($bad['votes']['orphaned'] === 1, 'vote against missing comment is detected');
    $check($bad['votes']['self_votes'] === 1, 'historical self-vote is detected');
    $check($bad['votes']['invalid_values'] === 1, 'invalid vote value is detected');
    $check($score('comments', 'id', 1) === 3, 'auditor never edits historical scores');

    // Real MariaDB: verify row locking and rollback, not only net-score math.
    $db->exec('INSERT INTO levels(level_id,account_id,is_deleted) VALUES (21,1,1),(22,1,0)');
    $check(!$repo->addLike(21,1,2,true) && !$repo->addLike(21,1,0,true,'192.0.2.1'),
        'soft-deleted level refuses authenticated and anonymous votes');
    $check($score('levels','level_id',21) === 0
        && (int)$db->query('SELECT COUNT(*) FROM likes WHERE type=1 AND item_id=21')->fetchColumn() === 0,
        'deleted level has no new vote or counter change');
    $check(!$repo->addLike(22,1,-1,true,'192.0.2.1'), 'negative actor is invalid');

    $other = $connect($database);
    $db->exec('SET SESSION innodb_lock_wait_timeout=1');
    $other->beginTransaction();
    try {
        $other->query('SELECT level_id FROM levels WHERE level_id=22 FOR UPDATE')->fetchColumn();
        $locked = false;
        try {
            $repo->addLike(22,1,2,true);
        } catch (PDOException $error) {
            $locked = (int)($error->errorInfo[1] ?? 0) === 1205;
            if (!$locked) {
                throw $error;
            }
        }
        $check($locked && !$db->inTransaction(), 'vote waits for target lock and rolls back on timeout');
        $check((int)$db->query('SELECT COUNT(*) FROM likes WHERE type=1 AND item_id=22')->fetchColumn() === 0,
            'lock timeout leaves no vote');
    } finally {
        $other->rollBack();
        $other = null;
    }

    $db->exec("CREATE TRIGGER reject_vote_counter BEFORE UPDATE ON levels
        FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='simulated vote counter failure'");
    try {
        $failed = false;
        try {
            $repo->addLike(22,1,2,true);
        } catch (PDOException $error) {
            $failed = true;
        }
        $check($failed && !$db->inTransaction() && $score('levels','level_id',22) === 0
            && (int)$db->query('SELECT COUNT(*) FROM likes WHERE type=1 AND item_id=22')->fetchColumn() === 0,
            'counter failure rolls back inserted vote');
    } finally {
        $db->exec('DROP TRIGGER reject_vote_counter');
    }

    $check($repo->addLike(22,1,2,true) && $score('levels','level_id',22) === 1
        && $repo->addLike(22,1,2,true) && $score('levels','level_id',22) === 1
        && $repo->addLike(22,1,2,false) && $score('levels','level_id',22) === -1,
        'live level accepts idempotent votes and exact direction changes');
    $db->exec('UPDATE likes SET is_like=7 WHERE type=1 AND item_id=22 AND account_id=2');
    $check(!$repo->addLike(22,1,2,true) && $score('levels','level_id',22) === -1
        && (int)$db->query('SELECT is_like FROM likes WHERE type=1 AND item_id=22 AND account_id=2')->fetchColumn() === 7,
        'corrupted historical vote is left for integrity audit');
    $check(!$db->inTransaction(), 'vote transactions are closed');

    echo "MUCHOCORE_LIKE_INTEGRITY_OK\n";
} finally {
    $db = null;
    $admin->exec('DROP DATABASE IF EXISTS ' . $database);
}
