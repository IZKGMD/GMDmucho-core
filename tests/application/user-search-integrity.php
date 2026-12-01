<?php
declare(strict_types=1);

$project = dirname(__DIR__, 2);
$compiled = in_array('--compiled', $argv, true);
$mysql = in_array('--mysql', $argv, true);
if ($compiled) {
    require $project.'/compat/php7/domain.php';
} else {
    require $project.'/vendor/autoload.php';
}

function userSearchCheck($condition, $name)
{
    if (!$condition) {
        throw new RuntimeException('FAIL '.$name);
    }
    echo 'PASS '.$name.PHP_EOL;
}

$server = null;
$database = null;
if ($mysql) {
    $host = getenv('TEST_DB_HOST');
    $port = getenv('TEST_DB_PORT') ?: '3306';
    $password = getenv('TEST_DB_ROOT_PASSWORD');
    if ($host !== '127.0.0.1' || !ctype_digit($port) || !is_string($password) || $password === '') {
        throw new RuntimeException('MySQL mode requires an isolated loopback CI database.');
    }
    $dsn = 'mysql:host=127.0.0.1;port='.(int)$port.';charset=utf8mb4';
    $options = array(PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false);
    $server = new PDO($dsn, 'root', $password, $options);
    $database = 'mc_user_search_'.bin2hex(random_bytes(6));
    $server->exec('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    register_shutdown_function(static function () use ($server, $database) {
        $server->exec('DROP DATABASE IF EXISTS '.$database);
    });
    $pdo = new PDO($dsn.';dbname='.$database, 'root', $password, $options);
} else {
    $pdo = new PDO('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION));
}

if ($mysql) {
    $pdo->exec("CREATE TABLE accounts (
        account_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        username VARCHAR(24) NOT NULL,
        role_id INT NULL,
        is_active TINYINT NOT NULL DEFAULT 1,
        is_banned TINYINT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE profiles (
        user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        account_id BIGINT UNSIGNED NOT NULL UNIQUE,
        stars INT UNSIGNED NOT NULL DEFAULT 0,
        moons INT UNSIGNED NOT NULL DEFAULT 0,
        demons INT UNSIGNED NOT NULL DEFAULT 0,
        diamonds INT UNSIGNED NOT NULL DEFAULT 0,
        secret_coins INT UNSIGNED NOT NULL DEFAULT 0,
        user_coins INT UNSIGNED NOT NULL DEFAULT 0,
        creator_points INT UNSIGNED NOT NULL DEFAULT 0,
        icon_id INT UNSIGNED NOT NULL DEFAULT 1,
        icon_type SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        glow TINYINT NOT NULL DEFAULT 0,
        demon_info TEXT NOT NULL,
        star_info TEXT NOT NULL,
        platformer_info TEXT NOT NULL,
        explosion INT NOT NULL DEFAULT 1,
        cube INT NOT NULL DEFAULT 1,
        ship INT NOT NULL DEFAULT 1,
        ball INT NOT NULL DEFAULT 1,
        ufo INT NOT NULL DEFAULT 1,
        wave INT NOT NULL DEFAULT 1,
        robot INT NOT NULL DEFAULT 1,
        spider INT NOT NULL DEFAULT 1,
        swing INT NOT NULL DEFAULT 1,
        jetpack INT NOT NULL DEFAULT 1,
        color1 INT NOT NULL DEFAULT 0,
        color2 INT NOT NULL DEFAULT 3,
        color3 INT NOT NULL DEFAULT 0,
        special INT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE roles (id INT NOT NULL PRIMARY KEY, code VARCHAR(32) NOT NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE mucho_clans (clan_id INT NOT NULL PRIMARY KEY, tag VARCHAR(16) NOT NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE mucho_clan_members (account_id BIGINT UNSIGNED NOT NULL, clan_id INT NOT NULL, KEY(account_id)) ENGINE=InnoDB");
} else {
    $pdo->exec("CREATE TABLE accounts (
        account_id INTEGER PRIMARY KEY, username TEXT NOT NULL, role_id INTEGER,
        is_active INTEGER NOT NULL DEFAULT 1, is_banned INTEGER NOT NULL DEFAULT 0
    )");
    $pdo->exec("CREATE TABLE profiles (
        user_id INTEGER PRIMARY KEY, account_id INTEGER NOT NULL UNIQUE,
        stars INTEGER NOT NULL DEFAULT 0, moons INTEGER NOT NULL DEFAULT 0,
        demons INTEGER NOT NULL DEFAULT 0, diamonds INTEGER NOT NULL DEFAULT 0,
        secret_coins INTEGER NOT NULL DEFAULT 0, user_coins INTEGER NOT NULL DEFAULT 0,
        creator_points INTEGER NOT NULL DEFAULT 0, icon_id INTEGER NOT NULL DEFAULT 1,
        icon_type INTEGER NOT NULL DEFAULT 0, glow INTEGER NOT NULL DEFAULT 0,
        demon_info TEXT NOT NULL DEFAULT '', star_info TEXT NOT NULL DEFAULT '',
        platformer_info TEXT NOT NULL DEFAULT '', explosion INTEGER NOT NULL DEFAULT 1,
        cube INTEGER NOT NULL DEFAULT 1, ship INTEGER NOT NULL DEFAULT 1,
        ball INTEGER NOT NULL DEFAULT 1, ufo INTEGER NOT NULL DEFAULT 1,
        wave INTEGER NOT NULL DEFAULT 1, robot INTEGER NOT NULL DEFAULT 1,
        spider INTEGER NOT NULL DEFAULT 1, swing INTEGER NOT NULL DEFAULT 1,
        jetpack INTEGER NOT NULL DEFAULT 1, color1 INTEGER NOT NULL DEFAULT 0,
        color2 INTEGER NOT NULL DEFAULT 3, color3 INTEGER NOT NULL DEFAULT 0,
        special INTEGER NOT NULL DEFAULT 0
    )");
    $pdo->exec("CREATE TABLE roles (id INTEGER PRIMARY KEY, code TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE mucho_clans (clan_id INTEGER PRIMARY KEY, tag TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE mucho_clan_members (account_id INTEGER NOT NULL, clan_id INTEGER NOT NULL)");
}

$pdo->exec("INSERT INTO roles(id,code) VALUES (1,'moderator')");
$pdo->exec("INSERT INTO mucho_clans(clan_id,tag) VALUES (5,'TEST')");
$accounts = array(
    array(1,'Alpha123Runner',null,1,0),
    array(2,'RunnerAlpha',1,1,0),
    array(3,'NoProfile',null,1,0),
    array(4,'123Runner',null,1,0),
    array(5,'BannedAlpha',null,1,1),
    array(6,'InactiveAlpha',null,0,0),
    array(7,'Percent%Name',null,1,0),
    array(8,'Under_score',null,1,0),
    array(9,'Bang!Name',null,1,0),
    array(10,'AlphaNoProfile',null,1,0)
);
$accountInsert = $pdo->prepare('INSERT INTO accounts(account_id,username,role_id,is_active,is_banned) VALUES (?,?,?,?,?)');
foreach ($accounts as $account) {
    $accountInsert->execute($account);
}
$profileInsert = $pdo->prepare('INSERT INTO profiles(user_id,account_id,stars,star_info,demon_info,platformer_info) VALUES (?,?,?,?,?,?)');
foreach (array(
    array(123,1,100,'alpha-history','',''),
    array(222,2,300,str_repeat('x',32768),'',''),
    array(444,4,200,'numeric-name','',''),
    array(777,7,10,'percent','',''),
    array(999,9,5,'bang','','')
) as $profile) {
    $profileInsert->execute($profile);
}
$pdo->exec('INSERT INTO mucho_clan_members(account_id,clan_id) VALUES (2,5)');

$repository = new MuchoCore\User\UserRepository($pdo);
$ids = static function ($rows) {
    return array_map('intval', array_column($rows, 'account_id'));
};
$checkIds = static function ($rows, $expected, $label) use ($ids) {
    userSearchCheck($ids($rows) === $expected, $label.' ('.json_encode($ids($rows)).')');
};

$alpha = $repository->search('Alpha',0,10);
$checkIds($alpha,array(2,1,10),'substring search keeps descending stars and stable account tie-break');
userSearchCheck($repository->searchCount('Alpha')===3,'substring count excludes banned and inactive accounts');
$checkIds($repository->search('Alpha',1,1),array(1),'pagination returns the same stable second result');
$checkIds($repository->search('Alpha',2,1),array(10),'pagination includes accounts without profiles');

$numeric = $repository->search('123',0,10);
$checkIds($numeric,array(4,1),'numeric search combines username substring and exact profile userID');
userSearchCheck($repository->searchCount('123')===2,'numeric EXISTS count does not duplicate accounts');
$checkIds($repository->search('123',0,1),array(4),'numeric page one');
$checkIds($repository->search('123',1,1),array(1),'numeric page two');

$checkIds($repository->search('%',0,10),array(7),'percent is treated as a literal search character');
userSearchCheck($repository->searchCount('%')===1,'escaped percent count');
$checkIds($repository->search('_',0,10),array(8),'underscore is treated as a literal search character');
$checkIds($repository->search('!',0,10),array(9),'escape character is treated literally');
userSearchCheck($repository->searchCount('')===8,'empty query retains active account listing semantics');
userSearchCheck($repository->search('Alpha',0,0)===array(),'zero result limit returns an empty page');

userSearchCheck($alpha[0]['role_code']==='moderator' && $alpha[0]['clan_tag']==='TEST',
    'selected page retains role and clan metadata');
userSearchCheck(strlen($alpha[0]['star_info'])===32768,'selected page retains full profile fields');

echo json_encode(array(
    'backend'=>$mysql?'mariadb':'sqlite',
    'runtime'=>PHP_VERSION,
    'compiled'=>$compiled,
    'checks'=>16,
    'result'=>'MUCHOCORE_USER_SEARCH_OK'
), JSON_PRETTY_PRINT).PHP_EOL;
