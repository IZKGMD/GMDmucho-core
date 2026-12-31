<?php
/** Private CLI fixture for shared-p0-http.py. Never deploy this test helper. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('TEST_DB_HOST')!=='127.0.0.1'||!getenv('TEST_DB_ROOT_PASSWORD'))throw new RuntimeException('Disposable local MariaDB required.');
$root=dirname(__DIR__,2);$mode=isset($argv[1])?$argv[1]:'';$stage=isset($argv[2])?realpath($argv[2]):false;
if(!$stage||!preg_match('/^mucho-p0-http-[A-Za-z0-9_-]+$/D',basename($stage)))throw new RuntimeException('Invalid isolated fixture directory.');
foreach(array('bootstrap','runtime','schema','auth') as $module)require_once $root.'/compat/php7/'.$module.'.php';
require_once $root.'/compat/php7/domain.php';
$settingsPath=$stage.'/config/php7-local.php';
$options=array(PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC);
$dsn='mysql:host=127.0.0.1;port='.(int)(getenv('TEST_DB_PORT')?:3306).';charset=utf8mb4';
$password=(string)getenv('TEST_DB_ROOT_PASSWORD');$server=new PDO($dsn,'root',$password,$options);
if($mode==='create'){
    $name='mc_p0_http_'.bin2hex(random_bytes(6));
    $settings=array('host'=>'127.0.0.1','port'=>(int)(getenv('TEST_DB_PORT')?:3306),'database'=>$name,'username'=>'root','password'=>$password,
        'site_url'=>'https://fixture.invalid','auth_pepper'=>bin2hex(random_bytes(32)),
        'enable_accounts'=>true,'enable_registration'=>true,'enable_writes'=>true,'enable_social'=>true,'enable_cloudsave'=>true);
    // The Python runner creates this private config directory before bootstrap.
    mucho7_private_write($settingsPath,"<?php return ".var_export($settings,true).';');
    $server->exec('CREATE DATABASE '.$name.' CHARACTER SET utf8mb4');
    $db=new PDO($dsn.';dbname='.$name,'root',$password,$options);mucho7_create_schema($db);
    $insert=$db->prepare('INSERT INTO accounts(account_id,username,email,password_hash,gjp2_hash) VALUES(?,?,?,?,?)');
    foreach(array(1=>'P0Owner',2=>'P0Other',3=>'P0Banned',4=>'P0Inactive') as $id=>$username){
        $secret='P0Fixture-'.$id.'!';
        $insert->execute(array($id,$username,strtolower($username).'@example.invalid',password_hash($secret,PASSWORD_BCRYPT,array('cost'=>4)),password_hash(sha1($secret.'mI29fmAnxgTs'),PASSWORD_BCRYPT,array('cost'=>4))));
        $db->prepare('INSERT INTO profiles(account_id,stars) VALUES(?,?)')->execute(array($id,100*$id));
    }
    $db->exec('UPDATE accounts SET is_banned=1 WHERE account_id=3');$db->exec('UPDATE accounts SET is_active=0 WHERE account_id=4');
    do{$migration=mucho7_domain_upgrade($db,8);}while($migration['remaining']>0);
    do{$import=mucho7_domain_import_step($db,$stage,32);}while(!$import['done']);
    // Match the real owner migration: a fresh installation with zero legacy
    // saves still needs a stable key BEFORE enabling the compiled handler.
    mucho7_domain_save_key($db,$stage);
    // Distinct user IDs catch accountID/userID namespace regressions.
    $db->exec('UPDATE profiles SET user_id=account_id+100');
    mucho7_private_write($stage.'/config/php7-complete.on','1');
    echo "P0_FIXTURE_CREATED\n";exit;
}
if(!is_file($settingsPath))throw new RuntimeException('Fixture is not initialized.');
$settings=require $settingsPath;$name=$settings['database'];
if(!preg_match('/^mc_p0_http_[a-f0-9]{12}$/D',$name))throw new RuntimeException('Invalid disposable database name.');
if($mode==='drop'){$server->exec('DROP DATABASE IF EXISTS '.$name);exit;}
$db=new PDO($dsn.';dbname='.$name,'root',$password,$options);
$db->exec("SET time_zone='+00:00'");
if ($mode === 'activation-token') {
    $db->exec('UPDATE accounts SET is_active=0 WHERE account_id=4');
    $service = new \MuchoCore\Account\AccountActivationService($db);
    echo $service->issue(4)['token'];
    exit;
}
if ($mode === 'endpoint-state') {
    echo json_encode(array(
        'active' => (int)$db->query('SELECT is_active FROM accounts WHERE account_id=4')->fetchColumn(),
        'tokens' => (int)$db->query('SELECT COUNT(*) FROM mucho_account_activation WHERE account_id=4')->fetchColumn(),
        'snapshots' => $db->query('SELECT account_id,payload_sha256 FROM mucho_account_user_info ORDER BY account_id')->fetchAll(),
        'ratings' => $db->query("SELECT level_id,details FROM moderation_logs WHERE action='DIFFICULTY_RATE_APPLIED' ORDER BY id")->fetchAll(),
        'levels' => $db->query('SELECT level_id,difficulty,stars,featured,auto_level,demon FROM levels ORDER BY level_id')->fetchAll()
    ));
    exit;
}
if($mode==='demonlist-seed'){
    $db->exec("INSERT INTO levels(level_id,account_id,name,description,level_data,demon)
        VALUES (951,1,'Shared Demon','','kS1,1;',1)");
    (new \MuchoCore\Demonlist\DemonlistService($db))->saveLevel(951,1,true);
    exit;
}
if($mode==='demonlist-approve'){
    $list=new \MuchoCore\Demonlist\DemonlistService($db);
    $pending=$list->pending();
    if(count($pending)!==1||!$list->review((int)$pending[0]['id'],(int)$pending[0]['revision'],1,'approve',''))throw new RuntimeException('Demonlist approval failed.');
    exit;
}
if($mode==='demonlist-revoke'){
    $list=new \MuchoCore\Demonlist\DemonlistService($db);
    $approved=$list->approvedForReview(951,0);
    if(count($approved)!==1||!$list->review((int)$approved[0]['id'],(int)$approved[0]['revision'],1,'revoke','Review <the recording>.'))throw new RuntimeException('Demonlist revocation failed.');
    exit;
}
if($mode==='demonlist-clear'){
    $db->exec('DELETE FROM mucho_demonlist_records WHERE level_id=951');
    $db->exec('DELETE FROM mucho_demonlist_levels WHERE level_id=951');
    $db->exec('DELETE FROM levels WHERE level_id=951');
    $db->exec('ALTER TABLE levels AUTO_INCREMENT=1');
    exit;
}
if($mode==='music-seed'){
    $id=731;
    $leaf=str_repeat('a',40).'.mp3';
    $url=$settings['site_url'].'/mc/music/'.$leaf;
    $db->prepare('INSERT INTO songs(id,name,author_name,size,download_url,is_verified) VALUES(?,?,?,?,?,1)')
        ->execute(array($id,'Shared fixture track','Fixture artist',1.25,$url));
    if(!is_dir($stage.'/storage/music-public'))mkdir($stage.'/storage/music-public',0700,true);
    file_put_contents($stage.'/storage/music-public/'.$leaf,'ID3'.str_repeat('0123456789',100));
    exit;
}
if($mode==='music-unverify'){
    $db->exec('UPDATE songs SET is_verified=0 WHERE id=731');
    exit;
}
if($mode==='download-counter-fail'){
    $db->exec("CREATE TRIGGER fixture_download_failure BEFORE INSERT ON mucho_level_downloads FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Fixture counter failure'");
    exit;
}
if($mode==='download-counter-restore'){
    $db->exec('DROP TRIGGER fixture_download_failure');
    exit;
}
if($mode==='profile-relationships-seed'){
    $db->exec("INSERT INTO friend_requests(account_id,to_account_id,comment,is_read) VALUES
        (2,1,'aW5jb21pbmc=',0),(3,1,'',1),(4,1,'',2)");
    exit;
}
if($mode==='profile-relationships-clear'){
    $db->exec('DELETE FROM friend_requests WHERE to_account_id=1');
    exit;
}
if($mode==='profile-legacy-block'||$mode==='profile-legacy-unblock'){
    $db->exec($mode==='profile-legacy-block'
        ? 'INSERT INTO php7_blocks(account_id,blocked_account_id) VALUES (2,1)'
        : 'DELETE FROM php7_blocks WHERE account_id=2 AND blocked_account_id=1');
    exit;
}
if($mode==='profile-search-seed'){
    $account=$db->prepare('INSERT INTO accounts(account_id,username,email,password_hash,gjp2_hash) VALUES (?,?,?,?,?)');
    $profile=$db->prepare('INSERT INTO profiles(account_id,stars) VALUES (?,10)');
    for($id=1000;$id<=1011;$id++){
        $account->execute(array($id,'Paging_'.$id,'paging-'.$id.'@example.invalid','fixture','fixture'));
        if($id!==1011)$profile->execute(array($id));
    }
    exit;
}
if($mode==='profile-search-clear'){
    $db->exec('DELETE FROM profiles WHERE account_id BETWEEN 1000 AND 1011');
    $db->exec('DELETE FROM accounts WHERE account_id BETWEEN 1000 AND 1011');
    exit;
}
if($mode==='creator-install'){(new \MuchoCore\CreatorEvents\CreatorEventsService($db))->install();exit;}
if($mode==='email-recovery-inspect'){
    $id=(int)$db->query("SELECT account_id FROM accounts WHERE username='P0MailUser'")->fetchColumn();
    $tokens=$db->prepare('SELECT token_hash FROM account_recovery_tokens WHERE account_id=? AND used_at IS NULL ORDER BY id');$tokens->execute(array($id));
    $ttl=$db->prepare('SELECT COALESCE(MAX(TIMESTAMPDIFF(SECOND,NOW(),expires_at)),0) FROM account_recovery_tokens WHERE account_id=? AND used_at IS NULL');$ttl->execute(array($id));
    $sessions=$db->prepare('SELECT COUNT(*) FROM mucho_legacy_19_sessions WHERE account_id=?');$sessions->execute(array($id));
    echo json_encode(array('email'=>$db->query("SELECT email FROM accounts WHERE username='P0MailUser'")->fetchColumn(),
        'token_hashes'=>$tokens->fetchAll(PDO::FETCH_COLUMN),'ttl_seconds'=>(int)$ttl->fetchColumn(),'sessions'=>(int)$sessions->fetchColumn()));exit;
}
if($mode==='email-recovery-expire'){
    $db->exec("UPDATE account_recovery_tokens SET expires_at=DATE_SUB(NOW(),INTERVAL 1 SECOND) WHERE account_id=(SELECT account_id FROM accounts WHERE username='P0MailUser')");exit;
}
if($mode==='email-recovery-atomic'){
    $recovery=new \MuchoCore\Account\RecoveryRepository($db);
    $ip=hash('sha256','127.0.0.1');
    $original=hash('sha256','fixture-original');
    $duplicate=hash('sha256','fixture-duplicate');
    $recovery->createToken(1,$original,1800,$ip);
    $recovery->createToken(2,$duplicate,1800,$ip);
    try {
        $recovery->createToken(1,$duplicate,1800,$ip);
        throw new RuntimeException('Duplicate token hash accepted.');
    } catch(PDOException $error) {
        if($error->getCode()!=='23000')throw $error;
    }
    if($db->inTransaction()||!$recovery->tokenIsValid($original)||!$recovery->tokenIsValid($duplicate))
        throw new RuntimeException('A failed token replacement removed a valid recovery token.');
    $replacement=hash('sha256','fixture-replacement');
    $recovery->createToken(1,$replacement,1800,$ip);
    if($recovery->tokenIsValid($original)||!$recovery->tokenIsValid($replacement)||!$recovery->tokenIsValid($duplicate))
        throw new RuntimeException('Replacing a token did not isolate the target account.');
    exit;
}
if($mode==='email-recovery-race-prepare'){
    $db->exec('DELETE FROM account_recovery_tokens WHERE account_id IN (1,2)');
    $db->exec('CREATE TRIGGER fixture_recovery_delay BEFORE INSERT ON account_recovery_tokens FOR EACH ROW DO SLEEP(0.4)');
    exit;
}
if(in_array($mode,array('email-recovery-race-first','email-recovery-race-second','email-recovery-race-same'),true)){
    $accountId=$mode==='email-recovery-race-second'?2:1;
    (new \MuchoCore\Account\RecoveryRepository($db))->createToken($accountId,hash('sha256',$mode),1800,hash('sha256','127.0.0.1'));
    exit;
}
if($mode==='email-recovery-race-verify'){
    $db->exec('DROP TRIGGER fixture_recovery_delay');
    $counts=$db->query('SELECT account_id, COUNT(*) FROM account_recovery_tokens WHERE account_id IN (1,2) GROUP BY account_id ORDER BY account_id')->fetchAll(PDO::FETCH_KEY_PAIR);
    if(count($counts)!==2||(int)$counts[1]!==1||(int)$counts[2]!==1)
        throw new RuntimeException('Parallel recovery writes lost or duplicated active tokens.');
    exit;
}
if($mode==='account-change-seed'){
    $db->prepare('INSERT INTO mucho_legacy_19_sessions(account_id,udid_hash,ip_address,expires_at) VALUES(2,?,?,DATE_ADD(NOW(),INTERVAL 1 HOUR))')->execute(array(password_hash('fixture-device',PASSWORD_BCRYPT,array('cost'=>4)),'127.0.0.1'));
    $db->prepare('INSERT INTO account_recovery_tokens(account_id,token_hash,expires_at,created_ip_hash) VALUES(2,?,DATE_ADD(NOW(),INTERVAL 1 HOUR),?)')->execute(array(hash('sha256','fixture-token'),hash('sha256','127.0.0.1')));exit;
}
if($mode==='account-change-inspect'){
    echo json_encode(array('sessions'=>(int)$db->query('SELECT COUNT(*) FROM mucho_legacy_19_sessions WHERE account_id=2')->fetchColumn(),
        'recovery'=>(int)$db->query('SELECT COUNT(*) FROM account_recovery_tokens WHERE account_id=2')->fetchColumn(),
        'audit'=>(int)$db->query("SELECT COUNT(*) FROM audit_logs WHERE account_id=2 AND action='account.password.changed'")->fetchColumn()));exit;
}
if($mode==='account-change-fail-audit'){
    $db->exec("CREATE TRIGGER fixture_account_audit_failure BEFORE INSERT ON audit_logs FOR EACH ROW BEGIN IF NEW.action='account.password.changed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Fixture audit failure'; END IF; END");exit;
}
if($mode==='account-change-restore-audit'){$db->exec('DROP TRIGGER fixture_account_audit_failure');exit;}
if($mode==='inspect'){
    $business=hash_init('sha256');
    foreach(array('accounts','profiles','levels','comments','account_comments','friends','messages','likes') as $table){
        $rows=$db->query('SELECT * FROM '.$table)->fetchAll();
        $encoded=array();foreach($rows as $row)$encoded[]=json_encode($row);
        sort($encoded,SORT_STRING);hash_update($business,$table.'|'.implode('|',$encoded));
    }
    echo json_encode(array(
        'levels'=>$db->query('SELECT level_id,account_id,name,level_version,level_data,level_info,settings_string,song_ids,sfx_ids,downloads,stars,is_deleted,wt2,auto_level,demon,demon_difficulty,custom_difficulty FROM levels ORDER BY level_id')->fetchAll(),
        'accounts'=>(int)$db->query('SELECT COUNT(*) FROM accounts')->fetchColumn(),
        'comments'=>(int)$db->query('SELECT COUNT(*) FROM comments')->fetchColumn(),
        'profiles'=>(int)$db->query('SELECT COUNT(*) FROM profiles')->fetchColumn(),
        'download_slots'=>(int)$db->query('SELECT COUNT(*) FROM mucho_level_downloads')->fetchColumn(),
        'queue_mutes'=>(int)$db->query("SELECT COUNT(*) FROM mucho_gd2209_restrictions WHERE kind='queue'")->fetchColumn(),
        'queue_audit'=>$db->query("SELECT action FROM mucho_gd2209_case_actions WHERE action IN ('QUEUE_MUTE','QUEUE_UNMUTE') ORDER BY id")->fetchAll(PDO::FETCH_COLUMN),
        'pending_reports'=>(int)$db->query("SELECT COUNT(*) FROM mucho_content_reports WHERE status='pending'")->fetchColumn(),
        'business_sha256'=>hash_final($business)
    ));exit;
}
if($mode==='read-only'||$mode==='writable'){
    $settings['enable_writes']=$mode==='writable';
    mucho7_private_write($settingsPath,"<?php return ".var_export($settings,true).';');exit;
}
if($mode==='friendships'){
    $db->exec('INSERT IGNORE INTO friends(account_id,friend_account_id) VALUES(1,2)');exit;
}
if($mode==='clear-friendships'){$db->exec('DELETE FROM friends');exit;}
if($mode==='owner-role'||$mode==='user-role'||$mode==='advisor-role'){
    $role=$mode==='owner-role'?'owner':($mode==='advisor-role'?'moderator':'user');
    $db->prepare('UPDATE accounts SET role_id=(SELECT id FROM roles WHERE code=?) WHERE account_id=1')->execute(array($role));exit;
}
if($mode==='repeat-rating-schema'){
    $migration=require $root.'/compat/php7/core/database/migrations/20261025_001_shared_level_rating_state.php';
    $migration($db);exit;
}
throw new RuntimeException('Unknown fixture operation.');
