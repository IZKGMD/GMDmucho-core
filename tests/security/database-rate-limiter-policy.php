<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
$compiled = in_array('--compiled', $argv, true);
$source = $root . ($compiled ? '/compat/php7/core' : '') . '/src/Security/';
require $source . 'RateLimitBackend.php';
require $source . 'DatabaseRateLimiter.php';

final class RateTestPdo extends PDO
{
    public bool $active = false;
    public int $begins = 0;
    public int $commits = 0;
    public int $rollbacks = 0;
    public int $prepares = 0;
    public int $deletes = 0;
    public string $failure = '';
    public mixed $count = '1';
    public function __construct() {}
    public function inTransaction(): bool {
        if ($this->failure === 'status') throw new RuntimeException('status');
        return $this->active;
    }
    public function beginTransaction(): bool {
        ++$this->begins;
        if ($this->failure === 'begin') return false;
        $this->active = true;
        return true;
    }
    public function commit(): bool {
        ++$this->commits;
        if ($this->failure === 'commit') return false;
        $this->active = false;
        return true;
    }
    public function rollBack(): bool {
        ++$this->rollbacks;
        if ($this->failure === 'rollback') throw new RuntimeException('rollback');
        $this->active = false;
        return true;
    }
    public function prepare(string $query, array $options = []): PDOStatement|false {
        ++$this->prepares;
        $type = str_starts_with($query, 'INSERT') ? 'write' : (str_starts_with($query, 'SELECT') ? 'read' : 'delete');
        if ($this->failure === 'prepare') return false;
        return new RateTestStatement($this, $type);
    }
}
final class RateTestStatement extends PDOStatement
{
    public function __construct(private RateTestPdo $db, private string $type) {}
    public function execute(?array $params = null): bool {
        if ($this->db->failure === $this->type) return false;
        if ($this->type === 'delete') ++$this->db->deletes;
        return true;
    }
    public function fetchColumn(int $column = 0): mixed { return $this->db->count; }
    public function closeCursor(): bool { return true; }
    public function rowCount(): int { return 1; }
}

$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) throw new RuntimeException($message);
    ++$checks;
};
foreach (['begin','prepare','write','read','commit','status'] as $failure) {
    foreach ([true,false] as $strict) {
        $db = new RateTestPdo();
        $db->failure = $failure;
        $rate = new \MuchoCore\Security\DatabaseRateLimiter($db);
        $allowed = $strict ? $rate->allowStrict('key',1,60) : $rate->allow('key',1,60);
        $check($allowed === !$strict && !$db->active, "$failure policy and transaction cleanup");
        $check($db->rollbacks === (in_array($failure,['begin','status'],true) ? 0 : 1), "$failure ownership");
    }
}
foreach ([false, null, 0, '-1', 'invalid', '4294967296'] as $count) {
    $db = new RateTestPdo();
    $db->count = $count;
    $rate = new \MuchoCore\Security\DatabaseRateLimiter($db);
    $check(!$rate->allowStrict('key',1,60) && $db->commits === 0 && $db->rollbacks === 1, 'invalid counter is not committed');
}
$db = new RateTestPdo();
$rate = new \MuchoCore\Security\DatabaseRateLimiter($db);
$check($rate->allowStrict('key',1,60) && $db->commits === 1, 'valid increment');
$db->count = '2';
$check(!$rate->allow('key',1,60) && $db->commits === 2, 'exhaustion remains denied in fail-open');
$db->active = true;
$before = $db->prepares;
$check(!$rate->allowStrict('key',1,60) && $rate->cleanup() === 0 && $db->active && $db->prepares === $before && $db->rollbacks === 0, 'caller transaction untouched');
$db->active = false;
$db->failure = 'delete';
$check($rate->cleanup() === 0 && $db->deletes === 0, 'failed cleanup reports no removals');
$db->failure = '';
$check($rate->cleanup() === 1 && $db->deletes === 1, 'valid cleanup');
$db->failure = 'rollback';
$db->count = false;
$check(!$rate->allowStrict('key',1,60) && $db->rollbacks === 1, 'rollback exception does not escape strict policy');
echo "database-rate-limiter-policy: $checks OK\n";
