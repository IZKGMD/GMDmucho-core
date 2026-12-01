<?php
declare(strict_types=1);

/**
 * Bounded local-only concurrency benchmark. No HTTP, production credentials,
 * configurable remote targets or application data. PHP 7.0 syntax.
 */
use MuchoCore\Security\RateLimiter;
use MuchoCore\Security\AbusePenaltyStore;
use MuchoCore\Security\DatabaseRateLimiter;
use MuchoCore\Security\DatabasePenaltyStore;

$root=dirname(__DIR__,2);
$compiled=in_array('--compiled',$argv,true);
$mysql=in_array('--mysql',$argv,true);
if ($compiled) require $root.'/compat/php7/domain.php';
else foreach (['Database/Migration','Security/RateLimitBackend','Security/PenaltyStoreBackend',
    'Security/RateLimiter','Security/AbusePenaltyStore','Security/DatabaseRateLimiter',
    'Security/DatabasePenaltyStore'] as $name) require $root.'/src/'.$name.'.php';

const MP_WORKERS=4;
const MP_ITERATIONS=100;
const MP_LIMIT=137;
const MP_WINDOW=300;

function mpCheck($condition,$message) {
    if (!$condition) throw new RuntimeException($message);
}
function mpConnect($database='') {
    $host=getenv('TEST_DB_HOST');
    $port=getenv('TEST_DB_PORT') ?: '3306';
    $password=getenv('TEST_DB_ROOT_PASSWORD');
    mpCheck($host==='127.0.0.1' && ctype_digit($port) && (int)$port>0 &&
        (int)$port<=65535 && is_string($password) && $password!=='','Requires isolated loopback MariaDB.');
    mpCheck($database==='' || preg_match('/^mc_guard_load_[a-f0-9]{12}$/D',$database)===1,'Invalid fixture database.');
    return new PDO('mysql:host=127.0.0.1;port='.$port.';charset=utf8mb4'.($database!==''?';dbname='.$database:''),
        'root',$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
}
function mpWait($predicate,$seconds,$message) {
    $until=microtime(true)+$seconds;
    do {
        clearstatcache();
        if ($predicate()) return;
        usleep(10000);
    } while (microtime(true)<$until);
    throw new RuntimeException($message);
}
function mpRemove($dir) {
    if (!is_dir($dir)) return;
    foreach (new FilesystemIterator($dir,FilesystemIterator::SKIP_DOTS) as $entry) {
        if ($entry->isDir()&&!$entry->isLink()) mpRemove($entry->getPathname());
        else unlink($entry->getPathname());
    }
    rmdir($dir);
}
if (isset($argv[1]) && $argv[1]==='--worker') {
    $dir=$argv[2]??'';
    $database=$argv[3]??'';
    $id=(int)($argv[4]??-1);
    mpCheck(dirname($dir)===sys_get_temp_dir() && preg_match('/^mc_guard_load_[a-f0-9]{12}$/D',basename($dir))===1 &&
        is_dir($dir) && !is_link($dir) && $id>=0 && $id<MP_WORKERS,'Invalid worker fixture.');
    mpCheck($database===basename($dir),'Mismatched fixture.');
    if ($mysql) {
        $db=mpConnect($database);
        $rate=new DatabaseRateLimiter($db);
        $penalties=new DatabasePenaltyStore($db);
    } else {
        $rate=new RateLimiter($dir.'/rate');
        $penalties=new AbusePenaltyStore($dir.'/penalty');
    }
    mpCheck(file_put_contents($dir.'/ready-'.$id,'ready')!==false,'Unable to signal readiness.');
    mpWait(function()use($dir){return is_file($dir.'/go');},15,'Worker start barrier timeout.');
    $penalty=$penalties->penalize('shared-penalty',30,120);
    $allowed=0;$independent=0;$latencies=[];
    for ($i=0;$i<MP_ITERATIONS;$i++) {
        $start=microtime(true);
        if ($rate->allowStrict('shared-bucket',MP_LIMIT,MP_WINDOW)) $allowed++;
        if ($rate->allowStrict('worker-'.$id,MP_ITERATIONS,MP_WINDOW)) $independent++;
        $latencies[]=(microtime(true)-$start)*1000;
    }
    $result=['allowed'=>$allowed,'independent'=>$independent,'penalty'=>$penalty,
        'latencies_ms'=>$latencies,'peak_bytes'=>memory_get_peak_usage(true)];
    mpCheck(file_put_contents($dir.'/result-'.$id,json_encode($result))!==false,'Unable to save worker result.');
    exit(0);
}

mpCheck(function_exists('proc_open'),'This local concurrency test requires proc_open.');
$database='mc_guard_load_'.bin2hex(random_bytes(6));
$dir=sys_get_temp_dir().'/'.$database;
mpCheck(mkdir($dir,0700),'Unable to create fixture directory.');
$server=null;$created=false;$children=[];
try {
    if ($mysql) {
        $server=mpConnect();
        $server->exec('CREATE DATABASE '.$database);
        $created=true;
        $db=mpConnect($database);
        $path=$root.'/database/migrations/20260927_001_security_storage.php';
        $migration=require ($compiled?mucho7_compiled_include($path):$path);
        $migration->up($db);
        $penalties=new DatabasePenaltyStore($db);
    } else {
        $penalties=new AbusePenaltyStore($dir.'/penalty');
    }
    for ($id=0;$id<MP_WORKERS;$id++) {
        $args=[PHP_BINARY,'-d','memory_limit=128M',__FILE__,'--worker',$dir,$database,(string)$id];
        if ($compiled) $args[]='--compiled';
        if ($mysql) $args[]='--mysql';
        $command='exec '.implode(' ',array_map('escapeshellarg',$args));
        $proc=proc_open($command,[0=>['file','/dev/null','r'],1=>['file',$dir.'/out-'.$id,'w'],
            2=>['file',$dir.'/err-'.$id,'w']],$pipes);
        mpCheck(is_resource($proc),'Unable to start worker.');
        $children[$id]=$proc;
    }
    mpWait(function()use($dir){
        for($i=0;$i<MP_WORKERS;$i++) if(!is_file($dir.'/ready-'.$i)) return false;
        return true;
    },15,'Worker readiness timeout.');
    $start=microtime(true);
    mpCheck(file_put_contents($dir.'/go','go')!==false,'Unable to release workers.');
    $exits=[];
    mpWait(function()use(&$children,&$exits){
        foreach($children as $id=>$proc) {
            if(isset($exits[$id])) continue;
            $state=proc_get_status($proc);
            if(!$state['running']) $exits[$id]=$state['exitcode'];
        }
        return count($exits)===MP_WORKERS;
    },25,'Worker completion timeout.');
    $elapsed=microtime(true)-$start;
    $allowed=0;$independent=0;$latencies=[];$peak=0;
    foreach($children as $id=>$proc) {
        proc_close($proc);unset($children[$id]);
        mpCheck($exits[$id]===0,'Worker '.$id.' failed: '.substr((string)file_get_contents($dir.'/err-'.$id),0,1000));
        $r=json_decode((string)file_get_contents($dir.'/result-'.$id),true);
        mpCheck(is_array($r)&&count($r['latencies_ms'])===MP_ITERATIONS,'Invalid worker result.');
        mpCheck($r['independent']===MP_ITERATIONS,'Independent quota lost requests.');
        mpCheck($r['penalty']['strikes']===1 && $r['penalty']['seconds']>0 && $r['penalty']['seconds']<=30,
            'Concurrent penalty unexpectedly escalated.');
        $allowed+=$r['allowed'];$independent+=$r['independent'];
        $latencies=array_merge($latencies,$r['latencies_ms']);$peak=max($peak,$r['peak_bytes']);
    }
    mpCheck($allowed===MP_LIMIT,'Shared quota lost increments or over-admitted: '.$allowed);
    $attempts=MP_WORKERS*MP_ITERATIONS;
    if ($mysql) {
        $q=$db->prepare('SELECT request_count FROM mucho_security_rate_limits WHERE bucket_key=?');
        $q->execute([hash('sha256','shared-bucket')]);$count=(int)$q->fetchColumn();$q->closeCursor();
    } else {
        $bucket=json_decode((string)file_get_contents($dir.'/rate/'.hash('sha256','shared-bucket').'.json'),true);
        $count=(int)$bucket['count'];
    }
    mpCheck($count===$attempts,'Persisted counter does not match attempts.');
    $state=$penalties->status('shared-penalty');
    mpCheck($state['active']&&$state['strikes']===1,'Penalty state inconsistent after workers.');
    sort($latencies,SORT_NUMERIC);
    $p95=$latencies[(int)ceil(count($latencies)*0.95)-1];
    echo json_encode(['backend'=>$mysql?'mariadb':'file','php'=>PHP_VERSION,'compiled'=>$compiled,
        'workers'=>MP_WORKERS,'shared_attempts'=>$attempts,'shared_allowed'=>$allowed,
        'shared_blocked'=>$attempts-$allowed,'independent_allowed'=>$independent,
        'persisted_shared_count'=>$count,'penalty_strikes'=>$state['strikes'],
        'elapsed_seconds'=>round($elapsed,4),'rate_operations_per_second'=>round(($attempts*2)/max($elapsed,0.000001),1),
        'p95_two_rate_operations_ms'=>round($p95,3),'peak_worker_bytes'=>$peak],JSON_PRETTY_PRINT).PHP_EOL;
    echo "MUCHOPROTECT_CONCURRENCY_OK\n";
} finally {
    foreach($children as $proc) {
        if(is_resource($proc)){proc_terminate($proc);proc_close($proc);}
    }
    if($created) $server->exec('DROP DATABASE '.$database);
    mpRemove($dir);
}
