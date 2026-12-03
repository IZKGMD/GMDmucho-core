<?php
declare(strict_types=1);
$project=dirname(__DIR__,2);
$compiled=in_array('--compiled',$argv,true);
if ($compiled) require $project.'/compat/php7/domain.php';
else require $project.'/vendor/autoload.php';
$root=$project.($compiled?'/compat/php7/core':'');
require $root.'/public/admin/pages/profile-score-review.php';
function canPermission($key){return ($key==='security.view' && $GLOBALS['allowed']) || ($key==='players.manage' && !empty($GLOBALS['release']));}
function csrf(){return 'fixture-csrf';}
function canAdminPage($key){return $key==='players' && $GLOBALS['players'];}
function adminIsPlain(){return false;}
function h($value){return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function renderReview(PDO $db,array $input): string {
    ob_start();muchoRenderProfileScoreReview($db,$input);return (string)ob_get_clean();
}
function reviewCheck(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo 'PASS '.$label.PHP_EOL;
}
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->sqliteCreateFunction('UNIX_TIMESTAMP',static function($value){return strtotime($value.' UTC');},1);
$GLOBALS['allowed']=false;$GLOBALS['players']=false;
reviewCheck(renderReview($db,['review_account'=>'1'])==='','permission guard before rendering');
$GLOBALS['allowed']=true;
$html=renderReview($db,['review_account'=>['1']]);
reviewCheck(str_contains($html,'valid positive account ID') && str_contains($html,'Score flags unavailable'),'invalid input and missing schema');
$db->exec('CREATE TABLE accounts(account_id INTEGER PRIMARY KEY,username TEXT)');
$db->exec("INSERT INTO accounts VALUES (1,'<script>test</script>')");
$db->exec('CREATE TABLE mucho_score_integrity_events(id INTEGER PRIMARY KEY,account_id INTEGER,level_id INTEGER,score_type TEXT,status TEXT,risk_score INTEGER,updated_at TEXT,reasons TEXT,score_id INTEGER,metrics TEXT)');
$db->exec("INSERT INTO mucho_score_integrity_events VALUES(1,1,7,'regular','suspicious',90,'2026-01-01','[\"manual_fixture\",\"<script>reason</script>\"]',7,'{}')");
$db->exec('CREATE TABLE mucho_profile_score_observations(account_id INTEGER,sequence_no INTEGER,observed_at TEXT,kind TEXT,previous_stats TEXT,submitted_stats TEXT)');
$q=$db->prepare('INSERT INTO mucho_profile_score_observations VALUES(1,?,?,?,?,?)');
$q->execute([1,gmdate('Y-m-d H:i:s',time()-100),'growth','{"stars":0}','{"stars":100}']);
$q->execute([2,gmdate('Y-m-d H:i:s',time()-10),'growth','{"stars":100}','{"stars":1500}']);
$html=renderReview($db,['review_account'=>'1']);
reviewCheck(str_contains($html,'90 / 100')&&str_contains($html,'manual_fixture')&&str_contains($html,'&lt;script&gt;reason&lt;/script&gt;'),'escaped risk and reason evidence');
reviewCheck(str_contains($html,'Manual review suggested')&&str_contains($html,'Stars: 100 → 1500'),'history and signal');
reviewCheck(str_contains($html,'&lt;script&gt;test&lt;/script&gt;')&&!str_contains($html,'<script>test</script>'),'escaped username');
reviewCheck(str_contains($html,'Completion evidence unavailable')&&str_contains($html,'Flagged level scores'),'unavailable evidence and candidates');
reviewCheck(!str_contains($html,'Open player management')&&!str_contains($html,'method="post"'),'read-only security permission');
$GLOBALS['players']=true;
reviewCheck(str_contains(renderReview($db,['review_account'=>'1']),'Open player management'),'permission-aware management link');
reviewCheck(str_contains(renderReview($db,['review_account'=>'2']),'Account not found'),'unknown account');
$GLOBALS['release']=true;
$html=renderReview($db,['review_account'=>'1']);
reviewCheck(str_contains($html,'score-review-release')&&str_contains($html,'fixture-csrf')
    &&str_contains($html,'evidence_version'),'authorized release form');

$db->exec('CREATE TABLE review_audit_fixture(event_id INTEGER PRIMARY KEY,details TEXT)');
$event=$db->query('SELECT * FROM mucho_score_integrity_events WHERE id=1')->fetch(PDO::FETCH_ASSOC);
$review=['event_id'=>'1','evidence_version'=>muchoScoreReviewVersion($event),'review_note'=>'Reviewed manually'];
$failed=false;
try{muchoReleaseReviewedScore($db,$review,static function(){throw new RuntimeException('audit unavailable');});}
catch(RuntimeException $error){$failed=true;}
reviewCheck($failed&&!$db->inTransaction()
    &&$db->query('SELECT status FROM mucho_score_integrity_events WHERE id=1')->fetchColumn()==='suspicious',
    'failed audit rolls back release');
$stale=$review;$stale['evidence_version']=str_repeat('0',64);$failed=false;
try{muchoReleaseReviewedScore($db,$stale,static function(){throw new LogicException('unexpected audit');});}
catch(RuntimeException $error){$failed=true;}
reviewCheck($failed&&!$db->inTransaction(),'stale evidence rejected');
$audit=static function($id,$details)use($db){
    $q=$db->prepare('INSERT INTO review_audit_fixture VALUES(?,?)');
    $q->execute([$id,json_encode($details)]);
};
reviewCheck(muchoReleaseReviewedScore($db,$review,$audit)===1,'authorized record release');
$after=$db->query('SELECT * FROM mucho_score_integrity_events WHERE id=1')->fetch(PDO::FETCH_ASSOC);
reviewCheck($after['status']==='trusted' && $after['risk_score']===$event['risk_score']
    && $after['reasons']===$event['reasons']
    && (int)$db->query('SELECT COUNT(*) FROM review_audit_fixture')->fetchColumn()===1,
    'review preserves evidence and records audit');
$failed=false;
try{muchoReleaseReviewedScore($db,$review,$audit);}catch(RuntimeException $error){$failed=true;}
reviewCheck($failed&&!$db->inTransaction(),'duplicate release rejected');
echo "MUCHOCORE_ADMIN_PROFILE_SCORE_REVIEW_OK\n";
