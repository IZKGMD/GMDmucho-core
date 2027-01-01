<?php

declare(strict_types=1);

use MuchoCore\Security\ProtectedBackup;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/Security/ProtectedBackup.php';

$command = $argv[1] ?? '';
if (!(($command === 'keygen' && $argc === 3)
    || (in_array($command, ['encrypt', 'decrypt'], true) && $argc === 5))) {
    fwrite(STDERR, "Usage:\n"
        . "  php bin/mucho-protect-backup.php keygen KEY_FILE\n"
        . "  php bin/mucho-protect-backup.php encrypt KEY_FILE INPUT OUTPUT\n"
        . "  php bin/mucho-protect-backup.php decrypt KEY_FILE INPUT OUTPUT\n");
    exit(2);
}

try {
    if ($command === 'keygen') {
        ProtectedBackup::generateKey($argv[2]);
    } elseif ($command === 'encrypt') {
        ProtectedBackup::encrypt($argv[2], $argv[3], $argv[4]);
    } else {
        ProtectedBackup::decrypt($argv[2], $argv[3], $argv[4]);
    }
    fwrite(STDOUT, "Protected backup operation completed.\n");
} catch (RuntimeException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
} catch (Throwable $error) {
    fwrite(STDERR, "Protected backup operation failed.\n");
    exit(1);
}
