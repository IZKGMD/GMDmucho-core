<?php
declare(strict_types=1);
namespace MuchoCore\Music;

use MuchoCore\Core\Environment;
use MuchoCoreLegacySongs\NetworkCatalog;
use PDO;

final class NewgroundsFactory
{
    public static function create(string $root, callable $db): NewgroundsApi
    {
        $dir=(string)Environment::get('MUCHO_LEGACY_SONGS_DIR',$root.'/storage/music-public');
        $url=(string)Environment::get('MUCHO_NG_PROVIDER_URL','');
        $format=(string)Environment::get('MUCHO_NG_PROVIDER_FORMAT','json');
        $provider=$url===''?null:NewgroundsProvider::http($url,
            (string)Environment::get('MUCHO_NG_PROVIDER_TOKEN',''),$root.'/storage/newgrounds-provider-cache',$format);
        $importer=null;
        if ($provider!==null && $format==='json' && Environment::get('MUCHO_NG_AUTO_IMPORT','0')==='1') {
            $importer=new NewgroundsAutoImport($db(),$dir,$root.'/storage/newgrounds-import',
                (string)Environment::get('MUCHO_NG_MEDIA_BASE',''),
                (string)Environment::get('MUCHO_PUBLIC_URL',''));
        }
        return new NewgroundsApi(static fn(int $id):array=>
            (new MusicLibrary($db(),new NetworkCatalog($db(),['/music/'=>$dir])))
                ->handle('newgrounds',['id'=>(string)$id]),$provider,
            new NewgroundsMetadataIndex($root.'/resources/newgrounds'),$importer);
    }
}
