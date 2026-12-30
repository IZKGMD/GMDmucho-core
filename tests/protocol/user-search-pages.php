<?php

declare(strict_types=1);

use MuchoCore\Account\AccountAuthenticator;
use MuchoCore\Account\AccountRepository;
use MuchoCore\Http\Request;
use MuchoCore\Protocol\GdUserEncoder;
use MuchoCore\User\UserController;
use MuchoCore\User\UserRepository;
use MuchoCore\User\UserService;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE accounts (account_id INTEGER PRIMARY KEY, username TEXT, role_id INTEGER, is_active INTEGER, is_banned INTEGER);
    CREATE TABLE roles (id INTEGER, code TEXT);
    CREATE TABLE mucho_clans (clan_id INTEGER, tag TEXT);
    CREATE TABLE mucho_clan_members (account_id INTEGER, clan_id INTEGER);
    CREATE TABLE profiles (account_id INTEGER, user_id INTEGER, stars, moons, demons, diamonds,
        secret_coins, user_coins, creator_points, icon_id, icon_type, glow, demon_info, star_info,
        platformer_info, explosion, cube, ship, ball, ufo, wave, robot, spider, swing, jetpack,
        color1, color2, color3, special)');
$insert = $db->prepare('INSERT INTO accounts VALUES (?, ?, NULL, 1, 0)');
for ($id = 1; $id <= 11; ++$id) {
    $insert->execute([$id, 'Player' . $id]);
}

$controller = new UserController(new UserService(
    $db, new AccountAuthenticator($db), new AccountRepository($db),
    new UserRepository($db), new GdUserEncoder()
));

$failures = [];
foreach (['search' => 'getGJUsers20', 'search209' => 'getGJUserSearch'] as $method => $route) {
    $send = static function (array $post) use ($controller, $method, $route): string {
        return $controller->$method(new Request('POST', '/' . $route, [], $post, []))->body;
    };
    $query = ['str' => 'Player'];
    $first = $send($query);
    if (!str_ends_with($first, '#11:0:10') || $send($query + ['page' => '0']) !== $first) {
        $failures[] = "$route default page";
    }
    foreach ([1, '01'] as $page) {
        $body = $send($query + ['page' => $page]);
        if (!str_starts_with($body, '1:Player11:') || !str_ends_with($body, '#11:10:10')) {
            $failures[] = "$route second page " . json_encode($page);
        }
    }
    foreach (['abc', '', '1.5', ['1'], null, -1, 1001, PHP_INT_MAX . '0'] as $page) {
        if ($send($query + ['page' => $page]) !== '-1') {
            $failures[] = "$route invalid page " . json_encode($page);
        }
    }
    if ($method === 'search209') {
        foreach (['search', 'query'] as $alias) {
            if ($send([$alias => 'Player']) !== $first) {
                $failures[] = "$route alias $alias";
            }
        }
    }
}
if ($failures !== []) {
    throw new RuntimeException(implode("\n", $failures));
}
echo "PASS user search pagination\n";
