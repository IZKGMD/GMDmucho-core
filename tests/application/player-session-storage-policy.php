<?php
declare(strict_types=1);

use MuchoCore\Account\PlayerSession;

$root = dirname(__DIR__, 2);
require $root . (in_array('--compiled', $argv, true) ? '/compat/php7/core' : '') . '/src/Account/PlayerSession.php';

final class SessionProbePdo extends PDO
{
    public array|false $row = false;
    public string $failure = '';
    public int $prepares = 0;
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        ++$this->prepares;
        return $this->failure === 'prepare' ? false : new SessionProbeStatement($this);
    }
}
final class SessionProbeStatement extends PDOStatement
{
    public function __construct(private SessionProbePdo $db) {}
    public function execute(?array $params = null): bool { return $this->db->failure !== 'execute'; }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->db->failure === 'fetch' ? false : $this->db->row;
    }
    public function errorCode(): ?string { return $this->db->failure === 'fetch' ? 'HY000' : '00000'; }
    public function closeCursor(): bool { return true; }
}
$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) throw new RuntimeException($label);
    ++$checks;
};
$db = new SessionProbePdo();
$row = ['account_id'=>42,'username'=>'Player','password_hash'=>'password-hash',
    'gjp2_hash'=>'gjp2-hash','is_active'=>1,'is_banned'=>0];
$session = PlayerSession::create($row);
foreach ([null, [], ['id'=>'42','credential_version'=>$session['credential_version']],
    ['id'=>0,'credential_version'=>$session['credential_version']], ['id'=>42,'credential_version'=>[]],
    ['id'=>42,'credential_version'=>'invalid'], ['id'=>42,'credential_version'=>str_repeat('g',64)]] as $bad) {
    $check(PlayerSession::resolve($db,$bad) === null && $db->prepares === 0,'invalid session rejected before database access');
}
$db->row = $row;
$check(PlayerSession::resolve($db,$session) === $session,'current session accepted');
$db->row = array_replace($row,['account_id'=>'42','is_active'=>'1','is_banned'=>'0','username'=>'Renamed']);
$check(PlayerSession::resolve($db,$session)['username'] === 'Renamed','string PDO fields and current username supported');
foreach (['account_id'=>43,'is_active'=>0,'is_banned'=>1,'password_hash'=>'changed',
    'gjp2_hash'=>'changed','username'=>[]] as $field=>$value) {
    $db->row = array_replace($row,[$field=>$value]);
    $check(PlayerSession::resolve($db,$session) === null,'changed or invalid account field '.$field);
}
foreach (['account_id','is_active','is_banned','username','password_hash'] as $field) {
    $db->row = $row;
    unset($db->row[$field]);
    $check(PlayerSession::resolve($db,$session) === null,'missing account field '.$field);
}
$db->row = false;
$check(PlayerSession::resolve($db,$session) === null,'deleted account revokes session');
$db->row = array_replace($row,['gjp2_hash'=>null]);
$legacy = PlayerSession::create($db->row);
$check(PlayerSession::resolve($db,$legacy) === $legacy,'legacy account without GJP2 supported');
$db->row = $row;
foreach (['prepare','execute','fetch'] as $fault) {
    $db->failure = $fault;
    $threw = false;
    try { PlayerSession::resolve($db,$session); } catch (RuntimeException $error) { $threw = true; }
    $check($threw,'storage failure distinguished from revocation: '.$fault);
}
$db->failure = '';
$check(PlayerSession::resolve($db,$session) === $session,'valid session works after storage recovery');
echo "player-session-storage-policy: $checks OK\n";
