<?php
declare(strict_types=1);

use MuchoCore\Database\Database;
use MuchoCore\Universe\Snapshot;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/vendor/autoload.php';

try {
    if (!extension_loaded('sodium')) {
        throw new RuntimeException('The sodium PHP extension is required.');
    }
    if ($argc !== 3 || !in_array($argv[1], ['keygen', 'snapshot'], true)) {
        fwrite(STDERR, "Usage: php bin/mucho-universe.php keygen|snapshot /private/path/universe.key\n");
        exit(2);
    }
    $path = $argv[2];
    $parent = realpath(dirname($path));
    $root = dirname(__DIR__);
    if ($parent === false || $parent === $root
        || (str_starts_with($parent, $root . '/') && !str_starts_with($parent, $root . '/storage/'))) {
        throw new RuntimeException('Choose a private key path outside the web root (or protected storage).');
    }
    if ($argv[1] === 'keygen') {
        umask(0077);
        $pair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($pair);
        $public = sodium_crypto_sign_publickey($pair);
        $handle = fopen($path, 'x');
        if ($handle === false) {
            throw new RuntimeException('Refusing to overwrite an existing key.');
        }
        try {
            $encoded = base64_encode($secret);
            if (fwrite($handle, $encoded) !== strlen($encoded)) {
                throw new RuntimeException('Key write failed.');
            }
        } finally {
            fclose($handle);
            sodium_memzero($secret);
            sodium_memzero($pair);
        }
        echo json_encode([
            'peer_id' => hash('sha256', $public),
            'public_key' => base64_encode($public),
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
        exit;
    }
    if (!is_file($path) || is_link($path) || (fileperms($path) & 0077) !== 0) {
        throw new RuntimeException('The key must be a private regular file (mode 0600).');
    }
    $raw = file_get_contents($path, false, null, 0, 256);
    $secret = Snapshot::decode($raw, SODIUM_CRYPTO_SIGN_SECRETKEYBYTES);
    if (strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
        throw new RuntimeException('Invalid signing key.');
    }
    try {
        $snapshot = Snapshot::export((new Database())->connection(), $secret, time());
        echo json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    } finally {
        sodium_memzero($secret);
        sodium_memzero($raw);
    }
} catch (Throwable $error) {
    fwrite(STDERR, "MuchoUniverse: " . $error->getMessage() . PHP_EOL);
    exit(1);
}
