<?php

declare(strict_types=1);

use MuchoCore\Database\Database;
use MuchoCore\Music\AuthorizedSongAlias;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (!in_array($argc, [3, 4], true)
    || !isset($argv[2]) || preg_match('/^[1-9][0-9]{0,9}$/D', $argv[2]) !== 1
    || (float) $argv[2] > 2147483647
    || !($argc === 4 && $argv[1] === '--authorized' && preg_match('/^[1-9][0-9]{0,9}$/D', $argv[3]) === 1
        && (float) $argv[3] <= 2147483647 || $argc === 3 && $argv[1] === '--revoke')) {
    fwrite(STDERR, "Usage: php bin/mucho-newgrounds-grant.php --authorized NG_ID LOCAL_ID\n"
        . "       php bin/mucho-newgrounds-grant.php --revoke NG_ID\n");
    exit(2);
}
require dirname(__DIR__) . '/vendor/autoload.php';

try {
    $aliases = AuthorizedSongAlias::configured((new Database())->connection());
    if ($argv[1] === '--authorized') {
        $aliases->grant((int) $argv[2], (int) $argv[3]);
        echo "Authorized local recording mapped to Newgrounds ID.\n";
    } else {
        $aliases->revoke((int) $argv[2]);
        echo "Alias revoked; local song and levels remain unchanged.\n";
    }
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
} catch (Throwable $error) {
    fwrite(STDERR, "Alias operation failed. Check migrations and local music configuration.\n");
    exit(1);
}
