<?php
declare(strict_types=1);
require dirname(__DIR__,2).(in_array('--compiled',$argv,true)?'/compat/php7/core':'').'/src/User/ProfileScoreObservation.php';
use MuchoCore\User\ProfileScoreObservation as Observation;
function contextCheck(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo 'PASS '.$label.PHP_EOL;
}
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE levels(level_id INTEGER PRIMARY KEY,stars INTEGER,length INTEGER,is_deleted INTEGER)');
$db->exec('CREATE TABLE mucho_level_scores(score_id INTEGER PRIMARY KEY,account_id INTEGER,level_id INTEGER,is_daily INTEGER,percent INTEGER,updated_at INTEGER)');
$db->exec('CREATE TABLE mucho_platformer_scores(score_id INTEGER PRIMARY KEY,account_id INTEGER,level_id INTEGER,time_ms INTEGER,updated_at INTEGER)');
$db->exec('CREATE TABLE mucho_score_integrity_events(score_id INTEGER,score_type TEXT,status TEXT,risk_score INTEGER,PRIMARY KEY(score_type,score_id))');
$db->exec('INSERT INTO levels VALUES(1,10,3,0),(2,5,3,0),(3,7,5,0),(4,9,3,1),(5,0,3,0),(6,3,3,0)');
$db->exec('INSERT INTO mucho_level_scores VALUES
 (1,1,1,0,100,9500),(2,1,1,1,100,9600),(3,1,2,0,99,9700),
 (4,1,4,0,100,9700),(5,2,2,0,100,9700),(6,1,2,0,100,9399),
 (7,1,5,0,100,9800),(8,1,6,0,100,10001),(9,1,3,0,100,9800)');
$db->exec('INSERT INTO mucho_platformer_scores VALUES
 (1,1,3,1500,9700),(2,1,2,1000,9700),(3,1,3,0,9700)');
$db->exec("INSERT INTO mucho_score_integrity_events VALUES
 (1,'regular','trusted',0),(2,'regular_daily','quarantined',95),(1,'platformer','suspicious',80)");
$r=Observation::completionContext($db,1,10000);
contextCheck($r['available'] && $r['complete_sample'],'available evidence');
contextCheck($r['classic_records']===2 && $r['timely_records']===1 && $r['platformer_records']===1,'mode, owner, completion and time filters');
contextCheck($r['distinct_rated_levels']===2 && $r['current_rated_stars']===17,'deduplicate timely replay and label current stars');
contextCheck($r['flagged_records']===2 && $r['unassessed_records']===1,'integrity evidence separated');
contextCheck(!$r['proof_of_progress'],'evidence is never proof of progress');
$r=Observation::completionContext($db,99,10000);
contextCheck($r['available'] && $r['classic_records']===0 && !$r['proof_of_progress'],'empty context is not cheating evidence');
$db->beginTransaction();
$q=$db->prepare('INSERT INTO mucho_level_scores VALUES(?,1,1,0,100,9900)');
for($i=100;$i<610;$i++) $q->execute([$i]);
$db->commit();
$r=Observation::completionContext($db,1,10000);
contextCheck(!$r['complete_sample'] && $r['classic_records']+$r['timely_records']===500,'bounded sample marks truncation');
$db->exec('DROP TABLE mucho_score_integrity_events');
$r=Observation::completionContext($db,1,10000);
contextCheck(!$r['available'] && !isset($r['classic_records']),'missing schema is not zero evidence');
echo "MUCHOCORE_PROFILE_COMPLETION_CONTEXT_OK\n";
