<?php
declare(strict_types=1);

use MuchoCore\Admin\AdminPasskeyService;
use MuchoCore\Admin\AdminRbac;
use MuchoCore\Admin\AdminBrowserSessionPolicy;
use MuchoCore\Admin\GameAccountPrivilegePolicy;
use MuchoCore\Branding\BrandingService;
use MuchoCore\Core\Environment;
use MuchoCore\Database\Database;
use MuchoCore\Http\Response;

require_once __DIR__.'/core/PlainAdmin.php';
require_once __DIR__.'/core/AdminChrome.php';
require_once __DIR__.'/core/GameAccountPrivilegePolicy.php';
require_once __DIR__.'/core/AdminBrowserSessionPolicy.php';
if (adminIsPlain()) {
    header_register_callback(static function (): void {
        foreach (headers_list() as $header) {
            if (stripos($header, 'Location:') === 0) {
                header('Location: '.adminPlainUrl(trim(substr($header, 9))));
            }
        }
        header("Content-Security-Policy: frame-ancestors 'none'; style-src 'none'; base-uri 'self'");
        header('Cache-Control: no-store');
    });
}

require dirname(__DIR__,2).'/vendor/autoload.php';

if (!headers_sent()) {
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: private, no-store, max-age=0');
    header("Content-Security-Policy: frame-ancestors 'none'");
}

// Load patcher modules before download/action routing so their handlers
// are available when a direct download request arrives.
require_once __DIR__.'/client-patcher-module.php';
require_once __DIR__.'/android-client-patcher-module.php';
require_once __DIR__.'/clients-module.php';

$__muchoAdminRequestId = bin2hex(random_bytes(8));

/**
 * Never expose internal exception details through the administrator UI.
 * Keep the full diagnostic server-side and return a stable generic response.
 */
function muchoAdminHandleException(Throwable $e): void
{
    global $__muchoAdminRequestId;

    error_log(sprintf(
        '[MuchoCore Admin] request=%s %s: %s | %s:%d',
        $__muchoAdminRequestId,
        $e::class,
        $e->getMessage(),
        $e->getFile(),
        $e->getLine()
    ));

    Response::clearOutputBuffers();

    if (adminIsPlain()) adminPlainStartOutput();

    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Request-ID: ' . $__muchoAdminRequestId);
    }

    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>MuchoCore Admin</title>'
        . '<style>body{font-family:system-ui,sans-serif;background:#07090f;color:#f4f7ff;display:grid;place-items:center;min-height:100vh;margin:0}.box{max-width:560px;padding:32px;border:1px solid #263246;border-radius:16px;background:#0f1520;text-align:center}p{color:#8e9bb0;line-height:1.6}.id{font:12px ui-monospace,monospace;color:#69758a;word-break:break-all}</style>'
        . '</head><body><main class="box"><h1>Something went wrong</h1>'
        . '<p>The administrator operation could not be completed. Try again later.</p>'
        . '<p class="id">Request ID: ' . htmlspecialchars(
            $__muchoAdminRequestId,
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        ) . '</p></main></body></html>';
    exit;
}

set_exception_handler('muchoAdminHandleException');
register_shutdown_function(static function (): void {
    $error = error_get_last();

    if ($error === null) {
        return;
    }

    $fatalTypes = [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE];

    if (!in_array($error['type'], $fatalTypes, true)) {
        return;
    }

    $exception = new Error($error['message']);
    muchoAdminHandleException($exception);
});

try {
    $db=(new Database())->connection();
    $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
} catch (Throwable $e) {
    error_log('[MuchoCore Admin] database unavailable: '.$e->getMessage());

    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    if (adminIsPlain()) adminPlainStartOutput();
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>MuchoCore Admin</title><style>body{font-family:system-ui,sans-serif;background:#07090f;color:#f4f7ff;display:grid;place-items:center;min-height:100vh;margin:0}.box{max-width:520px;padding:32px;border:1px solid #263246;border-radius:16px;background:#0f1520;text-align:center}p{color:#8e9bb0;line-height:1.6}</style></head><body><main class="box"><h1>MuchoCore Admin</h1><p>The database is temporarily unavailable. Please try again shortly.</p><p style="margin:24px 0 0;padding-top:14px;border-top:1px solid #263246;color:#69758a;font-size:12px">Powered by <a href="https://github.com/IZKGMD/GMDmucho-core" target="_blank" rel="noopener noreferrer" style="color:#8f9cff;text-decoration:none">MuchoCore 🛡️</a></p></main></body></html>';
    exit;
}

$brandingService=new BrandingService($db);
$branding=$brandingService->get();
$brandInitial=mb_substr($branding['server_name'],0,1,'UTF-8');
if ($brandInitial==='' || !preg_match('/^[\pL\pN]$/u',$brandInitial)) {
    $brandInitial='S';
}
$brandInitial=mb_strtoupper($brandInitial,'UTF-8');

$rootDir=dirname(__DIR__,2);

if (!defined('ROOT_DIR')) {
    define('ROOT_DIR',$rootDir);
}

if (!defined('CONTROL_DIR')) {
    define(
        'CONTROL_DIR',
        (string)(
            Environment::get('MUCHO_CONTROL_DIR', $rootDir.'/storage/control') ?? $rootDir.'/storage/control'
        )
    );
}

if (!defined('BACKUP_DIR')) {
    define(
        'BACKUP_DIR',
        (string)(
            Environment::get('MUCHO_BACKUP_DIR', $rootDir.'/storage/backups/admin-v2') ?? $rootDir.'/storage/backups/admin-v2'
        )
    );
}

@mkdir(CONTROL_DIR,0770,true);
@mkdir(BACKUP_DIR,0770,true);

$__muchoIsHttps =
    (($_SERVER['HTTPS'] ?? '') === 'on') ||
    (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

ini_set('session.use_strict_mode','1');
ini_set('session.cookie_httponly','1');
ini_set('session.cookie_secure', $__muchoIsHttps ? '1' : '0');
ini_set('session.cookie_samesite','Strict');

session_name('MUCHO_ADMIN');
session_start();

const MUCHO_ADMIN_IDLE_TIMEOUT = 1800;
const MUCHO_ADMIN_MAX_SESSION = 86400;

if (isset($_SESSION['admin']) && is_array($_SESSION['admin'])) {
    $now = time();
    $loginAt = (int)($_SESSION['admin_login_at'] ?? 0);
    $lastActivity = (int)($_SESSION['admin_last_activity'] ?? 0);

    if (
        $loginAt <= 0 ||
        $lastActivity <= 0 ||
        ($now - $loginAt) > MUCHO_ADMIN_MAX_SESSION ||
        ($now - $lastActivity) > MUCHO_ADMIN_IDLE_TIMEOUT
    ) {
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                (string)($params['path'] ?? '/'),
                (string)($params['domain'] ?? ''),
                (bool)($params['secure'] ?? false),
                (bool)($params['httponly'] ?? true)
            );
        }

        session_destroy();
        header('Location:/admin/');
        exit;
    }

    $_SESSION['admin_last_activity'] = $now;
}

/* =========================================================
   ADMIN TABLES
========================================================= */

$db->exec("
CREATE TABLE IF NOT EXISTS admin_users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(64) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role VARCHAR(32) NOT NULL DEFAULT 'admin',
    totp_secret VARCHAR(64) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

// Invalidate previous sessions after a password reset or account suspension.
if (isset($_SESSION['admin']) && is_array($_SESSION['admin'])) {
    $sessionId = (int) ($_SESSION['admin']['id'] ?? 0);
    $sessionQuery = $db->prepare('SELECT id,password_hash,is_active,role,username,password_must_set
        FROM admin_users WHERE id=:id LIMIT 1');
    $sessionQuery->execute(['id' => $sessionId]);
    $sessionRow = $sessionQuery->fetch(PDO::FETCH_ASSOC);
    $fingerprint = (string) ($_SESSION['admin_password_fingerprint'] ?? '');
    if (!AdminBrowserSessionPolicy::isCurrent(
        $_SESSION['admin'],
        $sessionRow ?: null,
        $fingerprint
    )) {
        unset($_SESSION['admin'], $_SESSION['admin_password_fingerprint'],
              $_SESSION['admin_login_at'], $_SESSION['admin_last_activity'],
              $_SESSION['csrf']);
    }
}

$db->exec("
CREATE TABLE IF NOT EXISTS admin_audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    admin_user_id BIGINT UNSIGNED NULL,
    username VARCHAR(64) NOT NULL,
    action VARCHAR(128) NOT NULL,
    target VARCHAR(255) NULL,
    metadata TEXT NULL,
    ip VARCHAR(45) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_admin_audit_time(created_at),
    KEY idx_admin_audit_action(action)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

/* First visit: let the server owner create administrator credentials in-browser.
 * Existing deployments are sealed permanently and retain their current accounts. */
$count=(int)$db->query(
    'SELECT COUNT(*) FROM admin_users'
)->fetchColumn();
$firstRunCompleted=\MuchoCore\Admin\FirstRunSetup::prepare($db,$count);

if ($count===0) {
    require_once __DIR__.'/first-run.php';
    muchoAdminFirstRun($db,$rootDir,$__muchoIsHttps,$firstRunCompleted);
}

/* =========================================================
   HELPERS
========================================================= */

function h(mixed $v): string
{
    return htmlspecialchars(
        (string)$v,
        ENT_QUOTES|ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function csrf(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf']=bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf'];
}

function checkCsrf(): void
{
    if (
        empty($_POST['csrf']) ||
        !hash_equals(csrf(),(string)$_POST['csrf'])
    ) {
        http_response_code(403);
        exit('CSRF rejected');
    }
}

function admin(): ?array
{
    return $_SESSION['admin'] ?? null;
}

function rank(string $role): int
{
    return match($role) {
        'owner'=>40,
        'admin'=>30,
        'moderator'=>20,
        'viewer'=>10,
        default=>0
    };
}

function canPermission(string $permission): bool
{
    global $db;
    return AdminRbac::can($db, admin(), $permission);
}

function requirePermission(string $permission): void
{
    global $db;
    AdminRbac::require($db, admin(), $permission);
}

function requireRank(int $rank): void
{
    global $db;

    $a=admin();

    if (!$a) {
        throw new RuntimeException('Authentication required.');
    }

    $role=(string)($a['role'] ?? '');

    // Preserve the historical built-in role behavior exactly.
    if (AdminRbac::isBuiltInRole($role)) {
        if (rank($role)<$rank) {
            throw new RuntimeException('Insufficient permissions.');
        }
        return;
    }

    $permission=AdminRbac::permissionForContext(
        isset($_POST['action']) ? (string)$_POST['action'] : null,
        isset($_GET['page']) ? (string)$_GET['page'] : null,
        $rank
    );

    if ($permission === null || !AdminRbac::can($db,$a,$permission)) {
        throw new RuntimeException('Insufficient permissions.');
    }
}

/**
 * The main admin form dispatcher must enforce the same game-role boundary as
 * the extracted accounts module. Game owner/elder roles must not be mutable
 * through a lower-ranked administrator account.
 */
function adminRequireGameAccountPrivilege(
    PDO $db,
    int $accountId,
    ?int $requestedRolePriority = null
): void {
    if ($accountId <= 0) {
        throw new RuntimeException('Invalid account.');
    }

    $stmt = $db->prepare(
        'SELECT COALESCE(r.code,\'user\') AS game_role,
                COALESCE(r.priority,0) AS game_priority
         FROM accounts a LEFT JOIN roles r ON r.id=a.role_id
         WHERE a.account_id=:id LIMIT 1'
    );
    $stmt->execute(['id' => $accountId]);
    $target = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$target) {
        throw new RuntimeException('Account not found.');
    }

    $actorRank = rank((string)(admin()['role'] ?? ''));
    if (GameAccountPrivilegePolicy::ownerRequired(
        $actorRank,
        (string)$target['game_role'],
        (int)$target['game_priority'],
        $requestedRolePriority
    )) {
        // A custom admin role can carry players.manage while rank() returns
        // zero. requireRank(40) maps custom roles to the current action's
        // permission, so it is not sufficient to enforce owner-only access.
        if ((string)(admin()['role'] ?? '') !== 'owner') {
            throw new RuntimeException('Only the owner can manage a privileged game account.');
        }
        requireRank(40);
    }
}

function canAdminPage(string $pageKey): bool
{
    global $db;

    $a=admin();
    if (!$a) {
        return false;
    }

    // News publishing is reserved to the actual owner, not every built-in role.
    if ($pageKey === 'news') {
        return (string)($a['role'] ?? '') === 'owner';
    }

    if ($pageKey === 'admins') return canPermission('self.security') || canPermission('admins.manage');
    if ($pageKey === 'advanced') return canPermission('system.manage');

    $permission=AdminRbac::permissionForContext(null,$pageKey,0);
    return $permission !== null && AdminRbac::can($db,$a,$permission);
}

function flash(string $text,string $type='ok'): void
{
    $_SESSION['flash']=[
        'text'=>$text,
        'type'=>$type
    ];
}

function audit(
    PDO $db,
    string $action,
    ?string $target=null,
    mixed $metadata=null
): void {
    $a=admin();

    $q=$db->prepare(
        'INSERT INTO admin_audit_logs
         (admin_user_id,username,action,target,metadata,ip)
         VALUES (:id,:user,:action,:target,:meta,:ip)'
    );

    $q->execute([
        'id'=>$a['id'] ?? null,
        'user'=>$a['username'] ?? 'unknown',
        'action'=>$action,
        'target'=>$target,
        'meta'=>$metadata===null
            ? null
            : json_encode(
                $metadata,
                JSON_UNESCAPED_UNICODE|
                JSON_UNESCAPED_SLASHES
            ),
        'ip'=>\MuchoCore\Http\ClientIp::resolve($_SERVER)
    ]);
}

function rootOp(string $op): string
{
    $allowed=[
        'status',
        'nginx-test',
        'nginx-reload',
        'php-restart',
        'cloudflare-restart',
        'composer',
        'migrate',
        'backup-code',
        'backup-db',
        'error-log',
        'access-log',
        'php-log',
        'cloudflare-log'
    ];

    if (!in_array($op,$allowed,true)) {
        throw new RuntimeException('Operation denied.');
    }

    $ops='/usr/local/sbin/mucho-admin-ops';

    if (!is_executable($ops)) {
        return 'This system operation is available on VPS installs only.';
    }

    return (string)shell_exec(
        'sudo '.$ops.' '.
        escapeshellarg($op).
        ' 2>&1'
    );
}

function tableExists(PDO $db,string $table): bool
{
    try {
        $q=$db->prepare(
            'SELECT 1
             FROM information_schema.tables
             WHERE table_schema=DATABASE()
               AND table_name=:table
             LIMIT 1'
        );

        $q->execute(['table'=>$table]);

        return (bool)$q->fetchColumn();
    } catch (Throwable) {
        return false;
    }
}

function countTable(PDO $db,string $table): int
{
    if (!tableExists($db,$table)) {
        return 0;
    }

    return (int)$db->query(
        "SELECT COUNT(*) FROM `$table`"
    )->fetchColumn();
}

function postLocal(string $path,array $data): string
{
    if (
        !preg_match(
            '~^/[A-Za-z0-9_./-]+\.php$~',
            $path
        )
    ) {
        throw new RuntimeException('Invalid endpoint.');
    }

    $accountUrl=(string)(
        Environment::get('MUCHO_ACCOUNT_URL', '')
        ?: 'https://localhost'
    );

    $publicHost=(string)(
        parse_url($accountUrl,PHP_URL_HOST)
        ?: 'localhost'
    );

    $ctx=stream_context_create([
        'http'=>[
            'method'=>'POST',
            'header'=>
                "Content-Type: application/x-www-form-urlencoded\r\n".
                "Host: ".$publicHost."\r\n",
            'content'=>http_build_query($data),
            'timeout'=>10,
            'ignore_errors'=>true
        ]
    ]);

    // The app and Caddy run in separate Docker containers. Reach Caddy by
    // service name instead of using the app container's 127.0.0.1.
    $r=@file_get_contents(
        'http://caddy'.$path,
        false,
        $ctx
    );

    return $r===false ? 'REQUEST_FAILED' : $r;
}

/* =========================================================
   TOTP
========================================================= */

function b32decode(string $secret): string
{
    $alphabet='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $secret=strtoupper(
        preg_replace('/[^A-Z2-7]/','',$secret)
    );

    $bits='';

    foreach(str_split($secret) as $c) {
        $p=strpos($alphabet,$c);

        if ($p===false) continue;

        $bits.=str_pad(decbin($p),5,'0',STR_PAD_LEFT);
    }

    $out='';

    foreach(str_split($bits,8) as $byte) {
        if (strlen($byte)===8) {
            $out.=chr(bindec($byte));
        }
    }

    return $out;
}

function totp(string $secret,int $offset=0): string
{
    $counter=intdiv(time(),30)+$offset;
    $bin=pack('N*',0).pack('N*',$counter);

    $hash=hash_hmac(
        'sha1',
        $bin,
        b32decode($secret),
        true
    );

    $o=ord(substr($hash,-1))&15;

    $code=(
        ((ord($hash[$o])&127)<<24) |
        ((ord($hash[$o+1])&255)<<16) |
        ((ord($hash[$o+2])&255)<<8) |
        (ord($hash[$o+3])&255)
    ) % 1000000;

    return str_pad((string)$code,6,'0',STR_PAD_LEFT);
}

function verifyTotp(string $secret,string $code): bool
{
    if (!preg_match('/^\d{6}$/',$code)) {
        return false;
    }

    return hash_equals(totp($secret,-1),$code)
        || hash_equals(totp($secret,0),$code)
        || hash_equals(totp($secret,1),$code);
}

function newTotpSecret(): string
{
    $alphabet='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $out='';

    for($i=0;$i<32;$i++) {
        $out.=$alphabet[random_int(0,31)];
    }

    return $out;
}

function generateAdminRecoveryCodes(PDO $db,int $adminId,int $count=10): array
{
    if ($adminId<=0 || $count<1 || $count>20) {
        throw new RuntimeException('Invalid recovery code request.');
    }

    if (!tableExists($db,'admin_recovery_codes')) {
        throw new RuntimeException('Recovery-code storage is unavailable. Run database migrations first.');
    }

    $db->prepare(
        'DELETE FROM admin_recovery_codes WHERE admin_user_id=:id AND used_at IS NULL'
    )->execute(['id'=>$adminId]);

    $codes=[];

    for ($i=0;$i<$count;$i++) {
        $raw=strtoupper(bin2hex(random_bytes(6)));
        $display=substr($raw,0,4).'-'.substr($raw,4,4).'-'.substr($raw,8,4);

        $q=$db->prepare(
            'INSERT INTO admin_recovery_codes
             (admin_user_id,code_hash)
             VALUES (:admin,:hash)'
        );

        $q->execute([
            'admin'=>$adminId,
            'hash'=>password_hash($display,PASSWORD_DEFAULT)
        ]);

        $codes[]=$display;
    }

    return $codes;
}

function verifyAdminRecoveryCode(PDO $db,int $adminId,string $input): bool
{
    $normalized=strtoupper(trim($input));
    $normalized=preg_replace('/[^A-Z0-9]/','',$normalized) ?? '';

    if ($adminId<=0 || strlen($normalized)!==12 || !tableExists($db,'admin_recovery_codes')) {
        return false;
    }

    $rows=$db->prepare(
        'SELECT id,code_hash
         FROM admin_recovery_codes
         WHERE admin_user_id=:admin
           AND used_at IS NULL
         ORDER BY id
         LIMIT 20'
    );

    $rows->execute(['admin'=>$adminId]);

    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $candidate=(string)$row['code_hash'];
        $probe=substr($normalized,0,4).'-'.substr($normalized,4,4).'-'.substr($normalized,8,4);

        if (!password_verify($probe,$candidate)) {
            continue;
        }

        $used=$db->prepare(
            'UPDATE admin_recovery_codes
             SET used_at=UTC_TIMESTAMP()
             WHERE id=:id
               AND used_at IS NULL'
        );
        $used->execute(['id'=>(int)$row['id']]);

        return $used->rowCount()===1;
    }

    return false;
}

function countUnusedAdminRecoveryCodes(PDO $db,int $adminId): int
{
    if ($adminId<=0 || !tableExists($db,'admin_recovery_codes')) {
        return 0;
    }

    $q=$db->prepare(
        'SELECT COUNT(*)
         FROM admin_recovery_codes
         WHERE admin_user_id=:id
           AND used_at IS NULL'
    );
    $q->execute(['id'=>$adminId]);

    return (int)$q->fetchColumn();
}


function totpProvisioningUri(
    string $secret,
    string $account,
    string $issuer
): string {
    $issuer=trim($issuer) !== ''
        ? trim($issuer)
        : 'MuchoCore';

    $account=trim($account) !== ''
        ? trim($account)
        : 'admin';

    return 'otpauth://totp/'.
        rawurlencode($issuer).':'.rawurlencode($account).
        '?secret='.rawurlencode($secret).
        '&issuer='.rawurlencode($issuer).
        '&algorithm=SHA1'.
        '&digits=6'.
        '&period=30';
}


function muchAdminPasskeyService(PDO $db): AdminPasskeyService
{
    global $branding;

    $name=trim((string)($branding['server_name'] ?? 'MuchoCore'));
    if($name===''){
        $name='MuchoCore';
    }

    return new AdminPasskeyService(
        $db,
        mb_substr($name,0,64,'UTF-8').' Admin'
    );
}

function muchPasskeyJson(mixed $payload,int $status=200): never
{
    if (adminIsPlain() && is_array($payload) && isset($payload['redirect'])) {
        $payload['redirect']=adminPlainUrl((string)$payload['redirect']);
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES
    );
    exit;
}

function muchPasskeyBody(): array
{
    $raw=(string)file_get_contents('php://input');
    $data=json_decode($raw,true);

    if(!is_array($data)){
        muchPasskeyJson(['ok'=>false,'error'=>'Invalid request body.'],400);
    }

    return $data;
}

function checkPasskeyCsrf(): void
{
    $token=(string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');

    if($token==='' || !hash_equals(csrf(),$token)){
        muchPasskeyJson(['ok'=>false,'error'=>'CSRF rejected.'],403);
    }
}

function muchPasskeyRateFile(): string
{
    $ip=\MuchoCore\Http\ClientIp::resolve($_SERVER);
    return '/tmp/mucho-admin-passkey-'.hash('sha256',$ip);
}

function muchPasskeyRateState(string $rate): array
{
    $state=['start'=>time(),'tries'=>0];

    if(is_file($rate)){
        $candidate=json_decode((string)file_get_contents($rate),true);
        if(is_array($candidate)){
            $state=array_merge($state,$candidate);
        }
    }

    if(time()-(int)$state['start']>900){
        $state=['start'=>time(),'tries'=>0];
    }

    return $state;
}

function muchPasskeyRateFailure(string $rate,array $state): void
{
    $state['tries']=(int)$state['tries']+1;
    file_put_contents(
        $rate,
        json_encode($state),
        LOCK_EX
    );
}

function establishAdminSession(array $row): void
{
    global $db;
    $query = $db->prepare('SELECT password_hash FROM admin_users WHERE id=:id AND is_active=1 LIMIT 1');
    $query->execute(['id' => (int) $row['id']]);
    $passwordHash = $query->fetchColumn();
    if (!is_string($passwordHash) || $passwordHash === '') {
        throw new RuntimeException('Administrator is no longer active.');
    }
    session_regenerate_id(true);
    $_SESSION['admin_password_fingerprint'] = hash('sha256', $passwordHash);

    $_SESSION['admin']=[
        'id'=>(int)$row['id'],
        'username'=>(string)$row['username'],
        'role'=>(string)$row['role']
    ];

    $_SESSION['admin_login_at']=time();
    $_SESSION['admin_last_activity']=time();
    $_SESSION['csrf']=bin2hex(random_bytes(32));
}


/* =========================================================
   Passkey authentication
========================================================= */

$passkeyAction=(string)($_GET['passkey'] ?? '');

if($passkeyAction!==''){
    try{
        if($_SERVER['REQUEST_METHOD']!=='POST'){
            muchPasskeyJson(['ok'=>false,'error'=>'POST required.'],405);
        }

        if($passkeyAction==='register-options'){
            if(!admin()){
                muchPasskeyJson(['ok'=>false,'error'=>'Authentication required.'],401);
            }

            checkPasskeyCsrf();

            if(!tableExists($db,'admin_passkeys')){
                muchPasskeyJson(['ok'=>false,'error'=>'Passkey storage is unavailable. Run migrations first.'],503);
            }

            $me=(int)admin()['id'];
            $q=$db->prepare(
                'SELECT username
                 FROM admin_users
                 WHERE id=:id AND is_active=1
                 LIMIT 1'
            );
            $q->execute(['id'=>$me]);
            $username=(string)($q->fetchColumn() ?: '');

            if($username===''){
                muchPasskeyJson(['ok'=>false,'error'=>'Administrator account is unavailable.'],409);
            }

            $args=muchAdminPasskeyService($db)->registrationOptions(
                $me,
                $username
            );

            muchPasskeyJson($args);
        }

        if($passkeyAction==='register-verify'){
            if(!admin()){
                muchPasskeyJson(['ok'=>false,'error'=>'Authentication required.'],401);
            }

            checkPasskeyCsrf();

            if(!tableExists($db,'admin_passkeys')){
                muchPasskeyJson(['ok'=>false,'error'=>'Passkey storage is unavailable. Run migrations first.'],503);
            }

            $payload=muchPasskeyBody();
            $label=trim((string)($payload['label'] ?? ''));
            $payload['label']=mb_substr($label,0,120,'UTF-8');

            $record=muchAdminPasskeyService($db)->verifyRegistration(
                (int)admin()['id'],
                $payload
            );

            audit(
                $db,
                'passkey.register',
                'admin:'.(int)admin()['id'],
                ['passkey_id'=>(int)$record['id']]
            );

            muchPasskeyJson([
                'ok'=>true,
                'passkey'=>$record
            ]);
        }

        if($passkeyAction==='revoke'){
            if(!admin()){
                muchPasskeyJson(['ok'=>false,'error'=>'Authentication required.'],401);
            }

            checkPasskeyCsrf();

            if(!tableExists($db,'admin_passkeys')){
                muchPasskeyJson(['ok'=>false,'error'=>'Passkey storage is unavailable. Run migrations first.'],503);
            }

            $payload=muchPasskeyBody();
            $id=(int)($payload['passkey_id'] ?? 0);

            if($id<=0){
                muchPasskeyJson(['ok'=>false,'error'=>'Invalid passkey.'],400);
            }

            $deleted=muchAdminPasskeyService($db)->deleteForAdmin(
                (int)admin()['id'],
                $id
            );

            if(!$deleted){
                muchPasskeyJson(['ok'=>false,'error'=>'Passkey not found.'],404);
            }

            audit(
                $db,
                'passkey.revoke',
                'admin:'.(int)admin()['id'],
                ['passkey_id'=>$id]
            );

            muchPasskeyJson(['ok'=>true]);
        }

        if($passkeyAction==='login-options'){
            $service=muchAdminPasskeyService($db);
            $args=$service->loginOptions();
            muchPasskeyJson($args);
        }

        if($passkeyAction==='login-verify'){
            $rate= muchPasskeyRateFile();
            $state=muchPasskeyRateState($rate);

            if((int)$state['tries']>=8){
                muchPasskeyJson(['ok'=>false,'error'=>'Too many attempts.'],429);
            }

            if(!tableExists($db,'admin_passkeys')){
                muchPasskeyJson(['ok'=>false,'error'=>'Passkey storage is unavailable. Run migrations first.'],503);
            }

            try{
                $result=muchAdminPasskeyService($db)->verifyLogin(
                    muchPasskeyBody()
                );
            }catch(\Throwable $e){
                muchPasskeyRateFailure($rate,$state);
                muchPasskeyJson(['ok'=>false,'error'=>'Passkey authentication failed.'],401);
            }

            @unlink($rate);

            $adminRow=[
                'id'=>(int)$result['admin']['id'],
                'username'=>(string)$result['admin']['username'],
                'role'=>(string)$result['admin']['role']
            ];

            if(!empty($result['requires_totp'])){
                $_SESSION['pending_passkey_admin']=[
                    'id'=>$adminRow['id'],
                    'created_at'=>time()
                ];

                audit(
                    $db,
                    'login.passkey.pending_totp',
                    (string)$adminRow['username']
                );

                muchPasskeyJson([
                    'ok'=>true,
                    'requires_totp'=>true
                ]);
            }

            establishAdminSession($adminRow);
            audit(
                $db,
                'login.passkey',
                (string)$adminRow['username']
            );

            muchPasskeyJson([
                'ok'=>true,
                'redirect'=>'/admin/'
            ]);
        }

        if($passkeyAction==='login-totp'){
            $pending=$_SESSION['pending_passkey_admin'] ?? null;

            if(!is_array($pending)){
                muchPasskeyJson(['ok'=>false,'error'=>'Passkey verification expired. Start again.'],401);
            }

            if(time()-(int)($pending['created_at'] ?? 0)>300){
                unset($_SESSION['pending_passkey_admin']);
                muchPasskeyJson(['ok'=>false,'error'=>'Passkey verification expired. Start again.'],401);
            }

            $payload=muchPasskeyBody();
            $otp=trim((string)($payload['otp'] ?? ''));
            $id=(int)($pending['id'] ?? 0);

            if($id<=0){
                unset($_SESSION['pending_passkey_admin']);
                muchPasskeyJson(['ok'=>false,'error'=>'Passkey verification expired. Start again.'],401);
            }

            $q=$db->prepare(
                'SELECT id,username,role,totp_secret,is_active
                 FROM admin_users
                 WHERE id=:id
                 LIMIT 1'
            );
            $q->execute(['id'=>$id]);
            $row=$q->fetch(PDO::FETCH_ASSOC) ?: null;

            if(
                $row===null ||
                empty($row['is_active']) ||
                empty($row['totp_secret'])
            ){
                unset($_SESSION['pending_passkey_admin']);
                muchPasskeyJson(['ok'=>false,'error'=>'Second-factor verification failed.'],401);
            }

            $ok=verifyTotp((string)$row['totp_secret'],$otp);
            $usedRecovery=false;

            if(!$ok){
                $usedRecovery=verifyAdminRecoveryCode(
                    $db,
                    (int)$row['id'],
                    $otp
                );
                $ok=$usedRecovery;
            }

            if(!$ok){
                muchPasskeyJson(['ok'=>false,'error'=>'Invalid second factor.'],401);
            }

            unset($_SESSION['pending_passkey_admin']);
            establishAdminSession($row);

            audit(
                $db,
                $usedRecovery
                    ? 'login.passkey.recovery_code'
                    : 'login.passkey',
                (string)$row['username']
            );

            muchPasskeyJson([
                'ok'=>true,
                'redirect'=>'/admin/'
            ]);
        }

        muchPasskeyJson(['ok'=>false,'error'=>'Unknown passkey action.'],404);
    }catch(\Throwable){
        muchPasskeyJson(['ok'=>false,'error'=>'Passkey operation failed.'],500);
    }
}


function muchAdminSetupBaseUrl(): string
{
    // Administrator invitations are credentials. Never build them from the
    // user-controlled Host or X-Forwarded-* request headers.
    $configured=trim((string)(
        Environment::get('MUCHO_PUBLIC_URL', '')
        ?: Environment::get('MUCHO_ACCOUNT_URL', '')
        ?: Environment::get('MUCHO_ADMIN_MAIL_ORIGIN', '')
        ?: ''
    ));
    $parts=parse_url($configured);
    if (!is_array($parts) ||
        ($parts['scheme'] ?? '')!=='https' ||
        empty($parts['host']) ||
        !preg_match('/^[a-z0-9.-]+$/iD',(string)$parts['host']) ||
        isset($parts['user']) || isset($parts['pass']) ||
        isset($parts['port']) || isset($parts['query']) ||
        isset($parts['fragment']) ||
        (isset($parts['path']) && $parts['path'] !== '/')) {
        throw new RuntimeException(
            'Set MUCHO_PUBLIC_URL (or MUCHO_ACCOUNT_URL) to the public HTTPS root before inviting administrators.'
        );
    }
    return 'https://'.strtolower((string)$parts['host']).'/admin/';
}

function muchAdminRenderPasswordSetup(PDO $db,string $token): never
{
    if (adminIsPlain()) adminPlainStartOutput();
    $token=trim($token);

    if (
        $token==='' ||
        strlen($token)!==64 ||
        !preg_match('/^[A-Za-z0-9_-]+$/D',$token)
    ) {
        http_response_code(400);
        exit('Invalid password setup link.');
    }

    $tokenHash=hash('sha256',$token);
    $q=$db->prepare(
        'SELECT id,username
         FROM admin_users
         WHERE password_must_set=1
           AND password_setup_token_hash=:token
           AND password_setup_expires_at>UTC_TIMESTAMP()
           AND is_active=1
         LIMIT 1'
    );
    $q->execute(['token'=>$tokenHash]);
    $row=$q->fetch(PDO::FETCH_ASSOC) ?: null;

    $error='';
    $success=false;

    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (
            empty($_POST['csrf']) ||
            !hash_equals(csrf(),(string)$_POST['csrf'])
        ) {
            http_response_code(403);
            exit('CSRF rejected');
        }

        $password=(string)($_POST['password'] ?? '');
        $confirm=(string)($_POST['password_confirm'] ?? '');

        if (!$row) {
            $error='This password setup link is invalid or expired.';
        } elseif (strlen($password)<12 || strlen($password)>72 ||
                  preg_match('/[\\x00-\\x1F\\x7F]/',$password)) {
            $error='Password must contain 12–72 bytes without control characters.';
        } elseif ($password!==$confirm) {
            $error='Passwords do not match.';
        } else {
            $db->beginTransaction();
            try {
                $update=$db->prepare(
                    'UPDATE admin_users
                     SET password_hash=:hash,
                         password_must_set=0,
                         password_setup_token_hash=NULL,
                         password_setup_expires_at=NULL
                     WHERE id=:id
                       AND password_must_set=1
                       AND password_setup_token_hash=:token
                       AND password_setup_expires_at>UTC_TIMESTAMP()'
                );
                $update->execute([
                    'hash'=>password_hash($password,PASSWORD_DEFAULT),
                    'id'=>(int)$row['id'],
                    'token'=>$tokenHash
                ]);

                if ($update->rowCount()!==1) {
                    $db->rollBack();
                    $error='This password setup link is invalid or expired.';
                } else {
                    // Previous bearer sessions must not reactivate after
                    // a recovery link finishes setting the new password.
                    $db->prepare('UPDATE mucho_admin_client_tokens
                        SET revoked_at=UTC_TIMESTAMP()
                        WHERE admin_user_id=:id AND revoked_at IS NULL')
                        ->execute(['id'=>(int)$row['id']]);
                    $db->commit();
                    $success=true;
                }
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                throw $e;
            }
        }
    }

    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Set administrator password</title>
<style>
body{margin:0;min-height:100vh;display:grid;place-items:center;background:#07090f;color:#f4f7ff;font-family:system-ui,sans-serif}
.card{width:min(460px,calc(100% - 32px));padding:28px;border:1px solid #263246;border-radius:18px;background:#0f1520;box-sizing:border-box}
h1{margin:0 0 7px;font-size:24px}p{color:#8996aa;line-height:1.55}
label{display:block;margin:14px 0 7px;color:#bfc9d9;font-size:12px;font-weight:700}
input{width:100%;box-sizing:border-box;padding:12px;border-radius:10px;border:1px solid #2a374b;background:#090d14;color:#fff;font-size:14px}
button{width:100%;margin-top:15px;padding:12px;border:0;border-radius:10px;background:#6f63ff;color:#fff;font-weight:800;cursor:pointer}
.err{margin:12px 0;padding:10px;border-radius:10px;background:#32171b;border:1px solid #653038;color:#ffb7bd}
.ok{margin:12px 0;padding:11px;border-radius:10px;background:#123226;border:1px solid #23583f;color:#8ce7b4}
.small{font-size:11px;color:#69778d}
</style>
<link rel="stylesheet" href="/admin/silk.css?v=2">
</head>
<body class="mc-setup"><div class="mc-sky" aria-hidden="true"></div>
<main class="card"><div class="mc-landscape" aria-hidden="true"></div>
<h1>Set your administrator password</h1>
<?php if($row): ?>
<p>Welcome, <b><?=h((string)$row['username'])?></b>. Create your own password before signing in to MuchoCore.</p>
<?php endif; ?>

<?php if($error!==''): ?>
<div class="err"><?=h($error)?></div>
<?php endif; ?>

<?php if($success): ?>
<div class="ok">Password created successfully.</div>
<p><a href="/admin/" style="color:#a69fff">Continue to administrator login</a></p>
<?php elseif($row): ?>
<form method="post" action="/admin/">
<input type="hidden" name="csrf" value="<?=csrf()?>">
<input type="hidden" name="action" value="admin-password-setup">
<input type="hidden" name="setup" value="<?=h($token)?>">
<label for="password">New password</label>
<input id="password" type="password" name="password" autocomplete="new-password" minlength="12" maxlength="72" required>
<label for="password_confirm">Confirm password</label>
<input id="password_confirm" type="password" name="password_confirm" autocomplete="new-password" minlength="12" maxlength="72" required>
<button>Create password</button>
</form>
<p class="small">This one-time setup link expires in 24 hours.</p>
<?php else: ?>
<p>This password setup link is invalid or expired. Ask the server owner to create a new administrator invitation.</p>
<?php endif; ?>
</main>
</body>
</html>
<?php
    exit;
}

$setupToken=(string)($_GET['setup'] ?? '');
if (
    $setupToken!=='' ||
    (string)($_POST['action'] ?? '')==='admin-password-setup'
) {
    if ($setupToken==='') {
        $setupToken=trim((string)($_POST['setup'] ?? ''));
    }

    muchAdminRenderPasswordSetup($db,$setupToken);
}

require_once __DIR__.'/email-recovery.php';
muchoAdminEmailRoute($db);

if (isset($_GET['file_recovery'])) {
    require_once dirname(__DIR__, 2).'/compat/php7/admin-file-recovery-page.php';
    $recoveryIp = \MuchoCore\Http\ClientIp::resolve($_SERVER);
    $recoveryLimiter = new \MuchoCore\Security\RateLimiter();
    muchoAdminFileRecoveryPage(
        $db, false, (int)(admin()['id'] ?? 0), $__muchoIsHttps, csrf(),
        '/admin/', '/assets/admin-file-recovery.js',
        static function (string $mode, int $id) use ($recoveryIp, $recoveryLimiter): bool {
            return $recoveryLimiter->allowStrict('admin-file-' . $mode . '-ip|' . $recoveryIp, 10, 900)
                && ($mode !== 'setup' || $recoveryLimiter->allowStrict('admin-file-issue|' . $id, 5, 900));
        },
        static function (int $id, string $password, string $otp) use ($db): bool {
            $query = $db->prepare('SELECT password_hash,totp_secret FROM admin_users
                WHERE id=? AND is_active=1 AND password_must_set=0');
            $query->execute([$id]);
            $account = $query->fetch(PDO::FETCH_ASSOC);
            return $account && password_verify($password, $account['password_hash'])
                && (empty($account['totp_secret']) || verifyTotp($account['totp_secret'], trim($otp))
                    || verifyAdminRecoveryCode($db, $id, trim($otp)));
        }
    );
}

/* =========================================================
   LOGIN
========================================================= */

if (isset($_POST['login'])) {
    $user=trim((string)($_POST['username'] ?? ''));
    $password=(string)($_POST['password'] ?? '');
    $otp=trim((string)($_POST['otp'] ?? ''));

    $ip=\MuchoCore\Http\ClientIp::resolve($_SERVER);
    $rate='/tmp/mucho-admin-'.hash('sha256',$ip);

    $state=[
        'start'=>time(),
        'tries'=>0
    ];

    if (is_file($rate)) {
        $x=json_decode(
            (string)file_get_contents($rate),
            true
        );

        if (is_array($x)) $state=$x;
    }

    if (time()-(int)$state['start']>900) {
        $state=[
            'start'=>time(),
            'tries'=>0
        ];
    }

    if ((int)$state['tries']>=8) {
        $loginError='Too many attempts.';
    } else {
        $q=$db->prepare(
            'SELECT *
             FROM admin_users
             WHERE username=:u
               AND is_active=1
             LIMIT 1'
        );

        $q->execute(['u'=>$user]);
        $row=$q->fetch(PDO::FETCH_ASSOC) ?: null;

        $passwordOk=$row
            && $password!==''
            && password_verify(
                $password,
                $row['password_hash']
            );

        $ok=$passwordOk;
        $usedRecovery=false;

        if (
            $ok &&
            !empty($row['totp_secret'])
        ) {
            $ok=verifyTotp(
                $row['totp_secret'],
                $otp
            );

            if (!$ok) {
                $usedRecovery=verifyAdminRecoveryCode(
                    $db,
                    (int)$row['id'],
                    $otp
                );
                $ok=$usedRecovery;
            }
        }

        if ($ok) {
            session_regenerate_id(true);

            $_SESSION['admin']=[
                'id'=>(int)$row['id'],
                'username'=>$row['username'],
                'role'=>$row['role']
            ];

            $_SESSION['admin_login_at']=time();
            $_SESSION['admin_last_activity']=time();
            $_SESSION['admin_password_fingerprint']=hash('sha256',(string)$row['password_hash']);

            $_SESSION['csrf']=bin2hex(random_bytes(32));

            @unlink($rate);

            audit(
                $db,
                $usedRecovery ? 'login.recovery_code' : 'login'
            );

            header('Location:/admin/');
            exit;
        }

        $state['tries']++;

        file_put_contents(
            $rate,
            json_encode($state),
            LOCK_EX
        );

        $loginError='Invalid credentials.';
    }
}

if (isset($_GET['logout'])) {
    if (admin()) {
        audit($db,'logout');
    }

    $_SESSION=[];
    session_destroy();

    header('Location:/admin/');
    exit;
}

/* =========================================================
   WEB CLIENT PATCHER DOWNLOAD
========================================================= */

if (admin() && isset($_GET['client_download'])) {
    handleClientPatcherDownload($rootDir);
}

if (admin() && isset($_GET['android_download'])) {
    handleAndroidPatcherDownload($rootDir);
}

if (admin() && isset($_GET['client_file'])) {
    tenantClientDownload($rootDir);
}

/* =========================================================
   BACKUP DOWNLOAD
========================================================= */

if (admin() && isset($_GET['download'])) {
    requirePermission('backups.download');

    $name=basename((string)$_GET['download']);

    if (!preg_match('/^[A-Za-z0-9._-]+$/',$name)) {
        exit('Invalid file');
    }

    $file=BACKUP_DIR.'/'.$name;

    if (!is_file($file)) {
        http_response_code(404);
        exit('Not found');
    }

    audit($db,'backup.download',$name);

    header('Content-Type: application/octet-stream');
    header(
        'Content-Disposition: attachment; filename="'.
        str_replace('"','',$name).'"'
    );
    header('Content-Length: '.filesize($file));

    readfile($file);
    exit;
}

/* =========================================================
   LIVE AUDIT FEED
========================================================= */

if (admin() && isset($_GET['audit_feed'])) {
    requirePermission('audit.view');

    $rows=$db->query(
        'SELECT
            id,
            username,
            action,
            target,
            created_at
         FROM admin_audit_logs
         ORDER BY id DESC
         LIMIT 20'
    )->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

    echo json_encode(
        [
            'ok'=>true,
            'server_time'=>gmdate('c'),
            'events'=>$rows
        ],
        JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES
    );
    exit;
}

/* =========================================================
   LOGIN PAGE
========================================================= */

if (! admin()):
if (adminIsPlain()) adminPlainStartOutput();
else ob_start();
?>
<!doctype html>
<html lang="en">
<head>
<link rel="icon" href="/assets/muchocore-favicon-v4.png" type="image/png" sizes="64x64">
<link rel="apple-touch-icon" href="/assets/muchocore-icon.png?v=3">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=h($branding['server_name'])?> Control</title>
<style>
:root{
--bg:#070910;
--sidebar:#0b0f16;
--panel:#111620;
--panel2:#151b27;
--panel3:#1a2130;
--border:#242d3c;
--border2:#303a4d;
--text:#f2f5ff;
--muted:#8995aa;
--accent:#7866ff;
--accent2:#9688ff;
--green:#40dc9c;
--red:#ff6477;
--yellow:#ffc95f;
--shadow:0 18px 60px rgba(0,0,0,.25);
--sidebar-width:245px
}

*{box-sizing:border-box}

html{scroll-behavior:smooth}

body{
margin:0;
background:
radial-gradient(circle at 85% -10%,rgba(120,102,255,.09),transparent 34%),
var(--bg);
color:var(--text);
font-family:Inter,system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;
font-size:14px
}

a{color:inherit;text-decoration:none}

button,input,select,textarea{font:inherit}

.shell{display:flex;min-height:100vh}

/* SIDEBAR */

aside{
position:fixed;
inset:0 auto 0 0;
z-index:50;
width:var(--sidebar-width);
background:rgba(11,15,22,.96);
backdrop-filter:blur(18px);
border-right:1px solid var(--border);
padding:14px 11px;
overflow-y:auto;
transition:.22s ease
}

.brandrow{
display:flex;
align-items:center;
justify-content:space-between;
gap:8px;
padding:5px 7px 17px
}

.logo{
font-size:21px;
font-weight:900;
letter-spacing:-.7px
}

.logo b{color:var(--accent2)}

.sidebar-toggle{
width:34px;
height:34px;
padding:0;
display:grid;
place-items:center;
background:var(--panel2);
border:1px solid var(--border);
border-radius:9px
}

.nav-title{
font-size:10px;
font-weight:800;
letter-spacing:.11em;
text-transform:uppercase;
color:#596579;
padding:16px 11px 6px
}

.admin-nav a{
display:flex;
align-items:center;
min-height:39px;
padding:9px 11px;
margin:2px 0;
border-radius:9px;
color:#9ca8ba;
font-size:13px;
font-weight:570;
transition:.13s ease
}

.admin-nav a:hover{
background:#161c27;
color:#fff
}

.admin-nav a.on{
background:linear-gradient(135deg,#28234a,#1d2031);
box-shadow:inset 0 0 0 1px #41396a;
color:#fff
}

.logout{
margin-top:14px!important;
color:#ff8996!important
}

/* COLLAPSED */

body.sidebar-collapsed aside{
width:74px
}

body.sidebar-collapsed main{
margin-left:74px;
width:calc(100% - 74px)
}

body.sidebar-collapsed .logo{
font-size:0
}

body.sidebar-collapsed  .logo:after{
content:var(--brand-initial,"M");
font-size:22px;
font-weight:900;
color:var(--accent2)
}

body.sidebar-collapsed .nav-title{
display:none
}

body.sidebar-collapsed .admin-nav a{
font-size:0;
justify-content:center
}

body.sidebar-collapsed .admin-nav a:after{
content:"•";
font-size:19px
}

/* MAIN */

main{
margin-left:var(--sidebar-width);
width:calc(100% - var(--sidebar-width));
min-height:100vh;
display:flex;
flex-direction:column;
padding:24px 28px 60px;
transition:.22s ease;
min-width:0
}

.head{
position:sticky;
top:0;
z-index:35;
display:flex;
align-items:center;
gap:18px;
justify-content:space-between;
margin:-24px -28px 20px;
padding:17px 28px;
background:rgba(7,9,16,.88);
backdrop-filter:blur(18px);
border-bottom:1px solid rgba(36,45,60,.75)
}

.head-title{
min-width:180px
}

h1{
margin:0;
font-size:24px;
letter-spacing:-.6px
}

h2{
font-size:17px;
margin:25px 0 11px
}

h3{margin:0 0 12px}

small,.muted{color:var(--muted)}

.user-pill{
display:flex;
align-items:center;
gap:8px;
background:var(--panel);
border:1px solid var(--border);
border-radius:999px;
padding:7px 11px;
white-space:nowrap
}

.avatar{
width:27px;height:27px;
display:grid;place-items:center;
border-radius:50%;
background:linear-gradient(145deg,var(--accent),#4b3db9);
font-weight:850
}

/* GLOBAL SEARCH */

.global-search{
flex:1;
max-width:630px;
display:flex;
align-items:center;
background:#0c1119;
border:1px solid var(--border);
border-radius:11px;
overflow:hidden;
transition:.15s
}

.global-search:focus-within{
border-color:#6055a4;
box-shadow:0 0 0 3px rgba(120,102,255,.1)
}

.global-search select,
.global-search input{
border:0!important;
border-radius:0!important;
background:transparent!important;
min-height:40px
}

.global-search select{
width:105px;
border-right:1px solid var(--border)!important
}

.global-search input{
flex:1;
min-width:80px
}

.global-search button{
margin:4px;
padding:8px 13px
}

/* CARDS */

.grid{
display:grid;
grid-template-columns:repeat(auto-fit,minmax(165px,1fr));
gap:12px
}

.boxgrid{
display:grid;
grid-template-columns:repeat(auto-fit,minmax(290px,1fr));
gap:12px
}

.card{
background:linear-gradient(145deg,var(--panel),#0f141d);
border:1px solid var(--border);
border-radius:13px;
padding:16px;
box-shadow:0 8px 28px rgba(0,0,0,.08)
}

.card:hover{
border-color:#303a4d
}

.value{
font-size:28px;
font-weight:850;
letter-spacing:-1px;
margin-top:5px
}

/* TABLE */

.table{
position:relative;
background:var(--panel);
border:1px solid var(--border);
border-radius:13px;
overflow:auto;
margin:12px 0;
box-shadow:0 8px 30px rgba(0,0,0,.08)
}

table{
width:100%;
border-collapse:separate;
border-spacing:0;
min-width:820px
}

th,td{
font-size:12.5px;
text-align:left;
padding:10px 11px;
border-bottom:1px solid #202836;
vertical-align:middle
}

th{
position:sticky;
top:0;
z-index:3;
background:#0e131c;
color:#8793a8;
font-size:11px;
font-weight:750;
letter-spacing:.025em
}

tr:last-child td{border-bottom:0}

tbody tr:hover td{
background:#151b25
}

/* INPUTS */

input,select,textarea{
background:#090d14;
color:#f3f6ff;
border:1px solid #293448;
border-radius:8px;
padding:8px 9px;
outline:none;
transition:.13s
}

input:focus,select:focus,textarea:focus{
border-color:#6659ae;
box-shadow:0 0 0 3px rgba(120,102,255,.1)
}

textarea{
width:100%;
min-height:115px;
resize:vertical
}

input[type="checkbox"]{
accent-color:var(--accent);
width:16px;
height:16px
}

/* BUTTONS */

button,.btn{
display:inline-flex;
align-items:center;
justify-content:center;
gap:6px;
border:0;
border-radius:8px;
padding:8px 11px;
background:linear-gradient(135deg,var(--accent),#6755df);
color:#fff;
font-weight:720;
cursor:pointer;
transition:.13s;
white-space:nowrap
}

button:hover,.btn:hover{
transform:translateY(-1px);
filter:brightness(1.08)
}

button:active,.btn:active{
transform:translateY(0)
}

.gray{
background:#252e3e!important;
color:#d7deeb!important
}

.red{
background:#472029!important;
color:#ff9daa!important
}

.green{
background:#174432!important;
color:#78e9b2!important
}

/* SEARCH */

.search{
display:flex;
gap:8px;
align-items:center;
flex-wrap:wrap;
margin:12px 0
}

.search input{
width:min(440px,100%);
min-height:39px
}

/* UI */

.row{
display:flex;
gap:9px;
flex-wrap:wrap;
align-items:center
}

.badge{
display:inline-flex;
align-items:center;
padding:4px 8px;
border-radius:999px;
background:#222a38;
border:1px solid #2b3444;
color:#afb9ca;
font-size:11px
}

.ok{color:var(--green)}
.bad{color:var(--red)}

.flash{
position:relative;
padding:12px 14px;
border-radius:10px;
background:#153126;
border:1px solid #25553f;
color:#82e6b3;
margin-bottom:15px;
box-shadow:var(--shadow)
}

.flash.error{
background:#35171d;
border-color:#56232d;
color:#ffa4af
}

pre{
background:#06090e;
border:1px solid var(--border);
border-radius:10px;
padding:14px;
white-space:pre-wrap;
overflow:auto;
max-height:570px;
font-size:12px;
line-height:1.55
}

.bar{
height:7px;
background:#252d3c;
border-radius:20px;
overflow:hidden;
margin-top:6px
}

.bar>i{
height:100%;
display:block;
background:linear-gradient(90deg,var(--accent),#a494ff);
border-radius:20px
}

.section-actions{
display:flex;
gap:8px;
flex-wrap:wrap;
margin-bottom:13px
}

.quick-grid{
display:grid;
grid-template-columns:repeat(auto-fit,minmax(160px,1fr));
gap:10px;
margin-bottom:17px
}

.quick-link{
padding:14px;
border:1px solid var(--border);
background:var(--panel);
border-radius:11px;
transition:.15s
}

.quick-link:hover{
border-color:#5d51a0;
background:#151b27;
transform:translateY(-1px)
}

/* MOBILE */

@media(max-width:950px){
.head{
flex-wrap:wrap
}
.global-search{
order:3;
max-width:none;
width:100%
}
}

@media(max-width:800px){
.shell{display:block}

aside{
position:static;
width:100%!important;
height:auto;
overflow:visible;
padding:10px
}

.brandrow{
padding-bottom:8px
}

.sidebar-toggle{display:none}

.admin-nav{
display:flex;
overflow-x:auto;
gap:4px;
padding-bottom:3px;
scrollbar-width:none
}

.admin-nav::-webkit-scrollbar{display:none}

.nav-title{display:none}

.admin-nav a,
body.sidebar-collapsed .admin-nav a{
font-size:12px;
white-space:nowrap;
justify-content:flex-start;
padding:9px 11px
}

body.sidebar-collapsed .admin-nav a:after{
display:none
}

.logout{margin-top:2px!important}

main,
body.sidebar-collapsed main{
margin:0;
width:100%;
padding:14px
}

.head{
position:static;
margin:-14px -14px 16px;
padding:14px;
background:#090c13
}

.head-title{
min-width:auto
}

h1{font-size:21px}

.user-pill{
padding:6px 9px
}

.global-search select{
width:95px
}

.card{
padding:14px
}

.table{
margin-left:-2px;
margin-right:-2px
}
}

@media(max-width:520px){
.user-pill .user-text{
display:none
}

.global-search button{
padding:8px 10px
}

.grid{
grid-template-columns:repeat(2,minmax(0,1fr))
}

.value{
font-size:23px
}

input,select{
max-width:100%
}
}

/* ==========================================================
   MUCHO MOBILE UX V4
========================================================== */

.mobile-menu-btn,
.mobile-overlay{
    display:none;
}

@media(max-width:800px){

    html,body{
        overflow-x:hidden;
    }

    body{
        background:#080a10;
    }

    /* OFF-CANVAS SIDEBAR */

    aside{
        position:fixed !important;
        z-index:1000;
        top:0;
        bottom:0;
        left:-290px;
        width:275px !important;
        height:100dvh;
        padding:14px 12px 28px;
        background:#0b0f16;
        border-right:1px solid #293143;
        overflow-y:auto;
        transition:left .22s ease;
        box-shadow:18px 0 55px rgba(0,0,0,.55);
    }

    body.mobile-menu-open aside{
        left:0;
    }

    .mobile-overlay{
        display:block;
        position:fixed;
        z-index:999;
        inset:0;
        background:rgba(0,0,0,.62);
        backdrop-filter:blur(2px);
        opacity:0;
        pointer-events:none;
        transition:opacity .2s ease;
    }

    body.mobile-menu-open .mobile-overlay{
        opacity:1;
        pointer-events:auto;
    }

    .brandrow{
        padding:5px 5px 15px;
    }

    .sidebar-toggle{
        display:none !important;
    }

    .nav-title{
        display:block !important;
        padding:16px 10px 5px;
        font-size:10px;
    }

    .admin-nav{
        display:block !important;
        overflow:visible !important;
    }

    .admin-nav a,
    body.sidebar-collapsed .admin-nav a{
        display:flex;
        justify-content:flex-start;
        width:100%;
        font-size:14px !important;
        padding:11px 12px;
        margin:3px 0;
        white-space:normal;
    }

    body.sidebar-collapsed .admin-nav a:after{
        display:none !important;
    }

    body.sidebar-collapsed .logo{
        font-size:21px !important;
    }

    body.sidebar-collapsed .logo:after{
        display:none;
    }

    /* MAIN */

    main,
    body.sidebar-collapsed main{
        margin-left:0 !important;
        width:100% !important;
        padding:14px 14px 55px;
    }

    /* HEADER */

    .head{
        position:sticky !important;
        top:0;
        z-index:80;
        display:grid !important;
        grid-template-columns:44px minmax(0,1fr) auto;
        gap:9px;
        align-items:center;
        margin:-14px -14px 17px !important;
        padding:11px 14px 12px !important;
        background:rgba(8,10,16,.96);
        border-bottom:1px solid #202736;
        backdrop-filter:blur(15px);
    }

    .mobile-menu-btn{
        display:grid;
        place-items:center;
        width:42px;
        height:42px;
        padding:0;
        border-radius:11px;
        font-size:20px;
        background:#171d29;
        border:1px solid #293347;
    }

    .head-title{
        min-width:0 !important;
    }

    .head-title h1{
        font-size:20px;
        line-height:1.15;
        white-space:nowrap;
        overflow:hidden;
        text-overflow:ellipsis;
    }

    .head-title small{
        display:block;
        margin-top:3px;
        white-space:nowrap;
        overflow:hidden;
        text-overflow:ellipsis;
    }

    .user-pill{
        width:40px;
        height:40px;
        padding:5px !important;
        justify-content:center;
    }

    .user-pill .avatar{
        width:28px;
        height:28px;
    }

    .user-text{
        display:none !important;
    }

    /* GLOBAL SEARCH */

    .global-search{
        grid-column:1 / -1;
        order:10;
        width:100% !important;
        max-width:none !important;
        min-width:0;
        display:grid;
        grid-template-columns:105px minmax(0,1fr) auto;
        gap:0;
        border-radius:11px;
        overflow:hidden;
    }

    .global-search select{
        width:105px !important;
        min-width:0;
    }

    .global-search input{
        width:100%;
        min-width:0;
    }

    .global-search button{
        margin:4px;
        padding:8px 11px;
    }

    /* CARDS */

    .grid{
        grid-template-columns:repeat(2,minmax(0,1fr)) !important;
        gap:9px;
    }

    .card{
        border-radius:13px;
        padding:14px;
    }

    .value{
        font-size:24px;
    }

    /* PLAYER CARDS */

    body[data-page="players"] .card{
        margin:10px 0 !important;
        overflow:hidden;
    }

    body[data-page="players"] .card > .row:first-child{
        margin-bottom:12px;
    }

    body[data-page="players"] .card form.row{
        display:grid !important;
        grid-template-columns:1fr 1fr;
        align-items:end;
        gap:9px;
        width:100%;
    }

    body[data-page="players"] .card form.row > input:not([type="hidden"]),
    body[data-page="players"] .card form.row > select{
        width:100% !important;
        max-width:none !important;
    }

    body[data-page="players"] .card form.row > input[name="username"],
    body[data-page="players"] .card form.row > input[name="email"]{
        grid-column:1 / -1;
    }

    body[data-page="players"] .card form.row > button{
        min-height:41px;
    }

    body[data-page="players"] .card form.row label{
        min-width:0;
    }

    body[data-page="players"] .card form.row label input{
        width:100% !important;
    }

    body[data-page="players"] .search{
        display:grid !important;
        grid-template-columns:minmax(0,1fr) auto;
        gap:8px;
    }

    body[data-page="players"] .search input{
        width:100% !important;
        min-width:0 !important;
    }

    /* TABLES */

    .table{
        width:calc(100vw - 28px);
        max-width:100%;
        overflow-x:auto;
        -webkit-overflow-scrolling:touch;
    }

    table{
        min-width:720px;
    }

    th,td{
        white-space:nowrap;
    }

    /* FORMS */

    textarea{
        min-height:100px;
    }

    button,.btn{
        min-height:38px;
    }

    /* QUICK CARDS */

    .quick-grid{
        grid-template-columns:1fr 1fr !important;
        gap:9px;
    }

    .quick-link{
        padding:13px;
        min-width:0;
    }

    .quick-link small{
        display:block;
        margin-top:4px;
        line-height:1.35;
    }
}

@media(max-width:430px){

    .global-search{
        grid-template-columns:95px minmax(0,1fr);
    }

    .global-search button{
        grid-column:1 / -1;
        width:calc(100% - 8px);
    }

    body[data-page="players"] .card form.row{
        grid-template-columns:1fr 1fr;
    }

    body[data-page="players"] .card form.row > button{
        grid-column:auto;
    }

    .quick-grid{
        grid-template-columns:1fr !important;
    }
}

</style>
<script src="/admin/admin-theme-bootstrap.js?v=1"></script>
<link rel="stylesheet" href="/muchocore-theme.css?v=3">
<script src="/muchocore-theme.js?v=5" defer></script>

<link rel="stylesheet" href="/assets/product-ui.css?v=2">
<link rel="stylesheet" href="/admin/product-admin.css?v=1">
<link rel="stylesheet" href="/admin/admin-simple.css?v=4">
<link rel="stylesheet" href="/admin/admin-polish.css?v=5"><link rel="stylesheet" href="/admin/admin-workspace.css?v=8">
<link rel="stylesheet" href="/admin/admin-motion.css?v=3"><script src="/admin/admin-motion.js?v=5" defer></script>
<link rel="stylesheet" href="/assets/mucho-design-system.css?v=2">
<link rel="stylesheet" href="/admin/mucho-console-v3.css?v=9">
<link rel="stylesheet" href="/admin/admin-unified.css?v=2">
<link rel="stylesheet" href="/admin/admin-light.css?v=4">
<script src="/admin/admin-simple.js?v=4" defer></script>
<link rel="stylesheet" href="/admin/silk.css?v=2">
</head>
<body class="admin-login mc-workspace" data-page="">

<div class="mc-sky" aria-hidden="true"></div>
<main class="admin-auth-card">
<div class="mc-landscape" aria-hidden="true"></div>
<header>
<?php adminBrand($branding['server_name']); adminInterfaceSwitch(); ?>
</header>
<span class="mc-auth-eyebrow">MuchoCore Admin</span>
<h1>Administrator sign in</h1>
<?php if (!empty($loginError)): ?><p class="err" role="alert"><?=h($loginError)?></p><?php endif ?>
<form method="post" id="adminLoginForm">
<div class="admin-login-methods" hidden>
<button type="button" class="gray" id="passwordMode" aria-controls="passwordLoginFields" aria-pressed="true">Password login</button>
<button type="button" class="gray" id="passkeyMode" aria-controls="passkeyLoginFields" aria-pressed="false">Passkey login</button>
</div>
<div id="passwordLoginFields">
<p class="admin-auth-field"><label for="adminUsername">Username</label><br>
<input id="adminUsername" name="username" autocomplete="username webauthn" autocapitalize="none" spellcheck="false" maxlength="64" required></p>
<p class="admin-auth-field"><label for="adminPassword">Password</label><br>
<input id="adminPassword" type="password" name="password" autocomplete="current-password" required></p>
</div>
<div id="passkeyLoginFields" hidden>
<p>Use a saved passkey. Your browser will open the native account or device picker.</p>
<button type="button" id="passkeyLoginButton">Continue with passkey</button>
<p id="passkeyStatus" role="status" aria-live="polite"></p>
</div>
<p id="otpLoginField" class="admin-auth-field"><label for="adminOtp">2FA or recovery code</label><br>
<input id="adminOtp" name="otp" autocomplete="one-time-code" autocapitalize="none" spellcheck="false" aria-describedby="adminOtpHelp">
<br><small id="adminOtpHelp">Leave empty if two-factor authentication is disabled.</small></p>
<div id="passkeyTotpField" hidden>
<p class="admin-auth-field"><label for="passkeyTotp">2FA or recovery code</label><br>
<input id="passkeyTotp" autocomplete="one-time-code" autocapitalize="none" spellcheck="false"></p>
<button type="button" id="passkeyTotpButton">Complete passkey sign-in</button>
</div>
<button id="normalSignInButton" name="login" value="1">Sign in</button>
<p style="text-align:center;margin:13px 0 0"><a href="/admin/?email_recovery=1" style="color:#ba9cee;font-size:13px">Forgot your password?</a></p>
<p style="text-align:center"><a href="/admin/?file_recovery=reset">Recover with a file</a></p>
<noscript><p>Password sign-in works without JavaScript. Passkeys require JavaScript.</p></noscript>
<script>
(() => {
    const passwordMode=document.getElementById('passwordMode');
    const passkeyMode=document.getElementById('passkeyMode');
    const passwordFields=document.getElementById('passwordLoginFields');
    const passkeyFields=document.getElementById('passkeyLoginFields');
    const otpField=document.getElementById('otpLoginField');
    const passkeyTotpField=document.getElementById('passkeyTotpField');
    const normalSignIn=document.getElementById('normalSignInButton');
    const username=document.querySelector('input[name="username"]');
    const password=document.querySelector('input[name="password"]');
    const otp=document.querySelector('input[name="otp"]');
    const passkeyTotp=document.getElementById('passkeyTotp');
    const status=document.getElementById('passkeyStatus');

    document.querySelector('.admin-login-methods').hidden=false;

    function setMode(mode){
        const passkey=mode==='passkey';

        passwordFields.hidden=passkey;
        passkeyFields.hidden=!passkey;
        otpField.hidden=passkey;
        passkeyTotpField.hidden=true;
        normalSignIn.hidden=passkey;

        username.disabled=passkey;
        password.disabled=passkey;
        otp.disabled=passkey;

        passwordMode.setAttribute('aria-pressed',String(!passkey));
        passkeyMode.setAttribute('aria-pressed',String(passkey));
        passwordMode.classList.toggle('green',mode==='password');
        passkeyMode.classList.toggle('green',passkey);

        if(status) status.textContent='';

        if(!passkey){
            username.focus();
        }
    }

    const b64uToBuffer=(value)=>{
        const padded=value.replace(/-/g,'+').replace(/_/g,'/')+'==='.slice((value.length+3)%4);
        const raw=atob(padded);
        const bytes=new Uint8Array(raw.length);
        for(let i=0;i<raw.length;i++) bytes[i]=raw.charCodeAt(i);
        return bytes.buffer;
    };

    const bufferToB64u=(buffer)=>{
        const bytes=new Uint8Array(buffer);
        let raw='';
        for(const byte of bytes) raw+=String.fromCharCode(byte);
        return btoa(raw).replace(/\+/g,'-').replace(/\//g,'_').replace(/=+$/,'');
    };

    const normalizeCreateOptions=(args)=>{
        if(args?.publicKey?.challenge) args.publicKey.challenge=b64uToBuffer(args.publicKey.challenge);
        if(args?.publicKey?.user?.id) args.publicKey.user.id=b64uToBuffer(args.publicKey.user.id);
        for(const item of (args?.publicKey?.excludeCredentials||[])){
            if(item?.id) item.id=b64uToBuffer(item.id);
        }
        return args;
    };

    const normalizeGetOptions=(args)=>{
        if(args?.publicKey?.challenge) args.publicKey.challenge=b64uToBuffer(args.publicKey.challenge);
        for(const item of (args?.publicKey?.allowCredentials||[])){
            if(item?.id) item.id=b64uToBuffer(item.id);
        }
        return args;
    };

    const passkeyFetch=async(action,body={})=>{
        const response=await fetch(window.location.pathname+'?passkey='+encodeURIComponent(action),{
            method:'POST',
            credentials:'same-origin',
            cache:'no-store',
            headers:{
                'Content-Type':'application/json'
            },
            body:JSON.stringify(body)
        });
        const data=await response.json().catch(()=>({ok:false,error:'Invalid server response.'}));
        if(!response.ok || data.ok===false){
            throw new Error(data.error||'Passkey request failed.');
        }
        return data;
    };

    const startPasskeyLogin=async()=>{
        if(!window.PublicKeyCredential || !navigator.credentials?.get){
            throw new Error('This browser does not support passkeys.');
        }

        if(status) status.textContent='Opening the native passkey picker…';
        const options=await passkeyFetch('login-options');
        const credential=await navigator.credentials.get(
            normalizeGetOptions(options)
        );

        if(!credential){
            throw new Error('No passkey was selected.');
        }

        const response=await passkeyFetch('login-verify',{
            id:credential.id||null,
            rawId:credential.rawId ? bufferToB64u(credential.rawId) : null,
            type:credential.type||'public-key',
            clientDataJSON:credential.response?.clientDataJSON
                ? bufferToB64u(credential.response.clientDataJSON)
                : null,
            authenticatorData:credential.response?.authenticatorData
                ? bufferToB64u(credential.response.authenticatorData)
                : null,
            signature:credential.response?.signature
                ? bufferToB64u(credential.response.signature)
                : null,
            userHandle:credential.response?.userHandle
                ? bufferToB64u(credential.response.userHandle)
                : null
        });

        if(response.requires_totp){
            passkeyTotpField.hidden=false;
            otpField.hidden=true;
            normalSignIn.hidden=true;
            if(status) status.textContent='Passkey verified. Complete the second factor.';
            passkeyTotp.focus();
            return;
        }

        window.location.href=response.redirect||window.location.pathname;
    };

    document.getElementById('passkeyLoginButton')?.addEventListener('click',async()=>{
        try{
            await startPasskeyLogin();
        }catch(error){
            if(status) status.textContent=error?.message||'Passkey sign-in failed.';
        }
    });

    document.getElementById('passkeyTotpButton')?.addEventListener('click',async()=>{
        try{
            const response=await passkeyFetch('login-totp',{
                otp:passkeyTotp?.value?.trim()||''
            });
            window.location.href=response.redirect||window.location.pathname;
        }catch(error){
            if(status) status.textContent=error?.message||'Second-factor verification failed.';
        }
    });

    passkeyTotp?.addEventListener('keydown',event=>{
        if(event.key==='Enter'){event.preventDefault();document.getElementById('passkeyTotpButton').click();}
    });
    passwordMode?.addEventListener('click',() => setMode('password'));
    passkeyMode?.addEventListener('click',() => setMode('passkey'));
    setMode('password');
})();
</script>
</form>
<?php adminFooter($branding) ?>
</main>

</body>
</html>
<?php
exit;
endif;

/* =========================================================
   ACTIONS
========================================================= */


require_once __DIR__.'/client-features-module.php';
require_once __DIR__.'/client-release-upload-module.php';

require_once __DIR__.'/security-monitoring-module.php';
require_once __DIR__.'/db-backup-center-module.php';
require_once __DIR__.'/core/AdminRouter.php';
require_once __DIR__.'/core/AdminUi.php';
require_once __DIR__.'/pages/dashboard.php';
require_once __DIR__.'/pages/release.php';
require_once __DIR__.'/pages/plugins.php';
require_once __DIR__.'/pages/intelligence.php';

// Draft media previews use the same refreshed owner session as the editor.
if (isset($_GET['news_image'])) {
    if ((string)(admin()['role'] ?? '')!=='owner') { http_response_code(403);exit; }
    $filename=is_string($_GET['news_image'])?$_GET['news_image']:'';
    \MuchoCore\News\NewsImageResponse::send($db,$filename,true);
}

if ($_SERVER['REQUEST_METHOD']==='POST') {
    checkCsrf();

    $action=(string)($_POST['action'] ?? '');

    try {
        if (in_array($action,['clan-save','clan-role','clan-kick','clan-transfer','clan-delete'],true)) {
            require __DIR__.'/actions/clans.php';
        }

        if (in_array($action,['migration-preview','migration-apply'],true)) {
            require __DIR__.'/actions/migration.php';
        }

        if (in_array($action,['news-save','news-toggle','news-delete'],true)) {
            require __DIR__.'/actions/news.php';
        }

        if (in_array($action,['gauntlet-save','gauntlet-delete','mappack-save','mappack-delete'],true)) {
            require __DIR__.'/actions/contentpacks.php';
        }

        if (in_array($action,['demonlist-level','demonlist-review'],true)) {
            require __DIR__.'/actions/demonlist.php';
        }

        if (str_starts_with($action,'client-patcher-')) {
            handleClientPatcherAction($db,$rootDir,$action);
        }

        if (str_starts_with($action,'android-patcher-')) {
            handleAndroidPatcherAction($db,$rootDir,$action);
        }

        if (str_starts_with($action,'v4-')) {
            require __DIR__.'/advanced-actions.php';
        }

        /* ACCOUNTS */

        if ($action==='account-save') {
            requireRank(30);

            $id=(int)($_POST['id'] ?? 0);

            $oldAccount=$db->prepare(
                'SELECT username FROM accounts WHERE account_id=:id LIMIT 1'
            );
            $oldAccount->execute(['id'=>$id]);
            $oldUsername=(string)($oldAccount->fetchColumn() ?: '');

            $role=trim((string)$_POST['role']);

            $roleQuery=$db->prepare(
                'SELECT id, COALESCE(priority,0) AS priority
                 FROM roles
                 WHERE code=:role
                 LIMIT 1'
            );

            $roleQuery->execute([
                'role'=>$role
            ]);

            $roleRow=$roleQuery->fetch(PDO::FETCH_ASSOC);

            if(!$roleRow) {
                throw new RuntimeException('Bad role');
            }

            adminRequireGameAccountPrivilege($db, $id, (int)$roleRow['priority']);

            $q=$db->prepare(
                'UPDATE accounts SET
                    username=:username,
                    email=:email,
                    role_id=:role_id,
                    is_active=:active,
                    is_banned=:banned
                 WHERE account_id=:id'
            );

            $newUsername=substr(
                trim((string)$_POST['username']),
                0,
                20
            );

            $q->execute([
                'username'=>$newUsername,
                'email'=>substr(
                    trim((string)$_POST['email']),
                    0,
                    254
                ),
                'role_id'=>(int)$roleRow['id'],
                'active'=>isset($_POST['active'])?1:0,
                'banned'=>isset($_POST['banned'])?1:0,
                'id'=>$id
            ]);

            if ($oldUsername !== $newUsername) {
                (new \MuchoCore\Search\LevelSearchIndexer($db))
                    ->rebuildAccount($id);
            }

            audit($db,'account.save',(string)$id);
            flash('Account saved.');
        }

        elseif ($action==='music-upload') {
            requireRank(30);

            $title=trim((string)($_POST['title'] ?? ''));
            $artist=trim((string)($_POST['artist'] ?? ''));

            if ($title==='' || mb_strlen($title,'UTF-8')>128) {
                throw new RuntimeException('Invalid song title.');
            }

            if ($artist==='' || mb_strlen($artist,'UTF-8')>128) {
                throw new RuntimeException('Invalid artist.');
            }

            if (
                !isset($_FILES['music_file']) ||
                ($_FILES['music_file']['error'] ?? -1)!==UPLOAD_ERR_OK
            ) {
                throw new RuntimeException('MP3 upload failed.');
            }

            $file=$_FILES['music_file'];
            $size=(int)($file['size'] ?? 0);

            if ($size<=0 || $size>(20*1024*1024)) {
                throw new RuntimeException('MP3 must be between 1 byte and 20 MB.');
            }

            $tmp=(string)($file['tmp_name'] ?? '');

            if (!is_uploaded_file($tmp)) {
                throw new RuntimeException('Invalid upload.');
            }

            $mime=(new finfo(FILEINFO_MIME_TYPE))->file($tmp);

            if (!in_array($mime,['audio/mpeg','audio/mp3','audio/x-mpeg'],true)) {
                throw new RuntimeException('Only MP3 files are allowed.');
            }

            $musicDir=$rootDir.'/storage/music-public';

            if (
                !is_dir($musicDir) &&
                !mkdir($musicDir,0770,true) &&
                !is_dir($musicDir)
            ) {
                throw new RuntimeException('Cannot create music directory.');
            }

            $stored=bin2hex(random_bytes(20)).'.mp3';
            $target=$musicDir.'/'.$stored;

            if (!move_uploaded_file($tmp,$target)) {
                throw new RuntimeException('Cannot store MP3.');
            }

            @chmod($target,0640);

            $baseUrl=rtrim(
                (string)(
                    Environment::get('MUCHO_ACCOUNT_URL', '')
                    ?: (
                        'https://'.
                        (string)($_SERVER['HTTP_HOST'] ?? 'localhost')
                    )
                ),
                '/'
            );

            $download=$baseUrl.'/music/'.rawurlencode($stored);

            try {
                $q=$db->prepare(
                    'INSERT INTO songs
                     (name,author_id,author_name,size,download_url,is_verified)
                     VALUES (:name,0,:author,:size,:url,1)'
                );

                $q->execute([
                    'name'=>$title,
                    'author'=>$artist,
                    'size'=>round($size/1024/1024,2),
                    'url'=>$download
                ]);
            } catch(Throwable $e) {
                @unlink($target);
                throw $e;
            }

            audit(
                $db,
                'music.upload',
                (string)$db->lastInsertId(),
                [
                    'title'=>$title,
                    'artist'=>$artist,
                    'size'=>$size
                ]
            );

            flash('Music uploaded successfully.');
        }


        elseif ($action==='music-verify') {
            requireRank(30);

            $id=(int)($_POST['id'] ?? 0);

            if ($id<=0) {
                throw new RuntimeException('Invalid song ID.');
            }

            $q=$db->prepare(
                'UPDATE songs
                 SET is_verified=1
                 WHERE id=:id'
            );

            $q->execute([
                'id'=>$id
            ]);

            audit(
                $db,
                'music.verify',
                (string)$id
            );

            flash('Song verified.');
        }

        elseif ($action==='music-unverify') {
            requireRank(30);

            $id=(int)($_POST['id'] ?? 0);

            if ($id<=0) {
                throw new RuntimeException('Invalid song ID.');
            }

            $q=$db->prepare(
                'UPDATE songs
                 SET is_verified=0
                 WHERE id=:id'
            );

            $q->execute([
                'id'=>$id
            ]);

            audit(
                $db,
                'music.unverify',
                (string)$id
            );

            flash('Song hidden from public music.');
        }

        elseif ($action==='music-delete') {
            requireRank(30);

            $id=(int)($_POST['id'] ?? 0);

            if ($id<=0) {
                throw new RuntimeException('Invalid song ID.');
            }

            $q=$db->prepare(
                'SELECT download_url
                 FROM songs
                 WHERE id=:id
                 LIMIT 1'
            );

            $q->execute([
                'id'=>$id
            ]);

            $song=$q->fetch(PDO::FETCH_ASSOC);

            if (!$song) {
                throw new RuntimeException('Song not found.');
            }

            $pathPart=(string)(
                parse_url(
                    (string)$song['download_url'],
                    PHP_URL_PATH
                ) ?? ''
            );

            $file=basename($pathPart);

            if (preg_match('/^[a-f0-9]{40}\\.mp3$/i',$file)===1) {
                $local=$rootDir.'/storage/music-public/'.$file;

                if (is_file($local)) {
                    @unlink($local);
                }
            }

            $q=$db->prepare(
                'DELETE FROM songs
                 WHERE id=:id'
            );

            $q->execute([
                'id'=>$id
            ]);

            audit(
                $db,
                'music.delete',
                (string)$id
            );

            flash('Song deleted.');
        }

        elseif ($action==='profile-save') {
            requireRank(30);

            $id=(int)$_POST['id'];

            $fields=[
                'stars',
                'moons',
                'diamonds',
                'secret_coins',
                'user_coins',
                'demons',
                'creator_points'
            ];

            $set=[];
            $args=['id'=>$id];

            foreach($fields as $f) {
                $set[]="`$f`=:$f";
                $args[$f]=max(
                    0,
                    (int)($_POST[$f] ?? 0)
                );
            }

            $q=$db->prepare(
                'UPDATE profiles SET '.
                implode(',',$set).
                ' WHERE account_id=:id'
            );

            $q->execute($args);

            audit($db,'profile.save',(string)$id);
            flash('Statistics saved.');
        }


        /* MUCHO_PROFILE_ADMIN_V1_ACTIONS */

        elseif ($action==='muchoprofile-save') {
            requireRank(30);

            $id=(int)($_POST['id'] ?? 0);

            if ($id<=0) {
                throw new RuntimeException('Invalid Account ID.');
            }

            $check=$db->prepare(
                'SELECT account_id FROM accounts
                 WHERE account_id=:id LIMIT 1'
            );
            $check->execute(['id'=>$id]);

            if (!$check->fetchColumn()) {
                throw new RuntimeException('Account not found.');
            }

            $db->exec("
                CREATE TABLE IF NOT EXISTS mucho_profile_customization (
                    account_id BIGINT PRIMARY KEY,
                    display_name VARCHAR(32) NOT NULL DEFAULT '',
                    status VARCHAR(48) NOT NULL DEFAULT '',
                    bio VARCHAR(240) NOT NULL DEFAULT '',
                    theme_primary VARCHAR(7) NOT NULL DEFAULT '#42D9CF',
                    theme_secondary VARCHAR(7) NOT NULL DEFAULT '#806EFF',
                    banner VARCHAR(64) NOT NULL DEFAULT 'gradient_01',
                    title VARCHAR(48) NOT NULL DEFAULT '',
                    badges TEXT NOT NULL,
                    pinned_levels VARCHAR(96) NOT NULL DEFAULT '',
                    showcase VARCHAR(200) NOT NULL DEFAULT 'stars,demons,creator_points',
                    favorite_difficulty VARCHAR(32) NOT NULL DEFAULT '',
                    online_visible TINYINT NOT NULL DEFAULT 1,
                    edit_token_hash VARCHAR(64) NOT NULL DEFAULT '',
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                        ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");

            $ensure=$db->prepare("
                INSERT INTO mucho_profile_customization
                (
                    account_id,
                    badges
                )
                VALUES
                (
                    :id,
                    '[]'
                )
                ON DUPLICATE KEY UPDATE
                    account_id=VALUES(account_id)
            ");
            $ensure->execute(['id'=>$id]);

            $cut=static function(string $v,int $max): string {
                $v=trim(str_replace(["\0","\r"],'',$v));

                return function_exists('mb_substr')
                    ? mb_substr($v,0,$max,'UTF-8')
                    : substr($v,0,$max);
            };

            $displayName=$cut(
                (string)($_POST['display_name'] ?? ''),
                32
            );

            $status=$cut(
                (string)($_POST['status'] ?? ''),
                48
            );

            $bio=$cut(
                (string)($_POST['bio'] ?? ''),
                240
            );

            $title=$cut(
                (string)($_POST['title'] ?? ''),
                48
            );

            $primary=strtoupper(
                trim((string)($_POST['theme_primary'] ?? ''))
            );

            if (!preg_match('/^#[0-9A-F]{6}$/',$primary)) {
                $primary='#42D9CF';
            }

            $secondary=strtoupper(
                trim((string)($_POST['theme_secondary'] ?? ''))
            );

            if (!preg_match('/^#[0-9A-F]{6}$/',$secondary)) {
                $secondary='#806EFF';
            }

            $banner=trim(
                (string)($_POST['banner'] ?? 'gradient_01')
            );

            if (!preg_match('/^[A-Za-z0-9_-]{0,64}$/',$banner)) {
                $banner='gradient_01';
            }

            $favorite=$cut(
                (string)($_POST['favorite_difficulty'] ?? ''),
                32
            );

            $showcase=$cut(
                (string)($_POST['showcase'] ?? ''),
                200
            );

            /*
             * Badges are controlled by administrators only.
             * Accept:
             * OWNER, IZK
             * or JSON ["OWNER","IZK"]
             */
            $badgeInput=trim(
                (string)($_POST['badges'] ?? '')
            );

            $badges=[];

            if ($badgeInput!=='') {
                if (str_starts_with($badgeInput,'[')) {
                    $decoded=json_decode($badgeInput,true);

                    if (is_array($decoded)) {
                        $badges=$decoded;
                    }
                } else {
                    $badges=preg_split(
                        '/[,\r\n]+/',
                        $badgeInput
                    ) ?: [];
                }
            }

            $cleanBadges=[];

            foreach($badges as $badge) {
                $badge=$cut((string)$badge,32);

                if ($badge==='') {
                    continue;
                }

                if (!in_array($badge,$cleanBadges,true)) {
                    $cleanBadges[]=$badge;
                }

                if (count($cleanBadges)>=8) {
                    break;
                }
            }

            $badgeJson=json_encode(
                $cleanBadges,
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES
            );

            $pinned=[];

            foreach(
                preg_split(
                    '/[,\s]+/',
                    trim((string)($_POST['pinned_levels'] ?? ''))
                ) ?: []
                as $levelID
            ) {
                if (
                    $levelID!=='' &&
                    ctype_digit($levelID) &&
                    (int)$levelID>0
                ) {
                    $pinned[]=(string)(int)$levelID;
                }

                if (count($pinned)>=3) {
                    break;
                }
            }

            $q=$db->prepare("
                UPDATE mucho_profile_customization SET
                    display_name=:display_name,
                    status=:status,
                    bio=:bio,
                    theme_primary=:primary,
                    theme_secondary=:secondary,
                    banner=:banner,
                    title=:title,
                    badges=:badges,
                    pinned_levels=:pinned,
                    showcase=:showcase,
                    favorite_difficulty=:favorite,
                    online_visible=:online
                WHERE account_id=:id
            ");

            $q->execute([
                'display_name'=>$displayName,
                'status'=>$status,
                'bio'=>$bio,
                'primary'=>$primary,
                'secondary'=>$secondary,
                'banner'=>$banner,
                'title'=>$title,
                'badges'=>$badgeJson,
                'pinned'=>implode(',',$pinned),
                'showcase'=>$showcase,
                'favorite'=>$favorite,
                'online'=>isset($_POST['online_visible']) ? 1 : 0,
                'id'=>$id
            ]);

            audit(
                $db,
                'muchoprofile.save',
                (string)$id,
                [
                    'title'=>$title,
                    'badges'=>$cleanBadges
                ]
            );

            flash('Mucho Profile saved.');
        }

        elseif ($action==='muchoprofile-token') {
            requireRank(30);

            $id=(int)($_POST['id'] ?? 0);

            if ($id<=0) {
                throw new RuntimeException('Invalid Account ID.');
            }

            $check=$db->prepare(
                'SELECT account_id FROM accounts
                 WHERE account_id=:id LIMIT 1'
            );
            $check->execute(['id'=>$id]);

            if (!$check->fetchColumn()) {
                throw new RuntimeException('Account not found.');
            }

            $db->exec("
                CREATE TABLE IF NOT EXISTS mucho_profile_customization (
                    account_id BIGINT PRIMARY KEY,
                    display_name VARCHAR(32) NOT NULL DEFAULT '',
                    status VARCHAR(48) NOT NULL DEFAULT '',
                    bio VARCHAR(240) NOT NULL DEFAULT '',
                    theme_primary VARCHAR(7) NOT NULL DEFAULT '#42D9CF',
                    theme_secondary VARCHAR(7) NOT NULL DEFAULT '#806EFF',
                    banner VARCHAR(64) NOT NULL DEFAULT 'gradient_01',
                    title VARCHAR(48) NOT NULL DEFAULT '',
                    badges TEXT NOT NULL,
                    pinned_levels VARCHAR(96) NOT NULL DEFAULT '',
                    showcase VARCHAR(200) NOT NULL DEFAULT 'stars,demons,creator_points',
                    favorite_difficulty VARCHAR(32) NOT NULL DEFAULT '',
                    online_visible TINYINT NOT NULL DEFAULT 1,
                    edit_token_hash VARCHAR(64) NOT NULL DEFAULT '',
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                        ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");

            $ensure=$db->prepare("
                INSERT INTO mucho_profile_customization
                (account_id,badges)
                VALUES (:id,'[]')
                ON DUPLICATE KEY UPDATE
                    account_id=VALUES(account_id)
            ");
            $ensure->execute(['id'=>$id]);

            $token=rtrim(
                strtr(
                    base64_encode(random_bytes(24)),
                    '+/',
                    '-_'
                ),
                '='
            );

            $q=$db->prepare("
                UPDATE mucho_profile_customization
                SET edit_token_hash=:hash
                WHERE account_id=:id
            ");

            $q->execute([
                'hash'=>hash('sha256',$token),
                'id'=>$id
            ]);

            $_SESSION['muchoprofile_issued_token']=[
                'id'=>$id,
                'token'=>$token
            ];

            audit(
                $db,
                'muchoprofile.token.regenerate',
                (string)$id
            );

            flash(
                'New Mucho Profile edit token generated.'
            );
        }

        elseif ($action==='password-reset') {
            requireRank(30);

            $id=(int)($_POST['id'] ?? 0);
            adminRequireGameAccountPrivilege($db, $id);
            $password=(string)($_POST['new_password'] ?? '');
            $passwordConfirm=(string)($_POST['new_password_confirm'] ?? '');

            if (strlen($password)<8) {
                throw new RuntimeException(
                    'Password must be at least 8 characters.'
                );
            }

            if (!hash_equals($password, $passwordConfirm)) {
                throw new RuntimeException(
                    'Passwords do not match.'
                );
            }

            $gjp2=sha1(
                $password.'mI29fmAnxgTs'
            );

            $q=$db->prepare(
                'UPDATE accounts SET
                    password_hash=:p,
                    gjp2_hash=:g
                 WHERE account_id=:id'
            );

            $db->beginTransaction();
            try {
                $q->execute([
                    'p'=>password_hash(
                        $password,
                        PASSWORD_DEFAULT
                    ),
                    'g'=>password_hash(
                        $gjp2,
                        PASSWORD_DEFAULT
                    ),
                    'id'=>$id
                ]);

                // Invalidates legacy 1.9 upload sessions with the credential
                // update. Failure rolls the whole password change back.
                $db->prepare(
                    'DELETE FROM mucho_legacy_19_sessions WHERE account_id=:id'
                )->execute(['id'=>$id]);
                $db->commit();
            } catch (Throwable $error) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $error;
            }

            audit($db,'account.password.reset',(string)$id);
            flash('Password changed.');
        }

        elseif ($action==='account-delete') {
            requireRank(40);

            $id=(int)($_POST['id'] ?? 0);

            if ($id<=0) {
                throw new RuntimeException('Invalid account.');
            }

            $q=$db->prepare(
                'SELECT * FROM accounts
                 WHERE account_id=:id LIMIT 1'
            );
            $q->execute(['id'=>$id]);
            $account=$q->fetch(PDO::FETCH_ASSOC);

            if (!$account) {
                throw new RuntimeException(
                    'Account not found.'
                );
            }

            $q=$db->prepare(
                'SELECT * FROM profiles
                 WHERE account_id=:id LIMIT 1'
            );
            $q->execute(['id'=>$id]);
            $profile=$q->fetch(PDO::FETCH_ASSOC);

            $db->exec("
                CREATE TABLE IF NOT EXISTS admin_deleted_accounts (
                    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    account_id BIGINT UNSIGNED NOT NULL,
                    username VARCHAR(64) NULL,
                    snapshot LONGTEXT NOT NULL,
                    deleted_by VARCHAR(64) NOT NULL,
                    deleted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    KEY idx_deleted_account(account_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");

            $snapshot=json_encode(
                [
                    'account'=>$account,
                    'profile'=>$profile
                ],
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES
            );

            $db->beginTransaction();

            try {
                $q=$db->prepare(
                    'INSERT INTO admin_deleted_accounts
                     (account_id,username,snapshot,deleted_by)
                     VALUES (:id,:username,:snapshot,:by)'
                );

                $q->execute([
                    'id'=>$id,
                    'username'=>$account['username'] ?? null,
                    'snapshot'=>$snapshot,
                    'by'=>admin()['username']
                ]);

                /* User level IDs */
                $q=$db->prepare(
                    'SELECT level_id FROM levels
                     WHERE account_id=:id'
                );
                $q->execute(['id'=>$id]);

                $levelIds=array_map(
                    'intval',
                    $q->fetchAll(PDO::FETCH_COLUMN)
                );

                /* User comments + comments on user's levels */
                $commentIds=[];

                if (tableExists($db,'comments')) {
                    if ($levelIds) {
                        $in=implode(',',$levelIds);

                        $q=$db->prepare(
                            "SELECT id FROM comments
                             WHERE account_id=:id
                                OR level_id IN ($in)"
                        );
                    } else {
                        $q=$db->prepare(
                            'SELECT id FROM comments
                             WHERE account_id=:id'
                        );
                    }

                    $q->execute(['id'=>$id]);

                    $commentIds=array_map(
                        'intval',
                        $q->fetchAll(PDO::FETCH_COLUMN)
                    );
                }

                /* Likes */
                if (tableExists($db,'likes')) {
                    $q=$db->prepare(
                        'DELETE FROM likes
                         WHERE account_id=:id'
                    );
                    $q->execute(['id'=>$id]);

                    if ($levelIds) {
                        $db->exec(
                            'DELETE FROM likes
                             WHERE type=1
                               AND item_id IN ('.
                            implode(',',$levelIds).
                            ')'
                        );
                    }

                    if ($commentIds) {
                        $db->exec(
                            'DELETE FROM likes
                             WHERE type=2
                               AND item_id IN ('.
                            implode(',',$commentIds).
                            ')'
                        );
                    }
                }

                /* Messages */
                if (tableExists($db,'messages')) {
                    $q=$db->prepare(
                        'DELETE FROM messages
                         WHERE account_id=:a
                            OR to_account_id=:b'
                    );
                    $q->execute([
                        'a'=>$id,
                        'b'=>$id
                    ]);
                }

                /* Friend requests */
                if (tableExists($db,'friend_requests')) {
                    $q=$db->prepare(
                        'DELETE FROM friend_requests
                         WHERE account_id=:a
                            OR to_account_id=:b'
                    );
                    $q->execute([
                        'a'=>$id,
                        'b'=>$id
                    ]);
                }

                /* Friends */
                if (tableExists($db,'friends')) {
                    $q=$db->prepare(
                        'DELETE FROM friends
                         WHERE account_id=:a
                            OR friend_account_id=:b'
                    );
                    $q->execute([
                        'a'=>$id,
                        'b'=>$id
                    ]);
                }

                /* Blocks */
                if (tableExists($db,'blocks')) {
                    $q=$db->prepare(
                        'DELETE FROM blocks
                         WHERE account_id=:a
                            OR blocked_account_id=:b'
                    );
                    $q->execute([
                        'a'=>$id,
                        'b'=>$id
                    ]);
                }

                /* Comments */
                if (tableExists($db,'comments')) {
                    if ($levelIds) {
                        $in=implode(',',$levelIds);

                        $q=$db->prepare(
                            "DELETE FROM comments
                             WHERE account_id=:id
                                OR level_id IN ($in)"
                        );
                    } else {
                        $q=$db->prepare(
                            'DELETE FROM comments
                             WHERE account_id=:id'
                        );
                    }

                    $q->execute(['id'=>$id]);
                }

                if (tableExists($db,'account_comments')) {
                    $q=$db->prepare(
                        'DELETE FROM account_comments
                         WHERE account_id=:id'
                    );
                    $q->execute(['id'=>$id]);
                }

                /* Levels */
                $q=$db->prepare(
                    'DELETE FROM levels
                     WHERE account_id=:id'
                );
                $q->execute(['id'=>$id]);

                /* Profile */
                $q=$db->prepare(
                    'DELETE FROM profiles
                     WHERE account_id=:id'
                );
                $q->execute(['id'=>$id]);

                /* Account */
                $q=$db->prepare(
                    'DELETE FROM accounts
                     WHERE account_id=:id'
                );
                $q->execute(['id'=>$id]);

                if ($q->rowCount()!==1) {
                    throw new RuntimeException(
                        'Failed to delete account.'
                    );
                }

                $db->commit();

                audit(
                    $db,
                    'account.delete',
                    (string)$id,
                    [
                        'username'=>$account['username']
                    ]
                );

                flash(
                    'Account #'.$id.' permanently deleted.'
                );

            } catch(Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }

                throw $e;
            }
        }

        /* LEVELS */

        elseif ($action==='level-details-save') {
            requirePermission('levels.manage');
            $id=(int)($_POST['id'] ?? 0);
            \MuchoCore\Admin\LevelAdminService::saveDetails(
                $db,$id,(string)($_POST['name'] ?? ''),isset($_POST['deleted'])
            );
            audit($db,'level.details.save',(string)$id);
            flash('Level saved.');
        }

        elseif ($action==='level-save') {
            requireRank(20);

            $id=(int)$_POST['id'];

            $q=$db->prepare(
                'UPDATE levels SET
                    name=:name,
                    stars=:stars,
                    difficulty=:difficulty,
                    demon=:demon,
                    demon_difficulty=:dd,
                    featured=:featured,
                    epic=:epic,
                    requested_stars=:requested,
                    downloads=:downloads,
                    likes=:likes,
                    is_deleted=:deleted
                 WHERE level_id=:id'
            );

            $q->execute([
                'name'=>substr(
                    (string)$_POST['name'],
                    0,
                    100
                ),
                'stars'=>max(
                    0,
                    min(10,(int)$_POST['stars'])
                ),
                'difficulty'=>max(
                    0,
                    (int)$_POST['difficulty']
                ),
                'demon'=>isset($_POST['demon'])?1:0,
                'dd'=>max(
                    0,
                    min(8,(int)($_POST['demon_difficulty'] ?? 0))
                ),
                'featured'=>isset($_POST['featured'])?1:0,
                'epic'=>max(0,min(3,(int)$_POST['epic'])),
                'requested'=>max(
                    0,
                    min(10,(int)$_POST['requested_stars'])
                ),
                'downloads'=>max(
                    0,
                    (int)$_POST['downloads']
                ),
                'likes'=>max(0,(int)$_POST['likes']),
                'deleted'=>isset($_POST['deleted'])?1:0,
                'id'=>$id
            ]);

            $creatorQuery=$db->prepare(
                'SELECT account_id FROM levels
                 WHERE level_id=:id
                 LIMIT 1'
            );
            $creatorQuery->execute(['id'=>$id]);
            $creatorId=(int)$creatorQuery->fetchColumn();

            if ($creatorId>0) {
                $cpQuery=$db->prepare(
                    'SELECT COALESCE(
                        SUM(
                            CASE WHEN stars>0 THEN 1 ELSE 0 END
                            + CASE WHEN featured>0 THEN 1 ELSE 0 END
                            + epic
                        ),
                        0
                    )
                    FROM levels
                    WHERE account_id=:account_id
                      AND is_deleted=0'
                );
                $cpQuery->execute(['account_id'=>$creatorId]);
                $creatorPoints=(int)$cpQuery->fetchColumn();

                $db->prepare(
                    'UPDATE profiles
                     SET creator_points=:cp
                     WHERE account_id=:account_id'
                )->execute([
                    'cp'=>$creatorPoints,
                    'account_id'=>$creatorId
                ]);
            }

            audit(
                $db,
                'level.save',
                (string)$id,
                [
                    'creator_account_id'=>$creatorId,
                    'creator_points'=>$creatorPoints ?? null
                ]
            );
            flash('Level saved and creator statistics synchronized.');
        }

        elseif ($action==='level-rate-save') {
            requireRank(20);

            $id=(int)($_POST['id'] ?? 0);
            if ($id<=0) {
                throw new RuntimeException('Invalid level ID.');
            }

            $stars=max(0,min(10,(int)($_POST['stars'] ?? 0)));
            $feature=max(0,min(4,(int)($_POST['feature'] ?? 0)));

            /*
             * One canonical difficulty selector for the admin UI.
             * Keep the old hidden-field fallback for compatibility with older
             * clients or bookmarks, but prefer the canonical profile value.
             */
            $difficultyProfiles=[
                'unrated'=>[
                    'difficulty'=>0,
                    'demon'=>0,
                    'demon_difficulty'=>0,
                    'auto_level'=>0,
                ],
                'auto'=>[
                    'difficulty'=>1,
                    'demon'=>0,
                    'demon_difficulty'=>0,
                    'auto_level'=>1,
                ],
                'easy'=>[
                    'difficulty'=>2,
                    'demon'=>0,
                    'demon_difficulty'=>0,
                    'auto_level'=>0,
                ],
                'normal'=>[
                    'difficulty'=>3,
                    'demon'=>0,
                    'demon_difficulty'=>0,
                    'auto_level'=>0,
                ],
                'hard'=>[
                    'difficulty'=>4,
                    'demon'=>0,
                    'demon_difficulty'=>0,
                    'auto_level'=>0,
                ],
                'harder'=>[
                    'difficulty'=>5,
                    'demon'=>0,
                    'demon_difficulty'=>0,
                    'auto_level'=>0,
                ],
                'insane'=>[
                    'difficulty'=>6,
                    'demon'=>0,
                    'demon_difficulty'=>0,
                    'auto_level'=>0,
                ],
                'easy-demon'=>[
                    'difficulty'=>50,
                    'demon'=>1,
                    'demon_difficulty'=>3,
                    'auto_level'=>0,
                ],
                'medium-demon'=>[
                    'difficulty'=>50,
                    'demon'=>1,
                    'demon_difficulty'=>4,
                    'auto_level'=>0,
                ],
                'hard-demon'=>[
                    'difficulty'=>50,
                    'demon'=>1,
                    'demon_difficulty'=>0,
                    'auto_level'=>0,
                ],
                'insane-demon'=>[
                    'difficulty'=>50,
                    'demon'=>1,
                    'demon_difficulty'=>5,
                    'auto_level'=>0,
                ],
                'extreme-demon'=>[
                    'difficulty'=>50,
                    'demon'=>1,
                    'demon_difficulty'=>6,
                    'auto_level'=>0,
                ],
            ];

            $difficultyProfile=trim((string)($_POST['difficulty_profile'] ?? ''));

            if ($difficultyProfile!=='') {
                if (!isset($difficultyProfiles[$difficultyProfile])) {
                    throw new RuntimeException('Invalid difficulty profile.');
                }

                $difficulty=(int)$difficultyProfiles[$difficultyProfile]['difficulty'];
                $demon=(int)$difficultyProfiles[$difficultyProfile]['demon'];
                $demonDifficulty=(int)$difficultyProfiles[$difficultyProfile]['demon_difficulty'];
                $autoLevel=(int)$difficultyProfiles[$difficultyProfile]['auto_level'];
                if ($demon===1) $stars=10;
                elseif ($autoLevel===1) $stars=1;
                elseif ($difficultyProfile==='unrated') {
                    $stars=0;
                    $feature=0;
                } elseif ($stars===10) {
                    throw new RuntimeException('Choose a Demon profile for a 10-star rating.');
                }
            } else {
                /* Backward-compatible fallback for older admin forms. */
                $difficulty=max(0,min(6,(int)($_POST['difficulty'] ?? 0)));
                $demon=isset($_POST['demon']) ? 1 : 0;
                $autoLevel=isset($_POST['auto_level']) ? 1 : 0;
                $demonDifficulty=max(0,min(8,(int)($_POST['demon_difficulty'] ?? 0)));

                if ($demon && $autoLevel) {
                    throw new RuntimeException('A level cannot be Auto and Demon at the same time.');
                }

                if ($autoLevel) {
                    $difficulty=1;
                    $demon=0;
                    $demonDifficulty=0;
                } elseif ($demon) {
                    $difficulty=50;
                    $stars=10;
                    if (!in_array($demonDifficulty,[0,3,4,5,6,8,9,10],true)) {
                        throw new RuntimeException('Invalid GD Demon subtype.');
                    }
                } else {
                    if ($stars===10) {
                        throw new RuntimeException('Choose a Demon profile for a 10-star rating.');
                    }
                    $demonDifficulty=0;
                }
            }

            $featured=$feature>0 ? 1 : 0;
            $epic=match($feature) {
                2=>1,
                3=>2,
                4=>3,
                default=>0
            };

            $beforeQuery=$db->prepare(
                'SELECT level_id,account_id,name,stars,difficulty,demon,
                        demon_difficulty,auto_level,featured,epic,
                        requested_stars,is_deleted
                 FROM levels
                 WHERE level_id=:id
                 LIMIT 1'
            );
            $beforeQuery->execute(['id'=>$id]);
            $before=$beforeQuery->fetch(PDO::FETCH_ASSOC);

            if (!$before) {
                throw new RuntimeException('Level not found.');
            }

            $db->beginTransaction();

            try {
                $q=$db->prepare(
                    'UPDATE levels SET
                        stars=:stars,
                        difficulty=:difficulty,
                        demon=:demon,
                        demon_difficulty=:demon_difficulty,
                        custom_difficulty=0,
                        auto_level=:auto_level,
                        featured=:featured,
                        epic=:epic,
                        requested_stars=0,
                        updated_at=NOW()
                     WHERE level_id=:id'
                );

                $q->execute([
                    'stars'=>$stars,
                    'difficulty'=>$difficulty,
                    'demon'=>$demon,
                    'demon_difficulty'=>$demonDifficulty,
                    'auto_level'=>$autoLevel,
                    'featured'=>$featured,
                    'epic'=>$epic,
                    'id'=>$id
                ]);

                $creatorId=(int)$before['account_id'];

                $cpQuery=$db->prepare(
                    'SELECT COALESCE(
                        SUM(
                            CASE WHEN stars>0 THEN 1 ELSE 0 END
                            + CASE WHEN featured>0 THEN 1 ELSE 0 END
                            + epic
                        ),
                        0
                    )
                    FROM levels
                    WHERE account_id=:account_id
                      AND is_deleted=0'
                );
                $cpQuery->execute(['account_id'=>$creatorId]);
                $creatorPoints=(int)$cpQuery->fetchColumn();

                $sync=$db->prepare(
                    'UPDATE profiles
                     SET creator_points=:cp
                     WHERE account_id=:account_id'
                );
                $sync->execute([
                    'cp'=>$creatorPoints,
                    'account_id'=>$creatorId
                ]);

                $db->commit();

                // Rating Studio changes must be visible on warm GD search pages.
                try {
                    \MuchoCore\Cache\CacheManager::fromEnvironment($db)
                        ->deletePrefix('mucho:levels:');
                } catch (Throwable $cacheError) {
                    error_log('[MuchoCore] rating cache invalidation failed: '.$cacheError->getMessage());
                }

                $featureBefore=match(true) {
                    (int)$before['epic']>=3 => 4,
                    (int)$before['epic']===2 => 3,
                    (int)$before['epic']===1 => 2,
                    (int)$before['featured']>0 => 1,
                    default => 0
                };

                audit(
                    $db,
                    'level.rate',
                    (string)$id,
                    [
                        'name'=>$before['name'],
                        'stars_before'=>(int)$before['stars'],
                        'difficulty_before'=>(int)$before['difficulty'],
                        'demon_before'=>(int)$before['demon'],
                        'demon_difficulty_before'=>(int)$before['demon_difficulty'],
                        'feature_before'=>$featureBefore,
                        'stars'=>$stars,
                        'difficulty'=>$difficulty,
                        'demon'=>$demon,
                        'demon_difficulty'=>$demonDifficulty,
                        'auto_level'=>$autoLevel,
                        'feature'=>$feature,
                        'featured'=>$featured,
                        'epic'=>$epic,
                        'creator_account_id'=>$creatorId,
                        'creator_points'=>$creatorPoints,
                        'request_cleared'=>(int)$before['requested_stars']>0
                    ]
                );

                flash(
                    'Rating published for #'.$id.'. Creator Points recalculated: '.
                    number_format($creatorPoints).'.'
                );
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }
        }

        elseif ($action==='comment-delete') {
            requireRank(20);

            $table=(string)$_POST['table'];
            $id=(int)$_POST['id'];

            if (!in_array(
                $table,
                ['comments','account_comments'],
                true
            )) {
                throw new RuntimeException('Invalid table');
            }

            $q=$db->prepare(
                "DELETE FROM `$table` WHERE id=:id"
            );
            $q->execute(['id'=>$id]);

            audit(
                $db,
                'comment.delete',
                "$table:$id"
            );

            flash('Comment deleted.');
        }

        elseif ($action==='message-delete') {
            requireRank(30);

            $id=(int)$_POST['id'];

            $q=$db->prepare(
                'DELETE FROM messages WHERE id=:id'
            );
            $q->execute(['id'=>$id]);

            audit($db,'message.delete',(string)$id);
            flash('Message deleted.');
        }

        elseif ($action==='relation-delete') {
            requireRank(20);

            $table=$_POST['table'] ?? '';
            if (!in_array($table,['friends','blocks','friend_requests'],true)) {
                throw new RuntimeException('Invalid relation');
            }

            $relations=new \MuchoCore\Social\RelationshipRepository($db);
            if ($table==='friend_requests') {
                $id=adminRecordId($_POST['id'] ?? null);
                if ($id===null) {
                    throw new RuntimeException('Invalid friend request ID.');
                }
                $q=$db->prepare('DELETE FROM friend_requests WHERE id=:id');
                $q->execute(['id'=>$id]);
                $removed=$q->rowCount()>0;
                $target=(string)$id;
            } else {
                $accountId=adminRecordId($_POST['account_id'] ?? null);
                $peerId=adminRecordId($_POST['peer_id'] ?? null);
                if ($accountId===null || $peerId===null) {
                    throw new RuntimeException('Invalid account pair.');
                }
                $removed=$table==='friends'
                    ? $relations->removeFriend($accountId,$peerId)
                    : $relations->unblock($accountId,$peerId);
                $target="$accountId:$peerId";
            }

            if ($removed) {
                audit($db,'relation.delete',"$table:$target");
                flash('Relationship removed.');
            } else {
                flash('This relationship no longer exists.','error');
            }
        }

        /* SETTINGS */

        elseif ($action==='settings-save') {
            requireRank(40);

            if (isset($_POST['maintenance'])) {
                file_put_contents(
                    CONTROL_DIR.'/maintenance.flag',
                    '1'
                );
            } else {
                @unlink(
                    CONTROL_DIR.'/maintenance.flag'
                );
            }

            if (isset($_POST['server_name'])) {
                $branding['server_name']=$brandingService->saveServerName(
                    (string)$_POST['server_name']
                );
            }

            $branding=$brandingService->saveServerCredit(
                (string)($_POST['server_by_name'] ?? ''),
                (string)($_POST['social_url'] ?? '')
            );

            if (isset($_POST['registrations_disabled'])) {
                file_put_contents(
                    CONTROL_DIR.'/registrations-disabled.flag',
                    '1'
                );
            } else {
                @unlink(
                    CONTROL_DIR.'/registrations-disabled.flag'
                );
            }

            audit($db,'settings.save');
            flash('Settings applied.');
        }

        /* ENDPOINT TESTER */

        elseif ($action==='endpoint-test') {
            requireRank(30);

            $endpoint=trim(
                (string)$_POST['endpoint']
            );

            $raw=trim(
                (string)$_POST['payload']
            );

            parse_str($raw,$data);

            $_SESSION['endpoint_result']=
                postLocal(
                    $endpoint,
                    is_array($data)?$data:[]
                );

            audit(
                $db,
                'endpoint.test',
                $endpoint
            );
        }

        /* SYSTEM */

        elseif ($action==='system-op') {
            requireRank(40);

            $op=(string)$_POST['op'];

            $_SESSION['system_output']=rootOp($op);

            audit($db,'system.'.$op);
            flash('Operation completed.');
        }

        /* ADMINS */

        elseif ($action==='admin-create') {
            requireRank(40);

            $username=trim(
                (string)$_POST['username']
            );

            $role=(string)$_POST['role'];

            if (
                !preg_match(
                    '/^[A-Za-z0-9_.-]{3,32}$/',
                    $username
                )
            ) {
                throw new RuntimeException(
                    'Invalid username.'
                );
            }

            if (!AdminRbac::roleExists($db,$role)) {
                throw new RuntimeException('Bad role');
            }

            if (!AdminRbac::canAssignRole($db,admin(),$role)) {
                throw new RuntimeException('You cannot assign this role.');
            }

            // Check the canonical HTTPS origin before creating any pending
            // account, so an invalid host cannot strand an invitation.
            $setupBase=muchAdminSetupBaseUrl();
            $setupToken=rtrim(
                strtr(
                    base64_encode(random_bytes(48)),
                    '+/',
                    '-_'
                ),
                '='
            );

            $q=$db->prepare(
                'INSERT INTO admin_users
                 (username,password_hash,role,password_must_set,
                  password_setup_token_hash,password_setup_expires_at)
                 VALUES (:u,:p,:r,1,:token_hash,:expires)'
            );

            $q->execute([
                'u'=>$username,
                'p'=>password_hash(
                    bin2hex(random_bytes(32)),
                    PASSWORD_DEFAULT
                ),
                'r'=>$role,
                'token_hash'=>hash('sha256',$setupToken),
                'expires'=>gmdate('Y-m-d H:i:s',time()+86400)
            ]);

            $_SESSION['admin_setup_invite']=[
                'username'=>$username,
                'url'=>$setupBase.'?setup='.rawurlencode($setupToken)
            ];

            audit($db,'admin.create',$username,['role'=>$role]);
            flash('Administrator created. Give them the one-time password setup link shown below.');
        }

        elseif ($action==='admin-setup-reissue') {
            requireRank(40);
            // This is an invitation management operation, not a generic
            // accounts.manage permission. Only the actual owner may reissue.
            if ((string)(admin()['role'] ?? '')!=='owner') {
                throw new RuntimeException('Only the owner can renew invitations.');
            }
            $setupBase=muchAdminSetupBaseUrl();
            $targetId=(int)($_POST['id'] ?? 0);
            if ($targetId<=0 || $targetId===(int)admin()['id']) {
                throw new RuntimeException('Invalid pending administrator.');
            }

            $q=$db->prepare(
                "SELECT username FROM admin_users
                 WHERE id=:id AND is_active=1 AND password_must_set=1
                   AND role<>'owner' LIMIT 1"
            );
            $q->execute(['id'=>$targetId]);
            $targetName=$q->fetchColumn();
            if (!is_string($targetName) || $targetName==='') {
                throw new RuntimeException(
                    'This administrator already has a password or is inactive.'
                );
            }

            $setupToken=rtrim(
                strtr(base64_encode(random_bytes(48)),'+/','-_'),'='
            );
            $renew=$db->prepare(
                "UPDATE admin_users
                 SET password_setup_token_hash=:hash,
                     password_setup_expires_at=:expires
                 WHERE id=:id AND is_active=1 AND password_must_set=1
                   AND role<>'owner'"
            );
            $renew->execute([
                'hash'=>hash('sha256',$setupToken),
                'expires'=>gmdate('Y-m-d H:i:s',time()+86400),
                'id'=>$targetId
            ]);
            if ($renew->rowCount()!==1) {
                throw new RuntimeException('Setup link could not be renewed.');
            }

            // The previous setup URL is invalid as soon as this update commits.
            $_SESSION['admin_setup_invite']=[
                'username'=>$targetName,
                'url'=>$setupBase.'?setup='.rawurlencode($setupToken)
            ];
            audit($db,'admin.setup.reissue',$targetName);
            flash('New setup link created. The previous link no longer works.');
        }

        elseif ($action==='admin-toggle') {
            requireRank(40);

            $id=(int)$_POST['id'];

            if ($id===(int)admin()['id']) {
                throw new RuntimeException(
                    'You cannot disable your own account.'
                );
            }

            $db->prepare(
                'UPDATE admin_users
                 SET is_active=1-is_active
                 WHERE id=:id'
            )->execute(['id'=>$id]);

            audit(
                $db,
                'admin.toggle',
                (string)$id
            );

            flash('Status changed.');
        }

        elseif ($action==='role-create') {
            requirePermission('roles.manage');

            $code=strtolower(trim((string)($_POST['code'] ?? '')));
            $name=trim((string)($_POST['name'] ?? ''));
            $permissions=is_array($_POST['permissions'] ?? null)
                ? $_POST['permissions']
                : [];

            if (!AdminRbac::canManagePermissionSet($db,admin(),$permissions)) {
                throw new RuntimeException('A role cannot grant permissions you do not have.');
            }

            AdminRbac::createRole($db,$code,$name,$permissions);

            audit($db,'role.create',$code,['permissions'=>AdminRbac::normalizePermissionList($permissions)]);
            flash('Custom role created.');
        }

        elseif ($action==='role-update') {
            requirePermission('roles.manage');

            $id=(int)($_POST['id'] ?? 0);
            $name=trim((string)($_POST['name'] ?? ''));
            $permissions=is_array($_POST['permissions'] ?? null)
                ? $_POST['permissions']
                : [];

            if (!AdminRbac::canManagePermissionSet($db,admin(),$permissions)) {
                throw new RuntimeException('A role cannot grant permissions you do not have.');
            }

            AdminRbac::updateRole($db,$id,$name,$permissions);

            audit($db,'role.update',(string)$id,['permissions'=>AdminRbac::normalizePermissionList($permissions)]);
            flash('Custom role updated.');
        }

        elseif ($action==='role-delete') {
            requirePermission('roles.manage');

            $id=(int)($_POST['id'] ?? 0);
            $stmt=$db->prepare('SELECT code FROM admin_roles WHERE id=:id LIMIT 1');
            $stmt->execute(['id'=>$id]);
            $code=(string)($stmt->fetchColumn() ?: '');

            if ($code==='') {
                throw new RuntimeException('Role not found.');
            }

            AdminRbac::deleteRole($db,$id);

            audit($db,'role.delete',$code);
            flash('Custom role deleted.');
        }

        elseif ($action==='2fa-generate') {
            requireRank(10);

            $_SESSION['pending_totp']=[
                'secret'=>newTotpSecret(),
                'created_at'=>time()
            ];

            audit($db,'2fa.setup.start');
            flash(
                'New authenticator setup started. Scan the QR code, then enter the 6-digit code.'
            );
        }

        elseif ($action==='2fa-cancel') {
            requireRank(10);

            unset($_SESSION['pending_totp']);

            audit($db,'2fa.setup.cancel');
            flash('Authenticator setup cancelled.');
        }

        elseif ($action==='2fa-enable') {
            requireRank(10);

            $pending=$_SESSION['pending_totp'] ?? null;

            if (is_array($pending)) {
                $secret=(string)($pending['secret'] ?? '');
                $createdAt=(int)($pending['created_at'] ?? 0);
            } else {
                $secret=(string)($pending ?? '');
                $createdAt=0;
            }

            $code=trim((string)$_POST['otp']);

            if (
                $secret==='' ||
                (
                    $createdAt>0 &&
                    (time()-$createdAt)>600
                ) ||
                !verifyTotp($secret,$code)
            ) {
                throw new RuntimeException(
                    'Invalid or expired authenticator code. Generate a new setup code and try again.'
                );
            }

            $q=$db->prepare(
                'UPDATE admin_users
                 SET totp_secret=:s
                 WHERE id=:id'
            );

            $q->execute([
                's'=>$secret,
                'id'=>admin()['id']
            ]);

            unset($_SESSION['pending_totp']);

            audit($db,'2fa.enable');
            flash('Google Authenticator 2FA enabled successfully.');
        }

        elseif ($action==='2fa-disable') {
            requireRank(10);

            $q=$db->prepare(
                'UPDATE admin_users
                 SET totp_secret=NULL
                 WHERE id=:id'
            );

            $q->execute([
                'id'=>admin()['id']
            ]);

            audit($db,'2fa.disable');
            flash('2FA disabled.');
        }

    } catch(Throwable $e) {
        global $__muchoAdminRequestId;

        error_log(sprintf(
            '[MuchoCore Admin] request=%s action=%s %s: %s | %s:%d',
            $__muchoAdminRequestId,
            $action,
            $e::class,
            $e->getMessage(),
            $e->getFile(),
            $e->getLine()
        ));

        flash(
            'The operation could not be completed. Please try again.',
            'error'
        );
    }

    if ($action==='level-rate-save') {
        $id=(int)($_POST['id'] ?? 0);
        $q=(string)($_POST['return_q'] ?? '');
        header(
            'Location:/admin/?page=rating&id='.
            rawurlencode((string)$id).
            '&q='.
            rawurlencode($q)
        );
        exit;
    }

    $return=(string)(
        $_POST['return']
        ?? $_GET['page']
        ?? 'dashboard'
    );

    $knownPages=require __DIR__.'/config/pages.php';
    if (!isset($knownPages[$return])) $return='dashboard';
    $returnQuery=['page'=>$return];
    if (in_array($return,['players','levels','moderation','songs','clans'],true)) {
        $returnState=adminListState([
            'q'=>$_POST['return_q'] ?? '',
            'filter'=>$_POST['return_filter'] ?? '',
            'p'=>$_POST['return_p'] ?? 1,
        ]);
        $returnQuery+=$returnState;
    }
    if (
        ($return==='players' && in_array($action,['account-save','profile-save','password-reset'],true)) ||
        (in_array($return,['levels','moderation'],true) && $action==='level-details-save')
    ) {
        $id=adminRecordId($_POST['id'] ?? null);
        if ($id!==null) {
            $returnQuery['id']=$id;
            if ($action==='profile-save') $returnQuery['tab']='statistics';
            if ($action==='password-reset') $returnQuery['tab']='password';
        }
    }
    if ($return==='clans' && $action!=='clan-delete') $returnQuery['id']=max(0,(int)($_POST['id'] ?? 0));
    if ($return==='news' && $action==='news-save' && isset($_SESSION['news_editor_draft'])) {
        $returnQuery['edit']=max(0,(int)($_POST['id'] ?? 0));
    }
    header('Location:/admin/?'.http_build_query($returnQuery));

    exit;
}

/* =========================================================
   PAGE DEFINITIONS
========================================================= */

$page=(string)($_GET['page'] ?? 'dashboard');

$pages=require __DIR__.'/config/pages.php';

if(!is_array($pages)){
    throw new RuntimeException(
        'Invalid admin page registry.'
    );
}

if (!isset($pages[$page])) {
    $page='dashboard';
}

if (admin() && !canAdminPage($page)) {
    flash('You do not have permission to access this section.','err');
    $page='dashboard';
}

$flash=$_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

if (adminIsPlain()) {
    adminPlainStartOutput();
    require __DIR__.'/core/plain-shell.php';
} else {
    ob_start();
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=h($branding['server_name'])?> Control</title>

<style>
:root{
--bg:#080a10;
--side:#0c1017;
--card:#111620;
--card2:#161c28;
--border:#222b39;
--text:#eef2ff;
--muted:#8792a7;
--accent:#7764ff;
--green:#39d995;
--red:#ff6377;
--yellow:#ffc85c
}
*{box-sizing:border-box}
body{
margin:0;background:var(--bg);color:var(--text);
font-family:Inter,system-ui,-apple-system,sans-serif
}
a{text-decoration:none;color:inherit}
.shell{min-height:100vh;display:flex}
aside{
width:235px;background:var(--side);
border-right:1px solid var(--border);
position:fixed;left:0;top:0;bottom:0;
padding:18px 13px;overflow-y:auto
}
.logo{
font-size:21px;font-weight:900;
padding:9px 12px 19px
}
.logo b{color:#8877ff}
.admin-nav a{
display:flex;padding:10px 12px;
border-radius:9px;margin:2px 0;
color:#9aa5b9;font-size:13px
}
.admin-nav a:hover,.admin-nav a.on{
background:#191f2b;color:white
}
main{
margin-left:235px;width:calc(100% - 235px);
padding:27px
}
.head{
display:flex;justify-content:space-between;
align-items:center;margin-bottom:20px
}
h1{margin:0;font-size:25px}
h2{font-size:18px;margin-top:25px}
small,.muted{color:var(--muted)}
.grid{
display:grid;
grid-template-columns:repeat(auto-fit,minmax(170px,1fr));
gap:13px
}
.card{
background:var(--card);
border:1px solid var(--border);
border-radius:14px;padding:17px
}
.value{
font-size:27px;font-weight:850;
margin-top:5px
}
.table{
background:var(--card);
border:1px solid var(--border);
border-radius:14px;overflow:auto;margin:13px 0
}
table{
width:100%;border-collapse:collapse;
min-width:850px
}
th,td{
font-size:12.5px;text-align:left;
padding:10px 12px;
border-bottom:1px solid #202836;
vertical-align:middle
}
th{
background:#0f141d;color:#8994a8;
position:sticky;top:0
}
input,select,textarea{
background:#090d14;color:white;
border:1px solid #293448;border-radius:8px;
padding:8px;font:inherit
}
textarea{width:100%;min-height:120px}
button,.btn{
border:0;border-radius:8px;
padding:8px 11px;background:var(--accent);
color:white;font-weight:700;cursor:pointer
}
.red{background:#4d2029!important;color:#ff9ba8!important}
.gray{background:#252e3e!important}
.green{background:#174432!important;color:#73e7ae!important}
.search{
display:flex;gap:8px;flex-wrap:wrap;
margin:12px 0
}
.search input{min-width:260px}
.flash{
padding:11px 13px;border-radius:10px;
background:#173125;color:#7be3ad;
margin:0 0 14px
}
.flash.error{
background:#3a181e;color:#ff9eaa
}
pre{
background:#06090e;border:1px solid var(--border);
border-radius:11px;padding:14px;
white-space:pre-wrap;overflow:auto;
max-height:620px;font-size:12px
}
.row{
display:flex;gap:10px;flex-wrap:wrap;
align-items:center
}
.badge{
padding:4px 8px;border-radius:999px;
background:#222a38;color:#abb5c7;
font-size:11px
}
.ok{color:var(--green)}
.bad{color:var(--red)}
.bar{
height:8px;background:#252d3c;
border-radius:20px;overflow:hidden;margin-top:6px
}
.bar>i{
height:100%;display:block;
background:#7564ff;border-radius:20px
}
.boxgrid{
display:grid;
grid-template-columns:repeat(auto-fit,minmax(300px,1fr));
gap:13px
}
.logout{color:#ff8794;margin-top:17px!important}

@media(max-width:800px){
.shell{display:block}
aside{
position:static;width:100%;height:auto;
overflow:auto
}
.admin-nav{
display:flex;overflow-x:auto;gap:3px
}
.admin-nav a{white-space:nowrap}
main{margin:0;width:100%;padding:15px}
.logo{padding-bottom:9px}
.head{margin-top:5px}
}
</style>

<style id="mucho-mobile-v5">
.mobile-menu-btn,
.mobile-overlay{
    display:none;
}

@media(max-width:800px){

html,body{
    width:100%;
    overflow-x:hidden;
}

.shell{
    display:block !important;
}

/* SIDEBAR */
aside{
    position:fixed !important;
    top:0 !important;
    bottom:0 !important;
    left:-285px !important;
    width:270px !important;
    height:100dvh !important;
    z-index:1001 !important;
    overflow-y:auto !important;
    background:#0b0f16 !important;
    border-right:1px solid #263044 !important;
    padding:14px 12px 30px !important;
    transition:left .22s ease !important;
    box-shadow:20px 0 60px rgba(0,0,0,.6);
}

body.mobile-menu-open aside{
    left:0 !important;
}

.mobile-overlay{
    display:block;
    position:fixed;
    inset:0;
    z-index:1000;
    background:rgba(0,0,0,.68);
    opacity:0;
    pointer-events:none;
    transition:.2s;
}

body.mobile-menu-open .mobile-overlay{
    opacity:1;
    pointer-events:auto;
}

/* SIDEBAR CONTENT */
.brandrow{
    display:flex !important;
    padding:5px 4px 15px !important;
}

.sidebar-toggle{
    display:none !important;
}

.nav-title{
    display:block !important;
    font-size:10px !important;
    padding:15px 10px 5px !important;
}

aside .admin-nav{
    display:block !important;
    overflow:visible !important;
}

aside .admin-nav a,
body.sidebar-collapsed aside .admin-nav a{
    display:flex !important;
    width:100% !important;
    font-size:14px !important;
    justify-content:flex-start !important;
    padding:11px 12px !important;
    margin:3px 0 !important;
    white-space:normal !important;
}

body.sidebar-collapsed aside .admin-nav a:after{
    display:none !important;
}

body.sidebar-collapsed .logo{
    font-size:21px !important;
}

body.sidebar-collapsed .logo:after{
    display:none !important;
}

/* MAIN */
main,
body.sidebar-collapsed main{
    margin-left:0 !important;
    width:100% !important;
    padding:14px 14px 55px !important;
}

/* HEADER */
.head{
    position:sticky !important;
    top:0 !important;
    z-index:100 !important;

    display:grid !important;
    grid-template-columns:44px minmax(0,1fr) 42px !important;
    gap:9px !important;
    align-items:center !important;

    margin:-14px -14px 18px !important;
    padding:11px 14px !important;

    background:rgba(8,10,16,.96) !important;
    border-bottom:1px solid #202838 !important;
    backdrop-filter:blur(16px);
}

.mobile-menu-btn{
    display:grid !important;
    place-items:center !important;
    width:42px !important;
    height:42px !important;
    padding:0 !important;
    font-size:20px !important;
    border-radius:11px !important;
}

.head-title{
    min-width:0 !important;
}

.head-title h1{
    margin:0 !important;
    font-size:21px !important;
    white-space:nowrap !important;
    overflow:hidden !important;
    text-overflow:ellipsis !important;
}

.head-title small{
    display:block !important;
    overflow:hidden !important;
    text-overflow:ellipsis !important;
    white-space:nowrap !important;
}

.user-pill{
    width:42px !important;
    height:42px !important;
    padding:5px !important;
    justify-content:center !important;
}

.user-pill .user-text{
    display:none !important;
}

/* GLOBAL SEARCH — separate row */
.global-search{
    grid-column:1 / -1 !important;
    width:100% !important;
    max-width:none !important;

    display:grid !important;
    grid-template-columns:105px minmax(0,1fr) auto !important;

    margin-top:2px !important;
}

.global-search select{
    width:105px !important;
    min-width:0 !important;
}

.global-search input{
    width:100% !important;
    min-width:0 !important;
}

.global-search button{
    margin:4px !important;
}

/* QUICK ACTIONS */
.quick-grid{
    display:grid !important;
    grid-template-columns:1fr 1fr !important;
    gap:10px !important;
    margin-bottom:16px !important;
}

.quick-link{
    display:block !important;
    min-width:0 !important;
    padding:14px !important;
}

.quick-link b{
    display:block !important;
    font-size:15px !important;
    margin-bottom:4px !important;
}

.quick-link small{
    display:block !important;
    line-height:1.35 !important;
}

/* STATS */
.grid{
    grid-template-columns:1fr 1fr !important;
    gap:10px !important;
}

.card{
    min-width:0 !important;
    overflow:hidden;
}

/* PLAYER SEARCH */
body[data-page="players"] .search{
    display:grid !important;
    grid-template-columns:minmax(0,1fr) auto !important;
    gap:8px !important;
}

body[data-page="players"] .search input{
    width:100% !important;
    min-width:0 !important;
}

/* PLAYER CARD */
body[data-page="players"] .card form.row{
    display:grid !important;
    grid-template-columns:1fr 1fr !important;
    gap:9px !important;
    width:100% !important;
}

body[data-page="players"] .card form.row
> input:not([type="hidden"]),
body[data-page="players"] .card form.row
> select{
    width:100% !important;
}

body[data-page="players"] input[name="username"],
body[data-page="players"] input[name="email"]{
    grid-column:1 / -1 !important;
}

/* TABLES */
.table{
    width:100% !important;
    max-width:100% !important;
    overflow-x:auto !important;
    -webkit-overflow-scrolling:touch;
}

table{
    min-width:720px !important;
}

}

@media(max-width:430px){

.global-search{
    grid-template-columns:95px minmax(0,1fr) !important;
}

.global-search button{
    grid-column:1 / -1 !important;
    width:calc(100% - 8px) !important;
}

.quick-grid{
    grid-template-columns:1fr !important;
}

}
</style>
<link rel="stylesheet" href="/admin/admin-i18n.css?v=2">
<link rel="stylesheet" href="/admin/admin-ui-v2.css?v=4">
<script src="/admin/admin-theme-bootstrap.js?v=1"></script>
<link rel="stylesheet" href="/muchocore-theme.css?v=3">
<script src="/muchocore-theme.js?v=5" defer></script>
<link rel="stylesheet" href="/assets/product-ui.css?v=2">
<link rel="stylesheet" href="/admin/product-admin.css?v=1">
<script src="/assets/product-ui.js?v=7" defer></script>
<link rel="stylesheet" href="/admin/admin-simple.css?v=4">
<script src="/admin/admin-simple.js?v=4" defer></script>
<link rel="stylesheet" href="/admin/admin-polish.css?v=5"><link rel="stylesheet" href="/admin/admin-workspace.css?v=8">
<link rel="stylesheet" href="/admin/admin-motion.css?v=3"><script src="/admin/admin-motion.js?v=5" defer></script>
<link rel="stylesheet" href="/assets/mucho-design-system.css?v=2">
<link rel="stylesheet" href="/admin/mucho-console-v3.css?v=9">
<link rel="stylesheet" href="/admin/admin-unified.css?v=2">
<link rel="stylesheet" href="/admin/admin-light.css?v=4">
<link rel="stylesheet" href="/admin/admin-alignment.css?v=5">
<?php if ($page==='admins'): ?>
<script src="/admin/assets/qrcode.min.js?v=20260925" id="muchoQrRenderer"></script>
<?php endif; ?>
<link rel="stylesheet" href="/admin/silk.css?v=2">
</head>
<body class="mc-admin" data-page="<?=h($page)?>" style='--brand-initial:"<?=h($brandInitial)?>";'>

<div class="mc-sky" aria-hidden="true"></div>
<a class="mc-skip" href="#main">Skip to content</a>

<div class="mobile-overlay" id="mobileOverlay"></div>

<div class="shell">

<aside id="adminNavigation" aria-label="Admin navigation">

<div class="brandrow">
<?php adminBrand($branding['server_name']); ?>
<button
 type="button"
 class="sidebar-toggle"
 id="sidebarToggle"
 aria-expanded="true"
 aria-controls="adminNavigation"
 title="Collapse menu"
>☰</button>
</div>

<section class="mc-instance" aria-label="Active server">
  <span>ACTIVE INSTANCE</span>
  <strong><?=h($branding['server_name'])?></strong>
  <a href="/dashboard" target="_blank" rel="noopener noreferrer">Player portal <span aria-hidden="true">↗</span></a>
</section>

<?php require __DIR__.'/core/navigation.php'; ?>
</aside>

<main id="main" tabindex="-1">

<div class="head">

<button
 type="button"
 class="mobile-menu-btn"
 id="mobileMenuButton"
 aria-label="Open menu"
 aria-expanded="false"
 aria-controls="adminNavigation"
>☰</button>

<?php
$adminPageDescriptions = [
 'dashboard'=>'Server activity and moderation at a glance',
 'players'=>'Search accounts and manage player profiles',
 'levels'=>'Review level metadata and publication status',
 'moderation'=>'Review pending requests and reported content',
 'rating'=>'Classify and publish level ratings',
 'songs'=>'Review, upload and manage community music',
 'news'=>'Publish and maintain in-game announcements',
 'plugins'=>'Installed extensions and plugin diagnostics',
 'settings'=>'Server configuration and branding',
 'system'=>'Infrastructure, status and maintenance',
 'backups'=>'Create and review server backups',
 'dbbackups'=>'Database snapshots and restoration',
 'admins'=>'Administrator access and account recovery',
 'roles'=>'Administrator permissions and roles',
 'audit'=>'Review privileged actions',
 'analytics'=>'Explore server activity and trends',
 'advanced'=>'Advanced server tools',
 'monitoring'=>'Service monitoring and diagnostics',
 'database'=>'Inspect database records',
 'endpoints'=>'API endpoints and protocol checks',
 'social'=>'Manage social features and relationships',
 'messages'=>'Inspect messages and reports',
 'comments'=>'Moderate comments',
 'clans'=>'Manage player clans',
 'contentpacks'=>'Manage downloadable content',
 'muchoprofiles'=>'Manage extended player profiles',
 'migration'=>'Migration and import tools',
 'intelligence'=>'Server insights and diagnostics',
 'release'=>'Release and update information',
 'clientpatcher'=>'Patch a game client for your server',
 'clients'=>'Manage client downloads',
];
?>
<div class="head-title">
<span class="mc-section-caption">MUCHOCORE ADMIN</span>
<h1><?=h($pages[$page])?></h1>
<small class="mc-page-description"><?=h($adminPageDescriptions[$page] ?? 'Manage this server workspace')?></small>
</div>

<?php if (canAdminPage('players') || canAdminPage('levels')): ?>
<form class="global-search" method="get" id="globalSearch">
<select name="page" aria-label="Search type">
<?php foreach (['players'=>'Players','levels'=>'Levels'] as $searchPage=>$searchLabel): ?>
<?php if (canAdminPage($searchPage)): ?><option value="<?=h($searchPage)?>" <?=$page===$searchPage?'selected':''?>><?=h($searchLabel)?></option><?php endif; ?>
<?php endforeach; ?>
</select>

<input
 id="globalSearchInput"
 name="q"
 value="<?=h(adminListState($_GET)['q'])?>"
 placeholder="Quick search…"
 autocomplete="off"
>

<button type="submit">Search</button>
</form>
<?php endif; ?>


<div class="mc-header-actions">

<details class="mc-view-menu"><summary aria-label="Interface options">View <span aria-hidden="true">⌄</span></summary><div class="mc-view-popover"><?php adminInterfaceSwitch($_GET); ?></div></details>
<button type="button" class="command-launcher" id="commandLauncher" aria-haspopup="dialog" aria-label="Quick navigation" title="Quick navigation (Ctrl+K)"><svg viewBox="0 0 20 20" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><rect x="3" y="3" width="5" height="5" rx="1"/><rect x="12" y="3" width="5" height="5" rx="1"/><rect x="3" y="12" width="5" height="5" rx="1"/><rect x="12" y="12" width="5" height="5" rx="1"/></svg><span class="sr-only">Quick navigation</span><kbd>Ctrl K</kbd></button>
<div class="mc-theme-slot"></div>
<div class="user-pill">
<div class="avatar">
<?=h(strtoupper(substr(admin()['username'],0,1)))?>
</div>

<div class="user-text">
<b><?=h(admin()['username'])?></b><br>
<small><?=h(admin()['role'])?></small>
</div>
</div>
</div>

</div>

<?php if($flash): ?>
<div class="flash <?=h($flash['type'])?>" role="<?=in_array($flash['type'],['err','error'],true)?'alert':'status'?>">
<?=h($flash['text'])?>
</div>
<?php endif ?>

<?php
} // Styled shell; page modules below are shared by both interfaces.

/* =========================================================
   DASHBOARD
========================================================= */

$adminRouter=buildMuchoAdminRouter();

if ($adminRouter->dispatch($page,$db)) {

    /*
     * Page rendered by modular admin router.
     */

}

elseif($page==='comments') {

foreach(
    [
        'comments'=>'Level comments',
        'account_comments'=>'Profile comments'
    ] as $table=>$label
) {
    if (!tableExists($db,$table)) continue;

    echo '<h2>'.h($label).'</h2>';

    $rows=$db->query(
        "SELECT * FROM `$table`
         ORDER BY id DESC LIMIT 120"
    )->fetchAll(PDO::FETCH_ASSOC);

    echo '<div class="table"><table>';

    if ($rows) {
        echo '<tr>';

        foreach(array_keys($rows[0]) as $k) {
            echo '<th>'.h($k).'</th>';
        }

        echo '<th></th></tr>';

        foreach($rows as $r) {
            echo '<tr>';

            foreach($r as $v) {
                $v=(string)$v;

                if (strlen($v)>120) {
                    $v=substr($v,0,120).'…';
                }

                echo '<td>'.h($v).'</td>';
            }

            echo '<td>
            <form method="post">
            <input type="hidden" name="csrf" value="'.csrf().'">
            <input type="hidden" name="action" value="comment-delete">
            <input type="hidden" name="return" value="comments">
            <input type="hidden" name="table" value="'.h($table).'">
            <input type="hidden" name="id" value="'.h($r['id']).'">
            <button class="red">Delete</button>
            </form>
            </td>';

            echo '</tr>';
        }
    }

    echo '</table></div>';
}
}

/* =========================================================
   MESSAGES
========================================================= */

elseif($page==='messages') {

if (!tableExists($db,'messages')) {
    echo '<div class="card">';
    echo '<h2 style="margin-top:0">Messages</h2>';
    echo '<p class="muted">The messages feature is not enabled in the current database schema.</p>';
    echo '<p class="muted small">No <code>messages</code> table exists, so the admin panel will not crash here anymore.</p>';
    echo '</div>';
} else {

$rows=$db->query(
    'SELECT
        m.*,
        a.username sender,
        b.username receiver
     FROM messages m
     LEFT JOIN accounts a ON a.account_id=m.account_id
     LEFT JOIN accounts b ON b.account_id=m.to_account_id
     ORDER BY m.id DESC LIMIT 150'
)->fetchAll(PDO::FETCH_ASSOC);

echo '<div class="table"><table>';
echo '<tr><th>ID</th><th>From</th><th>To</th><th>Subject</th><th>Body</th><th>Read</th><th></th></tr>';

foreach($rows as $r):
?>
<tr>
<td><?=h($r['id'])?></td>
<td><?=h($r['sender'] ?? $r['account_id'])?></td>
<td><?=h($r['receiver'] ?? $r['to_account_id'])?></td>
<td><?=h($r['subject'] ?? '')?></td>
<td><?=h($r['body'] ?? '')?></td>
<td><?=h($r['is_read'] ?? 0)?></td>
<td>
<form method="post">
<input type="hidden" name="csrf" value="<?=csrf()?>">
<input type="hidden" name="action" value="message-delete">
<input type="hidden" name="return" value="messages">
<input type="hidden" name="id" value="<?=h($r['id'])?>">
<button class="red">Delete</button>
</form>
</td>
</tr>
<?php endforeach ?>

</table></div>
<?php
}
}

/* =========================================================
   SOCIAL
========================================================= */

elseif($page==='social') {
    require __DIR__.'/pages/social.php';
}

/* =========================================================
   SONGS
========================================================= */

elseif($page==='songs') {
    require __DIR__.'/pages/songs.php';
}

/* =========================================================
   ANALYTICS
========================================================= */

elseif($page==='analytics') {

$charts=[];

try {
    $charts['Registrations — last 14 days']=$db->query(
        "SELECT DATE(created_at) d,COUNT(*) c
         FROM accounts
         WHERE created_at>=NOW()-INTERVAL 14 DAY
         GROUP BY DATE(created_at)
         ORDER BY d"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch(Throwable) {}

try {
    $charts['Levels — last 14 days']=$db->query(
        "SELECT DATE(created_at) d,COUNT(*) c
         FROM levels
         WHERE created_at>=NOW()-INTERVAL 14 DAY
         GROUP BY DATE(created_at)
         ORDER BY d"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch(Throwable) {}

foreach($charts as $title=>$data) {
    echo '<div class="card" style="margin-bottom:14px">';
    echo '<h2>'.h($title).'</h2>';

    $max=1;

    foreach($data as $x) {
        $max=max($max,(int)$x['c']);
    }

    foreach($data as $x) {
        $pct=((int)$x['c']/$max)*100;

        echo '<div style="margin:9px 0">';
        echo '<div class="row">';
        echo '<small>'.h($x['d']).'</small>';
        echo '<b>'.h($x['c']).'</b>';
        echo '</div>';
        echo '<div class="bar"><i style="width:'.
            h(round($pct,2)).
            '%"></i></div>';
        echo '</div>';
    }

    echo '</div>';
}
}

elseif($page==='advanced') {
    require __DIR__.'/advanced-module.php';
}

elseif($page==='monitoring') {
    require __DIR__.'/monitoring-module.php';
}

elseif($page==='intelligence') {
    renderIntelligenceScalePage($db);
}

/* =========================================================
   DATABASE BROWSER
========================================================= */

elseif($page==='database') {

requireRank(40);
$tables=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
$selected=is_string($_GET['table'] ?? null)?$_GET['table']:'';
$tableQuery=is_string($_GET['table_q'] ?? null)?substr(trim($_GET['table_q']),0,100):'';
?>
<p class="mc-page-lead">Browse your server tables. This view shows up to 100 rows per table.</p>
<div class="mc-database-layout">
<section class="card mc-database-catalog" aria-label="Database tables">
<h2>Tables <small>(<?=count($tables)?>)</small></h2>
<form method="get">
<input type="hidden" name="page" value="database">
<?php if($selected!==''): ?><input type="hidden" name="table" value="<?=h($selected)?>"><?php endif; ?>
<label for="databaseTableSearch" class="sr-only">Filter table names</label>
<input id="databaseTableSearch" name="table_q" value="<?=h($tableQuery)?>" placeholder="Find a table…" type="search">
<button type="submit" class="gray">Filter tables</button>
</form>
<nav class="mc-database-list" aria-label="Table selection">
<?php $visibleTables=0; foreach($tables as $t):
    if($tableQuery!=='' && stripos($t,$tableQuery)===false) continue;
    $visibleTables++;
?>
<a href="/admin/?page=database&amp;table=<?=rawurlencode($t)?>&amp;table_q=<?=rawurlencode($tableQuery)?>" <?=$selected===$t?'aria-current="page"':''?>><?=h($t)?></a>
<?php endforeach; ?>
<?php if(!$visibleTables): ?><p>No matching tables.</p><?php endif; ?>
</nav>
</section>
<section class="card mc-database-data">
<?php if($selected!=='' && in_array($selected,$tables,true)):
    $quotedTable=str_replace('`','``',$selected);
    $rows=$db->query("SELECT * FROM `$quotedTable` LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
?>
<div class="mc-section-label">Table preview</div>
<h2><?=h($selected)?></h2>
<p class="mc-page-lead"><?=count($rows)?> rows shown · Long values are shortened for display.</p>
<?php if($rows): ?>
<div class="table"><table>
<thead><tr><?php foreach(array_keys($rows[0]) as $k): ?><th scope="col"><?=h($k)?></th><?php endforeach; ?></tr></thead>
<tbody>
<?php foreach($rows as $r): ?><tr><?php foreach($r as $v):
    $v=(string)$v;
    if(strlen($v)>150) $v=substr($v,0,150).'…';
?><td><?=h($v)?></td><?php endforeach; ?></tr><?php endforeach; ?>
</tbody></table></div>
<?php else: ?><div class="mc-empty-panel"><strong>This table is empty</strong><p>There are no rows to display.</p></div><?php endif; ?>
<?php else: ?>
<div class="mc-empty-panel"><strong>Select a table</strong><p>Choose a table from the list to preview its rows.</p></div>
<?php endif; ?>
</section>
</div>
<?php
}

/* =========================================================
   ENDPOINT TESTER
========================================================= */

elseif($page==='endpoints') {
$result=$_SESSION['endpoint_result'] ?? null;
unset($_SESSION['endpoint_result']);
?>
<p class="mc-page-lead">Send a request through the local endpoint handler and inspect its response.</p>
<div class="mc-two-panel">
<section class="card">
<div class="mc-section-label">Request</div>
<h2>Endpoint tester</h2>
<form method="post">
<input type="hidden" name="csrf" value="<?=csrf()?>">
<input type="hidden" name="action" value="endpoint-test">
<input type="hidden" name="return" value="endpoints">
<div class="mc-form-field">
<label for="endpointPath">Endpoint path</label>
<input id="endpointPath" name="endpoint" value="/getGJLevels21.php" required spellcheck="false" autocomplete="off">
<small>Enter an endpoint path, for example /getGJLevels21.php.</small>
</div>
<div class="mc-form-field">
<label for="endpointPayload">POST payload</label>
<textarea id="endpointPayload" class="mc-api-payload" name="payload" placeholder="type=0&amp;page=0" spellcheck="false"></textarea>
<small>Use form data: key=value pairs separated by &amp;.</small>
</div>
<div class="mc-form-actions"><button type="submit">Send locally</button></div>
</form>
</section>
<section class="card mc-api-response" aria-live="polite">
<div class="mc-section-label">Output</div>
<?php if($result!==null): ?>
<h2>Response</h2>
<pre><?=h($result)?></pre>
<?php else: ?>
<h2>Response</h2>
<div class="mc-empty-panel"><strong>Ready for a request</strong><p>The handler response will appear here.</p></div>
<?php endif; ?>
</section>
</div>
<?php
}

/* =========================================================
   BACKUPS
========================================================= */

elseif($page==='backups') {

?>
<div class="card">
<div class="row">

<form method="post">
<input type="hidden" name="csrf" value="<?=csrf()?>">
<input type="hidden" name="action" value="system-op">
<input type="hidden" name="return" value="backups">
<input type="hidden" name="op" value="backup-code">
<button>Code backups</button>
</form>

<form method="post">
<input type="hidden" name="csrf" value="<?=csrf()?>">
<input type="hidden" name="action" value="system-op">
<input type="hidden" name="return" value="backups">
<input type="hidden" name="op" value="backup-db">
<button>Database backups</button>
</form>

</div>
</div>
<?php

$files=glob(BACKUP_DIR.'/*') ?: [];

usort(
    $files,
    fn($a,$b)=>filemtime($b)<=>filemtime($a)
);

echo '<div class="table"><table>';
echo '<tr><th>File</th><th>Size</th><th>Date</th><th></th></tr>';

foreach($files as $f) {
    echo '<tr>';
    echo '<td>'.h(basename($f)).'</td>';
    echo '<td>'.h(number_format(filesize($f)/1024/1024,2)).' MB</td>';
    echo '<td>'.h(date('Y-m-d H:i:s',filemtime($f))).'</td>';
    echo '<td><a class="btn gray" href="/admin/?download='.
        rawurlencode(basename($f)).
        '">Download</a></td>';
    echo '</tr>';
}

echo '</table></div>';
}

/* =========================================================
   SETTINGS
========================================================= */

elseif($page==='settings') {

$maintenance=is_file(
    CONTROL_DIR.'/maintenance.flag'
);

$regDisabled=is_file(
    CONTROL_DIR.'/registrations-disabled.flag'
);

?>
<div class="card mc-settings-card">
<form method="post">

<p>
<strong>Server branding</strong>
</p>

<p class="muted">
This name replaces the visible server logo on the public pages and player music dashboard. MuchoCore attribution stays in the footer.
</p>

<label for="mcServerName" class="mc-field-label">Server name</label>
<input
 type="text"
 id="mcServerName"
 name="server_name"
 maxlength="64"
 value="<?=h($branding['server_name'])?>"
 placeholder="My GDPS"
 style="width:min(520px,100%)"
>

<div class="mc-settings-fields">
 <div>
  <label for="mcServerBy" class="mc-field-label">Server by</label>
  <input
   type="text"
   id="mcServerBy"
   name="server_by_name"
   maxlength="64"
   value="<?=h($branding['server_by_name'] ?? '')?>"
   placeholder="Your nickname"
   style="width:100%"
  >
 </div>
 <div>
  <label for="mcSocialUrl" class="mc-field-label">Social/profile URL</label>
  <input
   type="url"
   id="mcSocialUrl"
   name="social_url"
   maxlength="512"
   value="<?=h($branding['social_url'] ?? '')?>"
   placeholder="https://discord.gg/..."
   style="width:100%"
  >
 </div>
</div>

<div class="muted small" style="margin:-6px 0 18px">
Shown in the public footer as <b>Server by</b>. Leave both fields empty to hide the credit.
</div>

<div class="mc-settings-preview" role="group" aria-label="Branding preview">
 <span class="mc-settings-preview-label">Preview</span>
 <strong><?=h($branding['server_name'])?></strong>
 <span class="mc-settings-preview-suffix">Control</span>
</div>
<input type="hidden" name="csrf" value="<?=csrf()?>">
<input type="hidden" name="action" value="settings-save">
<input type="hidden" name="return" value="settings">

<p>
<label>
<input
 type="checkbox"
 name="maintenance"
 <?=$maintenance?'checked':''?>
>
Maintenance mode
</label>
</p>

<p>
<label>
<input
 type="checkbox"
 name="registrations_disabled"
 <?=$regDisabled?'checked':''?>
>
Disable new registrations
</label>
</p>

<button>Apply</button>
</form>
</div>
<?php
}

/* =========================================================
   SYSTEM
========================================================= */

elseif($page==='system') {

$status=rootOp('status');

?>
<div class="card">
<pre><?=h($status)?></pre>
</div>

<div class="card" style="margin-top:13px">
<div class="row">

<?php

$ops=[
'nginx-test'=>'Nginx test',
'nginx-reload'=>'Reload Nginx',
'php-restart'=>'Restart PHP',
'cloudflare-restart'=>'Restart Cloudflare',
'composer'=>'Composer',
'migrate'=>'Migrations',
'error-log'=>'Nginx errors',
'access-log'=>'Nginx access',
'php-log'=>'PHP logs',
'cloudflare-log'=>'Cloudflare logs'
];

foreach($ops as $op=>$label):
?>
<form method="post">
<input type="hidden" name="csrf" value="<?=csrf()?>">
<input type="hidden" name="action" value="system-op">
<input type="hidden" name="return" value="system">
<input type="hidden" name="op" value="<?=h($op)?>">
<button class="gray"><?=h($label)?></button>
</form>
<?php endforeach ?>

</div>
</div>

<?php

if(isset($_SESSION['system_output'])) {
    echo '<pre>'.h($_SESSION['system_output']).'</pre>';
    unset($_SESSION['system_output']);
}
}

/* =========================================================
   ROLES & PERMISSIONS
========================================================= */

elseif($page==='roles') {

requirePermission('roles.manage');

$roleRows=$db->query(
    'SELECT id,code,name,is_system
     FROM admin_roles
     ORDER BY is_system DESC,name ASC'
)->fetchAll(PDO::FETCH_ASSOC);

$rolePermissionStmt=$db->prepare(
    'SELECT permission
     FROM admin_role_permissions
     WHERE role_id=:id
     ORDER BY permission'
);

?>
<div class="card">
<h2 style="margin-top:0">Create custom role</h2>
<p class="muted">Create a role with exactly the permissions this role should have.</p>

<form method="post">
<input type="hidden" name="csrf" value="<?=csrf()?>">
<input type="hidden" name="action" value="role-create">
<input type="hidden" name="return" value="roles">

<div class="mc-role-basics">
<input name="code" maxlength="32" placeholder="level-moderator" pattern="[a-z][a-z0-9_-]{1,31}" required>
<input name="name" maxlength="64" placeholder="Level Moderator" required>
</div>

<div class="mc-role-permissions">
<?php foreach(AdminRbac::permissions() as $permission=>$label): ?>
<label class="mc-role-permission">
<input type="checkbox" name="permissions[]" value="<?=h($permission)?>" style="margin-top:2px">
<span><b><?=h($label)?></b><small style="display:block;margin-top:2px;color:#6f7c91"><?=h($permission)?></small></span>
</label>
<?php endforeach; ?>
</div>

<button style="margin-top:14px">Create role</button>
</form>
</div>

<?php foreach($roleRows as $roleRow): ?>
<?php
$rolePermissionStmt->execute(['id'=>(int)$roleRow['id']]);
$rolePermissions=array_fill_keys(
    array_map('strval',$rolePermissionStmt->fetchAll(PDO::FETCH_COLUMN)),
    true
);
?>
<div class="card" style="margin-top:13px">
<div class="row" style="justify-content:space-between;align-items:center">
<div>
<h2 style="margin:0"><?=h($roleRow['name'])?></h2>
<div class="muted" style="margin-top:4px"><code><?=h($roleRow['code'])?></code> · <?=((int)$roleRow['is_system']===1?'Built-in':'Custom')?></div>
</div>
<?php if((int)$roleRow['is_system']===1): ?>
<span class="badge">System role</span>
<?php endif; ?>
</div>

<?php if((int)$roleRow['is_system']===1): ?>
<p class="muted" style="margin-bottom:0">Built-in roles keep the established MuchoCore permission model and cannot be modified from this page.</p>
<?php else: ?>
<form method="post" style="margin-top:13px">
<input type="hidden" name="csrf" value="<?=csrf()?>">
<input type="hidden" name="action" value="role-update">
<input type="hidden" name="return" value="roles">
<input type="hidden" name="id" value="<?=h((string)$roleRow['id'])?>">

<input name="name" maxlength="64" value="<?=h($roleRow['name'])?>" required style="width:min(520px,100%)">

<div class="mc-role-permissions">
<?php foreach(AdminRbac::permissions() as $permission=>$label): ?>
<label class="mc-role-permission">
<input type="checkbox" name="permissions[]" value="<?=h($permission)?>" <?=isset($rolePermissions[$permission])?'checked':''?> style="margin-top:2px">
<span><b><?=h($label)?></b><small style="display:block;margin-top:2px;color:#6f7c91"><?=h($permission)?></small></span>
</label>
<?php endforeach; ?>
</div>

<div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:14px">
<button>Save permissions</button>
</div>
</form>

<form method="post" onsubmit="return confirm('Delete this custom role?')">
<input type="hidden" name="csrf" value="<?=csrf()?>">
<input type="hidden" name="action" value="role-delete">
<input type="hidden" name="return" value="roles">
<input type="hidden" name="id" value="<?=h((string)$roleRow['id'])?>">
<button class="gray" type="submit">Delete role</button>
</form>
<?php endif; ?>
</div>
<?php endforeach; ?>

<?php
}

/* =========================================================
   ADMIN USERS + 2FA
========================================================= */

elseif($page==='admins') {

$me=$db->prepare(
    'SELECT * FROM admin_users WHERE id=:id'
);

$me->execute(['id'=>admin()['id']]);
$me=$me->fetch(PDO::FETCH_ASSOC);

?>
<div class="boxgrid">

<div class="card admin-2fa-card">
<style>
.admin-2fa-card{position:relative;overflow:hidden}
.admin-2fa-card .security-badge{display:inline-flex;align-items:center;gap:7px;padding:6px 9px;border-radius:999px;background:#123226;border:1px solid #23583f;color:#78e5ad;font-size:11px;font-weight:800}
.admin-2fa-card .security-dot{width:7px;height:7px;border-radius:50%;background:#42df9e;box-shadow:0 0 0 4px rgba(66,223,158,.12)}
.admin-2fa-card .setup-grid{display:grid;grid-template-columns:220px 1fr;gap:18px;align-items:center;margin-top:15px}
.admin-2fa-card .qr-box{display:grid;place-items:center;padding:13px;border-radius:14px;background:#fff;border:1px solid #fff;min-height:220px}
.admin-2fa-card .qr-box #totpQr canvas,.admin-2fa-card .qr-box #totpQr img{max-width:100%;height:auto}
.admin-2fa-card .qr-placeholder{width:100%;min-height:194px;display:grid;place-items:center;text-align:center;color:#667184;font-size:11px;background:#f7f8fb;border-radius:8px}
.admin-2fa-card .secret-box{display:flex;align-items:center;gap:8px;margin:8px 0 11px}
.admin-2fa-card .secret-value{flex:1;min-width:0;font:700 13px ui-monospace,SFMono-Regular,Menlo,monospace;letter-spacing:.08em;word-break:break-all;padding:11px 12px;border:1px solid #29364a;border-radius:10px;background:#090d14;color:#dde4f0}
.admin-2fa-card .copy-btn{background:#20293a!important;color:#cbd5e5!important;border:1px solid #303d52!important}
.admin-2fa-card .step{display:flex;gap:10px;margin:9px 0}
.admin-2fa-card .step-no{flex:0 0 24px;width:24px;height:24px;border-radius:50%;display:grid;place-items:center;background:#272149;color:#b9b0ff;font-size:11px;font-weight:850}
.admin-2fa-card .step-text{font-size:12px;color:#9aa6b9;line-height:1.45}
.admin-2fa-card .step-text b{color:#e4e9f2}
.admin-2fa-card .verify-row{display:flex;gap:8px;margin-top:10px}
.admin-2fa-card .verify-row input{flex:1;min-width:0;text-align:center;letter-spacing:.28em;font-weight:800}
.admin-2fa-card .warning{margin-top:12px;padding:10px 11px;border-radius:10px;background:#241f12;border:1px solid #4a4026;color:#cfc08f;font-size:10px;line-height:1.45}
.admin-2fa-card .disabled-state{margin-top:13px;padding:13px;border-radius:12px;background:#101720;border:1px solid #283346}
.admin-2fa-card .disabled-state b{display:block;margin-bottom:4px}
@media(max-width:640px){.admin-2fa-card .setup-grid{grid-template-columns:1fr}.admin-2fa-card .qr-box{max-width:245px;margin:auto}.admin-2fa-card .verify-row{flex-direction:column}.admin-2fa-card .copy-btn{min-height:40px}}
</style>

<?php
$pendingRaw=$_SESSION['pending_totp'] ?? null;
$pendingSecret=is_array($pendingRaw)
    ? (string)($pendingRaw['secret'] ?? '')
    : (string)($pendingRaw ?? '');
$pendingCreated=is_array($pendingRaw)
    ? (int)($pendingRaw['created_at'] ?? 0)
    : 0;
$pendingValid=
    $pendingSecret!=='' &&
    (
        $pendingCreated<=0 ||
        (time()-$pendingCreated)<=600
    );
$totpIssuer=trim((string)$branding['server_name']) ?: 'MuchoCore';
$totpUri=$pendingValid
    ? totpProvisioningUri(
        $pendingSecret,
        (string)($me['username'] ?? admin()['username']),
        $totpIssuer
    )
    : '';
?>

<div class="row" style="justify-content:space-between;align-items:center">
    <div>
        <h2 style="margin:0">Google Authenticator</h2>
        <small>Time-based one-time passwords (TOTP)</small>
    </div>
    <?php if(!empty($me['totp_secret'])): ?>
        <span class="security-badge"><span class="security-dot"></span> Protected</span>
    <?php else: ?>
        <span class="badge">Not enabled</span>
    <?php endif; ?>
</div>

<?php if(!empty($me['totp_secret'])): ?>

<div class="disabled-state" style="background:#123226;border-color:#23583f">
    <b class="ok">Two-factor authentication is active.</b>
    <small>Sign-in requires a current 6-digit code from your authenticator app.</small>
</div>

<div class="warning">
Keep access to your authenticator device. Disabling 2FA removes the extra sign-in factor from this administrator account.
</div>

<form method="post" style="margin-top:12px">
<input type="hidden" name="csrf" value="<?=csrf()?>">
<input type="hidden" name="action" value="2fa-disable">
<input type="hidden" name="return" value="admins">
<button class="red">Disable 2FA</button>
</form>

<?php elseif($pendingValid): ?>

<div class="setup-grid">
    <div class="qr-box">
        <div id="totpQr" aria-label="Authenticator QR code"></div>
        <div id="totpQrStatus" class="qr-placeholder" hidden>QR renderer is loading…</div>
    </div>

    <div>
        <div class="step">
            <span class="step-no">1</span>
            <div class="step-text"><b>Open Google Authenticator</b><br>Tap <b>+</b> and choose <b>Scan a QR code</b>.</div>
        </div>
        <div class="step">
            <span class="step-no">2</span>
            <div class="step-text"><b>Scan this code</b><br>The setup is local; the secret is not sent to a QR-code service.</div>
        </div>
        <div class="step">
            <span class="step-no">3</span>
            <div class="step-text"><b>Confirm the 6-digit code</b><br>Enter the current code below to activate 2FA.</div>
        </div>

        <div style="margin-top:12px">
            <small>Manual setup key</small>
            <div class="secret-box">
                <div class="secret-value" id="totpSecret"><?=h($pendingSecret)?></div>
                <button type="button" class="copy-btn" id="copyTotpSecret">Copy</button>
            </div>
        </div>

        <form method="post">
            <input type="hidden" name="csrf" value="<?=csrf()?>">
            <input type="hidden" name="action" value="2fa-enable">
            <input type="hidden" name="return" value="admins">
            <div class="verify-row">
                <input
                    name="otp"
                    inputmode="numeric"
                    autocomplete="one-time-code"
                    pattern="[0-9]{6}"
                    maxlength="6"
                    placeholder="000000"
                    required
                >
                <button>Enable 2FA</button>
            </div>
        </form>

        <form method="post" style="margin-top:8px">
            <input type="hidden" name="csrf" value="<?=csrf()?>">
            <input type="hidden" name="action" value="2fa-cancel">
            <input type="hidden" name="return" value="admins">
            <button type="submit" class="gray">Cancel setup</button>
        </form>
    </div>
</div>

<div class="warning">
This setup key is the recovery credential for your TOTP factor. Store it privately and never post it publicly. The setup QR expires after 10 minutes.
</div>

<script>
(() => {
    const uri = <?=json_encode($totpUri, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)?>;
    const qr = document.getElementById('totpQr');
    const status = document.getElementById('totpQrStatus');

    const renderQr = () => {
        if (!qr || !uri) return;
        if (typeof QRCode === 'undefined') {
            if (status) {
                status.hidden = false;
                status.textContent = 'Loading QR renderer…';
            }
            const script=document.createElement('script');
            script.src='/admin/assets/qrcode.min.js?v=20260925';
            script.onload=renderQr;
            script.onerror=() => {
                if (status) {
                    status.hidden=false;
                    status.textContent='QR renderer failed to load. Use the manual setup key below.';
                }
            };
            document.head.appendChild(script);
            return;
        }

        qr.textContent='';
        new QRCode(qr, {
            text: uri,
            width: 240,
            height: 240,
            colorDark: '#111827',
            colorLight: '#ffffff',
            correctLevel: QRCode.CorrectLevel.L
        });

        if (status) status.hidden=true;
    };

    renderQr();

    document.getElementById('copyTotpSecret')?.addEventListener('click', async () => {
        const secret = document.getElementById('totpSecret')?.textContent?.trim() || '';
        try {
            await navigator.clipboard.writeText(secret);
        } catch {
            const ta = document.createElement('textarea');
            ta.value = secret;
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            document.execCommand('copy');
            ta.remove();
        }

        const button = document.getElementById('copyTotpSecret');
        if (button) {
            const original = button.textContent;
            button.textContent = 'Copied';
            setTimeout(() => button.textContent = original, 1200);
        }
    });
})();
</script>

<?php elseif($pendingSecret!=='' && !$pendingValid): ?>

<div class="warning">
The previous authenticator setup expired. Generate a new QR code to continue.
</div>

<form method="post" style="margin-top:10px">
<input type="hidden" name="csrf" value="<?=csrf()?>">
<input type="hidden" name="action" value="2fa-generate">
<input type="hidden" name="return" value="admins">
<button>Generate new QR code</button>
</form>

<?php else: ?>

<div class="disabled-state">
    <b>Protect this administrator account.</b>
    <small>Use Google Authenticator or another TOTP-compatible authenticator app. The setup flow will show a QR code and a manual key.</small>
</div>

<form method="post" style="margin-top:12px">
<input type="hidden" name="csrf" value="<?=csrf()?>">
<input type="hidden" name="action" value="2fa-generate">
<input type="hidden" name="return" value="admins">
<button>Set up Google Authenticator</button>
</form>

<?php endif; ?>

</div>

<?php
$passkeyRows=tableExists($db,'admin_passkeys')
    ? muchAdminPasskeyService($db)->listForAdmin((int)admin()['id'])
    : [];
?>
<div class="card admin-passkey-card" style="margin-top:13px">
<style>
.admin-passkey-card{position:relative;overflow:hidden;background:linear-gradient(145deg,#111926,#0d131d)}
.admin-passkey-card .passkey-badge{display:inline-flex;align-items:center;padding:6px 9px;border-radius:999px;background:#133528;border:1px solid #285c45;color:#8df0ba;font-size:11px;font-weight:800}
.admin-passkey-card .passkey-empty{margin-top:12px;padding:13px;border-radius:12px;background:#101720;border:1px solid #283346}
.admin-passkey-card .passkey-list{display:grid;gap:8px;margin-top:12px}
.admin-passkey-card .passkey-item{display:flex;gap:10px;align-items:center;justify-content:space-between;padding:11px 12px;border:1px solid #273448;border-radius:11px;background:#0b1018}
.admin-passkey-card .passkey-meta{min-width:0}
.admin-passkey-card .passkey-name{font-weight:800;color:#e8edf7}
.admin-passkey-card .passkey-id{margin-top:3px;font:11px ui-monospace,SFMono-Regular,Menlo,monospace;color:#6f7d93;overflow:hidden;text-overflow:ellipsis}
.admin-passkey-card .passkey-time{margin-top:4px;font-size:10px;color:#79869a}
.admin-passkey-card .passkey-actions{display:flex;gap:7px;align-items:center;flex-wrap:wrap}
@media(max-width:640px){.admin-passkey-card .passkey-item{align-items:flex-start;flex-direction:column}.admin-passkey-card .passkey-actions{width:100%}}
</style>

<div class="row" style="justify-content:space-between;align-items:center">
    <div>
        <h2 style="margin:0">Passkeys / WebAuthn</h2>
        <small>Passwordless sign-in with a native browser or device credential</small>
    </div>
    <?php if(count($passkeyRows)>0): ?>
        <span class="passkey-badge"><?=h((string)count($passkeyRows))?> active</span>
    <?php else: ?>
        <span class="badge">Not set</span>
    <?php endif; ?>
</div>

<div style="display:flex;gap:8px;align-items:center;margin-top:12px;flex-wrap:wrap">
    <input id="newPasskeyLabel" maxlength="120" placeholder="Passkey name" autocomplete="off" style="flex:1;min-width:170px">
    <button type="button" id="registerPasskey">Register a passkey</button>
</div>
<div id="passkeyRegistrationStatus" style="margin-top:8px;color:#7f8ba0;font-size:11px;min-height:16px"></div>

<?php if(!$passkeyRows): ?>
<div class="passkey-empty">
    <b>No passkeys registered.</b>
    <small style="display:block;margin-top:4px">Register a device credential to enable passwordless Admin sign-in.</small>
</div>
<?php else: ?>
<div class="passkey-list">
<?php foreach($passkeyRows as $passkey): ?>
    <div class="passkey-item">
        <div class="passkey-meta">
            <div class="passkey-name"><?=h($passkey['label'])?></div>
            <div class="passkey-id"><?=h($passkey['credential_id'])?></div>
            <div class="passkey-time">
                Created <?=h($passkey['created_at'])?>
                · Last used <?=h($passkey['last_used_at'] ?? 'Never')?>
            </div>
        </div>
        <div class="passkey-actions">
            <button
                type="button"
                class="gray revoke-passkey"
                data-passkey-id="<?=h((string)$passkey['id'])?>"
            >Revoke</button>
        </div>
    </div>
<?php endforeach; ?>
</div>
<?php endif; ?>

<div style="margin-top:11px;color:#7f8ba0;font-size:10px;line-height:1.5">
The private key stays on the authenticator. MuchoCore stores only the public credential and verification metadata. Passkey sign-in still requires TOTP or a recovery code when that second factor is enabled for this administrator.
</div>
</div>

<script>
(() => {
    const csrf=<?=json_encode(csrf(),JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)?>;
    const status=document.getElementById('passkeyRegistrationStatus');
    const label=document.getElementById('newPasskeyLabel');

    const b64uToBuffer=(value)=>{
        const padded=value.replace(/-/g,'+').replace(/_/g,'/')+'==='.slice((value.length+3)%4);
        const raw=atob(padded);
        const bytes=new Uint8Array(raw.length);
        for(let i=0;i<raw.length;i++) bytes[i]=raw.charCodeAt(i);
        return bytes.buffer;
    };

    const bufferToB64u=(buffer)=>{
        const bytes=new Uint8Array(buffer);
        let raw='';
        for(const byte of bytes) raw+=String.fromCharCode(byte);
        return btoa(raw).replace(/\+/g,'-').replace(/\//g,'_').replace(/=+$/,'');
    };

    const normalizeCreateOptions=(args)=>{
        if(args?.publicKey?.challenge) args.publicKey.challenge=b64uToBuffer(args.publicKey.challenge);
        if(args?.publicKey?.user?.id) args.publicKey.user.id=b64uToBuffer(args.publicKey.user.id);
        for(const item of (args?.publicKey?.excludeCredentials||[])){
            if(item?.id) item.id=b64uToBuffer(item.id);
        }
        return args;
    };

    const request=async(action,body={})=>{
        const response=await fetch(window.location.pathname+'?passkey='+encodeURIComponent(action),{
            method:'POST',
            credentials:'same-origin',
            cache:'no-store',
            headers:{
                'Content-Type':'application/json',
                'X-CSRF-Token':csrf
            },
            body:JSON.stringify(body)
        });
        const data=await response.json().catch(()=>({ok:false,error:'Invalid server response.'}));
        if(!response.ok || data.ok===false){
            throw new Error(data.error||'Passkey request failed.');
        }
        return data;
    };

    document.getElementById('registerPasskey')?.addEventListener('click',async()=>{
        try{
            if(!window.PublicKeyCredential || !navigator.credentials?.create){
                throw new Error('This browser does not support passkeys.');
            }

            if(status) status.textContent='Opening the native passkey picker…';
            const options=await request('register-options');
            const credential=await navigator.credentials.create(
                normalizeCreateOptions(options)
            );

            if(!credential){
                throw new Error('Passkey registration was cancelled.');
            }

            await request('register-verify',{
                label:label?.value?.trim()||'Admin Passkey',
                id:credential.id||null,
                rawId:credential.rawId ? bufferToB64u(credential.rawId) : null,
                type:credential.type||'public-key',
                clientDataJSON:credential.response?.clientDataJSON
                    ? bufferToB64u(credential.response.clientDataJSON)
                    : null,
                attestationObject:credential.response?.attestationObject
                    ? bufferToB64u(credential.response.attestationObject)
                    : null
            });

            window.location.reload();
        }catch(error){
            if(status) status.textContent=error?.message||'Passkey registration failed.';
        }
    });

    document.querySelectorAll('.revoke-passkey').forEach(button=>{
        button.addEventListener('click',async()=>{
            const id=Number(button.dataset.passkeyId||0);
            if(!id || !confirm('Revoke this passkey?')) return;

            try{
                await request('revoke',{passkey_id:id});
                window.location.reload();
            }catch(error){
                if(status) status.textContent=error?.message||'Passkey revoke failed.';
            }
        });
    });
})();
</script>

<div class="card admin-recovery-card" style="margin-top:13px">
<style>
.admin-recovery-card{position:relative;overflow:hidden}
.admin-recovery-card .recovery-badge{display:inline-flex;align-items:center;padding:6px 9px;border-radius:999px;background:#183046;border:1px solid #285579;color:#9fd5ff;font-size:11px;font-weight:800}
.admin-recovery-card .recovery-grid{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:12px}
.admin-recovery-card .recovery-code{padding:10px 11px;border:1px solid #2a374b;border-radius:9px;background:#0b1018;color:#eef2ff;font:750 12px ui-monospace,SFMono-Regular,Menlo,monospace;letter-spacing:.08em;text-align:center}
.admin-recovery-card .recovery-note{margin-top:11px;color:#7f8ba0;font-size:10px;line-height:1.5}
@media(max-width:640px){.admin-recovery-card .recovery-grid{grid-template-columns:1fr}}
</style>
<div class="row" style="justify-content:space-between;align-items:center">
    <div>
        <h2 style="margin:0">MFA Recovery Codes</h2>
        <small>One-time fallback codes for the authenticator factor</small>
    </div>
    <?php if(!empty($me['totp_secret'])): ?>
        <span class="recovery-badge"><?=h((string)$unusedRecoveryCodes)?> left</span>
    <?php else: ?>
        <span class="badge">Requires 2FA</span>
    <?php endif; ?>
</div>

<?php if(!empty($recoveryCodes)): ?>
<div class="warning" style="margin-top:13px">
    Save these codes now. They are shown once and are stored only as password hashes.
</div>
<div class="recovery-grid">
<?php foreach($recoveryCodes as $code): ?>
    <div class="recovery-code"><?=h($code)?></div>
<?php endforeach; ?>
</div>
<div class="key-actions" style="margin-top:11px">
    <button type="button" class="copy-btn" id="copyRecoveryCodes">Copy all codes</button>
</div>
<script>
document.getElementById('copyRecoveryCodes')?.addEventListener('click',async()=>{
    const values=[...document.querySelectorAll('.recovery-code')].map(x=>x.textContent.trim()).join('\n');
    try{await navigator.clipboard.writeText(values)}catch{
        const ta=document.createElement('textarea');
        ta.value=values; ta.style.position='fixed'; ta.style.opacity='0';
        document.body.appendChild(ta); ta.select(); document.execCommand('copy'); ta.remove();
    }
    const b=document.getElementById('copyRecoveryCodes');
    if(b){const old=b.textContent;b.textContent='Copied';setTimeout(()=>b.textContent=old,1200)}
});
</script>
<?php elseif(!empty($me['totp_secret'])): ?>
<div class="disabled-state" style="margin-top:12px">
    <b><?=h((string)$unusedRecoveryCodes)?> unused recovery codes remain.</b>
    <small>Regenerating codes immediately revokes the previous unused set.</small>
</div>
<form method="post" style="margin-top:10px">
    <input type="hidden" name="csrf" value="<?=csrf()?>">
    <input type="hidden" name="action" value="recovery-generate">
    <input type="hidden" name="return" value="admins">
    <button>Generate new recovery codes</button>
</form>
<?php else: ?>
<div class="disabled-state" style="margin-top:12px">
    <b>Recovery codes become available with 2FA.</b>
    <small>When Google Authenticator is enabled, MuchoCore generates a fresh one-time recovery set.</small>
</div>
<?php endif; ?>
<div class="recovery-note">Each code can be used once. Store them offline or in a password manager; never commit them to the repository.</div>
</div>

</div>

<?php
$adminSetupInvite=$_SESSION['admin_setup_invite'] ?? null;
unset($_SESSION['admin_setup_invite']);
?>

<?php if(is_array($adminSetupInvite) && !empty($adminSetupInvite['url'])): ?>
<div class="card" style="margin-bottom:13px">
<h2>Administrator invitation</h2>
<p style="color:#9aa6b9;line-height:1.5">Give this one-time link to <b><?=h((string)($adminSetupInvite['username'] ?? 'administrator'))?></b>. They will create their own password. The link expires in 24 hours and is shown only once.</p>
<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
<input readonly value="<?=h((string)$adminSetupInvite['url'])?>" style="flex:1;min-width:220px">
<button type="button" onclick="navigator.clipboard?.writeText(this.previousElementSibling.value);this.textContent='Copied';setTimeout(()=>this.textContent='Copy link',1200)">Copy link</button>
</div>
</div>
<?php endif; ?>

<?php
$myRecovery = \MuchoCore\Admin\AdminEmailRecovery::status($db, (int) admin()['id']);
$verifiedRecoveryEmail = (string) ($myRecovery['verified_email'] ?? '');
$pendingRecoveryEmail = (string) ($myRecovery['pending_email'] ?? '');
?>
<div class="card" style="margin-bottom:15px">
<h2>Recovery email</h2>
<p><a href="/admin/?file_recovery=setup">Create an encrypted recovery file</a></p>
<p style="color:#b8adc7;line-height:1.5">Use a verified email address to reset your administrator password without server-console access. Two-factor authentication stays enabled.</p>
<?php if($verifiedRecoveryEmail!==''): ?>
<p><b>Verified:</b> <?=h($verifiedRecoveryEmail)?></p>
<?php else: ?>
<p>No recovery email verified yet.</p>
<?php endif; ?>
<?php if($pendingRecoveryEmail!==''): ?><p>Awaiting verification: <?=h($pendingRecoveryEmail)?></p><?php endif; ?>
<?php if(!\MuchoCore\Admin\AdminSmtp::configured()): ?>
<p style="color:#dabf88">Password recovery is not ready: email delivery is not configured.
The server owner must privately set MUCHO_ADMIN_SMTP_HOST, MUCHO_ADMIN_SMTP_USER,
MUCHO_ADMIN_SMTP_PASSWORD and MUCHO_ADMIN_MAIL_FROM, plus an HTTPS public origin
(MUCHO_ADMIN_MAIL_ORIGIN, MUCHO_PUBLIC_URL or MUCHO_ACCOUNT_URL). Do not paste SMTP
passwords into the browser or public logs.</p>
<?php endif; ?>
<form method="post" action="/admin/">
<input type="hidden" name="csrf" value="<?=h(csrf())?>">
<input type="hidden" name="action" value="admin-email-bind">
<label>Recovery email<input type="email" name="email" autocomplete="email" maxlength="254" required placeholder="you@example.com"></label>
<label>Current admin password<input type="password" name="current_password" autocomplete="current-password" required></label>
<?php if(!empty($me['totp_secret'])): ?><label>Authenticator or recovery code<input name="otp" autocomplete="one-time-code" required></label><?php endif; ?>
<button <?php if(!\MuchoCore\Admin\AdminSmtp::configured()) echo 'disabled title="Configure SMTP first"'; ?>>Send confirmation email</button>
</form>
</div>

<?php if(canPermission('admins.manage')): ?>

<div class="card">
<h2>Add administrator</h2>

<form method="post">

<input type="hidden" name="csrf" value="<?=csrf()?>">
<input type="hidden" name="action" value="admin-create">
<input type="hidden" name="return" value="admins">

<p><label>Username<input name="username" placeholder="Username" autocomplete="off" maxlength="32" required></label></p>
<p style="font-size:11px;color:#7f8ba0;line-height:1.5">The administrator will create their own password using a one-time setup link after you create the account.</p>

<label>Role<select name="role">
<?php foreach(AdminRbac::roles($db) as $roleCode=>$roleName): ?>
<option value="<?=h($roleCode)?>" <?=$roleCode==='viewer'?'selected':''?>><?=h($roleName)?></option>
<?php endforeach; ?>
</select></label>

<button>Create</button>
</form>
</div>

<?php endif ?>
<?php
$newRecoveryCodes=$_SESSION['new_recovery_codes'] ?? [];
unset($_SESSION['new_recovery_codes']);

$recoveryCodes=is_array($newRecoveryCodes)
    ? array_values(array_filter($newRecoveryCodes,'is_string'))
    : [];

$unusedRecoveryCodes=countUnusedAdminRecoveryCodes(
    $db,
    (int)admin()['id']
);
?>
<?php

$admins=$db->query(
    'SELECT id,username,role,is_active,password_must_set,
            password_setup_expires_at,totp_secret,created_at
     FROM admin_users
     ORDER BY id'
)->fetchAll(PDO::FETCH_ASSOC);

echo '<div class="table"><table>';
echo '<tr><th>ID</th><th>User</th><th>Role</th><th>2FA</th><th>Active</th><th>Password</th><th></th></tr>';

foreach($admins as $a) {
    echo '<tr>';
    echo '<td>'.h($a['id']).'</td>';
    echo '<td>'.h($a['username']).'</td>';
    echo '<td>'.h(AdminRbac::roleName($db,(string)$a['role'])).' <code style="font-size:10px;color:#6f7c91">'.h($a['role']).'</code></td>';
    echo '<td>'.(!empty($a['totp_secret'])?'YES':'NO').'</td>';
    echo '<td>'.h($a['is_active']).'</td>';
    echo '<td>'.((int)$a['password_must_set']===1
        ? 'Awaiting setup' : 'Set').'</td>';

    echo '<td>';

    if(
        canPermission('admins.manage') &&
        (int)$a['id']!==(int)admin()['id']
    ) {
        if ((int)$a['password_must_set']===1 &&
            (int)$a['is_active']===1 && (string)$a['role']!=='owner' &&
            (string)(admin()['role'] ?? '')==='owner') {
            echo '<form method="post">
            <input type="hidden" name="csrf" value="'.h(csrf()).'">
            <input type="hidden" name="action" value="admin-setup-reissue">
            <input type="hidden" name="return" value="admins">
            <input type="hidden" name="id" value="'.h($a['id']).'">
            <button class="gray">New setup link</button>
            </form>';
        }

        echo '<form method="post">
        <input type="hidden" name="csrf" value="'.csrf().'">
        <input type="hidden" name="action" value="admin-toggle">
        <input type="hidden" name="return" value="admins">
        <input type="hidden" name="id" value="'.h($a['id']).'">
        <button class="gray">Toggle</button>
        </form>';
    }

    echo '</td></tr>';
}

echo '</table></div>';
}

/* =========================================================
   AUDIT
========================================================= */

elseif($page==='audit') {

$rows=$db->query(
    'SELECT *
     FROM admin_audit_logs
     ORDER BY id DESC
     LIMIT 400'
)->fetchAll(PDO::FETCH_ASSOC);

echo '<div class="table"><table>';
echo '<tr><th>Time</th><th>User</th><th>Action</th><th>Target</th><th>IP</th><th>Metadata</th></tr>';

foreach($rows as $r) {
    echo '<tr>';
    echo '<td>'.h($r['created_at']).'</td>';
    echo '<td>'.h($r['username']).'</td>';
    echo '<td>'.h($r['action']).'</td>';
    echo '<td>'.h($r['target']).'</td>';
    echo '<td>'.h($r['ip']).'</td>';
    echo '<td>'.h($r['metadata']).'</td>';
    echo '</tr>';
}

echo '</table></div>';
}

?>

<?php adminFooter($branding) ?>

</main>
<?php if (!adminIsPlain()): ?>
</div>
<?php endif ?>


</body>
</html>
