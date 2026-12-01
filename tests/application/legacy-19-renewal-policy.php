<?php
declare(strict_types=1);

use MuchoCore\Account\AccountAuthenticator;

$root = dirname(__DIR__,2);
require $root . (in_array('--compiled',$argv,true) ? '/compat/php7/core' : '') . '/src/Account/AccountAuthenticator.php';

final class LegacyRenewalPdo extends PDO
{
    public array $rows = [];
    public array|false $account = false;
    public string|false $grant = false;
    public string $fault = '';
    public bool $active = false;
    public array $events = [];
    public function __construct() {}
    public function inTransaction(): bool { return $this->active; }
    public function beginTransaction(): bool {
        $this->events[] = 'begin';
        if ($this->fault === 'begin') return false;
        return $this->active = true;
    }
    public function commit(): bool {
        $this->events[] = 'commit';
        if ($this->fault === 'commit') return false;
        $this->active = false;
        return true;
    }
    public function rollBack(): bool {
        $this->events[] = 'rollback';
        $this->active = false;
        return true;
    }
    public function prepare(string $query,array $options=[]): PDOStatement|false {
        $type = str_starts_with($query,'UPDATE') ? 'touch' : (str_contains($query,'INNER JOIN') ? 'find' : (str_contains($query,'FROM accounts') ? 'account' : 'grant'));
        if ($this->fault === $type.'-prepare') return false;
        return new LegacyRenewalStatement($this,$type);
    }
}
final class LegacyRenewalStatement extends PDOStatement
{
    public function __construct(private LegacyRenewalPdo $db,private string $type) {}
    public function execute(?array $params=null): bool {
        $this->db->events[] = $this->type;
        return $this->db->fault !== $this->type.'-execute';
    }
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args): array { return $this->db->rows; }
    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0): mixed { return $this->db->account; }
    public function fetchColumn(int $column=0): mixed { return $this->db->grant; }
    public function closeCursor(): bool { return true; }
}
$checks = 0;
$check = static function (bool $ok,string $label) use (&$checks): void {
    if (!$ok) throw new RuntimeException($label);
    ++$checks;
};
$device = 'fixture-device';
$account = ['account_id'=>42,'username'=>'Player','password_hash'=>'fixture-hash',
    'gjp2_hash'=>'fixture-gjp2','is_active'=>1,'is_banned'=>0];
$hash = password_hash($device,PASSWORD_BCRYPT,['cost'=>4]);
$row = $account + ['user_id'=>101,'session_id'=>7,'udid_hash'=>$hash];
$make = static function () use ($row,$account,$hash): LegacyRenewalPdo {
    $db = new LegacyRenewalPdo();
    $db->rows = [$row];
    $db->account = $account;
    $db->grant = $hash;
    return $db;
};
$reject = static function (LegacyRenewalPdo $db,string $udid='fixture-device'): bool {
    try { (new AccountAuthenticator($db))->authenticateLegacy19Upload(42,$udid,'192.0.2.10'); }
    catch (RuntimeException $error) { return $error->getMessage() === 'Unauthorized.'; }
    return false;
};
$db = $make();
$result = (new AccountAuthenticator($db))->authenticateLegacy19Upload(42,$device,'192.0.2.10');
$check($result === $account + ['user_id'=>101] && !$db->active,'valid grant returns account without grant data');
$check($db->events === ['find','begin','account','grant','touch','commit'],'account lock precedes grant lock');
$db = $make();
$check($reject($db,'wrong-device') && $db->events === ['find'],'wrong device never opens a write transaction');
$db = $make();
$db->rows[0]['is_banned'] = 1;
$check($reject($db) && $db->events === ['find'],'already banned account never renews');
$db = $make();
$db->active = true;
$check($reject($db) && $db->active && $db->events === [],'caller transaction is untouched');
foreach (['is_banned'=>1,'is_active'=>0,'password_hash'=>'rotated','gjp2_hash'=>'rotated','account_id'=>43] as $field=>$value) {
    $db = $make();
    $db->account[$field] = $value;
    $check($reject($db) && !$db->active && $db->events === ['find','begin','account','rollback'],'changed account rejected: '.$field);
}
foreach ([false,'replacement-hash'] as $grant) {
    $db = $make();
    $db->grant = $grant;
    $check($reject($db) && !$db->active && $db->events === ['find','begin','account','grant','rollback'],'missing or changed grant rejected');
}
foreach (['find-prepare','find-execute','begin','account-prepare','account-execute','grant-prepare','grant-execute','touch-prepare','touch-execute','commit'] as $fault) {
    $db = $make();
    $db->fault = $fault;
    $check($reject($db) && !$db->active,'storage failure rejects grant: '.$fault);
    $check(in_array('rollback',$db->events,true) === !in_array($fault,['find-prepare','find-execute','begin'],true),'transaction ownership: '.$fault);
}
echo "legacy-19-renewal-policy: $checks OK\n";
