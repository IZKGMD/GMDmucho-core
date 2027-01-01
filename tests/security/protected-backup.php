<?php

declare(strict_types=1);

use MuchoCore\Security\ProtectedBackup;

require_once dirname(__DIR__, 2) . '/src/Security/ProtectedBackup.php';

function backupCheck(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException('Protected backup regression: ' . $description);
    }
    echo 'PASS ' . $description . PHP_EOL;
}

function backupReject(callable $operation, string $description): void
{
    try {
        $operation();
    } catch (RuntimeException | SodiumException $error) {
        echo 'PASS rejected: ' . $description . PHP_EOL;
        return;
    }
    throw new RuntimeException('Accepted invalid input: ' . $description);
}

$root = sys_get_temp_dir() . '/muchoprotect-backup-' . bin2hex(random_bytes(16));
if (!mkdir($root, 0700)) {
    throw new RuntimeException('Cannot create backup test directory.');
}

try {
    $key = $root . '/key';
    $otherKey = $root . '/key-next';
    $source = $root . '/source.bin';
    $archive = $root . '/archive.mcb';
    $restored = $root . '/restored.bin';
    $tampered = $root . '/tampered.mcb';
    $destination = $root . '/must-not-exist';

    ProtectedBackup::generateKey($key);
    ProtectedBackup::generateKey($otherKey);
    clearstatcache();
    backupCheck((fileperms($key) & 0777) === 0600, 'owner-only key permissions');
    backupCheck(file_get_contents($key) !== file_get_contents($otherKey), 'independent random keys');
    backupReject(static fn() => ProtectedBackup::generateKey($key), 'key overwrite');

    $payload = random_bytes(2 * 1048576 + 137) . "\x00\xff";
    file_put_contents($source, $payload);
    ProtectedBackup::encrypt($key, $source, $archive);
    ProtectedBackup::decrypt($key, $archive, $restored);
    backupCheck(file_get_contents($restored) === $payload, 'multi-record binary round trip');
    backupCheck(file_get_contents($source) === $payload, 'input remains unchanged');
    backupCheck((fileperms($archive) & 0777) === 0600 && (fileperms($restored) & 0777) === 0600, 'private outputs');
    $archiveBytes = file_get_contents($archive);
    $second = $root . '/second.mcb';
    ProtectedBackup::encrypt($key, $source, $second);
    backupCheck($archiveBytes !== file_get_contents($second), 'fresh stream header per encryption');

    backupReject(static fn() => ProtectedBackup::encrypt($key, $source, $archive), 'archive overwrite');
    backupReject(static fn() => ProtectedBackup::decrypt($key, $archive, $restored), 'restore overwrite');
    backupCheck(file_get_contents($archive) === $archiveBytes && file_get_contents($restored) === $payload, 'existing outputs preserved');
    backupReject(static fn() => ProtectedBackup::decrypt($otherKey, $archive, $destination), 'incorrect key');
    backupCheck(!file_exists($destination), 'incorrect key published no plaintext');

    $headerLength = strlen("MCBACKUP\0\x01") + 16 + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;
    $firstLength = unpack('Nlength', substr($archiveBytes, $headerLength, 4))['length'] + 4;
    $secondOffset = $headerLength + $firstLength;
    $secondLength = unpack('Nlength', substr($archiveBytes, $secondOffset, 4))['length'] + 4;
    $headerDamage = $archiveBytes;
    $headerDamage[$headerLength - 1] = $headerDamage[$headerLength - 1] ^ "\x01";
    $cipherDamage = $archiveBytes;
    $cipherDamage[$headerLength + 5] = $cipherDamage[$headerLength + 5] ^ "\x01";
    $lastDamage = $archiveBytes;
    $lastDamage[strlen($lastDamage) - 1] = $lastDamage[strlen($lastDamage) - 1] ^ "\x01";
    $corruptions = [
        'header corruption' => $headerDamage,
        'ciphertext corruption' => $cipherDamage,
        'last tag corruption after valid records' => $lastDamage,
        'truncated record' => substr($archiveBytes, 0, -1),
        'missing final record' => substr($archiveBytes, 0, -(4 + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES)),
        'appended bytes' => $archiveBytes . 'extra',
        'oversized length' => substr_replace($archiveBytes, pack('N', 2097152), $headerLength, 4),
        'reordered records' => substr($archiveBytes, 0, $headerLength)
            . substr($archiveBytes, $secondOffset, $secondLength)
            . substr($archiveBytes, $headerLength, $firstLength)
            . substr($archiveBytes, $secondOffset + $secondLength),
    ];
    foreach ($corruptions as $description => $bytes) {
        file_put_contents($tampered, $bytes);
        backupReject(static fn() => ProtectedBackup::decrypt($key, $tampered, $destination), $description);
        backupCheck(!file_exists($destination), 'no output published after ' . $description);
    }
    chmod($key, 0644);
    clearstatcache();
    backupReject(static fn() => ProtectedBackup::encrypt($key, $source, $destination), 'insecure key permissions');
    chmod($key, 0600);
    $invalidKey = $root . '/invalid-key';
    file_put_contents($invalidKey, 'invalid');
    chmod($invalidKey, 0600);
    backupReject(static fn() => ProtectedBackup::encrypt($invalidKey, $source, $destination), 'invalid key encoding');
    symlink($key, $root . '/linked-key');
    backupReject(static fn() => ProtectedBackup::encrypt($root . '/linked-key', $source, $destination), 'symlink key');
    symlink($root . '/absent', $root . '/linked-output');
    backupReject(static fn() => ProtectedBackup::decrypt($key, $archive, $root . '/linked-output'), 'dangling symlink output');
    $empty = $root . '/empty';
    file_put_contents($empty, '');
    ProtectedBackup::encrypt($key, $empty, $root . '/empty.mcb');
    ProtectedBackup::decrypt($key, $root . '/empty.mcb', $root . '/empty.restored');
    backupCheck(file_get_contents($root . '/empty.restored') === '', 'empty backup round trip');
    backupCheck(glob($root . '/.mucho-protect-*.partial') === [], 'temporary files removed');
    echo "MUCHOPROTECT_BACKUP_OK\n";
} finally {
    foreach (glob($root . '/*') ?: [] as $file) {
        unlink($file);
    }
    foreach (glob($root . '/.mucho-protect-*.partial') ?: [] as $file) {
        unlink($file);
    }
    rmdir($root);
}
