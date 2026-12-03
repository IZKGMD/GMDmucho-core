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
    'id' => 4,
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

$filters = [];
$length = $_GET['length'] ?? null;
if ($length !== null) {
    if (!is_string($length) || !preg_match('/^[0-5]$/D', $length)) {
        muchoV2Fail('invalid_length');
    }
    $filters['len'] = $length;
}

$award = $_GET['award'] ?? null;
if ($award !== null) {
    if (!is_string($award) || !in_array($award, ['featured', 'epic', 'legendary', 'mythic'], true)) {
        muchoV2Fail('invalid_award');
    }
    $filters[$award] = '1';
}

$rating = $_GET['rating'] ?? null;
if ($rating !== null) {
    if (!is_string($rating) || !in_array($rating, ['rated', 'unrated'], true)) {
        muchoV2Fail('invalid_rating');
    }
    $filters[$rating === 'rated' ? 'star' : 'noStar'] = '1';
}

foreach (['original' => 'original', 'two_player' => 'twoPlayer', 'verified_coins' => 'coins'] as $parameter => $filter) {
    $value = $_GET[$parameter] ?? '0';
    if (!is_string($value) || !in_array($value, ['0', '1'], true)) {
        muchoV2Fail('invalid_' . $parameter);
    }
    $filters[$filter] = $value;
}

$cursorMode = $view === 'id';
$beforeId = null;
if ($cursorMode) {
    if ($page !== 0) {
        muchoV2Fail('invalid_page');
    }
    $rawCursor = $_GET['before_id'] ?? '0';
    $beforeId = filter_var($rawCursor, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 0],
    ]);
    if ($beforeId === false) {
        muchoV2Fail('invalid_before_id');
    }
} elseif (isset($_GET['before_id'])) {
    muchoV2Fail('invalid_before_id');
}

$includeTotal = $_GET['include_total'] ?? ($cursorMode ? '0' : '1');
if (!is_string($includeTotal) || !in_array($includeTotal, ['0', '1'], true)) {
    muchoV2Fail('invalid_include_total');
}
$includeTotal = $includeTotal === '1';
if ($cursorMode && $includeTotal) {
    muchoV2Fail('invalid_include_total');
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
        limit: $includeTotal ? $limit : $limit + 1,
        input: $filters,
        literalSearch: true,
        includeTotal: $includeTotal,
        beforeId: $beforeId,
    );

    $hasMore = $includeTotal
        ? $offset + $limit < $result['total']
        : count($result['levels']) > $limit;
    $levels = [];
    foreach (array_slice($result['levels'], 0, $limit) as $row) {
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
            'difficulty' => (int)$row['difficulty'],
            'demon' => (bool)$row['demon'],
            'demon_difficulty' => (int)$row['demon_difficulty'],
            'auto' => (bool)$row['auto_level'],
            'coins' => (int)$row['coins'],
            'coins_verified' => (bool)$row['coins_verified'],
            'two_player' => (bool)$row['two_player'],
            'original_level_id' => (int)$row['original_level_id'],
            'object_count' => (int)$row['object_count'],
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

    $payload = [
        'ok' => true,
        'api' => 'MuchoCore',
        'version' => MUCHO_V2_VERSION,
        'levels' => $levels,
        'page' => $page,
        'page_size' => $limit,
        'total' => $includeTotal ? $result['total'] : null,
        'next_page' => !$cursorMode && $page < 1000 && $hasMore ? $page + 1 : null,
    ];
    if ($cursorMode) {
        $payload['next_before_id'] = $hasMore ? $levels[count($levels) - 1]['id'] : null;
    }
    muchoV2Send($payload);
} catch (Throwable $error) {
    error_log('[MuchoCore Levels API] ' . $error->getMessage());
    muchoV2Fail('catalog_unavailable', 503);
}
