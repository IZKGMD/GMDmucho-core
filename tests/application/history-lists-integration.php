<?php
declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'MuchoCore\\')) {
        require dirname(__DIR__, 2) . '/src/' . str_replace('\\', '/', substr($class, 10)) . '.php';
    }
});

use MuchoCore\Comment\CommentHistoryRepository;
use MuchoCore\Comment\CommentHistoryService;
use MuchoCore\LevelList\LevelListRepository;
use MuchoCore\LevelList\LevelListService;
use MuchoCore\V71\AuthService;

function historyCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL ' . $message);
    }
    echo 'PASS ' . $message . PHP_EOL;
}

$host = getenv('TEST_DB_HOST');
$port = getenv('TEST_DB_PORT') ?: '3306';
$password = getenv('TEST_DB_ROOT_PASSWORD');
if ($host !== '127.0.0.1' || !is_string($password) || $password === '') {
    throw new RuntimeException('Requires an isolated local/CI database, never production.');
}
$connect = static fn(?string $db): PDO => new PDO(
    'mysql:host=' . $host . ';port=' . $port . ($db === null ? '' : ';dbname=' . $db) . ';charset=utf8mb4',
    'root', $password,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
     PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
$name = 'mc_history_test_' . bin2hex(random_bytes(6));
$server = $connect(null);
$post = $_POST;
try {
    $server->exec('CREATE DATABASE ' . $name . ' CHARACTER SET utf8mb4');
    $db = $connect($name);
    $db->exec('CREATE TABLE accounts (
        account_id BIGINT PRIMARY KEY, username VARCHAR(20), gjp2_hash VARCHAR(64),
        is_active TINYINT DEFAULT 1, is_banned TINYINT DEFAULT 0) ENGINE=InnoDB');
    $credential = str_repeat('a', 40);
    $q = $db->prepare('INSERT INTO accounts(account_id,username,gjp2_hash) VALUES (?,?,?)');
    foreach ([[1, 'Alice'], [501, 'Bob'], [2, 'NoProfile']] as [$id, $username]) {
        $q->execute([$id, $username, hash('sha256', $credential)]);
    }
    // Alice's player ID collides with Bob's account ID on purpose.
    $db->exec('CREATE TABLE profiles (account_id BIGINT PRIMARY KEY, user_id BIGINT UNIQUE,
        cube INT, icon_id INT, color1 INT, color2 INT, icon_type INT, special INT, glow INT) ENGINE=InnoDB');
    $db->exec('INSERT INTO profiles VALUES (1,501,42,7,11,12,2,1,0),(501,901,3,3,2,3,0,0,0)');
    $db->exec('CREATE TABLE levels (level_id BIGINT PRIMARY KEY, is_deleted TINYINT,
        is_unlisted TINYINT, unlisted2 TINYINT DEFAULT 0) ENGINE=InnoDB');
    $db->exec('INSERT INTO levels (level_id,is_deleted,is_unlisted) VALUES (10,0,0),(11,0,0),(12,1,0),(13,0,1)');
    $db->exec('INSERT INTO levels VALUES (14,0,0,1)');
    $db->exec('CREATE TABLE comments (id BIGINT PRIMARY KEY, account_id BIGINT, level_id BIGINT,
        content VARCHAR(1024), likes INT, is_spam TINYINT DEFAULT 0, percent INT DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
    $q = $db->prepare('INSERT INTO comments(id,account_id,level_id,content,likes) VALUES (?,?,?,?,?)');
    foreach ([
        [100,1,10,'hello 😀',1], [101,1,11,'second',5], [102,1,10,'third',5],
        [103,1,12,'deleted',0], [104,1,13,'unlisted',0], [105,1,99,'missing level',0],
        [106,999,10,'missing account',0], [200,501,10,'Bob only',0], [300,2,10,'legacy',0],
        [107,1,14,'friends-only secret',100],
    ] as $row) { $q->execute($row); }

    $repo = new CommentHistoryRepository($db);
    $service = new CommentHistoryService($repo);
    $result = $repo->byUserId(501, 0, 10, false);
    historyCheck($result['total'] === 3 && $result['visible'] === 3 &&
        array_column($result['rows'], 'commentID') === [102,101,100],
        'player ID selects its author, not the colliding account');
    historyCheck((int)$result['rows'][0]['userID'] === 501 &&
        (int)$result['rows'][0]['extID'] === 1 && $result['rows'][0]['userName'] === 'Alice',
        'wire player ID and account ID remain distinct');
    historyCheck((int)$result['rows'][0]['icon'] === 42 &&
        (int)$result['rows'][0]['color1'] === 11 && (int)$result['rows'][0]['color2'] === 12 &&
        (int)$result['rows'][0]['iconType'] === 2 && (int)$result['rows'][0]['special'] === 1,
        'history returns the actual author appearance');
    historyCheck($repo->byUserId(999, 0, 10, false)['total'] === 0,
        'orphaned accounts are excluded from counts and rows');
    historyCheck($repo->byUserId(1, 0, 10, false)['total'] === 0,
        'an account ID is not silently treated as a different player ID');
    $byAccount = $repo->byAccountId(501, 0, 10, false);
    historyCheck($byAccount['total'] === 1 && (int)$byAccount['rows'][0]['userID'] === 901,
        'explicit account history retains its own player ID');
    $page = $repo->byUserId(501, 1, 1, true);
    historyCheck($page['total'] === 3 && $page['visible'] === 1 &&
        (int)$page['rows'][0]['commentID'] === 101,
        'likes ties, pagination and public-only counts stay consistent');

    $_POST = ['userID'=>'501', 'gameVersion'=>'22'];
    $wire = $service->get();
    historyCheck(str_contains($wire, '~3~501~') && str_contains($wire, ':1~Alice~7~1~9~42') &&
        substr_count($wire, '#') === 1 && str_ends_with($wire, '#3:0:10'),
        '2.2 history uses inline authors when binaryVersion is omitted');
    $_POST = ['userID'=>'501', 'gameVersion'=>'19', 'binaryVersion'=>'30'];
    historyCheck(str_contains($service->get(), '#501:Alice:1#3:0:10'),
        'older clients retain their separate user section');
    $_POST = ['accountID'=>'501', 'gameVersion'=>'22'];
    historyCheck(str_contains($service->get(), base64_encode('Bob only')) && str_contains($service->get(), '~3~901~'),
        'explicit accountID fallback resolves that account only');
    $_POST = ['userID'=>'501', 'accountID'=>'501', 'gameVersion'=>'22'];
    historyCheck(!str_contains($service->get(), base64_encode('Bob only')), 'userID takes precedence over accountID');
    $_POST = ['userID'=>['501']];
    historyCheck($service->get() === '-1', 'malformed identities produce the protocol failure sentinel');
    $_POST = ['userID'=>'777'];
    historyCheck($service->get() === '-2', 'unknown players have no comments');

    $_POST = ['userID'=>'501', 'gameVersion'=>'22', 'page'=>'1000'];
    historyCheck($service->get() === '-2', 'page beyond comment history is an empty result');

    // Verify ordinary comment repositories and actual MariaDB assignment order.
    $db->exec("ALTER TABLE accounts ADD role VARCHAR(20) NOT NULL DEFAULT 'user'");
    $db->exec('CREATE TABLE account_comments (
        id BIGINT PRIMARY KEY, account_id BIGINT, content TEXT, created_at TIMESTAMP
    ) ENGINE=InnoDB');
    $db->exec("INSERT INTO account_comments VALUES
        (1,1,'first','2026-01-01 00:00:00'),(2,1,'second','2026-01-01 00:00:00'),
        (3,1,'third','2026-01-01 00:00:00'),(4,999,'orphan','2026-01-01 00:00:00')");
    $comments = new \MuchoCore\Interaction\CommentRepository($db);
    historyCheck($comments->countLevelComments(10) === 4, 'level count excludes missing author');
    historyCheck($comments->countAccountComments(999) === 0, 'profile count excludes missing author');
    historyCheck(array_map('intval', array_column($comments->getAccountComments(1,0,2),'id')) === [3,2]
        && array_map('intval', array_column($comments->getAccountComments(1,1,2),'id')) === [1],
        'equal-timestamp profile comments have stable non-overlapping pages');
    historyCheck($comments->getAccountComments(1,PHP_INT_MAX,PHP_INT_MAX) === [],
        'oversized profile pagination is bounded');

    $db->exec('CREATE TABLE mucho_level_scores (
        account_id BIGINT NOT NULL, level_id BIGINT NOT NULL,
        is_daily INT NOT NULL, daily_id BIGINT NOT NULL, percent INT NOT NULL,
        coins INT, attempts INT, clicks INT, play_time INT, progresses TEXT,
        created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL,
        PRIMARY KEY(account_id,level_id,is_daily,daily_id)
    ) ENGINE=InnoDB');
    $commentService = new \MuchoCore\Interaction\CommentService(
        $comments, new \MuchoCore\Account\AccountAuthenticator($db),
        new \MuchoCore\Protocol\GdCommentEncoder(), $db
    );
    $progress = new ReflectionMethod($commentService, 'recordCommentProgress');
    $progress->invoke($commentService,1,10,40);
    $db->exec('UPDATE mucho_level_scores SET updated_at=1');
    $progress->invoke($commentService,1,10,75);
    $score = $db->query('SELECT percent,updated_at,created_at FROM mucho_level_scores')->fetch();
    historyCheck((int)$score['percent'] === 75 && (int)$score['updated_at'] > 1,
        'improving comment progress refreshes the record timestamp');
    $db->exec('UPDATE mucho_level_scores SET updated_at=123');
    $progress->invoke($commentService,1,10,75);
    $progress->invoke($commentService,1,10,60);
    $scoreAfter = $db->query('SELECT percent,updated_at,created_at FROM mucho_level_scores')->fetch();
    historyCheck((int)$scoreAfter['percent'] === 75 && (int)$scoreAfter['updated_at'] === 123
        && $scoreAfter['created_at'] === $score['created_at'],
        'equal and lower progress preserve the record and its timestamp');

    $db->exec('CREATE TABLE friends (account_id BIGINT, friend_account_id BIGINT) ENGINE=InnoDB');
    $db->exec('INSERT INTO friends VALUES (1,2),(501,1),(1,501)');
    $lists = new LevelListRepository($db);
    $ids = $lists->friendAccountIds(1);
    sort($ids);
    historyCheck($ids === [1,2,501], 'native prepared friend query includes both directions without duplicates');
    historyCheck($lists->friendAccountIds(0) === [], 'invalid friendship owner has no friends');
    $migration = require dirname(__DIR__, 2) . '/database/migrations/20260924_003_v71_runtime_schema.php';
    $migration($db);
    $db->exec("INSERT INTO mucho_level_lists(account_id,list_name,level_ids,created_at,updated_at,unlisted)
        VALUES (1,'own','10',1,1,0),(2,'friend','10',2,2,0),(501,'incoming','11',3,3,0),
               (501,'hidden','11',4,4,1),(999,'stranger','10',5,5,0)");
    $_POST = ['type'=>'13', 'accountID'=>'1', 'gjp2'=>$credential];
    $listService = new LevelListService($lists, new AuthService($db));
    $wire = $listService->get();
    historyCheck(str_contains($wire, '2:friend:') && str_contains($wire, '2:incoming:') &&
        !str_contains($wire, '2:own:') && !str_contains($wire, '2:hidden:') &&
        !str_contains($wire, '2:stranger:') && str_contains($wire, '#2:0:10#'),
        'authenticated friends list search returns public friend lists only');
    $_POST = ['type'=>'0', 'str'=>'riend', 'page'=>'0'];
    $wire = $listService->get();
    historyCheck(str_contains($wire, '2:friend:') && str_contains($wire, '#1:0:10#'),
        'native prepared name search uses the same text parameter for results and total');
    $_POST['page'] = '1';
    historyCheck($listService->get() === '-1', 'a page past the last matching list is empty');
    historyCheck($lists->allLevelsExist([10,11]) && !$lists->allLevelsExist([10,12]) &&
        !$lists->allLevelsExist([10,99]) && !$lists->allLevelsExist([]),
        'list validation rejects deleted, missing and empty level selections');
    historyCheck($lists->allLevelsExist([13]), 'explicit unlisted level IDs retain supported list behavior');
    $before = (int)$db->query('SELECT COUNT(*) FROM mucho_level_lists')->fetchColumn();
    $_POST = ['secret'=>'Wmfd2893gb7', 'accountID'=>'1', 'gjp2'=>$credential,
              'listName'=>'Broken', 'listLevels'=>'10,12'];
    historyCheck($listService->upload() === '-6' &&
        (int)$db->query('SELECT COUNT(*) FROM mucho_level_lists')->fetchColumn() === $before,
        'rejected list upload leaves stored lists unchanged');
    $_POST['listLevels'] = '10,11';
    foreach ([['1'], '1junk', '-1'] as $invalidListId) {
        $_POST['listID'] = $invalidListId;
        historyCheck($listService->upload() === '-1' &&
            (int)$db->query('SELECT COUNT(*) FROM mucho_level_lists')->fetchColumn() === $before,
            'an invalid update ID cannot create a new list');
    }

    $db->exec('ALTER TABLE profiles DROP COLUMN cube, DROP COLUMN special');
    $row = $repo->byUserId(501, 0, 1, false)['rows'][0];
    historyCheck((int)$row['icon'] === 7 && (int)$row['special'] === 0,
        'earlier profile schemas use icon_id and glow');
    $db->exec('DROP TABLE profiles');
    $row = $repo->byUserId(1, 0, 1, false)['rows'][0];
    historyCheck((int)$row['userID'] === 1 && (int)$row['icon'] === 1,
        'schemas without profiles retain legacy account identity defaults');
    $db->exec('DROP TABLE levels');
    $_POST = ['userID'=>'1'];
    historyCheck($service->get() === '-1', 'missing level visibility data fails closed');
    echo "HISTORY_LISTS_INTEGRATION_OK\n";
} finally {
    $_POST = $post;
    $server->exec('DROP DATABASE IF EXISTS ' . $name);
}
