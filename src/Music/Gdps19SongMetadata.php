<?php
declare(strict_types=1);
namespace MuchoCore\Music;

/** Metadata parser for the documented 1.9 GDPS web API. No media grant inferred. */
final class Gdps19SongMetadata
{
    public static function parse(int $id,string $raw):array
    {
        if (strlen($raw)>16384) return [503,null];
        $v=json_decode($raw,true);
        if (!is_array($v)) return [503,null];
        if (($v['success']??null)===false && ($v['error']['type']??null)==='not_found') return [404,null];
        $d=$v['data']??null;
        if (($v['success']??null)!==true || !is_array($d) ||
            ($d['id']??null)!==$id || ($d['ingame_song_source']??null)!==0 ||
            ($d['artist_approved']??null)!==true) return [404,null];
        // Reuse the standard field validation. Do not expose the upstream audio URL.
        foreach (['title','artist_name'] as $k) {
            if (!is_string($d[$k]??null) || trim($d[$k])==='' || strlen($d[$k])>512 ||
                !preg_match('//u',$d[$k]) || preg_match('/[\x00-\x1f\x7f]/',$d[$k])) return [503,null];
        }
        return [200,['id'=>$id,'title'=>$d['title'],'artist'=>$d['artist_name'],'metadata_allowed'=>true]];
    }
}
