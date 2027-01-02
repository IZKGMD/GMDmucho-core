<?php

declare(strict_types=1);

use MuchoCore\Music\SongCatalogApi;

require_once __DIR__ . '/bootstrap.php';

muchoV2RequireMethod('GET');
try {
    [$status, $body] = (new SongCatalogApi(muchoV2Db()))->handle($_GET);
    muchoV2Send($body, $status);
} catch (Throwable $error) {
    error_log('[MuchoCore] Song catalog temporarily unavailable.');
    muchoV2Send(['error' => 'catalog_unavailable'], 503);
}
