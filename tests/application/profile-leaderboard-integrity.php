<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
require $root.(in_array('--compiled', $argv, true) ? '/compat/php7/core' : '').'/src/User/UserRepository.php';
$mysql = in_array('--mysql', $argv, true);
$server = null;
$database = null;
if ($mysql) {
    $host = getenv('TEST_DB_HOST');
    $port = getenv('TEST_DB_PORT') ?: '3306';
    $password = getenv('TEST_DB_ROOT_PASSWORD');
    if ($host !== '127.0.0.1' || !ctype_digit($port) || !is_string($password) || $password === '') {
        throw new RuntimeException('Requires isolated loopback MariaDB.');
    }
    $dsn = 'mysql:host=127.0.0.1;port='.$port.';charset=utf8mb4';
    $options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false];
    $server = new PDO($dsn,'root',$password,$options);
    $database = 'mc_profile_rank_'.bin2hex(random_bytes(6));
    $server->exec('CREATE DATABASE '.$database);
    // Register cleanup before connecting to the fixture database.
    register_shutdown_function(static function() use ($server,$database) {
        $server->exec('DROP DATABASE '.$database);
    });
    $db = new PDO($dsn.';dbname='.$database,'root',$password,$options);
} else {
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->sqliteCreateFunction('GREATEST', 'max', 2);
}
$db->exec('CREATE TABLE accounts(account_id INTEGER PRIMARY KEY, username TEXT, role_id INTEGER, is_active INTEGER, is_banned INTEGER)');
$db->exec('CREATE TABLE profiles(account_id INTEGER PRIMARY KEY, stars INTEGER, creator_points INTEGER, game_version INTEGER)');
$db->exec('CREATE TABLE roles(id INTEGER PRIMARY KEY, code TEXT)');
$db->exec('CREATE TABLE mucho_clans(clan_id INTEGER,tag TEXT)');
$db->exec('CREATE TABLE mucho_clan_members(clan_id INTEGER,account_id INTEGER)');
$db->exec('CREATE TABLE friends(account_id INTEGER,friend_account_id INTEGER)');
$db->exec("INSERT INTO accounts VALUES
 (1,'ModernA',NULL,1,0),(2,'ModernB',NULL,1,0),(3,'Legacy',NULL,1,0),
 (4,'Invalid',NULL,1,0),(5,'Banned',NULL,1,1),(6,'Inactive',NULL,0,0),
 (7,'Zero',NULL,1,0),(8,'Negative',NULL,1,0)");
$db->exec('INSERT INTO profiles VALUES
 (1,100,2,22),(2,100,3,22),(3,150,1,19),(4,10000001,4,22),
 (5,500,5,22),(6,400,6,22),(7,0,0,22),(8,-1,0,22)');
$db->exec('INSERT INTO friends VALUES(1,2),(1,3),(1,4),(1,5),(1,6),(1,7),(1,8),(3,1)');
$repo = new \MuchoCore\User\UserRepository($db);
function checkProfileRank(array $rows, array $expected, string $label) {
    $ids = array_map('intval', array_column($rows, 'account_id'));
    if ($ids !== $expected) {
        throw new RuntimeException($label.': '.json_encode($ids));
    }
    echo 'PASS '.$label.PHP_EOL;
}
checkProfileRank($repo->leaderboardTop(100,22), [1,2], 'modern top excludes invalid, banned and inactive');
checkProfileRank($repo->leaderboardTop(100,19), [3], 'legacy top isolation');
checkProfileRank($repo->leaderboardTop(100,0), [3,1,2], 'unversioned top and deterministic ties');
checkProfileRank($repo->leaderboardFriends(1,100,22), [1,2,7], 'modern friends exclude invalid and legacy but allow zero');
checkProfileRank($repo->leaderboardFriends(3,100,19), [3], 'legacy friends use the same version scope as top');
checkProfileRank($repo->leaderboardFriends(1,100,0), [3,1,2,7], 'unversioned friends remain cross-version');
checkProfileRank($repo->leaderboardRelative(1,50,22), [1,2,7], 'relative excludes invalid, banned and inactive');
checkProfileRank($repo->leaderboardRelative(4,50,22), [1,2], 'invalid target falls back to clean top');
checkProfileRank($repo->leaderboardCreators(100,22), [4,2,1], 'creator ranking is independent of star validation');
checkProfileRank($repo->leaderboardTop(1,22), [1], 'ranking limit and stable tie');
checkProfileRank($repo->leaderboardTop(0,22), [], 'zero limit stays empty');
$db->exec("INSERT INTO roles VALUES(1,'moderator')");
$db->exec('UPDATE accounts SET role_id=1 WHERE account_id=2');
$db->exec("INSERT INTO mucho_clans VALUES(5,'TEST')");
$db->exec('INSERT INTO mucho_clan_members VALUES(5,2)');
$db->exec("ALTER TABLE profiles ADD COLUMN star_info TEXT");
$q=$db->prepare('UPDATE profiles SET star_info=? WHERE account_id=2');
$q->execute([str_repeat('x',32768)]);
$rows=$repo->leaderboardFriends(1,2,22);
checkProfileRank($rows,[1,2],'friends limit before detail fetch and deterministic tie');
if (array_map('intval',array_column($rows,'rank'))!==[1,2] ||
    $rows[1]['role_code']!=='moderator' || $rows[1]['clan_tag']!=='TEST' ||
    strlen($rows[1]['star_info'])!==32768) {
    throw new RuntimeException('friend details or ranks changed');
}
echo "PASS friend details and ranks unchanged\n";
checkProfileRank($repo->leaderboardFriends(1,0,22),[],'zero friend limit');
checkProfileRank($repo->leaderboardFriends(0,100,22),[],'invalid friend target');
checkProfileRank($repo->leaderboardFriends(3,1,0),[3],'reverse relation and limit');

// Compare the bounded neighbourhood against a full, independent sorted reference.
$db->exec('CREATE INDEX idx_fixture_stars ON profiles(stars DESC, account_id ASC, game_version)');
$account=$db->prepare('INSERT INTO accounts(account_id,username,role_id,is_active,is_banned) VALUES (?,?,NULL,?,?)');
$profile=$db->prepare('INSERT INTO profiles(account_id,stars,creator_points,game_version) VALUES (?,?,0,?)');
$db->beginTransaction();
for ($i=9;$i<=2500;$i++) {
    $account->execute([$i,'Fixture'.$i,$i%17===0?0:1,$i%13===0?1:0]);
    $profile->execute([$i,$i%23===0?0:($i%97)*10,$i%3===0?19:22]);
}
$db->commit();
$checks=0;
foreach ([0,19,22] as $version) {
    $filter=$version===0?'':($version>=20?' AND p.game_version>=20':' AND p.game_version BETWEEN 1 AND 19');
    $all=$db->query('SELECT p.account_id,p.stars FROM profiles p JOIN accounts a ON a.account_id=p.account_id
        WHERE a.is_active=1 AND a.is_banned=0 AND p.stars BETWEEN 0 AND 10000000'.$filter.
        ' ORDER BY p.stars DESC,p.account_id ASC')->fetchAll(PDO::FETCH_ASSOC);
    $ids=array_map('intval',array_column($all,'account_id'));
    $targets=[$ids[0],$ids[24],$ids[25],$ids[26],$ids[(int)(count($ids)/2)],$ids[count($ids)-1],4,5,6,999999];
    foreach($targets as $id) {
        foreach([0,1,25,50,51,1000] as $limit) {
            $pos=array_search($id,$ids,true);
            $expected=[];
            if ($pos===false) {
                foreach($all as $row) {
                    if ((int)$row['stars']>0) $expected[]=[(int)$row['account_id'],count($expected)+1];
                }
                $expected=array_slice($expected,0,$limit);
            } else {
                $first=max(0,$pos-min(25,intdiv($limit,2)));
                for($j=$first;$j<=min(count($ids)-1,$pos+25)&&count($expected)<$limit;$j++) {
                    $expected[]=[$ids[$j],$j+1];
                }
            }
            $actual=[];
            foreach($repo->leaderboardRelative($id,$limit,$version) as $row) {
                $actual[]=[(int)$row['account_id'],(int)$row['rank']];
            }
            if ($pos!==false && $limit>0 && !in_array($id,array_column($actual,0),true)) {
                throw new RuntimeException('relative ranking omitted the requested account');
            }
            if ($actual!==$expected) throw new RuntimeException('relative parity failed: version='.$version.' id='.$id.' limit='.$limit);
            $checks++;
        }
    }
}
echo 'PASS '.$checks.' bounded relative ranking comparisons (2500 fixture accounts)'.PHP_EOL;
echo "MUCHOCORE_PROFILE_LEADERBOARD_INTEGRITY_OK\n";
