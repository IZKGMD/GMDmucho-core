<?php

declare(strict_types=1);

use MuchoCore\Score\ScoreIntegrity;

if (in_array('--compiled', $argv, true)) {
    require dirname(__DIR__, 2) . '/compat/php7/domain.php';
} else {
    require dirname(__DIR__, 2) . '/src/Score/ScoreIntegrity.php';
}

$regularWriter = (string)file_get_contents(
    dirname(__DIR__, 2) . '/src/Score/LevelScoreController.php'
);
$platformerWriter = (string)file_get_contents(
    dirname(__DIR__, 2) . '/src/Score/PlatformerScoreController.php'
);

if (
    !str_contains($regularWriter, 'ON DUPLICATE KEY UPDATE') ||
    !str_contains($regularWriter, 'LAST_INSERT_ID(score_id)') ||
    !str_contains($regularWriter, 'percent=GREATEST(percent,VALUES(percent))')
) {
    throw new RuntimeException('regular score writer lost atomic best-score upsert');
}

if (
    !str_contains($platformerWriter, 'ON DUPLICATE KEY UPDATE') ||
    !str_contains($platformerWriter, 'LAST_INSERT_ID(score_id)') ||
    !str_contains($platformerWriter, 'VALUES(time_ms)<time_ms') ||
    !str_contains($platformerWriter, 'VALUES(points)>points')
) {
    throw new RuntimeException('platformer score writer lost atomic best-score upsert');
}

$trusted = ScoreIntegrity::evaluateRegular(
    42, 100, 50, 120, 'progress'
);

if ($trusted['status'] !== ScoreIntegrity::STATUS_TRUSTED) {
    throw new RuntimeException('normal score must remain trusted');
}

$suspicious = ScoreIntegrity::evaluateRegular(
    100, 1, 1, 2, ''
);

if ($suspicious['status'] !== ScoreIntegrity::STATUS_SUSPICIOUS) {
    throw new RuntimeException('impossible regular score was not flagged');
}

$incomplete = ScoreIntegrity::evaluateRegular(100, 0, 0, 0, '',
    ['attempts','clicks','play_time','progresses']);
if ($incomplete['status'] !== ScoreIntegrity::STATUS_UNASSESSED ||
    $incomplete['risk_score'] !== 0 || count($incomplete['metrics']['missing_fields']) !== 4) {
    throw new RuntimeException('missing telemetry is not an observed zero');
}
if (ScoreIntegrity::effectiveStatus($incomplete) !== ScoreIntegrity::STATUS_UNASSESSED) {
    throw new RuntimeException('unassessed status must survive persistence');
}
$platformer = ScoreIntegrity::evaluatePlatformer(
    100,
    500
);

if ($platformer['status'] !== ScoreIntegrity::STATUS_SUSPICIOUS) {
    throw new RuntimeException('impossible platformer score was not flagged');
}

if (!ScoreIntegrity::quarantineEnabled()) {
    putenv('MUCHO_ANTICHEAT_QUARANTINE=1');
    $_ENV['MUCHO_ANTICHEAT_QUARANTINE'] = '1';
}

if (!ScoreIntegrity::quarantineEnabled()) {
    throw new RuntimeException('quarantine feature flag contract failed');
}

if (ScoreIntegrity::effectiveStatus($suspicious) !== ScoreIntegrity::STATUS_QUARANTINED) {
    throw new RuntimeException('suspicious score must persist as quarantined when quarantine is enabled');
}

// Missing telemetry table intentionally forces a verdict write failure.
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE score_fixture (id INTEGER PRIMARY KEY)');
$write = static function () use ($db): int {
    $db->exec('INSERT INTO score_fixture DEFAULT VALUES');
    return (int)$db->lastInsertId();
};
$failed = false;
try {
    ScoreIntegrity::persist($db, $write, 'regular', 1, 1, $suspicious);
} catch (PDOException $error) {
    $failed = true;
}
if (!$failed || $db->inTransaction() || (int)$db->query('SELECT COUNT(*) FROM score_fixture')->fetchColumn() !== 0) {
    throw new RuntimeException('quarantine must roll back score without verdict');
}
ScoreIntegrity::persist($db, static fn () => null, 'regular', 1, 1, $trusted);
if ($db->inTransaction()) {
    throw new RuntimeException('unchanged score must close transaction without writing verdict');
}
$_ENV['MUCHO_ANTICHEAT_QUARANTINE'] = '0';
ScoreIntegrity::persist($db, $write, 'regular', 1, 1, $trusted);
if ($db->inTransaction() || (int)$db->query('SELECT COUNT(*) FROM score_fixture')->fetchColumn() !== 1) {
    throw new RuntimeException('telemetry failure must not block score in observation mode');
}
echo "score-integrity-contract: OK
";
