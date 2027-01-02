<?php
declare(strict_types=1);

use MuchoCore\Universe\Registry;
use MuchoCore\Universe\Catalog;
use MuchoCore\Universe\Snapshot;

const MUCHO_V2_RATE_LIMIT_ENDPOINT = '/api/v2/universe.php';

require_once __DIR__ . '/bootstrap.php';

$directory = Registry::directory();
if (!Registry::enabled()) {
    muchoV2Fail('universe_disabled', 404);
}
if (!extension_loaded('sodium')) {
    muchoV2Fail('universe_unavailable', 503);
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    muchoV2Fail('method_not_allowed', 405);
}
try {
    $catalog = new Catalog($directory);
    if ($method === 'POST') {
        $limit = Snapshot::MAX_BODY * 2;
        $contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
        $body = $contentType === 'application/x-www-form-urlencoded'
            ? ($_POST['snapshot'] ?? null)
            : file_get_contents('php://input', false, null, 0, $limit + 1);
        if (!is_string($body) || strlen($body) > $limit) {
            muchoV2Fail('snapshot_too_large', 413);
        }
        try {
            $envelope = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($envelope)) {
                muchoV2Fail('invalid_snapshot', 400);
            }
            $result = $catalog->publish($envelope, time());
        } catch (InvalidArgumentException $error) {
            $code = $error->getMessage();
            muchoV2Fail($code, match ($code) {
                'unknown_peer', 'invalid_signature' => 403,
                'stale_snapshot' => 409,
                default => 400,
            });
        } catch (JsonException) {
            muchoV2Fail('invalid_snapshot', 400);
        }
        muchoV2Send(['ok' => true] + $result);
    }
    $query = $_GET['q'] ?? '';
    $page = filter_var($_GET['page'] ?? '0', FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 0, 'max_range' => 256],
    ]);
    if (!is_string($query) || strlen($query) > 100 || preg_match('/\p{Cc}/u', $query) !== 0 || $page === false) {
        muchoV2Fail('invalid_query', 400);
    }
    muchoV2Send(['ok' => true, 'protocol' => 1] + $catalog->search(trim($query), $page, time()));
} catch (Throwable $error) {
    error_log('[MuchoUniverse] ' . get_class($error));
    muchoV2Fail('universe_unavailable', 503);
}
