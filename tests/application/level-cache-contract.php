<?php
declare(strict_types=1);

namespace MuchoCore\Level {
    // Count repository calls independently of MariaDB and network state.
    final class LevelRepository
    {
        public int $calls = 0;
        public function search(int $type, string $search, int $gameVersion, int $offset, int $limit, int $demonFilter, array $input): array
        {
            $this->calls++;
            return ['levels'=>[], 'total'=>0];
        }
    }
}

namespace {
    use MuchoCore\Cache\CacheInterface;
    use MuchoCore\Level\LevelRepository;
    use MuchoCore\Level\LevelService;
    use MuchoCore\Protocol\GdLevelListEncoder;

    $root = dirname(__DIR__, 2);
    $compiled = in_array('--compiled', $argv, true);
    require $root . ($compiled ? '/compat/php7/domain.php' : '/vendor/autoload.php');

    $cache = new class implements CacheInterface {
        public array $entries = [];
        public bool $failRead = false;
        public bool $failWrite = false;
        public function get(string $key): ?string {
            if ($this->failRead) throw new RuntimeException('Cache read fixture');
            return $this->entries[$key] ?? null;
        }
        public function set(string $key, string $value, int $ttlSeconds): void {
            if ($this->failWrite) throw new RuntimeException('Cache write fixture');
            $this->entries[$key] = $value;
        }
        public function delete(string $key): void { unset($this->entries[$key]); }
        public function deletePrefix(string $prefix): void {}
    };
    $repo = new LevelRepository();
    $service = new LevelService($repo, new GdLevelListEncoder(), $cache);
    function verifyCache(bool $ok, string $label): void {
        if (!$ok) throw new RuntimeException($label);
        echo 'PASS ' . $label . PHP_EOL;
    }
    $base = ['type'=>'0', 'gameVersion'=>'22', 'binaryVersion'=>'51'];
    verifyCache($service->getLevels($base) === '-2' && $repo->calls === 1, 'initial cache miss');
    $defaults = ['diff'=>'-', 'len'=>'-', 'star'=>'0', 'song'=>'0',
        'customSong'=>'0', 'coins'=>'0', 'featured'=>'0', 'gauntlet'=>'0',
        'uuid'=>'ignored-transport'];
    verifyCache($service->getLevels($base + $defaults) === '-2' && $repo->calls === 1,
        'equivalent defaults and transport fields reuse cache');
    verifyCache($service->getLevels($base + ['star'=>'1']) === '-2' && $repo->calls === 2,
        'active filter remains isolated');
    verifyCache($service->getLevels(array_merge($base, ['binaryVersion'=>'47'])) === '-2' && $repo->calls === 3,
        'wire versions remain isolated');
    verifyCache($service->getLevels($base + ['accountID'=>'42']) === '-2' && $repo->calls === 4,
        'account context bypasses public cache');
    verifyCache($service->getLevels($base + ['diff'=>['1']]) === '-2' && $repo->calls === 5,
        'non-scalar filter bypasses public cache');
    $cache->failRead = true;
    verifyCache($service->getLevels($base) === '-2' && $repo->calls === 6,
        'cache read failure falls back to repository');
    $cache->failRead = false;
    $cache->failWrite = true;
    verifyCache($service->getLevels($base + ['page'=>'2']) === '-2' && $repo->calls === 7,
        'cache write failure preserves repository response');
    echo "MUCHOCORE_LEVEL_CACHE_CONTRACT_OK\n";
}
