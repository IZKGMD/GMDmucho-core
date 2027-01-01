<?php
declare(strict_types=1);

use MuchoCore\Community\PublicRatingFeed;

const MUCHO_V2_RATE_LIMIT_ENDPOINT = '/api/v2/ratings.php';

require_once __DIR__ . '/bootstrap.php';

muchoV2RequireMethod('GET');

$limit = filter_var($_GET['limit'] ?? (string)PublicRatingFeed::DEFAULT_LIMIT, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1, 'max_range' => PublicRatingFeed::MAX_LIMIT],
]);
if ($limit === false) {
    muchoV2Fail('invalid_limit');
}

$afterId = null;
if (array_key_exists('after_id', $_GET)) {
    $value = $_GET['after_id'];
    if (!is_string($value) || preg_match('/^(?:0|[1-9][0-9]*)$/D', $value) !== 1) {
        muchoV2Fail('invalid_after_id');
    }
    $afterId = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    if ($afterId === false) {
        muchoV2Fail('invalid_after_id');
    }
}

try {
    $feed = (new PublicRatingFeed(muchoV2Db()))->read($afterId, $limit);
    muchoV2Send([
        'ok' => true,
        'api' => 'MuchoCore',
        'version' => MUCHO_V2_VERSION,
        'limit' => $limit,
    ] + $feed);
} catch (Throwable $error) {
    error_log('[MuchoCore Rating Feed] ' . get_class($error));
    muchoV2Fail('rating_feed_unavailable', 503);
}
