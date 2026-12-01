<?php
declare(strict_types=1);

namespace MuchoCore\Core {
    final class Environment {
        public static string $cache = '1';
        public static function get(string $key, ?string $default = null): ?string {
            return $key === 'MUCHO_AUTH_CACHE' ? self::$cache : $default;
        }
    }
}
namespace MuchoCore\Account {
    function function_exists($name): bool { return $name === 'apcu_enabled' || \function_exists($name); }
    function apcu_enabled(): bool {
        if ($GLOBALS['cacheFault'] === 'enabled') throw new \RuntimeException('cache unavailable');
        return true;
    }
    function apcu_fetch($key) {
        $type = str_ends_with($key, ':key') ? 'secret' : 'read';
        if ($GLOBALS['cacheFault'] === $type) throw new \RuntimeException('cache read failed');
        return $GLOBALS['cacheData'][$key] ?? false;
    }
    function apcu_add($key, $value): bool {
        if ($GLOBALS['cacheFault'] === 'add') throw new \RuntimeException('cache key failed');
        if (isset($GLOBALS['cacheData'][$key])) return false;
        $GLOBALS['cacheData'][$key] = $value;
        return true;
    }
    function apcu_store($key, $value, $ttl): bool {
        if ($GLOBALS['cacheFault'] === 'write') throw new \RuntimeException('cache write failed');
        if ($GLOBALS['cacheFault'] === 'write-false') return false;
        $GLOBALS['cacheData'][$key] = $value;
        return true;
    }
    function password_verify($credential, $hash): bool {
        ++$GLOBALS['hashChecks'];
        return \password_verify($credential, $hash);
    }
}
namespace {
    use MuchoCore\Account\AccountAuthenticator;
    use MuchoCore\Account\Gjp2Credential;
    use MuchoCore\Account\VerifiedCredentialCache;
    use MuchoCore\Core\Environment;

    $root = dirname(__DIR__, 2);
    $compiled = in_array('--compiled', $argv, true);
    $source = $root . ($compiled ? '/compat/php7/core' : '') . '/src/Account/';
    require $source . 'Gjp2Credential.php';
    require $source . 'AccountAuthenticator.php';
    if (!$compiled) require $source . 'VerifiedCredentialCache.php';
    $GLOBALS['cacheFault'] = '';
    $GLOBALS['cacheData'] = [];
    $GLOBALS['hashChecks'] = 0;

    final class AuthProbePdo extends PDO {
        public array|false $row = false;
        public string $fault = '';
        public int $profileId = 101;
        public int $repairs = 0;
        public function __construct() {}
        public function prepare(string $query, array $options = []): PDOStatement|false {
            $type = str_starts_with($query, 'INSERT') ? 'repair' : (str_contains($query, 'FROM accounts a') ? 'account' : 'profile');
            if ($this->fault === $type . '-prepare') return false;
            return new AuthProbeStatement($this, $type);
        }
    }
    final class AuthProbeStatement extends PDOStatement {
        public function __construct(private AuthProbePdo $db, private string $type) {}
        public function execute(?array $params = null): bool {
            if ($this->db->fault === $this->type . '-execute') return false;
            if ($this->type === 'repair') ++$this->db->repairs;
            return true;
        }
        public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed {
            return $this->db->row;
        }
        public function fetchColumn(int $column = 0): mixed { return $this->db->profileId; }
        public function closeCursor(): bool { return true; }
    }
    $checks = 0;
    $check = static function (bool $ok, string $label) use (&$checks): void {
        if (!$ok) throw new RuntimeException($label);
        ++$checks;
    };
    $pass = '  fixture password  ';
    $hash = password_hash($pass, PASSWORD_BCRYPT, ['cost'=>4]);
    $gjp2 = Gjp2Credential::derive($pass);
    $row = ['account_id'=>42,'username'=>'Player','password_hash'=>$hash,
        'gjp2_hash'=>password_hash($gjp2,PASSWORD_BCRYPT,['cost'=>4]),'is_active'=>1,'is_banned'=>0,'user_id'=>101];
    $db = new AuthProbePdo();
    $db->row = $row;
    $auth = new AccountAuthenticator($db);
    $check($auth->authenticate(42,$pass)['user_id'] === 101,'exact password accepted');
    $check($auth->authenticate(42,$gjp2)['account_id'] === 42,'GJP2 accepted');
    $check($auth->authenticateGjp2(42,'incorrect') === null,'incorrect credential rejected');
    $check($auth->authenticateGjp2(42,trim($pass)) === null,'password spaces preserved');
    $db->row = array_replace($row,['account_id'=>'42','is_active'=>'1','is_banned'=>'0']);
    $check($auth->authenticate(42,$pass)['account_id'] === '42','PDO numeric strings accepted');
    foreach (['account_id'=>43,'is_active'=>0,'is_banned'=>1] as $field=>$value) {
        $db->row = array_replace($row,[$field=>$value]);
        $check($auth->authenticateGjp2(42,$gjp2) === null,'invalid account state: '.$field);
    }
    $db->row = $row;
    unset($db->row['is_banned']);
    $check($auth->authenticateGjp2(42,$gjp2) === null,'missing account status rejected');
    $db->row = $row;
    foreach (['account-prepare','account-execute'] as $fault) {
        $db->fault = $fault;
        $check($auth->authenticateGjp2(42,$gjp2) === null && $db->repairs === 0,'database failure does not authenticate');
    }
    $db->row['user_id'] = null;
    foreach (['repair-prepare','repair-execute','profile-prepare','profile-execute'] as $fault) {
        $db->fault = $fault;
        $check($auth->authenticateGjp2(42,$gjp2) === null,'profile failure does not authenticate: '.$fault);
    }
    $db->fault = '';
    $check($auth->authenticate(42,$pass)['user_id'] === 101,'profile repair succeeds');
    $db->profileId = 0;
    $check($auth->authenticateGjp2(42,$gjp2) === null,'missing repaired profile rejected');

    if (!$compiled) {
        $GLOBALS['cacheData'] = [];
        $before = $GLOBALS['hashChecks'];
        $check(VerifiedCredentialCache::verify($pass,$hash) && $GLOBALS['hashChecks'] === $before + 1,'cold cache verifies hash');
        $check(VerifiedCredentialCache::verify($pass,$hash) && $GLOBALS['hashChecks'] === $before + 1,'warm cache avoids duplicate hash work');
        $check(!VerifiedCredentialCache::verify('wrong',$hash),'cache rejects other credentials');
        $changed = password_hash('changed',PASSWORD_BCRYPT,['cost'=>4]);
        $check(!VerifiedCredentialCache::verify($pass,$changed),'changed hash invalidates previous proof');
        foreach (['enabled','secret','add','read','write','write-false'] as $fault) {
            $GLOBALS['cacheData'] = [];
            $GLOBALS['cacheFault'] = $fault;
            $check(VerifiedCredentialCache::verify($pass,$hash),'valid credential survives cache failure: '.$fault);
            $check(!VerifiedCredentialCache::verify('wrong',$hash),'cache failure never authorizes incorrect credential: '.$fault);
        }
        $GLOBALS['cacheFault'] = '';
        Environment::$cache = '0';
        $before = $GLOBALS['hashChecks'];
        $check(VerifiedCredentialCache::verify($pass,$hash) && $GLOBALS['hashChecks'] === $before + 1,'disabled cache verifies directly');
        $check(!VerifiedCredentialCache::verify($pass,''),'missing hash rejected');
    }
    echo "account-auth-storage-policy: $checks OK\n";
}
