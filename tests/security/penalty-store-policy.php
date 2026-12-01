<?php
declare(strict_types=1);

namespace MuchoCore\Security {
    function flock($fp, $operation) {
        if (isset($GLOBALS['penaltyRace']) && $operation === $GLOBALS['penaltyRace'][1]) {
            $path = $GLOBALS['penaltyRace'][0];
            unset($GLOBALS['penaltyRace']);
            if (!unlink($path) || file_put_contents($path, json_encode([
                'expires'=>time()+60,'last'=>time(),'strikes'=>2,
            ])) === false) {
                throw new \RuntimeException('Cannot replace penalty fixture');
            }
        }
        return \flock($fp, $operation);
    }
    function fwrite($fp, $data) {
        if (!empty($GLOBALS['penaltyWriteFailure'])) return false;
        return \fwrite($fp, $data);
    }
}

namespace {
    $root = dirname(__DIR__,2);
    $compiled = in_array('--compiled',$argv,true);
    if ($compiled) require $root . '/compat/php7/domain-polyfills.php';
    $source = $root . ($compiled ? '/compat/php7/core' : '') . '/src/Security/';
    foreach (['PenaltyStoreBackend','AbusePenaltyStore','DatabasePenaltyStore'] as $name) {
        require $source . $name . '.php';
    }
    $checks = 0;
    function penaltyCheck(bool $ok, string $message): void {
        if (!$ok) throw new RuntimeException($message);
        ++$GLOBALS['checks'];
    }
    $failure = ['seconds'=>0,'strikes'=>0];
    $dir = sys_get_temp_dir() . '/muchocore-penalty-test-' . bin2hex(random_bytes(8));
    $store = new \MuchoCore\Security\AbusePenaltyStore($dir);
    try {
        penaltyCheck($store->penalize('a') === ['seconds'=>15,'strikes'=>1],'first penalty');
        $path = $dir . '/' . hash('sha256','a') . '.json';
        $original = file_get_contents($path);
        $duplicate = $store->penalize('a');
        penaltyCheck($duplicate['seconds']>0 && $duplicate['seconds']<=15 && $duplicate['strikes']===1 && file_get_contents($path)===$original,'active penalty is not extended');
        file_put_contents($path,json_encode(['expires'=>time()-1,'last'=>time()-16,'strikes'=>1]));
        penaltyCheck($store->penalize('a') === ['seconds'=>30,'strikes'=>2],'new violation after expiry escalates');
        file_put_contents($path,json_encode(['expires'=>time()-7200,'last'=>time()-7300,'strikes'=>1]));
        $GLOBALS['penaltyRace'] = [$path,LOCK_EX];
        $replacement = $store->penalize('a');
        penaltyCheck($replacement['seconds']>0 && $replacement['seconds']<=60 && $replacement['strikes']===2 && !isset($GLOBALS['penaltyRace']), 'writer retries detached inode and preserves active penalty');
        penaltyCheck(json_decode(file_get_contents($path),true)['strikes'] === 2,'replacement file not escalated');
        $GLOBALS['penaltyRace'] = [$path,LOCK_SH];
        $state = $store->status('a');
        penaltyCheck($state['active'] && $state['strikes'] === 2,'reader retries detached inode');
        $GLOBALS['penaltyWriteFailure'] = true;
        penaltyCheck($store->penalize('b') === $failure,'failed write is not reported as persisted');
        unset($GLOBALS['penaltyWriteFailure']);
        $b = $dir . '/' . hash('sha256','b') . '.json';
        file_put_contents($b,'{broken');
        penaltyCheck($store->penalize('b') === $failure && file_get_contents($b) === '{broken','corrupt penalty is preserved');
        unlink($b);
        symlink($path,$b);
        penaltyCheck($store->penalize('b') === $failure && !$store->status('b')['active'],'symlink denied');
        penaltyCheck(json_decode(file_get_contents($path),true)['strikes'] === 2,'symlink target unchanged');
        unlink($b);
        touch($path,time()-7200);
        penaltyCheck($store->cleanup(60) === 0 && is_file($path),'active penalty survives cleanup');
        file_put_contents($path,json_encode(['expires'=>time()-7200,'last'=>time()-7300,'strikes'=>2]));
        touch($path,time()-7200);
        penaltyCheck($store->cleanup(60) === 1 && !$store->status('a')['active'],'expired penalty collected');
        penaltyCheck($store->penalize('c',15,900,-1) === $failure,'negative strike window rejected');
    } finally {
        unset($GLOBALS['penaltyRace'],$GLOBALS['penaltyWriteFailure']);
        foreach (glob($dir.'/*.json') ?: [] as $path) unlink($path);
        rmdir($dir);
    }

    final class PenaltyTestPdo extends PDO {
        public bool $active = false;
        public int $rollbacks = 0;
        public int $commits = 0;
        public int $prepares = 0;
        public string $failure = '';
        public array $row = ['last_at'=>0,'strikes'=>0];
        public array $saved = [];
        public function __construct() {}
        public function inTransaction(): bool { return $this->active; }
        public function beginTransaction(): bool {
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
            if ($this->failure === 'rollback') throw new RuntimeException('rollback failed');
            $this->active = false;
            return true;
        }
        public function prepare(string $query,array $options=[]): PDOStatement|false {
            ++$this->prepares;
            if ($this->failure === 'prepare') return false;
            return new PenaltyTestStatement($this,strtok($query,' '));
        }
    }
    final class PenaltyTestStatement extends PDOStatement {
        public function __construct(private PenaltyTestPdo $db,private string $type) {}
        public function execute(?array $params=null): bool {
            if ($this->db->failure === $this->type) return false;
            if ($this->type === 'UPDATE') $this->db->saved = $params;
            return true;
        }
        public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0): mixed {
            return in_array($this->db->failure,['fetch','rollback'],true) ? false : $this->db->row;
        }
        public function closeCursor(): bool { return true; }
        public function rowCount(): int { return 1; }
    }
    foreach (['begin','prepare','INSERT','SELECT','fetch','UPDATE','commit','rollback'] as $fault) {
        $db = new PenaltyTestPdo();
        $db->failure = $fault;
        $store = new \MuchoCore\Security\DatabasePenaltyStore($db);
        penaltyCheck($store->penalize('a') === $failure,'failure policy '.$fault);
        penaltyCheck($db->rollbacks === ($fault === 'begin' ? 0 : 1),'rollback ownership '.$fault);
        penaltyCheck($db->active === ($fault === 'rollback'),'transaction state '.$fault);
    }
    $db = new PenaltyTestPdo();
    $store = new \MuchoCore\Security\DatabasePenaltyStore($db);
    penaltyCheck($store->penalize('a') === ['seconds'=>15,'strikes'=>1] && $db->commits === 1,'committed first penalty');
    $db->row = ['expires_at'=>time()+40,'last_at'=>time(),'strikes'=>2];
    $db->saved = [];
    $duplicate = $store->penalize('a');
    penaltyCheck($duplicate['seconds']>0 && $duplicate['seconds']<=40 && $duplicate['strikes']===2 && $db->saved===[] && !$db->active,'active DB penalty does not extend or write');
    $db->row = ['expires_at'=>time()-1,'last_at'=>time()-31,'strikes'=>2];
    penaltyCheck($store->penalize('a') === ['seconds'=>60,'strikes'=>3] && $db->saved['expires']-$db->saved['last_at'] === 60,'committed escalation');
    $db->row = ['last_at'=>time()-7200,'strikes'=>8];
    penaltyCheck($store->penalize('a') === ['seconds'=>15,'strikes'=>1],'strike window expiry');
    $db->active = true;
    $prepares = $db->prepares;
    penaltyCheck($store->penalize('a') === $failure && $store->cleanup() === 0 && $db->active && $db->prepares === $prepares && $db->rollbacks === 0,'caller transaction untouched');
    $db->active = false;
    $db->failure = 'DELETE';
    penaltyCheck($store->cleanup() === 0,'failed cleanup');
    $db->failure = '';
    penaltyCheck($store->cleanup() === 1,'independent cleanup');
    echo "penalty-store-policy: $checks OK\n";
}
