<?php
/** Browser administration for the native shared runtime. PHP 7.0+. */
declare(strict_types=1);
// Keep incidental output from host configuration/includes away from headers.
// Downloads and machine-readable responses discard it at their response boundary.
ob_start();
function mucho7_admin_clean_response()
{
    mucho7_clear_output_buffers();
}
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
$adminNonce=base64_encode(random_bytes(18));
header("Content-Security-Policy: default-src 'none'; style-src 'self' 'nonce-".$adminNonce."'; script-src 'self' 'nonce-".$adminNonce."'; connect-src 'self'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
$root=dirname(__DIR__);
$script=isset($_SERVER['SCRIPT_NAME'])?$_SERVER['SCRIPT_NAME']:'/public/php7-admin.php';
$publicBase=rtrim(str_replace('\\','/',dirname($script)),'/.');
if(substr($script,-10)==='/admin.php')$publicBase.='/public';
define('ROOT_DIR',$root);define('CONTROL_DIR',$root.'/config');
require_once $root.'/compat/php7/bootstrap.php';
if(!mucho7_https()) {http_response_code(403);echo 'Open the panel over HTTPS.';exit;}
foreach(array('runtime','schema','auth','news','admin') as $module){require_once $root.'/compat/php7/'.$module.'.php';}
require_once $root.'/compat/php7/admin-ui/actions.php';
require_once $root.'/compat/php7/admin-emergency.php';
require_once $root.'/compat/php7/admin-ui/bridge.php';
require_once $root.'/compat/php7/core-update.php';
require_once $root.'/compat/php7/patcher.php';
require_once $root.'/compat/php7/passkeys.php';
session_name('muchocore7_admin_'.substr(hash('sha256',$root),0,12));
ini_set('session.cookie_httponly','1');ini_set('session.cookie_secure','1');
ini_set('session.use_strict_mode','1');ini_set('session.cookie_samesite','Strict');
session_start();
if(empty($_SESSION['csrf'])){$_SESSION['csrf']=bin2hex(random_bytes(24));}
if(!empty($_SESSION['aid']) && (time()-(int)$_SESSION['last_seen']>1800 || time()-(int)$_SESSION['signed_in']>28800)) {
    unset($_SESSION['aid']);session_regenerate_id(true);
}
$error='';$notice=isset($_SESSION['notice'])?$_SESSION['notice']:'';unset($_SESSION['notice']);
$user=null;$pdo=null;$settings=array();$hasOwner=true;$schemaReady=false;$freshInstall=false;
$emergencyReady=false;
$page=isset($_GET['page']) && is_string($_GET['page'])?$_GET['page']:'overview';
if($page==='diagnostics')$page='system';
$pageAliases=array('updates'=>'system','clients'=>'clientpatcher','backups'=>'dbbackups');if(isset($pageAliases[$page]))$page=$pageAliases[$page];
if(!in_array($page,array('overview','dashboard','players','levels','rating','demonlist','universe','moderation','comments','messages','songs','news','settings','system','audit','dbbackups','admins','roles','clans','contentpacks','social','plugins','muchoprofiles','analytics','database','endpoints','intelligence','clientfeatures','clientpatcher','securitycenter','monitoring','advanced','migration'),true)){$page='dashboard';}
$method=isset($_SERVER['REQUEST_METHOD'])?strtoupper((string)$_SERVER['REQUEST_METHOD']):'GET';
try {
    if(!is_file($root.'/config/php7-local.php')){throw new RuntimeException('Configure the connection in config/php7-local.php or run php7-setup.php first.');}
    $settings=mucho7_load_settings($root.'/config/php7-local.php'); $pdo=mucho7_connect($settings);
    // Shared hosts may serve several installations from one PHP session store.
    // A valid session for another installation must never grant this one's ID.
    $instance=hash_hmac('sha256',$root.'|'.(string)$settings['host'].'|'.(string)$settings['database'],(string)$settings['password']);
    if(!empty($_SESSION['aid']) && (!isset($_SESSION['instance']) || !hash_equals($instance,(string)$_SESSION['instance']))) {
        unset($_SESSION['aid']);$_SESSION['csrf']=bin2hex(random_bytes(24));session_regenerate_id(true);
    }
    $freshInstall=count($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN))===0;
    if(!$freshInstall){
        mucho7_admin_registry_install($pdo);
        // Idempotent upgrade for existing 5v.pl installations.
        mucho7_admin_mail_install($pdo);
    }
    // Existing native sessions referred to game IDs. The first import retains
    // those IDs; record the explicit principal namespace before future use.
    if(!empty($_SESSION['aid']) && empty($_SESSION['admin_registry'])){
        $q=$pdo->prepare('SELECT id FROM php7_admin_users WHERE account_id=?');$q->execute(array((int)$_SESSION['aid']));
        $legacyId=(int)$q->fetchColumn();if($legacyId>0){$_SESSION['aid']=$legacyId;$_SESSION['admin_registry']=1;}else unset($_SESSION['aid']);
    }
    $hasOwner=$freshInstall?false:mucho7_admin_has_owner($pdo);
    // Existing installations also receive the FTP-readable emergency code.
    // It remains a PHP-denied private file and is never returned over HTTP.
    $emergencyReady=$hasOwner && mucho7_emergency_ensure($root,true);
    if ($hasOwner && !$emergencyReady)
        error_log('[MuchoCore 5v] Private emergency recovery file unavailable.');
    if(!empty($_SESSION['aid'])){
        $candidate=mucho7_admin_user($pdo,(int)$_SESSION['aid']);
        if($candidate){
            $security=mucho7_admin_security_row($pdo,(int)$candidate['account_id']);
            if((int)$security['auth_version']===(isset($_SESSION['auth_version'])?(int)$_SESSION['auth_version']:0))$user=$candidate;
        }
        if(!$user){unset($_SESSION['aid']);session_regenerate_id(true);$_SESSION['csrf']=bin2hex(random_bytes(24));}
    }
    if($user){$_SESSION['last_seen']=time();}
    if($user && $page==='admins'){mucho7_admin_security_install($pdo);mucho7_passkeys_install($pdo);}
    if($user && $user['role']==='owner' && $page==='news')mucho7_news_install($pdo,$root);
    // A rejected form must render the same editor, not the upgrade fallback.
    if($user) {
        $tables=$pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        $schemaReady=count(array_diff(mucho7_admin_tables(),$tables))===0;
    }
    if (isset($_GET['file_recovery']) && !$freshInstall) {
        require_once $root.'/compat/php7/admin-file-recovery-page.php';
        $recoveryIp = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        muchoAdminFileRecoveryPage(
            $pdo, true, (int)($user['account_id'] ?? 0), true, csrf(),
            $script, $publicBase.'/assets/admin-file-recovery.js',
            static function (string $mode, int $id) use ($pdo, $settings, $recoveryIp): bool {
                $identity = $mode === 'setup' ? (string)$id : $recoveryIp;
                return mucho7_admin_mail_rate($pdo, 'admin-file-'.$mode, $identity, $recoveryIp, $settings);
            },
            static function (int $id, string $password, string $otp) use ($pdo, $settings): bool {
                mucho7_admin_mail_reauthenticate($pdo, $id, $password, trim($otp), $settings);
                return true;
            }
        );
    }
    $setupToken=isset($_GET['setup'])&&is_string($_GET['setup'])?$_GET['setup']:(isset($_POST['setup'])&&is_string($_POST['setup'])?$_POST['setup']:'');
    $setupMode=$setupToken!=='' || (isset($_POST['action'])&&$_POST['action']==='admin-password-setup');
    $setupSuccess=false;
    if($method==='POST') {
        $postLimit=isset($_POST['action']) && $_POST['action']==='music-upload'?22*1024*1024:131072;
        if(isset($_POST['action'])&&is_string($_POST['action'])&&strpos($_POST['action'],'shared-patcher-')===0)$postLimit=2097152+65536;
        if(isset($_POST['action']) && $_POST['action']==='news-save')$postLimit=37*1024*1024;
        if((isset($_SERVER['CONTENT_LENGTH']) && (int)$_SERVER['CONTENT_LENGTH']>$postLimit)
            || !isset($_POST['csrf']) || !is_string($_POST['csrf']) || !hash_equals($_SESSION['csrf'],$_POST['csrf'])) {
            http_response_code(403);throw new RuntimeException('The form expired. Refresh the page and try again.');
        }
        $action=isset($_POST['action']) && is_string($_POST['action'])?$_POST['action']:'';
        if(strpos($action,'shared-passkey-')===0)mucho7_passkey_json(mucho7_passkey_action($pdo,$user,$action,$root,$settings,$instance,$_POST));
        if($action==='admin-password-setup'){
            mucho7_admin_setup_password($pdo,$_POST,$settings);$setupSuccess=true;
        }elseif($action==='admin-emergency-reset'){
            if(!$pdo || !$hasOwner)throw new RuntimeException('Owner recovery unavailable.');
            $ownerUsername=null;
            $ok=mucho7_emergency_reset($pdo,$root,
                isset($_POST['emergency_code'])?$_POST['emergency_code']:'',
                isset($_POST['password'])?$_POST['password']:'',
                isset($_POST['confirmation'])?$_POST['confirmation']:'',
                isset($_SERVER['REMOTE_ADDR'])?$_SERVER['REMOTE_ADDR']:'',
                $settings,$ownerUsername);
            if(!$ok)throw new RuntimeException('Recovery code invalid or unavailable. Check the private FTP file and retry.');
            // Prevent a previously authenticated local session from surviving.
            $_SESSION=array();
            session_regenerate_id(true);
            $_SESSION['emergency_recovered_username']=$ownerUsername;
            header('Location: ?emergency_status=changed',true,303);exit;
        }elseif(in_array($action,array(
            'admin-mail-verify-confirm','admin-mail-reset-request','admin-mail-reset-apply'
        ),true)){
            if(!$pdo || !$hasOwner)throw new RuntimeException('Administrator recovery is unavailable.');
            $ip=isset($_SERVER['REMOTE_ADDR'])?(string)$_SERVER['REMOTE_ADDR']:'';
            if($action==='admin-mail-verify-confirm'){
                $ok=mucho7_admin_mail_confirm($pdo,isset($_POST['token'])?$_POST['token']:'');
                header('Location: ?email_status='.($ok?'verified':'invalid'),true,303);exit;
            }
            if($action==='admin-mail-reset-request'){
                mucho7_admin_mail_request_reset($pdo,
                    isset($_POST['email'])?$_POST['email']:'',$ip,$settings,$script);
                header('Location: ?email_status=sent',true,303);exit;
            }
            $ok=mucho7_admin_mail_reset_password($pdo,
                isset($_POST['token'])?$_POST['token']:'',
                isset($_POST['password'])?$_POST['password']:'',
                isset($_POST['confirmation'])?$_POST['confirmation']:'',
                $ip,$settings);
            header('Location: ?email_status='.($ok?'changed':'invalid'),true,303);exit;
        }else{
        if($action==='login' || ($action==='bootstrap' && !$hasOwner)) {
            $pepper=isset($settings['auth_pepper'])?$settings['auth_pepper']:'';
            $ip=isset($_SERVER['REMOTE_ADDR'])?(string)$_SERVER['REMOTE_ADDR']:'';
            if($action==='bootstrap') {
                mucho7_admin_bootstrap_limit($root,$ip,isset($settings['password'])?$settings['password']:'');
                $aid=mucho7_admin_initialize($pdo,$settings,$_POST,$root);
                mucho7_admin_registry_install($pdo);
                $q=$pdo->prepare('SELECT id FROM php7_admin_users WHERE account_id=?');$q->execute(array($aid));$aid=(int)$q->fetchColumn();
                if($aid<=0){
                    $q=$pdo->prepare("SELECT a.account_id,a.username FROM accounts a JOIN roles r ON r.id=a.role_id WHERE r.code='owner' AND a.username=?");$q->execute(array($_POST['userName']));$ownerRow=$q->fetch(PDO::FETCH_ASSOC);
                    $pdo->prepare("INSERT INTO php7_admin_users(account_id,username,role) VALUES(?,?,'owner')")->execute(array($ownerRow['account_id'],$ownerRow['username']));$aid=(int)$pdo->lastInsertId();
                }
            } else {
                $aid=mucho7_admin_password_login($pdo,$_POST,$ip,$settings);
            }
            $loginUser=$aid>0?mucho7_admin_user($pdo,$aid):null;
            if(!$loginUser){throw new RuntimeException('Check the username, password, and administrator role.');}
            $factorVersion=mucho7_admin_factor_login($pdo,$aid,isset($_POST['otp']) && is_string($_POST['otp'])?trim($_POST['otp']):'');
            $user=$loginUser;
            mucho7_admin_establish_session($aid,$factorVersion,$instance);$_SESSION['notice']='Signed in.';
            // The authenticated owner login POST authorizes one automatic,
            // resumable activation sequence. A GET never mutates the database.
            $needsCore=$loginUser['role']==='owner'
                && (!is_file($root.'/config/php7-complete.on')
                    || is_file($root.'/config/php7-core-transition.json'));
            if($needsCore){
                $_SESSION['core_auto_start']=1;
                $_SESSION['core_auto_flow']=1;
            }else{
                unset($_SESSION['core_auto_start'],$_SESSION['core_auto_flow']);
            }
            $nextPage=$needsCore?'system':'overview';
            header('Location: ?page='.$nextPage,true,303);exit;
        }
        if(!$user){http_response_code(403);throw new RuntimeException('Sign in to the panel first.');}
        if($action==='admin-mail-verify-send'){
            mucho7_admin_mail_reauthenticate($pdo,(int)$user['account_id'],
                isset($_POST['current_password'])?$_POST['current_password']:'',
                isset($_POST['otp'])?$_POST['otp']:'',$settings);
            $ok=mucho7_admin_mail_request_verify($pdo,(int)$user['account_id'],
                isset($_POST['email'])?$_POST['email']:'',
                isset($_SERVER['REMOTE_ADDR'])?$_SERVER['REMOTE_ADDR']:'',
                $settings,$script);
            $_SESSION['notice']=$ok
                ? 'Verification email submitted to the mail relay. Delivery may take a long time due to the 5v.pl mail queue. Check your inbox and spam folder. The verification link is valid for 24 hours from the request.'
                : 'Mail relay did not accept the verification message. Use FTP owner recovery until delivery is confirmed.';
            header('Location: ?page=admins',true,303);exit;
        }
        if($action==='logout') {
            $_SESSION=array();session_regenerate_id(true);header('Location: ?',true,303);exit;
        }
        if($action==='core-upgrade'||$action==='core-install'){
            $progress=$action==='core-install'?mucho7_core_deploy($pdo,(int)$user['account_id'],$root):mucho7_core_upgrade($pdo,(int)$user['account_id'],$root,$settings);
            $_SESSION['notice']=$progress['message'];
            if(!$progress['done']){
                $_SESSION['core_upgrade_continue']=$progress['delay'];
            }else{
                unset($_SESSION['core_upgrade_continue'],$_SESSION['core_auto_start']);
                // The auto-install journey ends on the next useful action.
                if($action==='core-upgrade'&&!empty($_SESSION['core_auto_flow'])){
                    unset($_SESSION['core_auto_flow']);
                    header('Location: ?page=clientpatcher',true,303);exit;
                }
            }
            header('Location: ?page=system',true,303);exit;
        }
        $runtimeLock=mucho7_core_lock($root,false);
        if(is_file($root.'/config/php7-core-transition.json'))throw new RuntimeException('Core migration is in progress. Changes will be available after it finishes.');
        if($action==='universe-export'){
            require_once $root.'/compat/php7/universe.php';
            $snapshot=mucho7_universe_export($pdo,$user,time());
            mucho7_admin_clean_response();
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(array('ok'=>true)+$snapshot);exit;
        }
        if(strpos($action,'shared-patcher-')===0)mucho7_patcher_json(mucho7_patcher_action($pdo,$user,$action,$root,$_POST));
        if($action==='backup'){mucho7_admin_clean_response();mucho7_admin_backup($pdo,(int)$user['account_id']);exit;}
        if($action==='dbbackup-download'){
            require_once $root.'/compat/php7/admin-backups.php';
            mucho7_admin_clean_response();
            mucho7_admin_backup_action($pdo,(int)$user['account_id'],$action,$_POST);exit;
        }
        mucho7_admin_ui_action($pdo,(int)$user['account_id'],$action,$_POST,$root,$settings);
        $_SESSION['notice']=$action==='upgrade'?'Database updated. Existing data was preserved.':'Changes saved.';
        $return=array('page'=>$page);
        if($action==='endpoint-test')$return['page']='endpoints';
        foreach(array('q','filter','p') as $key){if(isset($_POST['return_'.$key]) && is_string($_POST['return_'.$key]))$return[$key]=substr($_POST['return_'.$key],0,128);}
        if($page==='advanced'&&isset($_POST['tab'])&&is_string($_POST['tab']))$return['tab']=substr($_POST['tab'],0,32);
        if($page==='rating' && isset($_POST['id']))$return['id']=(int)$_POST['id'];
        if(isset($_GET['ui']) && $_GET['ui']==='plain')$return['ui']='plain';
        header('Location: ?'.http_build_query($return),true,303);exit;
        }
    }
} catch(PDOException $e){
    unset($_SESSION['core_upgrade_continue'],$_SESSION['core_auto_start'],$_SESSION['core_auto_flow']);
    $error='Database operation failed. Check the connection and update the database schema in the panel.';
    error_log('[MuchoCore Shared admin] Database operation failed');
} catch(Exception $e){unset($_SESSION['core_upgrade_continue'],$_SESSION['core_auto_start'],$_SESSION['core_auto_flow']);$error=$e->getMessage();}
catch(Error $e){unset($_SESSION['core_upgrade_continue'],$_SESSION['core_auto_start'],$_SESSION['core_auto_flow']);$error='The action failed. Details were recorded in the server log.';error_log('[MuchoCore Shared admin] '.get_class($e));}
if($method==='POST'&&isset($_POST['action'])&&is_string($_POST['action'])&&strpos($_POST['action'],'shared-patcher-')===0)mucho7_patcher_json(array('ok'=>false,'error'=>$error!==''?$error:'The request failed.'),http_response_code()>=400?http_response_code():400);
if($method==='POST'&&isset($_POST['action'])&&is_string($_POST['action'])&&strpos($_POST['action'],'shared-passkey-')===0)mucho7_passkey_json(array('ok'=>false,'error'=>$error!==''?$error:'The request failed.'),http_response_code()>=400?http_response_code():400);
if(isset($_GET['shared_patcher_download'])){
    try{mucho7_patcher_download($pdo,$user,$root);}catch(Exception $e){http_response_code(404);exit('Client download is unavailable.');}
}
if(!empty($setupMode)){
    $script=isset($_SERVER['SCRIPT_NAME'])?(string)$_SERVER['SCRIPT_NAME']:'/mc/admin.php';$publicBase='';
    $row=$pdo&&!$setupSuccess?mucho7_admin_setup_row($pdo,$setupToken):null;
    $success=$setupSuccess;$token=$setupToken;
    echo mucho7_admin_ui_html((function()use($root,$row,$success,$token,$script,$error){ob_start();require $root.'/compat/php7/admin-ui/password-setup.php';return ob_get_clean();})());exit;
}
$emergencyRoute=isset($_GET['emergency_recovery']) || isset($_GET['emergency_status']);
if($emergencyRoute){
    if(!$pdo || !$hasOwner){http_response_code(503);exit('Owner recovery unavailable.');}
    $recoveredUsername=null;
    if(isset($_GET['emergency_status']) && $_GET['emergency_status']==='changed'
        && isset($_SESSION['emergency_recovered_username'])){
        $recoveredUsername=(string)$_SESSION['emergency_recovered_username'];
        unset($_SESSION['emergency_recovered_username']);
    }
    echo mucho7_admin_ui_html((function()use($root,$script,$adminNonce,$error,$emergencyReady,$recoveredUsername){
        ob_start();
        require $root.'/compat/php7/admin-ui/emergency-recovery.php';
        return ob_get_clean();
    })());exit;
}
$mailRoute=isset($_GET['email_recovery']) || isset($_GET['email_verify'])
    || isset($_GET['email_reset']) || isset($_GET['email_status']);
if($mailRoute){
    if(!$pdo || !$hasOwner){http_response_code(503);exit('Administrator recovery unavailable.');}
    echo mucho7_admin_ui_html((function()use($root,$script,$adminNonce,$error){
        ob_start();
        require $root.'/compat/php7/admin-ui/email-recovery.php';
        return ob_get_clean();
    })());
    exit;
}
if(isset($_GET['news_image'])){
    if(!$user || $user['role']!=='owner'){http_response_code(403);exit;}
    mucho7_admin_clean_response();
    \MuchoCore\News\NewsImageResponse::send($pdo,is_string($_GET['news_image'])?$_GET['news_image']:'',true);
}
if(isset($_GET['news_feed'])){
    mucho7_admin_clean_response();
    header('Content-Type: application/json; charset=utf-8');
    if(!$pdo || !is_file($root.'/config/php7-news-sql.on')){http_response_code(503);echo '{"posts":[]}';exit;}
    try{echo json_encode(array('posts'=>(new \MuchoCore\News\NewsService($pdo))->published()));}
    catch(Exception $e){http_response_code(503);echo '{"posts":[]}';}
    exit;
}
if(isset($_GET['audit_feed'])){
    mucho7_admin_clean_response();
    header('Content-Type: application/json; charset=utf-8');
    if(!mucho7_admin_can($pdo,$user,'audit.view')){http_response_code(403);echo '{"ok":false}';exit;}
    $events=$pdo->query(mucho7_admin_audit_rows_sql($pdo).' LIMIT 20')->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode(array('ok'=>true,'events'=>$events));exit;
}
require $root.'/compat/php7/admin-view.php';
