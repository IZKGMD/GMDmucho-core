<?php
declare(strict_types=1);
use Mucho\NewgroundsDirect\{AudioPortal,DirectApi};
require_once __DIR__.'/bootstrap.php';
require_once MUCHO_V2_ROOT.'/services/newgrounds-direct/src/AudioPortal.php';
require_once MUCHO_V2_ROOT.'/services/newgrounds-direct/src/DirectApi.php';
muchoV2RequireMethod('GET');
try {
    [$status,$body]=(new DirectApi(new AudioPortal(),MUCHO_V2_ROOT.'/storage/newgrounds-direct-cache'))->handle($_GET);
    muchoV2Send($body,$status);
} catch(Throwable $e) {
    error_log('[MuchoNewgroundsDirect] '.$e->getMessage());
    muchoV2Send(['version'=>2,'error'=>'service_unavailable'],503);
}
