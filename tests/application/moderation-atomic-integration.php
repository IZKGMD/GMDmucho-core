<?php
declare(strict_types=1);
require dirname(__DIR__,2) . (in_array('--compiled',$argv,true) ? '/compat/php7/domain.php' : '/vendor/autoload.php');
use MuchoCore\Account\AccountAuthenticator;
use MuchoCore\Cache\CacheInterface;
use MuchoCore\Moderation\ModerationRepository;
use MuchoCore\Moderation\ModerationService;
if (getenv('TEST_DB_HOST') !== '127.0.0.1' || !getenv('TEST_DB_ROOT_PASSWORD')) throw new RuntimeException('Local CI only');
$dsn = 'mysql:host=127.0.0.1;port=' . (getenv('TEST_DB_PORT') ?: '3306');
$pass = (string)getenv('TEST_DB_ROOT_PASSWORD');
$options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false];
$server = new PDO($dsn,'root',$pass,$options);
$name = 'mc_rating_' . bin2hex(random_bytes(5));
function ratingCheck(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo 'PASS ' . $label . PHP_EOL;
}
try {
    $server->exec('CREATE DATABASE '.$name);
    $db = new PDO($dsn.';dbname='.$name,'root',$pass,$options);
    $db->exec('CREATE TABLE roles(id INT PRIMARY KEY, code VARCHAR(32)) ENGINE=InnoDB');
    $db->exec("INSERT INTO roles VALUES (1,'user'),(2,'moderator'),(3,'owner')");
    $db->exec('CREATE TABLE accounts(account_id INT PRIMARY KEY,username VARCHAR(32),password_hash VARCHAR(255),gjp2_hash VARCHAR(255),role_id INT,is_active INT DEFAULT 1,is_banned INT DEFAULT 0) ENGINE=InnoDB');
    $db->exec('CREATE TABLE profiles(account_id INT PRIMARY KEY,user_id INT,creator_points INT DEFAULT 0) ENGINE=InnoDB');
    $q=$db->prepare('INSERT INTO accounts(account_id,username,password_hash,gjp2_hash,role_id) VALUES (?,?,?,?,?)');
    foreach ([1,2,3] as $id) {
        $q->execute([$id,'Fixture'.$id,password_hash('pass-'.$id,PASSWORD_DEFAULT),'',$id]);
        $db->exec('INSERT INTO profiles(account_id,user_id) VALUES ('.$id.','.$id.')');
    }
    $db->exec('CREATE TABLE levels(level_id INT PRIMARY KEY,account_id INT,is_deleted INT DEFAULT 0,stars INT DEFAULT 0,difficulty INT DEFAULT 0,demon INT DEFAULT 0,demon_difficulty INT DEFAULT 0,custom_difficulty INT DEFAULT 0,auto_level INT DEFAULT 0,featured INT DEFAULT 0,epic INT DEFAULT 0,coins_verified INT DEFAULT 0,requested_stars INT DEFAULT 5,updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
    $db->exec('INSERT INTO levels(level_id,account_id) VALUES (1,1),(2,1)');
    $db->exec('CREATE TABLE moderation_logs(id INT AUTO_INCREMENT PRIMARY KEY,moderator_account_id INT,level_id INT,action VARCHAR(64),details TEXT) ENGINE=InnoDB');
    $db->exec('CREATE TABLE moderation_suggestions(id INT AUTO_INCREMENT PRIMARY KEY,level_id INT,account_id INT,stars INT,feature_tier INT,coins_verified INT) ENGINE=InnoDB');
    $cache = new class implements CacheInterface {
        public function get(string $key): ?string {return null;}
        public function set(string $key,string $value,int $ttlSeconds): void {}
        public function delete(string $key): void {}
        public function deletePrefix(string $prefix): void {throw new RuntimeException('Cache offline');}
    };
    $repo = new ModerationRepository($db);
    $service = new ModerationService(new AccountAuthenticator($db),$repo,$cache);
    $scalar = static function(string $sql) use ($db): int {return (int)$db->query($sql)->fetchColumn();};
    $service->rateStars(3,'pass-3',1,5);
    ratingCheck($scalar('SELECT stars FROM levels WHERE level_id=1')===5 && $scalar('SELECT creator_points FROM profiles WHERE account_id=1')===1 && $scalar('SELECT COUNT(*) FROM moderation_logs')===1,'cache outage does not reverse committed rating');
    $db->exec("CREATE TRIGGER reject_log BEFORE INSERT ON moderation_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='audit fixture'");
    foreach ([PDO::ERRMODE_EXCEPTION,PDO::ERRMODE_SILENT] as $mode) {
        $db->setAttribute(PDO::ATTR_ERRMODE,$mode);
        $failed=false;
        try {$service->rateDemon(3,'pass-3',2,5);} catch (RuntimeException $error) {$failed=true;}
        ratingCheck($failed && !$db->inTransaction() && $scalar('SELECT stars FROM levels WHERE level_id=2')===0 && $scalar('SELECT creator_points FROM profiles WHERE account_id=1')===1,'failed audit rolls back rating and creator points');
        $failed=false;
        try {$service->suggestStars(2,'pass-2',2,6,1,0);} catch (RuntimeException $error) {$failed=true;}
        ratingCheck($failed && $scalar('SELECT COUNT(*) FROM moderation_suggestions')===0,'failed audit rolls back suggestion');
    }
    $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $db->exec('DROP TRIGGER reject_log');
    $service->rateDemon(3,'pass-3',2,5);
    ratingCheck($scalar('SELECT demon_difficulty FROM levels WHERE level_id=2')===6 && $scalar('SELECT creator_points FROM profiles WHERE account_id=1')===2 && $scalar('SELECT requested_stars FROM levels WHERE level_id=2')===0,'demon rating and creator points stay synchronized');
    $failed=false;
    try {$service->rateStars(2,'pass-2',2,7);} catch (RuntimeException $error) {$failed=true;}
    ratingCheck($failed && $scalar('SELECT stars FROM levels WHERE level_id=2')===10,'regular moderator cannot apply direct star rate');
    $service->suggestStars(2,'pass-2',2,7,1,0);
    ratingCheck($scalar('SELECT COUNT(*) FROM moderation_suggestions')===1 && $scalar('SELECT stars FROM levels WHERE level_id=2')===10,'regular moderator suggestion remains non-mutating');
    $controller = new \MuchoCore\Moderation\ModerationController($service);
    $call = static function (array $post, string $method = 'POST') use ($controller): string {
        return $controller->rateDifficulty(new \MuchoCore\Http\Request($method,'/rateGJLevel.php',[],$post,[]))->body;
    };
    $valid = ['accountID'=>'3','gjp'=>'pass-3','levelID'=>'1','rating'=>'2'];
    ratingCheck($call($valid)==='1','legacy direct difficulty returns success');
    ratingCheck($scalar('SELECT difficulty FROM levels WHERE level_id=1')===20 &&
        $scalar('SELECT stars FROM levels WHERE level_id=1')===5 &&
        $scalar('SELECT creator_points FROM profiles WHERE account_id=1')===2,
        'legacy difficulty preserves stars and creator points');
    ratingCheck($call(array_replace($valid,['rating'=>'6']))==='1' &&
        $scalar('SELECT demon FROM levels WHERE level_id=1')===1,'legacy demon flag');
    ratingCheck($call(array_replace($valid,['rating'=>'7']))==='1' &&
        $scalar('SELECT auto_level FROM levels WHERE level_id=1')===1 &&
        $scalar('SELECT demon FROM levels WHERE level_id=1')===0,'legacy auto flag');
    ratingCheck($call(array_replace($valid,['accountID'=>'2','gjp'=>'pass-2']))==='-1','ordinary moderator cannot directly change difficulty');
    ratingCheck($call(array_replace($valid,['rating'=>'99']))==='-1','invalid difficulty denied');
    ratingCheck($call(array_replace($valid,['levelID'=>'999']))==='-1','missing level denied');
    ratingCheck($call($valid,'GET')==='-1','non-POST mutation denied');
    ratingCheck($call(array_replace($valid,['gjp'=>'wrong']))==='-1','invalid credential denied');
    $db->exec("CREATE TRIGGER reject_log BEFORE INSERT ON moderation_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='audit fixture'");
    ratingCheck($call($valid)==='-1' && $scalar('SELECT auto_level FROM levels WHERE level_id=1')===1,
        'legacy difficulty rolls back on audit failure');
    echo "MUCHOCORE_MODERATION_ATOMIC_OK\n";
} finally {
    $server->exec('DROP DATABASE IF EXISTS '.$name);
}
