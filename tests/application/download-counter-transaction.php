<?php
declare(strict_types=1);

$root = dirname(__DIR__,2);
$compiled = in_array('--compiled',$argv,true);
require $root.($compiled?'/compat/php7/domain.php':'/vendor/autoload.php');

use MuchoCore\Level\LevelDownloadTracker;

function downloadCheck($ok, $label) {
    if (!$ok) throw new RuntimeException('FAIL '.$label);
    echo 'PASS '.$label.PHP_EOL;
}
$host=getenv('TEST_DB_HOST');
$port=getenv('TEST_DB_PORT')?:'3306';
$password=getenv('TEST_DB_ROOT_PASSWORD');
if ($host!=='127.0.0.1' || !ctype_digit($port) || !is_string($password) || $password==='') {
    throw new RuntimeException('Requires isolated loopback MariaDB.');
}
$dsn='mysql:host=127.0.0.1;port='.$port.';charset=utf8mb4';
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false];
$server=new PDO($dsn,'root',$password,$options);
$name='mc_download_test_'.bin2hex(random_bytes(6));
$server->exec('CREATE DATABASE '.$name);
try {
    $db=new PDO($dsn.';dbname='.$name,'root',$password,$options);
    $db->exec('CREATE TABLE levels(level_id BIGINT PRIMARY KEY, downloads INT NOT NULL DEFAULT 0, is_deleted TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB');
    $db->exec('INSERT INTO levels(level_id,is_deleted) VALUES(1,0),(2,1)');
    $migration=$root.'/database/migrations/20261007_001_level_download_dedup.php';
    if ($compiled) $migration=mucho7_compiled_include($migration);
    $install=require $migration;
    $install($db);
    $tracker=new LevelDownloadTracker($db);
    $ip='192.0.2.18';
    $count=static function() use ($db) { return (int)$db->query('SELECT downloads FROM levels WHERE level_id=1')->fetchColumn(); };
    $slots=static function() use ($db) { return (int)$db->query('SELECT COUNT(*) FROM mucho_level_downloads')->fetchColumn(); };
    downloadCheck(!$tracker->record(2,$ip)&&!$tracker->record(999,$ip)&&$slots()===0,'deleted and absent levels never claim slots');
    $db->beginTransaction();
    $db->exec('UPDATE levels SET downloads=55 WHERE level_id=1');
    $rejected=false;
    try {$tracker->record(1,$ip);} catch (RuntimeException $error) {$rejected=true;}
    downloadCheck($rejected&&$db->inTransaction()&&$count()===55&&$slots()===0,'caller transaction remains untouched');
    $db->rollBack();
    foreach ([PDO::ERRMODE_EXCEPTION,PDO::ERRMODE_SILENT] as $mode) {
        $db->exec("CREATE TRIGGER download_fixture_fault BEFORE UPDATE ON levels FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='isolated counter fault'");
        $db->setAttribute(PDO::ATTR_ERRMODE,$mode);
        $failed=false;
        try {$tracker->record(1,$ip);} catch (RuntimeException $error) {$failed=true;}
        $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        downloadCheck($failed&&!$db->inTransaction()&&$count()===0&&$slots()===0,'counter fault rolls back claimed slot, PDO mode '.$mode);
        $db->exec('DROP TRIGGER download_fixture_fault');
    }
    downloadCheck($tracker->record(1,$ip)&&$tracker->record(1,$ip)&&!$tracker->record(1,$ip)&&$count()===2&&$slots()===2,'recovery preserves exact two-slot limit');
    $db->exec('UPDATE mucho_level_downloads SET created_at=DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 8 DAY)');
    downloadCheck($tracker->record(1,$ip)&&$count()===3&&$slots()===1,'expired window reuses slots');
    echo "MUCHOCORE_DOWNLOAD_COUNTER_TRANSACTION_OK\n";
} finally {
    $server->exec('DROP DATABASE '.$name);
}
