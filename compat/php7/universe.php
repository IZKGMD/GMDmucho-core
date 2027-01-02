<?php
declare(strict_types=1);

/** Public level metadata only. The operator's browser signs protocol v1. */
function mucho7_universe_export(PDO $db, $actor, $now)
{
    if (!is_array($actor) || !isset($actor['role']) || $actor['role'] !== 'owner') {
        throw new RuntimeException('Only the owner can publish MuchoUniverse.');
    }
    $rows = $db->query('SELECT level_id, name, game_version, length, stars FROM levels
        WHERE is_deleted=0 AND is_unlisted=0 AND unlisted2=0 ORDER BY level_id DESC LIMIT 200')->fetchAll(PDO::FETCH_ASSOC);
    $levels = array();
    foreach ($rows as $row) {
        $id = (int)$row['level_id'];
        $name = (string)$row['name'];
        $version = (int)$row['game_version'];
        $length = (int)$row['length'];
        $stars = (int)$row['stars'];
        if ($id < 1 || $id > 9007199254740991 || $name === '' || strlen($name)>256
            || preg_match('/\p{Cc}/u',$name)!==0 || $version<0 || $version>1000
            || $length<0 || $length>5 || $stars<0 || $stars>1000000) {
            continue;
        }
        $levels[] = array('id'=>$id,'name'=>$name,'game_version'=>$version,'length'=>$length,'stars'=>$stars);
    }
    return array('issued_at'=>(int)$now,'levels'=>$levels);
}
