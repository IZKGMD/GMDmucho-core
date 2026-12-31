<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use MuchoCore\Community\PublicRatingFeed;

if (getenv('TEST_DB_HOST') !== '127.0.0.1' || !getenv('TEST_DB_ROOT_PASSWORD')) {
    throw new RuntimeException('Rating feed integration requires isolated MariaDB.');
}
$dsn = 'mysql:host=127.0.0.1;port=' . (getenv('TEST_DB_PORT') ?: '3306');
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false];
$password = (string)getenv('TEST_DB_ROOT_PASSWORD');
$server = new PDO($dsn, 'root', $password, $options);
$name = 'mc_rating_feed_' . bin2hex(random_bytes(5));
function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo 'PASS ' . $label . PHP_EOL;
}
try {
    $server->exec('CREATE DATABASE ' . $name);
    $db = new PDO($dsn . ';dbname=' . $name, 'root', $password, $options);
    $db->exec("CREATE TABLE accounts (
        account_id BIGINT UNSIGNED PRIMARY KEY, username VARCHAR(40) NOT NULL,
        is_active TINYINT NOT NULL, is_banned TINYINT NOT NULL
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE levels (
        level_id BIGINT UNSIGNED PRIMARY KEY, account_id BIGINT UNSIGNED NOT NULL,
        name VARCHAR(40) NOT NULL, stars TINYINT NOT NULL, featured TINYINT NOT NULL, epic TINYINT NOT NULL,
        is_deleted TINYINT NOT NULL, is_unlisted TINYINT NOT NULL, unlisted2 TINYINT NOT NULL
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE moderation_logs (
        id BIGINT UNSIGNED PRIMARY KEY, level_id BIGINT UNSIGNED NOT NULL,
        moderator_account_id BIGINT NOT NULL, action VARCHAR(64) NOT NULL,
        details TEXT, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB");
    $db->exec("INSERT INTO accounts VALUES (1,'Public maker',1,0),(2,'Banned maker',1,1),(3,'Inactive maker',0,0)");
    $db->exec("INSERT INTO levels VALUES
        (10,1,'Rated',8,1,1,0,0,0),(11,1,'Second',10,1,3,0,0,0),
        (12,1,'Unlisted',10,1,0,0,1,0),(13,1,'Private',10,1,0,0,0,1),
        (14,1,'Deleted',10,1,0,1,0,0),(15,2,'Banned creator',10,1,0,0,0,0),
        (16,3,'Inactive creator',10,1,0,0,0,0),(17,1,'Unrated',0,0,0,0,0,0)");
    $db->exec("INSERT INTO moderation_logs (id,level_id,moderator_account_id,action,details) VALUES
        (1,10,999,'RATE_APPLIED','private metadata'),
        (2,12,999,'RATE_APPLIED','private metadata'),
        (3,10,999,'SUGGESTION_SENT','private metadata'),
        (4,13,999,'RATE_APPLIED','private metadata'),
        (5,11,999,'STAR_RATE_APPLIED','private metadata'),
        (6,14,999,'RATE_APPLIED','private metadata'),
        (7,15,999,'RATE_APPLIED','private metadata'),
        (8,16,999,'RATE_APPLIED','private metadata'),
        (9,17,999,'RATE_APPLIED','private metadata'),
        (10,10,999,'RATE_APPLIED','private metadata')");
    $read = new PublicRatingFeed($db);
    $first = $read->read(null, 2);
    check(array_column($first['events'], 'event_id') === [5,10] && $first['next_after_id'] === 10
        && $first['snapshot_truncated'] && !$first['has_more'], 'initial chronological snapshot is bounded');
    $page = $read->read(0, 2);
    check(array_column($page['events'], 'event_id') === [1,5] && $page['has_more']
        && $page['next_after_id'] === 5, 'cursor skips private, unrelated and unapproved actions');
    check($page['events'][0]['level']['award'] === 'epic' && $page['events'][1]['level']['award'] === 'mythic',
        'current award state is explicit');
    $rest = $read->read($page['next_after_id'], 2);
    check(array_column($rest['events'], 'event_id') === [10] && !$rest['has_more'], 'next page has no overlap');
    $empty = $read->read(10);
    check($empty['events'] === [] && $empty['next_after_id'] === 10 && !$empty['has_more'], 'empty poll preserves cursor');
    $encoded = json_encode($page, JSON_THROW_ON_ERROR);
    check(!str_contains($encoded, 'private metadata') && !str_contains($encoded, '999')
        && !str_contains($encoded, 'moderator_account_id'), 'moderator identities and audit details never leave database');
    $db->exec("UPDATE levels SET is_unlisted=1 WHERE level_id=10");
    check(array_column($read->read(0)['events'], 'event_id') === [5], 'visibility changes remove prior events immediately');
    $rejected = false;
    try {$read->read(0, 51);} catch (InvalidArgumentException $error) {$rejected = true;}
    check($rejected, 'unbounded feed page rejected');
    echo "MUCHOCORE_PUBLIC_RATING_FEED_OK\n";
} finally {
    $server->exec('DROP DATABASE IF EXISTS ' . $name);
}
