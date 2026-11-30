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
    $endpoint = (string)Environment::get('MUCHO_NG_PROVIDER_URL','');
    $provider = $endpoint === '' ? null : NewgroundsProvider::http($endpoint,
        (string)Environment::get('MUCHO_NG_PROVIDER_TOKEN',''),MUCHO_V2_ROOT.'/storage/newgrounds-provider-cache');
    $api = new NewgroundsApi(static function (int $id): array {
        $db = muchoV2Db();
        $dir = (string)Environment::get('MUCHO_LEGACY_SONGS_DIR', MUCHO_V2_ROOT.'/storage/music-public');
        return (new MusicLibrary($db,new NetworkCatalog($db,['/music/'=>$dir])))
            ->handle('newgrounds',['id'=>(string)$id]);
    }, $provider,new NewgroundsMetadataIndex(MUCHO_V2_ROOT.'/resources/newgrounds'));
    [$status,$body] = $api->handle($op,$_GET);
    muchoV2Send($body,$status);
} catch (Throwable $e) {
    error_log('[MuchoNewgrounds] '.$e->getMessage());
    muchoV2Send(['version'=>1,'error'=>'catalog_unavailable'],503);
}
