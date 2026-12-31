<?php

declare(strict_types=1);

/**
 * MuchoProtect defensive regression: no network, database or production writes.
 */
if (in_array('--compiled', $argv, true)) {
    require_once dirname(__DIR__, 2) . '/compat/php7/domain.php';
} else {
    require_once dirname(__DIR__, 2) . '/src/Core/Environment.php';
    require_once dirname(__DIR__, 2) . '/src/Http/ClientIp.php';
    require_once dirname(__DIR__, 2) . '/src/Compatibility/ClientVersion.php';
    require_once dirname(__DIR__, 2) . '/src/Http/Request.php';
    require_once dirname(__DIR__, 2) . '/src/Routing/Router.php';
    require_once dirname(__DIR__, 2) . '/src/Security/RateLimitBackend.php';
    require_once dirname(__DIR__, 2) . '/src/Security/PenaltyStoreBackend.php';
    require_once dirname(__DIR__, 2) . '/src/Security/RateLimiter.php';
    require_once dirname(__DIR__, 2) . '/src/Security/AbusePenaltyStore.php';
    require_once dirname(__DIR__, 2) . '/src/Security/MuchoProtect.php';
}

use MuchoCore\Http\Request;
use MuchoCore\Security\AbusePenaltyStore;
use MuchoCore\Security\MuchoProtect;
use MuchoCore\Security\RateLimiter;

function protectHardeningCheck(bool $condition, string $description)
{
    if (!$condition) {
        throw new RuntimeException('MuchoProtect hardening regression: ' . $description);
    }
    echo 'PASS ' . $description . PHP_EOL;
}

$root = sys_get_temp_dir() . '/muchoprotect-harden-' . bin2hex(random_bytes(8));
$limitDir = $root . '/limits';
$auditDir = $root . '/audit';
mkdir($limitDir, 0700, true);
mkdir($auditDir, 0700, true);

putenv('MUCHO_PROTECT=1');
$_ENV['MUCHO_PROTECT'] = '1';
putenv('MUCHO_PROTECT_AUDIT_DIR=' . $auditDir);
$_ENV['MUCHO_PROTECT_AUDIT_DIR'] = $auditDir;
$auditKeyFile = $root . '/protect-audit.key';
$auditKey = random_bytes(32);
file_put_contents($auditKeyFile, base64_encode($auditKey) . PHP_EOL);
chmod($auditKeyFile, 0600);
putenv('MUCHO_PROTECT_AUDIT_KEY_FILE=' . $auditKeyFile);
$_ENV['MUCHO_PROTECT_AUDIT_KEY_FILE'] = $auditKeyFile;

try {
    $limiter = new RateLimiter($limitDir);
    $key = 'corrupted-on-disk-rate-counter';
    $bucket = $limitDir . '/' . hash('sha256', $key) . '.json';
    $cases = ['{broken', '{"start":"not-a-timestamp","count":4}',
        '{"start":10,"count":-4}', '{"start":10,"count":9223372036854775807}'];

    foreach ($cases as $invalid) {
        file_put_contents($bucket, $invalid);
        protectHardeningCheck(!$limiter->allowStrict($key, 2, 60),
            'malformed counter fails closed instead of resetting its quota');
        protectHardeningCheck($limiter->allow($key, 2, 60),
            'fail-open accepts a storage error without rewriting the counter');
        protectHardeningCheck(file_get_contents($bucket) === $invalid,
            'corrupt counter remains untouched for investigation');
    }
    unlink($bucket);
    protectHardeningCheck($limiter->allowStrict($key, 2, 60),
        'fresh counter starts normally');
    protectHardeningCheck($limiter->allowStrict($key, 2, 60),
        'valid second request is allowed');
    protectHardeningCheck(!$limiter->allowStrict($key, 2, 60),
        'valid quota is enforced on the next request');
    protectHardeningCheck(!$limiter->allow($key, 2, 60),
        'fail-open enforces a valid exhausted quota');

    // Several supported legacy front controllers can compose their route
    // prefixes. All aliases should consume the exact same endpoint budget.
    $protect = new MuchoProtect(
        new RateLimiter($root . '/game-limits'),
        new AbusePenaltyStore($root . '/penalties')
    );
    $variants = [
        '/uploadGJComment21.php',
        '/api/uploadGJComment21.php',
        '/api/database/uploadGJComment21.php',
        '/accounts/api/uploadGJComment21.php',
    ];
    for ($i = 0; $i < 8; $i++) {
        $path = $variants[$i % count($variants)];
        $request = new Request('POST', $path, [], [],
            ['REMOTE_ADDR' => '192.0.2.168']);
        $result = $protect->inspect($request, $path);
        protectHardeningCheck($result['decision'] === 'allow',
            'legacy route aliases share a normal eight-request burst');
    }

    // Router and MuchoProtect must agree on legacy version aliases and on
    // arbitrarily nested compatibility prefixes. Otherwise real registration
    // requests reach the handler without the registration-specific budget.
    $registration = new MuchoProtect(
        new RateLimiter($root . '/registration-limits'),
        new AbusePenaltyStore($root . '/registration-penalties')
    );
    $paths = [
        '/registerGJAccount.php',
        '/registerGJAccount19.php',
        '/' . str_repeat('api/', 12) . 'registerGJAccount22.php',
    ];
    foreach ($paths as $index => $path) {
        $request = new Request('POST', $path, [], [],
            ['REMOTE_ADDR' => '192.0.2.201']);
        $decision = $registration->inspect($request, $path);
        protectHardeningCheck(
            $decision['decision'] === ($index < 2 ? 'allow' : 'block')
                && ($index < 2 || $decision['reason'] === 'burst_limit'),
            'registration aliases and nested paths retain one burst budget ' . ($index + 1)
        );
    }
    protectHardeningCheck(
        (new \MuchoCore\Routing\Router())->normalizePath($paths[2]) === '/registergjaccount',
        'deep compatibility path resolves to registration at the router'
    );

    // The same mapped IPv4 address must never acquire a second IP budget.
    $mapped = new MuchoProtect(
        new RateLimiter($root . '/mapped-limits'),
        new AbusePenaltyStore($root . '/mapped-penalties')
    );
    foreach (['198.51.100.10', '::ffff:198.51.100.10', '198.51.100.10'] as $index => $ip) {
        $decision = $mapped->inspect(new Request('POST', '/registerGJAccount.php', [], [],
            ['REMOTE_ADDR' => $ip]), '/registerGJAccount.php');
        protectHardeningCheck($decision['decision'] === ($index < 2 ? 'allow' : 'block'),
            'IPv4 and mapped IPv6 share one client quota ' . ($index + 1));
    }
    $canonical = new ReflectionMethod($mapped, 'canonicalIp');
    $canonical->setAccessible(true);
    $network = new ReflectionMethod($mapped, 'networkKey');
    $network->setAccessible(true);
    protectHardeningCheck($network->invoke($mapped, $canonical->invoke($mapped, '::ffff:198.51.100.11'))
        === '198.51.100.0/24' && $network->invoke($mapped, $canonical->invoke($mapped, '::ffff:203.0.113.11'))
        === '203.0.113.0/24', 'mapped addresses retain distinct IPv4 network quotas');

    // Seed a realistic oversized audit file to exercise a single rotation.
    $auditFile = $auditDir . '/events.ndjson';
    file_put_contents($auditFile, str_repeat("{\"old\":true}\n", 750000));
    clearstatcache(true, $auditFile);
    protectHardeningCheck(filesize($auditFile) > 8 * 1024 * 1024,
        'oversized audit fixture exceeds storage ceiling');

    $path = '/api/database/uploadGJComment21.php';
    $blocked = $protect->inspect(
        new Request('POST', $path, [], [], ['REMOTE_ADDR' => '192.0.2.168']),
        $path
    );
    protectHardeningCheck($blocked['decision'] === 'block'
        && $blocked['reason'] === 'burst_limit',
        'nested legacy route cannot evade endpoint-specific rate limit');
    clearstatcache(true, $auditFile);
    protectHardeningCheck(filesize($auditFile) < 8 * 1024 * 1024,
        'audit log retains its bounded size after rotation');
    $contents = (string)file_get_contents($auditFile);
    $records = array_filter(explode("\n", trim($contents)), 'strlen');
    $last = json_decode((string)end($records), true);
    protectHardeningCheck(is_array($last)
        && ($last['reason'] ?? '') === 'burst_limit'
        && ($last['endpoint'] ?? '') === '/uploadgjcomment21',
        'audit retains current denial with canonical endpoint');
    protectHardeningCheck((fileperms($auditFile) & 0777) === 0600,
        'audit log is private to the PHP user');

    protectHardeningCheck(($last['ip_hash_scheme'] ?? '') === 'hmac-sha256-v1'
        && ($last['ip_hash'] ?? '') === hash_hmac('sha256', "muchoprotect/audit-ip/v1\0" . inet_pton('192.0.2.168'), $auditKey)
        && $last['ip_hash'] !== hash('sha256', '192.0.2.168'),
        'audit uses a domain-separated keyed IP fingerprint');
    $fingerprint = new ReflectionMethod($protect, 'auditFingerprint');
    $fingerprint->setAccessible(true);
    protectHardeningCheck($fingerprint->invoke($protect, '::ffff:192.0.2.168')['ip_hash'] === $last['ip_hash'],
        'IPv4 and mapped IPv6 have the same audit identity');
    file_put_contents($auditKeyFile, base64_encode(random_bytes(32)) . PHP_EOL);
    $rotated = $fingerprint->invoke($protect, '192.0.2.168');
    protectHardeningCheck($rotated['ip_hash'] !== $last['ip_hash']
        && $rotated['ip_hash_key_id'] !== $last['ip_hash_key_id'], 'key rotation changes pseudonym and key ID');
    chmod($auditKeyFile, 0644);
    clearstatcache(true, $auditKeyFile);
    protectHardeningCheck($fingerprint->invoke($protect, '192.0.2.168')['ip_hash'] === null,
        'world-readable key is not used');
    chmod($auditKeyFile, 0600);
    unlink($auditKeyFile);
    protectHardeningCheck($fingerprint->invoke($protect, '192.0.2.168')['ip_hash'] === null,
        'missing key omits audit identity, never falls back to raw SHA-256');
    $denied = $protect->inspect(new Request('POST', $path, [], [], ['REMOTE_ADDR' => '192.0.2.168']), $path);
    protectHardeningCheck($denied['decision'] === 'block', 'missing audit key cannot bypass active protection');
    $entries = array_filter(explode("\n", trim((string)file_get_contents($auditFile))), 'strlen');
    $missingKeyEvent = json_decode((string)end($entries), true);
    protectHardeningCheck(array_key_exists('ip_hash', $missingKeyEvent) && $missingKeyEvent['ip_hash'] === null,
        'denial remains auditable without exposing IP');

    echo "MUCHOPROTECT_HARDENING_PASS\n";
} finally {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($root);
}
