<?php
declare(strict_types=1);
namespace MuchoCore\Music;

/** Parse the GD key/value song wire format. Metadata only; never authorize media. */
final class GdSongMetadata
{
    public static function parse(int $id, string $raw): array
    {
        $raw=trim($raw);
        if (in_array($raw,['-1','-2'],true)) return [404,null];
        if ($raw==='' || strlen($raw)>16384) return [503,null];
        $parts=explode('~|~',$raw);
        if (count($parts)%2 || count($parts)>64) return [503,null];
        $fields=[];
        for ($i=0;$i<count($parts);$i+=2) {
            $k=$parts[$i];
            if (!ctype_digit($k) || array_key_exists($k,$fields)) return [503,null];
            $fields[$k]=$parts[$i+1];
        }
        if (($fields[1]??null)!==(string)$id || trim($fields[2]??'')==='' ||
            trim($fields[4]??'')==='' || strlen($fields[2])>512 || strlen($fields[4])>512 ||
            !preg_match('//u',$fields[2].$fields[4]) ||
            preg_match('/[\x00-\x1f\x7f]/',$fields[2].$fields[4])) return [503,null];
        return [200,['id'=>$id,'title'=>$fields[2],'artist'=>$fields[4],'metadata_allowed'=>true]];
    }
}
