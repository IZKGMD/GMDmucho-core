<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
if ($argc !== 2 || !preg_match('/^[1-9][0-9]{0,17}$/D', $argv[1])) {
    fwrite(STDERR, "Usage: php bin/mucho-review-profile.php ACCOUNT_ID\n");
    exit(64);
}
require dirname(__DIR__).'/vendor/autoload.php';
try {
    $db = (new \MuchoCore\Database\Database())->connection();
    $report = \MuchoCore\User\ProfileScoreObservation::review($db,(int)$argv[1]);
    echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR,"Profile review unavailable. Verify database configuration and migrations.\n");
    exit(1);
}
