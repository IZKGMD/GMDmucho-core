<?php

declare (strict_types=1);
require_once dirname(__DIR__, 3) . '/domain.php';
require \mucho7_compiled_include(dirname(\MUCHO7_PROJECT_ROOT . '/tests/application', 2) . '/vendor/autoload.php');
use MuchoCore\Music\SongUsageController;
use MuchoCore\Music\SongUsageService;
use MuchoCore\Http\Request;
$host = getenv('TEST_DB_HOST');
$password = getenv('TEST_DB_ROOT_PASSWORD');
$port = getenv('TEST_DB_PORT') ?: '3306';
if ($host !== '127.0.0.1' || !is_string($password) || $password === '') {
    throw new RuntimeException('Song usage test requires isolated MariaDB.');
}
$connect = static function ($name) use ($host, $port, $password): PDO {
    return new PDO('mysql:host=' . $host . ';port=' . $port . ($name ? ';dbname=' . $name : '') . ';charset=utf8mb4', 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
};
$dbName = 'mc_song209_' . bin2hex(random_bytes(5));
$server = $connect(null);
$check = static function (bool $ok, string $label) {
    if (!$ok) {
        throw new RuntimeException('GD 2.209 song usage: ' . $label);
    }
};
try {
    $server->exec('CREATE DATABASE ' . $dbName . ' CHARACTER SET utf8mb4');
    $db = $connect($dbName);
    $db->exec("CREATE TABLE accounts (\n        account_id INT PRIMARY KEY, username VARCHAR(20) NOT NULL,\n        password_hash VARCHAR(255) NOT NULL, gjp2_hash VARCHAR(255) NOT NULL,\n        is_active TINYINT NOT NULL DEFAULT 1, is_banned TINYINT NOT NULL DEFAULT 0\n    ) ENGINE=InnoDB");
    $db->exec('CREATE TABLE profiles (user_id INT PRIMARY KEY, account_id INT NOT NULL)');
    $db->exec('CREATE TABLE friends (account_id INT NOT NULL, friend_account_id INT NOT NULL)');
    $account = $db->prepare('INSERT INTO accounts VALUES (?, ?, ?, ?, 1, 0)');
    $credentials = [];
    foreach ([1, 2, 3, 4] as $id) {
        $password = 'test-pass-' . $id;
        $credentials[$id] = sha1($password . 'mI29fmAnxgTs');
        $account->execute([$id, 'Player' . $id, password_hash($password, PASSWORD_DEFAULT), password_hash($credentials[$id], PASSWORD_DEFAULT)]);
    }
    $db->exec('INSERT INTO profiles VALUES (1,1),(2,2),(3,3),(4,4)');
    $db->exec('INSERT INTO friends VALUES (2,1)');
    $db->exec('CREATE TABLE levels (
        level_id INT PRIMARY KEY,
        song_id INT NOT NULL,
        account_id INT NOT NULL DEFAULT 1,
        unlisted2 TINYINT NOT NULL DEFAULT 0,
        is_deleted TINYINT NOT NULL DEFAULT 0,
        is_unlisted TINYINT NOT NULL DEFAULT 0,
        stars INT NOT NULL DEFAULT 0,
        downloads INT NOT NULL DEFAULT 0,
        featured INT NOT NULL DEFAULT 0,
        epic INT NOT NULL DEFAULT 0,
        demon INT NOT NULL DEFAULT 0,
        auto_level INT NOT NULL DEFAULT 0,
        difficulty INT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB');
    $db->exec('INSERT INTO levels
        (level_id,song_id,stars,downloads,featured,epic,demon,auto_level,difficulty,is_deleted,is_unlisted)
        VALUES
        (101,11,0,100,0,0,0,0,10,0,0),
        (102,11,3,50,0,0,0,0,20,0,0),
        (103,11,6,100,1,0,0,0,40,0,0),
        (104,11,10,200,1,1,1,0,50,0,0),
        (105,11,9,300,1,2,0,0,50,0,0),
        (106,11,2,400,1,3,0,0,10,0,0),
        (107,11,1,500,0,0,0,1,50,0,0),
        (108,11,2,800,0,0,0,0,20,1,0),
        (109,11,2,900,0,0,0,0,20,0,1),
        (110,12,2,1000,0,0,0,0,20,0,0)');
    $db->exec('INSERT INTO levels
        (level_id,song_id,stars,downloads,featured,epic,demon,auto_level,difficulty,is_deleted,is_unlisted,unlisted2,account_id)
        VALUES
        (111,11,0,60,1,0,0,0,40,0,0,0,1),
        (112,11,0,70,0,2,0,0,30,0,0,0,1),
        (114,11,3,1100,0,0,0,0,20,0,0,1,1),
        (115,11,4,1200,0,0,0,0,30,0,1,1,1),
        (116,11,4,1000,0,0,0,0,30,1,0,0,1),
        (117,11,3,1000,0,0,0,0,20,0,1,0,3)');
    $service = new SongUsageService($db);
    $expected = '9,8,1680#0:0:1|0:2:1|1:4:2|2:6:1|3:3:1|3:5:1|4:1:1';
    $check($service->usage(11) === $expected, 'exact 2.209 comma/hash/pipe/colon wire, tier mapping and privacy');
    $check($service->usage(12345) === '0,0,0#', 'zero-usage semantics');
    $check($service->usage(0) === '-1', 'nonpositive song rejected');
    $controller = new SongUsageController($service);
    $response = $controller->get(new Request('POST', '/database/getGJSongUsage.php', [], ['songID' => '11', 'binaryVersion' => '51', 'gameVersion' => '22'], []));
    $check($response->body === $expected && $response->status === 200, 'normal 2.209 controller request');
    $check($controller->get(new Request('POST', '/database/getGJSongUsage.php', [], ['songID' => '0'], []))->body === '-1', 'invalid request denied');
    $authenticated = static function (array $fields, string $method = 'POST') use ($controller): string {
        return $controller->get(new Request($method, '/getGJSongUsage.php', [], $fields, []))->body;
    };
    $owner = ['songID' => '11', 'accountID' => '1', 'gjp2' => $credentials[1]];
    $friend = ['songID' => '11', 'accountID' => '2', 'gjp2' => $credentials[2]];
    $stranger = ['songID' => '11', 'accountID' => '4', 'gjp2' => $credentials[4]];
    $check($authenticated($owner) === '12,11,4880#0:0:1|0:2:3|0:3:1|1:4:2|2:6:1|3:3:1|3:5:1|4:1:1', 'owner sees all own unlisted levels');
    $check($authenticated($friend) === '11,10,3980#0:0:1|0:2:2|0:3:1|1:4:2|2:6:1|3:3:1|3:5:1|4:1:1', 'friend sees shared levels but not directly unlisted or unrelated private levels');
    $check($authenticated($stranger) === $expected, 'unrelated account sees only public levels');
    $check($authenticated(array_replace($owner, ['gjp2' => $credentials[2]])) === '-1', 'incorrect credential denied');
    $check($authenticated(array_replace($owner, ['accountID' => ['1']])) === '-1', 'invalid account ID denied');
    $check($authenticated(['songID' => '11', 'accountID' => '0']) === '-1', 'explicit unauthenticated account denied');
    $check($authenticated(['songID' => '11'], 'GET') === '-1', 'non-POST request denied');
    echo "MUCHOCORE_GD_2209_SONG_USAGE_OK\n";
} finally {
    $server->exec('DROP DATABASE IF EXISTS ' . $dbName);
}
