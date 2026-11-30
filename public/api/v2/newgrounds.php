<?php
declare(strict_types=1);

use MuchoCore\Core\Environment;
use MuchoCore\Music\MusicLibrary;
use MuchoCore\Music\NewgroundsApi;
use MuchoCore\Music\NewgroundsProvider;
use MuchoCore\Music\NewgroundsMetadataIndex;
use MuchoCoreLegacySongs\NetworkCatalog;

require_once __DIR__.'/bootstrap.php';
require_once MUCHO_V2_ROOT.'/patchers/android/legacy-custom-songs/server/legacy-songs/library.php';
muchoV2RequireMethod('GET');
$op = $_GET['op'] ?? 'resolve';
if (!is_string($op)) muchoV2Send(['version'=>1,'error'=>'invalid_operation'],400);
try {
    $api = \MuchoCore\Music\NewgroundsFactory::create(MUCHO_V2_ROOT,'muchoV2Db');
    [$status,$body] = $api->handle($op,$_GET);
    muchoV2Send($body,$status);
} catch (Throwable $e) {
    error_log('[MuchoNewgrounds] '.$e->getMessage());
    muchoV2Send(['version'=>1,'error'=>'catalog_unavailable'],503);
}
