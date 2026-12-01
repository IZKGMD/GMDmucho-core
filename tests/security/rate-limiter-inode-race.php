<?php
declare(strict_types=1);

namespace MuchoCore\Security {
    // Deterministically simulate cleanup unlinking an opened, expired bucket
    // before the writer acquires its lock; another writer recreates the path.
    function flock($stream, $operation) {
        if ($operation === LOCK_EX && isset($GLOBALS['rateRacePath'])) {
            $path = $GLOBALS['rateRacePath'];
            unset($GLOBALS['rateRacePath']);
            if (!unlink($path) || file_put_contents($path, json_encode([
                'start'=>time(), 'count'=>1, 'window'=>60,
            ])) === false) {
                throw new \RuntimeException('Cannot replace race fixture');
            }
        }
        return \flock($stream, $operation);
    }
}

namespace {
    $root = dirname(__DIR__, 2);
    $compiled = in_array('--compiled', $argv, true);
    if ($compiled) {
        require $root . '/compat/php7/domain-polyfills.php';
    }
    $source = $root . ($compiled ? '/compat/php7/core' : '') . '/src/Security/';
    require $source . 'RateLimitBackend.php';
    require $source . 'RateLimiter.php';
    $dir = sys_get_temp_dir() . '/muchocore-rate-race-' . bin2hex(random_bytes(8));
    $limiter = new \MuchoCore\Security\RateLimiter($dir);
    try {
        foreach ([true,false] as $strict) {
            $key = $strict ? 'strict' : 'legacy';
            $path = $dir . '/' . hash('sha256', $key) . '.json';
            $method = $strict ? 'allowStrict' : 'allow';
            if (!$limiter->$method($key,1,60)) {
                throw new RuntimeException('Initial request rejected');
            }
            file_put_contents($path, json_encode(['start'=>time()-7200,'count'=>1,'window'=>60]));
            touch($path,time()-7200);
            $GLOBALS['rateRacePath'] = $path;
            if ($limiter->$method($key,1,60) || isset($GLOBALS['rateRacePath'])) {
                throw new RuntimeException('Detached bucket was counted instead of current quota');
            }
            $state = json_decode(file_get_contents($path),true);
            if ($state['count'] !== 2 || $limiter->$method($key,1,60)) {
                throw new RuntimeException('Replacement bucket quota was not preserved');
            }
        }
        echo "rate-limiter-inode-race: OK\n";
    } finally {
        unset($GLOBALS['rateRacePath']);
        foreach (glob($dir . '/*.json') ?: [] as $path) {
            unlink($path);
        }
        rmdir($dir);
    }
}
