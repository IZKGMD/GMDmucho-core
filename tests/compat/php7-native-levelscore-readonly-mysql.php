<?php
/**
 * Native 2.209 level scores: read-only requests omit percent.
 * Run on modern PHP8 or the compiled PHP7 runtime, with a disposable
 * 127.0.0.1 MariaDB. This file uses PHP7-compatible syntax throughout.
 */
declare(strict_types=1);
$root=dirname(__DIR__,2);
if(getenv('MUCHO_SCORE_TEST_COMPILED')==='1'){
    require_once $root.'/compat/php7/domain.php';
}else{
    require_once $root.'/vendor/autoload.php';
}
$host=getenv('TEST_DB_HOST');
$password=getenv('TEST_DB_ROOT_PASSWORD');
$port=getenv('TEST_DB_PORT')?:'3306';
if($host!=='127.0.0.1'||!is_string($password)||$password===''||!ctype_digit((string)$port)){
    throw new RuntimeException('Score read-only test requires isolated MariaDB');
}
function scoreReadCheck($ok,$reason){
    if(!$ok)throw new RuntimeException('GD 2.209 score read-only: '.$reason);
}
$connect=function($name)use($host,$password,$port){
    return new PDO('mysql:host='.$host.';port='.$port.
        ($name?';dbname='.$name:'').';charset=utf8mb4','root',$password,
        array(PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
              PDO::ATTR_EMULATE_PREPARES=>false,
              PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC));
};
$dbName='mc_score_read_'.bin2hex(random_bytes(5));
$admin=$connect(null);
try{
    $admin->exec('CREATE DATABASE '.$dbName.' CHARACTER SET utf8mb4');
    $db=$connect($dbName);
    $db->exec('CREATE TABLE accounts(
        account_id INT PRIMARY KEY,username VARCHAR(40),
        password_hash VARCHAR(255),gjp2_hash VARCHAR(255),
        is_active TINYINT NOT NULL DEFAULT 1,
        is_banned TINYINT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB');
    $db->exec('CREATE TABLE profiles(
        user_id INT PRIMARY KEY,account_id INT UNIQUE,
        cube INT,color1 INT,color2 INT,color3 INT,
        icon_type INT,special INT
    ) ENGINE=InnoDB');
    $db->exec('CREATE TABLE levels(level_id INT PRIMARY KEY,is_deleted TINYINT,length INT NOT NULL DEFAULT 5)');
    $db->exec('INSERT INTO levels VALUES(77,0,5)');
    $db->exec('CREATE TABLE friends(account_id INT,friend_account_id INT)');
    $db->exec('INSERT INTO friends VALUES(1,2)');
    $db->exec('CREATE TABLE mucho_level_scores(
        score_id INT AUTO_INCREMENT PRIMARY KEY,
        account_id INT,level_id INT,is_daily TINYINT,daily_id INT,
        percent INT,coins INT,attempts INT,clicks INT,play_time INT,
        progresses TEXT,created_at INT,updated_at INT,
        UNIQUE KEY uq_mucho_level_score_account_level_daily(account_id,level_id,is_daily)
    ) ENGINE=InnoDB');
    $db->exec('CREATE TABLE mucho_score_integrity_events(
        id INT AUTO_INCREMENT UNIQUE,score_type VARCHAR(32),score_id INT,
        account_id INT,level_id INT,risk_score INT,
        status VARCHAR(32),reasons TEXT,metrics TEXT,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY(score_type,score_id)
    ) ENGINE=InnoDB');
    $db->exec('CREATE TABLE mucho_platformer_scores (
        score_id INT AUTO_INCREMENT PRIMARY KEY,
        account_id INT NOT NULL,
        level_id INT NOT NULL,
        time_ms INT NOT NULL,
        points INT NOT NULL,
        created_at INT NOT NULL,
        updated_at INT NOT NULL,
        UNIQUE KEY uq_platformer_account_level(account_id,level_id)
    ) ENGINE=InnoDB');
    foreach(array(1=>'Alice',2=>'Bob',3=>'Cara',4=>'Zero') as $id=>$name){
        $s=$db->prepare('INSERT INTO accounts(
            account_id,username,password_hash,gjp2_hash
        ) VALUES(:id,:name,:password,:gjp)');
        $s->execute(array('id'=>$id,'name'=>$name,
            'password'=>password_hash('pw'.$id,PASSWORD_DEFAULT),
            'gjp'=>password_hash('gjp'.$id,PASSWORD_DEFAULT)));
        $db->prepare('INSERT INTO profiles VALUES(?,?,?,?,?,?,?,?)')->execute(
            array(1000+$id,$id,5,12,13,14,2,1)
        );
    }
    $now=time();
    $insert=$db->prepare('INSERT INTO mucho_level_scores (
        account_id,level_id,is_daily,daily_id,percent,coins,attempts,clicks,
        play_time,progresses,created_at,updated_at
    ) VALUES (?,?,0,0,?,?,2,4000,90,?, ?, ?)');
    foreach(array(1=>75,2=>90,3=>85) as $id=>$percent){
        $insert->execute(array($id,77,$percent,1,'', $now-20,$now-$id));
    }

    // Exercise the real upgrade twice on an existing legacy row.
    $legacyId=(int)$db->query('SELECT score_id FROM mucho_level_scores WHERE account_id=1')->fetchColumn();
    $migration = require $root . (getenv('MUCHO_SCORE_TEST_COMPILED')==='1' ? '/compat/php7/core/database/migrations/20261202_001_timely_score_identity.php' : '/database/migrations/20261202_001_timely_score_identity.php');
    $migration($db);
    $migration($db);
    scoreReadCheck((int)$db->query('SELECT score_id FROM mucho_level_scores WHERE account_id=1')->fetchColumn()===$legacyId,
        'timely migration preserves existing score identities');
    $_ENV['MUCHO_ANTICHEAT_QUARANTINE']='0';
    $controller=new \MuchoCore\Score\LevelScoreController(
        $db,new \MuchoCore\Account\AccountAuthenticator($db)
    );
    $req=function($actor,$extra=array()) {
        return new \MuchoCore\Http\Request('POST',
            '/database/getGJLevelScores211.php',array(),
            array_merge(array(
                'accountID'=>(string)$actor,
                'gjp2'=>'pw'.$actor,
                'levelID'=>'77',
                'gameVersion'=>'22',
                'binaryVersion'=>'51',
            ),$extra),array());
    };
    $before=(int)$db->query('SELECT COUNT(*) FROM mucho_level_scores')->fetchColumn();
    $last=(int)$db->query('SELECT updated_at FROM mucho_level_scores WHERE account_id=1')->fetchColumn();
    $read=$controller->regular($req(1))->body;
    scoreReadCheck(strpos($read,'1:Bob:')!==false&&strpos($read,'1:Alice:')!==false,
        'no-percent query returns existing friends leaderboard');
    scoreReadCheck(strpos($read,'1:Cara:')===false,
        'omitted type selects friends, not global leaderboard');
    scoreReadCheck((int)$db->query('SELECT COUNT(*) FROM mucho_level_scores')->fetchColumn()===$before,
        'reading scores never inserts a fake 0 percent');
    scoreReadCheck((int)$db->query('SELECT updated_at FROM mucho_level_scores WHERE account_id=1')->fetchColumn()===$last,
        'read-only access leaves timestamps untouched');
    $empty=$controller->regular($req(4))->body;
    scoreReadCheck($empty==='',
        'player without stored score receives empty friends leaderboard');
    scoreReadCheck((int)$db->query('SELECT COUNT(*) FROM mucho_level_scores WHERE account_id=4')->fetchColumn()===0,
        'no auto-submission for new account');

    foreach(array('', 'x', '-1', '101', '5.5') as $invalid){
        scoreReadCheck($controller->regular($req(4,array('percent'=>$invalid)))->body==='-1',
            'malformed explicit percent must fail closed: '.$invalid);
    }
    scoreReadCheck((int)$db->query('SELECT COUNT(*) FROM mucho_level_scores WHERE account_id=4')->fetchColumn()===0,
        'invalid data never writes a score');
    scoreReadCheck($controller->regular($req(4,array('gjp2'=>'wrong')))->body==='-1',
        'read-only scoreboard still requires valid authentication');

    // Distinguish omitted optional parameters from malformed explicit values.
    foreach(array(
        array('type'=>'not-a-number'),
        array('type'=>'-1'),
        array('s10'=>'not-a-daily'),
        array('s10'=>'-10'),
    ) as $malformed){
        scoreReadCheck($controller->regular($req(4,$malformed))->body==='-1',
            'malformed leaderboard selector/timely ID rejected');
    }
    scoreReadCheck((int)$db->query('SELECT COUNT(*) FROM mucho_level_scores WHERE account_id=4')->fetchColumn()===0,
        'malformed selector/timely ID never creates a score');

    $posted=$controller->regular($req(4,array('type'=>'1','percent'=>'0')))->body;
    scoreReadCheck($posted!=='' && $posted!=='-1',
        'explicit percent zero still submits and returns leaderboard');
    scoreReadCheck((int)$db->query('SELECT COUNT(*) FROM mucho_level_scores WHERE account_id=4 AND percent=0')->fetchColumn()===1,
        'explicit zero persisted exactly once');
    scoreReadCheck((int)$db->query('SELECT COUNT(*) FROM mucho_level_scores')->fetchColumn()===$before+1,
        'exactly one new score created');
    // A real failed write must not be mistaken for an unchanged best score.
    $beforeScore = $db->query('SELECT * FROM mucho_level_scores WHERE account_id=4 AND is_daily=0')->fetch();
    $beforeVerdict = $db->query("SELECT * FROM mucho_score_integrity_events WHERE score_type='regular' AND score_id=".(int)$beforeScore['score_id'])->fetch();
    scoreReadCheck(is_array($beforeVerdict),'initial record has an integrity verdict');
    foreach(array(
        array('BEFORE UPDATE ON mucho_level_scores', '0', true, 'score update'),
        array('BEFORE INSERT ON mucho_score_integrity_events', '1', true, 'quarantine verdict'),
        array('BEFORE INSERT ON mucho_score_integrity_events', '0', false, 'observation verdict')
    ) as $fixture){
        $_ENV['MUCHO_ANTICHEAT_QUARANTINE']=$fixture[1];
        $db->exec("CREATE TRIGGER score_write_failure ".$fixture[0].
            " FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture failure'");
        $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_SILENT);
        try{
            $response=$controller->regular($req(4,array('type'=>'1','percent'=>'50')))->body;
        }finally{
            $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
            $db->exec('DROP TRIGGER score_write_failure');
        }
        scoreReadCheck(!$db->inTransaction(),'transaction closed after '.$fixture[3]);
        $row=$db->query('SELECT * FROM mucho_level_scores WHERE account_id=4 AND is_daily=0')->fetch();
        $verdict=$db->query("SELECT * FROM mucho_score_integrity_events WHERE score_type='regular' AND score_id=".(int)$beforeScore['score_id'])->fetch();
        if($fixture[2]){
            scoreReadCheck($response==='-1' && $row===$beforeScore && $verdict===$beforeVerdict,
                'failed '.$fixture[3].' preserves record and verdict');
        }else{
            scoreReadCheck($response!=='-1' && (int)$row['percent']===50 && $verdict===$beforeVerdict,
                'observation mode keeps gameplay available when telemetry fails');
        }
    }
    $_ENV['MUCHO_ANTICHEAT_QUARANTINE']='0';
    $db->beginTransaction();
    $called=false;
    $rejected=false;
    try{
        \MuchoCore\Score\ScoreIntegrity::persist($db,function()use(&$called){$called=true;return null;},
            'regular',4,77,array());
    }catch(RuntimeException $error){$rejected=true;}
    scoreReadCheck($rejected && !$called && $db->inTransaction(),'caller transaction stays untouched');
    $db->rollBack();

    // Old clients may omit optional telemetry; record that uncertainty.
    $_ENV['MUCHO_ANTICHEAT_QUARANTINE']='1';
    $legacy=$controller->regular($req(4,array('type'=>'1','percent'=>'100','gameVersion'=>'20','binaryVersion'=>'24')))->body;
    $event=$db->query("SELECT status,risk_score,metrics FROM mucho_score_integrity_events WHERE score_type='regular' AND score_id=".(int)$beforeScore['score_id'])->fetch();
    scoreReadCheck(strpos($legacy,'1:Zero:')!==false && $event['status']==='unassessed'
        && (int)$event['risk_score']===0 && count(json_decode($event['metrics'],true)['missing_fields'])===4,
        'legacy score with absent telemetry is unassessed, not quarantined');
    foreach(array(array('bad'),str_repeat('A',133337)) as $badTrace){
        scoreReadCheck($controller->regular($req(4,array('type'=>'1','percent'=>'100','s6'=>$badTrace)))->body==='-1',
            'invalid trace cannot be accepted as an absent trace');
    }
    $_ENV['MUCHO_ANTICHEAT_QUARANTINE']='0';

    // Repeated rotations must not inherit another rotation's result.
    foreach(array(array(11,95),array(100012,20),array(200013,40)) as $rotation){
        $body=$controller->regular($req(1,array('type'=>'1','s10'=>(string)$rotation[0],'percent'=>(string)$rotation[1])))->body;
        scoreReadCheck(strpos($body,':3:'.$rotation[1].':')!==false && substr_count($body,'1:Alice:')===1,
            'independent score for rotation '.$rotation[0]);
    }
    scoreReadCheck((int)$db->query('SELECT COUNT(*) FROM mucho_level_scores WHERE account_id=1 AND is_daily=1')->fetchColumn()===3,
        'one account can have three independent rotation records');
    $body=$controller->regular($req(1,array('type'=>'1','s10'=>'100012')))->body;
    scoreReadCheck(strpos($body,':3:20:')!==false && strpos($body,':3:95:')===false,
        'read-only weekly table cannot return a prior daily result');
    $body=$controller->regular($req(1,array('type'=>'1','s10'=>'999')))->body;
    scoreReadCheck($body==='', 'unknown rotation has no inherited scores');
    $body=$controller->regular($req(1,array('type'=>'1','s10'=>'0')))->body;
    scoreReadCheck(strpos($body,':3:75:')!==false && strpos($body,':3:95:')===false,
        'ordinary leaderboard remains isolated from rotations');
    // GD 2.209 platformer leaderboard uses the same client credentials.
    // Bad numeric identities and selectors MUST NOT be cast to valid values.
    $plat = new \MuchoCore\Score\PlatformerScoreController(
        $db,new \MuchoCore\Account\AccountAuthenticator($db)
    );
    $platReq=function($extra=array()) {
        return new \MuchoCore\Http\Request('POST',
            '/database/getGJLevelScoresPlat.php',array(),
            array_merge(array(
                'accountID'=>'1',
                'gjp2'=>'pw1',
                'levelID'=>'77',
                'gameVersion'=>'22',
                'binaryVersion'=>'51',
            ),$extra),array());
    };
    $initial=$plat->handle($platReq(array('type'=>'1')))->body;
    scoreReadCheck($initial==='', 'platformer read-only fetch with no scores');
    foreach(array(
        array('accountID'=>'1junk','time'=>'300','points'=>'5'),
        array('levelID'=>'77junk','time'=>'300','points'=>'5'),
        array('mode'=>'not-a-number','time'=>'300','points'=>'5'),
        array('type'=>'not-a-number','time'=>'300','points'=>'5'),
        array('time'=>'not-a-number','points'=>'5'),
        array('time'=>'-5','points'=>'5'),
        array('time'=>'300','points'=>'not-a-number'),
        array('time'=>'300','points'=>'-5'),
    ) as $malformed){
        scoreReadCheck($plat->handle($platReq($malformed))->body==='-1',
            'malformed platformer numeric request rejected');
    }
    scoreReadCheck((int)$db->query('SELECT COUNT(*) FROM mucho_platformer_scores')->fetchColumn()===0,
        'invalid platformer data never writes a score');

    $created=$plat->handle($platReq(array('type'=>'1','time'=>'300','points'=>'5')))->body;
    scoreReadCheck(strpos($created,'1:Alice:')!==false && strpos($created,':3:300:')!==false,
        'valid platformer score is stored and serialized');
    scoreReadCheck(strpos($created,':14:2:15:14:')!==false,
        'platformer leaderboard preserves icon type and color3 field positions');
    scoreReadCheck((int)$db->query('SELECT COUNT(*) FROM mucho_platformer_scores')->fetchColumn()===1,
        'valid platformer score creates exactly one entry');
    $improved=$plat->handle($platReq(array('type'=>'1','time'=>'200','points'=>'8')))->body;
    scoreReadCheck(strpos($improved,':3:200:')!==false,
        'faster platformer completion atomically updates best time');

    // Independent time/point records must be monotonic regardless of tab.
    $db->exec('UPDATE mucho_platformer_scores SET updated_at=123 WHERE account_id=1');
    $plat->handle($platReq(array('type'=>'1','mode'=>'1','time'=>'5000','points'=>'20')));
    $best=$db->query('SELECT time_ms,points,updated_at,score_id FROM mucho_platformer_scores')->fetch();
    scoreReadCheck((int)$best['time_ms']===200 && (int)$best['points']===20 && (int)$best['updated_at']>123,
        'higher points cannot overwrite best time');
    $integrity=$db->query("SELECT risk_score,status FROM mucho_score_integrity_events WHERE score_type='platformer' AND score_id=".(int)$best['score_id'])->fetch();
    scoreReadCheck((int)$integrity['risk_score']>=70 && $integrity['status']==='suspicious',
        'lower-risk points run cannot clear retained flagged time');
    $plat->handle($platReq(array('type'=>'1','mode'=>'0','time'=>'150','points'=>'1')));
    $best=$db->query('SELECT time_ms,points FROM mucho_platformer_scores')->fetch();
    scoreReadCheck((int)$best['time_ms']===150 && (int)$best['points']===20,
        'faster time cannot overwrite maximum points');
    $db->exec('UPDATE mucho_platformer_scores SET updated_at=123 WHERE account_id=1');
    $plat->handle($platReq(array('type'=>'1','mode'=>'1','time'=>'6000','points'=>'2')));
    $best=$db->query('SELECT time_ms,points,updated_at FROM mucho_platformer_scores')->fetch();
    scoreReadCheck((int)$best['time_ms']===150 && (int)$best['points']===20 && (int)$best['updated_at']===123,
        'worse run cannot alter either record or timestamp');
    $timeBoard=$plat->handle($platReq(array('type'=>'1','mode'=>'0')))->body;
    $pointBoard=$plat->handle($platReq(array('type'=>'1','mode'=>'1')))->body;
    scoreReadCheck(strpos($timeBoard,':3:150:')!==false && strpos($pointBoard,':3:20:')!==false,
        'both leaderboard modes return their independent personal best');
    $_ENV['MUCHO_ANTICHEAT_QUARANTINE']='1';
    scoreReadCheck($plat->handle($platReq(array('type'=>'1','mode'=>'0')))->body==='',
        'retained suspicious result remains hidden when quarantine is enabled');
    require $root.(getenv('MUCHO_SCORE_TEST_COMPILED')==='1'?'/compat/php7/core':'').'/public/admin/pages/profile-score-review.php';
    $event=$db->query("SELECT * FROM mucho_score_integrity_events WHERE score_type='platformer'")->fetch();
    $review=array('event_id'=>(string)$event['id'],'evidence_version'=>muchoScoreReviewVersion($event),'review_note'=>'Reviewed fixture');
    $failed=false;
    try{muchoReleaseReviewedScore($db,$review,function(){throw new RuntimeException('audit unavailable');});}
    catch(RuntimeException $error){$failed=true;}
    scoreReadCheck($failed&&!$db->inTransaction()&&$db->query("SELECT status FROM mucho_score_integrity_events WHERE id=".(int)$event['id'])->fetchColumn()===$event['status'],
        'failed audit rolls back release');
    $stale=$review;$stale['evidence_version']=str_repeat('0',64);$failed=false;
    try{muchoReleaseReviewedScore($db,$stale,function(){throw new LogicException('unexpected audit');});}
    catch(RuntimeException $error){$failed=true;}
    scoreReadCheck($failed&&!$db->inTransaction(),'stale evidence rejected');
    $db->exec('CREATE TABLE review_audit_fixture(event_id INT PRIMARY KEY,note VARCHAR(120)) ENGINE=InnoDB');
    $audit=function($id,$details)use($db){$db->prepare('INSERT INTO review_audit_fixture VALUES(?,?)')->execute(array($id,$details['note']));};
    scoreReadCheck(muchoReleaseReviewedScore($db,$review,$audit)===1,'authorized record release');
    $after=$db->query("SELECT * FROM mucho_score_integrity_events WHERE id=".(int)$event['id'])->fetch();
    scoreReadCheck($after['status']==='trusted' && $after['risk_score']===$event['risk_score'] && $after['reasons']===$event['reasons']
        && (int)$db->query('SELECT COUNT(*) FROM review_audit_fixture')->fetchColumn()===1,
        'review preserves evidence and records audit');
    scoreReadCheck(strpos($plat->handle($platReq(array('type'=>'1','mode'=>'0')))->body,'1:Alice:')!==false,
        'reviewed score returns to leaderboard');
    $failed=false;
    try{muchoReleaseReviewedScore($db,$review,$audit);}catch(RuntimeException $error){$failed=true;}
    scoreReadCheck($failed&&!$db->inTransaction(),'duplicate release rejected');
    $_ENV['MUCHO_ANTICHEAT_QUARANTINE']='0';

    // Compare the actual native date field under a deliberately non-UTC TZ.
    $db->exec('UPDATE mucho_platformer_scores SET updated_at=1700000000 WHERE account_id=1');
    $oldTZ=date_default_timezone_get();
    date_default_timezone_set('Pacific/Honolulu');
    try{
        $legacy=$plat->handle($platReq(array('type'=>'1','binaryVersion'=>'50')))->body;
        scoreReadCheck(strpos($legacy,':42:14/11/2023 22.13')!==false,
            'older platformer clients still receive a UTC date');
        $native=$platReq(array('type'=>'1'));
        if(getenv('MUCHO_SCORE_TEST_COMPILED')==='1'){
            scoreReadCheck(strpos($plat->handle($native)->body,':42:14/11/2023 22.13')!==false,
                'compiled PHP7 still sends a UTC date');
        }else{
            $storedTime=time()-4*3600-60;
            $db->prepare('UPDATE mucho_platformer_scores SET updated_at=? WHERE account_id=1')
                ->execute(array($storedTime));
            scoreReadCheck(strpos($plat->handle($native)->body,':42:4 hours')!==false,
                'the 2.209 platformer leaderboard receives a relative age');
            scoreReadCheck((int)$db->query('SELECT updated_at FROM mucho_platformer_scores WHERE account_id=1')
                ->fetchColumn()===$storedTime, 'reading a relative age leaves the stored timestamp untouched');
        }
    }finally{
        date_default_timezone_set($oldTZ);
    }
    scoreReadCheck((int)$db->query('SELECT COUNT(*) FROM mucho_platformer_scores')->fetchColumn()===1,
        'platformer fetch never creates a second score');

    $db->exec('UPDATE profiles SET icon_type=NULL WHERE account_id=2');
    $db->prepare('INSERT INTO mucho_platformer_scores
        (account_id,level_id,time_ms,points,created_at,updated_at)
        VALUES (2,77,350,4,?,?)')->execute(array(time(),time()));
    $fallback=$plat->handle($platReq(array('type'=>'1','mode'=>'0')))->body;
    scoreReadCheck(strpos($fallback,'1:Bob:2:1002:9:5:10:12:11:13:14:0:15:14:16:2:3:350:')!==false,
        'missing platformer icon type defaults to zero without shifting color3');

    echo "MUCHOCORE_GD2209_SCORE_READONLY_MYSQL_OK\n";
}finally{
    $admin->exec('DROP DATABASE IF EXISTS '.$dbName);
}
