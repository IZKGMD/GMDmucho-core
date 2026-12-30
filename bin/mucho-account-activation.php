<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use MuchoCore\Account\AccountActivationService;
use MuchoCore\Admin\AdminSmtp;
use MuchoCore\Database\Database;

if (PHP_SAPI !== 'cli' || $argc !== 2 || !ctype_digit($argv[1]) || (int)$argv[1] <= 0) {
    fwrite(STDERR, "Usage: php bin/mucho-account-activation.php ACCOUNT_ID\n");
    exit(1);
}
try {
    if (!AdminSmtp::configured() || AdminSmtp::origin() === null) {
        throw new RuntimeException('Configure authenticated SMTP and the canonical HTTPS origin first.');
    }
    $issued = (new AccountActivationService((new Database())->connection()))->issue((int)$argv[1]);
    $link = AdminSmtp::origin() . '/accounts/activate.php?token=' . $issued['token'];
    if (!AdminSmtp::send($issued['email'], 'Activate your MuchoCore account',
        "Confirm your account activation:\n" . $link . "\n\nThis one-time link expires after 30 minutes.\n")) {
        throw new RuntimeException('Activation email delivery failed. Retry to replace the token.');
    }
    fwrite(STDOUT, "Activation email sent.\n");
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
