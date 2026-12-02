<?php
declare(strict_types=1);
$root=dirname(__DIR__,2);
if (in_array('--compiled',$argv,true)) {
    require $root.'/compat/php7/domain.php';
} else {
    require $root.'/vendor/autoload.php';
}
$host=getenv('TEST_DB_HOST');
$port=getenv('TEST_DB_PORT')?:'3306';
$password=getenv('TEST_DB_ROOT_PASSWORD');
if ($host!=='127.0.0.1' || !ctype_digit($port) || !is_string($password) || $password==='') {
    throw new RuntimeException('Requires isolated MariaDB.');
}
function partialCheck($ok,$message) {
    if (!$ok) throw new RuntimeException($message);
    echo 'PASS '.$message.PHP_EOL;
}
$_ENV['MUCHO_PROFILE_SCORE_OBSERVATION']='0';
$dsn='mysql:host=127.0.0.1;port='.$port.';charset=utf8mb4';
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false];
$admin=new PDO($dsn,'root',$password,$options);
$name='mc_partial_sync_'.bin2hex(random_bytes(6));
$admin->exec('CREATE DATABASE '.$name);
try {
    $db=new PDO($dsn.';dbname='.$name,'root',$password,$options);
    $db->exec("CREATE TABLE accounts(account_id BIGINT UNSIGNED PRIMARY KEY,username VARCHAR(32),
        password_hash VARCHAR(255),gjp2_hash VARCHAR(255),is_active INT,is_banned INT) ENGINE=InnoDB");
    foreach (require $root.'/database/migrations/002_profiles.php' as $sql) $db->exec($sql);
    $db->exec("ALTER TABLE profiles ADD game_version INT DEFAULT 22, ADD binary_version INT DEFAULT 0,
        ADD cube INT DEFAULT 1, ADD ship INT DEFAULT 1, ADD swing INT DEFAULT 1, ADD jetpack INT DEFAULT 1,
        ADD special INT DEFAULT 0, ADD color3 INT DEFAULT 0, ADD demon_info VARCHAR(255) DEFAULT '',
        ADD star_info VARCHAR(255) DEFAULT '', ADD platformer_info VARCHAR(255) DEFAULT ''");
    $db->prepare("INSERT INTO accounts VALUES(1,'Fixture',?,'',1,0)")
        ->execute([password_hash('fixture-password',PASSWORD_BCRYPT,['cost'=>4])]);
    $db->exec('INSERT INTO profiles(user_id,account_id,creator_points) VALUES(71,1,9)');
    $service=new \MuchoCore\User\UserService($db,new \MuchoCore\Account\AccountAuthenticator($db),
        new \MuchoCore\Account\AccountRepository($db),new \MuchoCore\User\UserRepository($db),
        new \MuchoCore\Protocol\GdUserEncoder());
    $sync=function(array $data) use($service) {
        return $service->updateScore(1,'fixture-password',$data);
    };
    $row=function()use($db){return $db->query('SELECT * FROM profiles WHERE account_id=1')->fetch(PDO::FETCH_ASSOC);};
    partialCheck($sync(['gameVersion'=>'22','binaryVersion'=>'51','stars'=>'42','moons'=>'8','accIcon'=>'19',
        'accShip'=>'23','accSwing'=>'7','accJetpack'=>'8','color1'=>'5','color2'=>'6','color3'=>'-1',
        'special'=>'1','accGlow'=>'1','dinfo'=>'1,2','sinfo'=>'3,4','pinfo'=>'5,6'])==='71','modern sync returns user ID');
    $before=$row();
    partialCheck($sync(['gameVersion'=>'19','stars'=>'43','color1'=>'','accShip'=>''])==='71','partial legacy sync succeeds');
    $after=$row();
    foreach (['icon_id','cube','ship','swing','jetpack','color1','color2','color3','special','glow','demon_info','star_info','platformer_info','moons','creator_points'] as $key) {
        partialCheck($after[$key]===$before[$key],'omitted or empty numeric field preserved: '.$key);
    }
    partialCheck((int)$after['stars']===43,'submitted statistic changes');
    $sync(['gameVersion'=>'22','stars'=>'0','color3'=>'0','special'=>'0','accGlow'=>'0','dinfo'=>'']);
    $after=$row();
    partialCheck((int)$after['stars']===0 && (int)$after['color3']===0 && (int)$after['special']===0 &&
        (int)$after['glow']===0 && $after['demon_info']==='', 'explicit zero and explicit empty detail remain supported');
    partialCheck($after['star_info']==='3,4' && $after['platformer_info']==='5,6','unsubmitted details remain intact');
    $sync(['gameVersion'=>'21','sinfo'=>'1,2,3,4,5,6,7,8,9,10,11,12']);
    $after=$row();
    partialCheck($after['star_info']==='1,2,3,4,5,6,0,0' && $after['platformer_info']==='7,8,9,10,11,12,0',
        'legacy sinfo still derives both breakdowns');
    $sync(['gameVersion'=>'22','icon'=>'31']);
    $after=$row();
    partialCheck((int)$after['icon_id']===31 && (int)$after['cube']===19,'icon alias updates only submitted appearance');
    // Legacy ID lists are classified using current server metadata.
    $db->exec('CREATE TABLE levels(level_id INT PRIMARY KEY,length INT,demon INT,demon_difficulty INT,is_deleted INT)');
    $db->exec('INSERT INTO levels VALUES
        (1,3,1,3,0),(2,3,1,4,0),(3,3,1,0,0),(4,3,1,5,0),(5,3,1,6,0),
        (6,5,1,3,0),(7,5,1,4,0),(8,5,1,0,0),(9,5,1,5,0),(10,5,1,6,0),
        (11,3,1,3,1),(12,3,0,3,0),(13,3,1,7,0),(14,6,1,6,0)');
    $sync(['gameVersion'=>'21','demons'=>'50','dinfo'=>'1,1,2,3,4,5,6,7,8,9,10,11,12,13,14,999',
        'dinfow'=>'2','dinfog'=>'3']);
    partialCheck($row()['demon_info']==='1,1,2,1,1,1,1,1,1,2,2,3',
        'classify ten buckets, deduplicate IDs, skip deleted and ordinary levels, no fabricated demons');
    partialCheck((int)$row()['demons']===50,'client total stays independent of breakdown');
    $sync(['gameVersion'=>'21','stars'=>'1']);
    partialCheck($row()['demon_info']==='1,1,2,1,1,1,1,1,1,2,2,3','omitted list preserves previous breakdown');
    $sync(['gameVersion'=>'21','dinfo'=>'','dinfow'=>'4','dinfog'=>'2']);
    partialCheck($row()['demon_info']==='0,0,0,0,0,0,0,0,0,0,4,2','explicit empty list retains weekly and gauntlet totals');
    $sync(['gameVersion'=>'21','dinfo'=>'999']);
    partialCheck($row()['demon_info']==='0,0,0,0,0,0,0,0,0,0,0,0','unknown IDs never become wire counters');
    $sync(['gameVersion'=>'22','dinfo'=>'1,2,3']);
    partialCheck($row()['demon_info']==='1,2,3','modern raw format remains unchanged');
    echo "MUCHOCORE_PROFILE_PARTIAL_SYNC_OK\n";
} finally {
    $admin->exec('DROP DATABASE IF EXISTS '.$name);
}
