<?php

declare(strict_types=1);

use MuchoCore\Level\LevelRepository;

const MUCHO_V2_RATE_LIMIT_ENDPOINT = '/api/v2/levels.php';

require_once __DIR__ . '/bootstrap.php';

muchoV2RequireMethod('GET');

$query = $_GET['q'] ?? '';
if (!is_string($query) || strlen($query) > 100 || preg_match('/\p{Cc}/u', $query) !== 0) {
    muchoV2Fail('invalid_query');
}
$query = trim($query);
if (ctype_digit($query) && filter_var(ltrim($query, '0'), FILTER_VALIDATE_INT) === false) {
    muchoV2Fail('invalid_query');
}

$views = [
    'search' => 0,
    'recent' => 4,
    'downloaded' => 1,
    'liked' => 2,
    'featured' => 6,
    'rated' => 11,
];
$view = $_GET['view'] ?? ($query === '' ? 'recent' : 'search');
if (!is_string($view) || !isset($views[$view]) || ($query !== '' && $view !== 'search')) {
    muchoV2Fail('invalid_view');
}

$page = filter_var($_GET['page'] ?? '0', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 0, 'max_range' => 1000],
]);
if ($page === false) {
    muchoV2Fail('invalid_page');
}

$gameVersion = filter_var($_GET['game_version'] ?? '0', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 0, 'max_range' => 1000],
]);
if ($gameVersion === false) {
    muchoV2Fail('invalid_game_version');
}

try {
    $limit = 10;
    $offset = $page * $limit;
    $result = (new LevelRepository(muchoV2Db()))->search(
        type: $views[$view],
        search: $query,
        // Without a compatibility filter, include all modern award tiers.
        gameVersion: $gameVersion ?: PHP_INT_MAX,
        offset: $offset,
        limit: $limit,
        literalSearch: true,
    );

    $levels = [];
    foreach ($result['levels'] as $row) {
        $levels[] = [
            'id' => (int)$row['level_id'],
            'name' => $row['name'],
            'creator' => [
                'account_id' => (int)$row['account_id'],
                'user_id' => (int)$row['user_id'],
                'name' => $row['username'],
            ],
            'game_version' => (int)$row['game_version'],
            'level_version' => (int)$row['level_version'],
            'length' => (int)$row['length'],
            'downloads' => (int)$row['downloads'],
            'likes' => (int)$row['likes'],
            'stars' => (int)$row['stars'],
            'featured' => (int)$row['featured'] > 0,
            'award' => match ((int)$row['epic']) {
                1 => 'epic',
                2 => 'legendary',
                3 => 'mythic',
                default => (int)$row['featured'] > 0 ? 'featured' : null,
            },
            'custom_song_id' => $row['song_protocol_id'] === null ? null : (int)$row['song_protocol_id'],
        ];
    }

    muchoV2Send([
        'ok' => true,
        'api' => 'MuchoCore',
        'version' => MUCHO_V2_VERSION,
        'levels' => $levels,
        'page' => $page,
        'page_size' => $limit,
        'total' => $result['total'],
        'next_page' => $page < 1000 && $offset + $limit < $result['total'] ? $page + 1 : null,
    ]);
} catch (Throwable $error) {
    error_log('[MuchoCore Levels API] ' . $error->getMessage());
    muchoV2Fail('catalog_unavailable', 503);
}
